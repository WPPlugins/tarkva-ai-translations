<?php

namespace TarkvaAit\Pipeline;

use TarkvaAit\Language\Language;
use TarkvaAit\Language\Registry;
use TarkvaAit\Pipeline\Engine\EngineAdapter;
use TarkvaAit\Pipeline\Engine\EngineRegistry;
use TarkvaAit\Queue\QueueStore;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Status;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class Worker {
	/** @var array<string, int> */
	private array $down = array();

	public function __construct(
		private readonly Registry $registry,
		private readonly QueueStore $queue,
		private readonly TextStore $store,
		private readonly EngineRegistry $engines,
		private readonly Glossary $glossary,
		private readonly Budget $budget,
	) {}

	/** @return array<string, mixed> */
	public function translate_now( int $source_id, int $lang_id ): array {
		$stats = array( 'claimed' => 0, 'translated' => 0, 'failed' => 0, 'deferred' => 0, 'batched' => 0, 'engines' => array() );
		$this->queue->retranslate( $source_id, $lang_id );
		$jobs = $this->queue->claim_text( $source_id, $lang_id );
		if ( $jobs ) {
			$stats['claimed'] = count( $jobs );
			$this->process( $lang_id, $jobs, $stats );
		}
		return $stats;
	}

	/** @param object[] $jobs */
	public function process( int $lang_id, array $jobs, array &$stats ): void {
		if ( ! $jobs ) {
			return;
		}
		$site_source = $this->registry->source();
		$target      = $this->registry->by_id( $lang_id );
		if ( ! $site_source || ! $target || $target->is_source() ) {
			foreach ( $jobs as $job ) {
				$this->queue->fail( (int) $job->id, 'Language not configured', 1 );
				++$stats['failed'];
			}
			return;
		}
		foreach ( $jobs as $i => $job ) {
			$context = json_decode( (string) ( $job->context ?? '' ), true ) ?: array();
			if ( empty( $context['retranslate'] ) && ! apply_filters( 'tarkva_ait_queue_text', true, $lang_id, $context ) ) {
				$this->queue->complete( (int) $job->id );
				unset( $jobs[ $i ] );
			}
		}
		if ( ! $jobs ) {
			return;
		}
		global $wpdb;
		$ids   = array_map( static fn( $j ) => (int) $j->source_id, $jobs );
		$langs = $wpdb->get_results( $wpdb->prepare( 'SELECT id, lang_id FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Schema::table( 'sources' ) ), $ids ) ), OBJECT_K );
		$groups = array();
		foreach ( $jobs as $job ) {
			$groups[ (int) ( $langs[ $job->source_id ]->lang_id ?? $site_source->id ) ][] = $job;
		}
		foreach ( $groups as $src_lang_id => $group ) {
			$source = 0 === $src_lang_id ? self::msgid_language() : ( $this->registry->by_id( $src_lang_id ) ?? $site_source );
			$this->process_group( $source, $target, $group, $stats );
		}
	}

	private function glossary_language( Language $source ): int {
		if ( 0 !== $source->id ) {
			return $source->id;
		}
		$site = $this->registry->source();
		$iso  = static fn( string $locale ): string => strtolower( (string) strtok( $locale, '_' ) );
		return $site && $iso( $site->locale ) === $iso( $source->locale ) ? $site->id : 0;
	}

	private function memory( object $src, Language $source, Language $target ): ?string {
		$text = (string) $src->text;
		if ( str_contains( $text, '<' ) || str_contains( $text, '&' ) || ! preg_match( '/\S\s+\S/u', $text ) ) {
			return null;
		}
		$langs = array( $source->id => true );
		$langs[ $this->glossary_language( $source ) ] = true;
		if ( 0 !== $source->id && $this->glossary_language( self::msgid_language() ) === $source->id ) {
			$langs[0] = true;
		}
		$formats = array( \TarkvaAit\Store\Text::FORMAT_PLAIN, \TarkvaAit\Store\Text::FORMAT_HTML );
		if ( ! preg_match( '/%(?:\d+\$)?[a-z]|\{/i', $text ) ) {
			$formats[] = \TarkvaAit\Store\Text::FORMAT_PRINTF;
		}
		$hashes = array();
		foreach ( array_keys( $langs ) as $lang_id ) {
			foreach ( $formats as $format ) {
				if ( $format !== (int) $src->format || (int) $lang_id !== (int) $src->lang_id ) {
					$hashes[] = \TarkvaAit\Store\Text::hash( \TarkvaAit\Store\Text::normalize( $text, $format ), $format, (int) $lang_id );
				}
			}
		}
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT t.text FROM %i s JOIN %i t ON t.source_id = s.id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 AND t.status IN (1,2,3,4) WHERE s.hash IN (' . implode( ',', array_fill( 0, count( $hashes ), '%s' ) ) . ') ORDER BY t.status DESC LIMIT 1', array_merge( array( Schema::table( 'sources' ), Schema::table( 'translations' ), $target->id ), $hashes ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a list of %s placeholders filled from $hashes.
		return is_string( $found ) && '' !== $found ? $found : null;
	}

	private static function msgid_language(): Language {
		$locale = (string) apply_filters( 'tarkva_ait_gettext_msgid_locale', 'en_US' );
		return new Language( 0, $locale, null, 'en', array(), 'English', 'English', false, Language::ROLE_SOURCE, Language::STATUS_ACTIVE, 0, array() );
	}

	/** @param object[] $jobs */
	private function process_group( Language $source, Language $target, array $jobs, array &$stats ): void {
		$chain = $this->engines->chain( $source, $target );
		if ( ! $chain ) {
			$this->down['none'] = 300;
			$stats['down']      = true;
			foreach ( $jobs as $job ) {
				$this->queue->release( (int) $job->id, 300, 'No engine is set up and ready.' );
			}
			return;
		}
		$ready = array_values( array_filter( $chain, static fn( EngineAdapter $e ): bool => 0 === Engine\EngineHealth::down_until( $e->id() ) ) );
		if ( ! $ready ) {
			$wait              = max( 60, min( array_map( static fn( EngineAdapter $e ): int => Engine\EngineHealth::down_until( $e->id() ), $chain ) ) - time() );
			$this->down['all'] = $wait;
			$stats['down']     = true;
			foreach ( $jobs as $job ) {
				$this->queue->release( (int) $job->id, $wait, (string) ( $job->last_error ?? '' ) );
			}
			return;
		}
		$chain = $ready;

		$items = array();
		$jobs_by_id = array();
		$sending    = array();
		$gloss = $this->glossary_language( $source );
		$dnt   = $this->glossary->dnt_terms( $gloss );
		$llm_only = (bool) $chain;
		foreach ( $chain as $engine ) {
			$llm_only = $llm_only && $engine instanceof Engine\UsesGlossary;
		}
		$mask = $llm_only ? array() : $dnt;
		foreach ( $jobs as $job ) {
			$src = $this->store->source( (int) $job->source_id );
			if ( ! $src || ! in_array( (int) $job->kind, array( QueueStore::KIND_TEXT, QueueStore::KIND_PLURAL ), true ) ) {
				$this->queue->complete( (int) $job->id );
				continue;
			}
			$context  = json_decode( (string) $job->context, true ) ?: array();
			if ( 'gettext' === ( $context['type'] ?? '' ) && \TarkvaAit\Gettext\GettextLayer::personal( (string) $src->text ) ) {
				$this->queue->complete( (int) $job->id );
				continue;
			}
			$fix      = self::fix_hint( $job );
			if ( '' !== $fix ) {
				$context['fix'] = $fix;
			}
			$existing = $this->store->translation( (int) $src->id, $target->id );
			if ( $existing && ! in_array( (int) $existing->status, Status::MT_OVERWRITABLE, true ) && empty( $context['retranslate'] ) ) {
				$this->queue->complete( (int) $job->id );
				continue;
			}
			$memory = QueueStore::KIND_TEXT === (int) $job->kind && empty( $context['retranslate'] ) ? ( $this->memory( $src, $source, $target ) ?? ( $this->store->number_variants( array( (string) $src->text ), (int) $src->format, (int) $src->lang_id, $target )[ (string) $src->text ] ?? null ) ?? $this->shown_memory( $src, $target ) ) : null;
			if ( null !== $memory ) {
				$this->store->save_translation( (int) $src->id, $target->id, $memory, Status::MACHINE, 'memory' );
				$this->queue->complete( (int) $job->id );
				++$stats['translated'];
				$stats['engines']['memory'] = ( $stats['engines']['memory'] ?? 0 ) + 1;
				continue;
			}
			$visible  = (string) preg_replace( Placeholders::TOKEN_PATTERN, ' ', Placeholders::protect( (string) $src->text, (int) $src->format )['text'] );
			$glossary = $this->glossary->matches( $visible, $gloss, $target->locale );
			$jobs_by_id[ (int) $job->id ] = array( 'job' => $job, 'src' => $src, 'parts' => array(), 'done' => array(), 'error' => '' );
			$mine = array();

			if ( QueueStore::KIND_PLURAL === (int) $job->kind ) {
				foreach ( $this->plural_parts( (int) $src->id, (string) $src->text, $target ) as $form => $part ) {
					$mine += $this->item( $job, 'f' . $form, $part['text'], (int) $src->format, $mask, $glossary, $context + array( 'plural_form' => $form, 'example_number' => $part['n'], 'note' => sprintf( 'Plural form %d of %s, used for numbers like %d.', $form, $target->full_name(), $part['n'] ) ) );
				}
			} else {
				$markup_only = \TarkvaAit\Store\Text::FORMAT_HTML === (int) $src->format && ! preg_match( '/\p{L}/u', wp_strip_all_tags( (string) $src->text ) );
				$blocks      = LongText::blocks( (string) $src->text, (int) $src->format );
				if ( $blocks ) {
					$known = empty( $context['retranslate'] ) ? $this->block_texts( $blocks, (int) $src->lang_id, $target->id ) : array();
					$n = 0;
					foreach ( $blocks as $at => $block ) {
						if ( isset( $known[ $block ] ) ) {
							continue;
						}
						$seen  = (string) preg_replace( Placeholders::TOKEN_PATTERN, ' ', Placeholders::protect( $block, \TarkvaAit\Store\Text::FORMAT_HTML )['text'] );
						$part  = array( 'part' => ( $at + 1 ) . '/' . count( $blocks ) );
						$prior = $at > 0 ? ( $known[ $blocks[ $at - 1 ] ] ?? null ) : null;
						if ( null !== $prior ) {
							$part['before'] = self::tail( (string) $prior );
						}
						$mine += $this->item( $job, 'b' . $n++, $block, \TarkvaAit\Store\Text::FORMAT_HTML, $mask, $this->glossary->matches( $seen, $gloss, $target->locale ), $part + $context );
					}
				} elseif ( ! $markup_only ) {
					$mine += $this->item( $job, 'm', (string) $src->text, (int) $src->format, $mask, $glossary, $context );
				}
				if ( \TarkvaAit\Store\Text::FORMAT_HTML === (int) $src->format ) {
					foreach ( self::attribute_texts( (string) $src->text ) as $n => $value ) {
						$mine += $this->item( $job, 'a' . $n, $value, \TarkvaAit\Store\Text::FORMAT_PLAIN, $mask, $glossary, array( 'field' => 'attribute', 'note' => 'Image alt text, title or label inside the content.' ) );
					}
				}
			}
			$texts = array_map( static fn( array $item ): string => $item['format'] . "\0" . $item['source'], array_values( $mine ) );
			if ( array_intersect_key( array_flip( $texts ), $sending ) ) {
				unset( $jobs_by_id[ (int) $job->id ] );
				$this->queue->release( (int) $job->id, self::SHARED_WAIT );
				$stats['released'] = ( $stats['released'] ?? 0 ) + 1;
				continue;
			}
			$sending += array_fill_keys( $texts, true );
			$items   += $mine;
			foreach ( $items as $id => $item ) {
				if ( (int) $item['job']->id === (int) $job->id ) {
					$jobs_by_id[ (int) $job->id ]['parts'][ $id ] = true;
				}
			}
			if ( ! $jobs_by_id[ (int) $job->id ]['parts'] && QueueStore::KIND_TEXT === (int) $job->kind && LongText::blocks( (string) $src->text, (int) $src->format ) ) {
				$this->finish_job( $jobs_by_id[ (int) $job->id ], $target, 'memory', 0 );
				unset( $jobs_by_id[ (int) $job->id ] );
				++$stats['translated'];
				$stats['engines']['memory'] = ( $stats['engines']['memory'] ?? 0 ) + 1;
			}
		}

		if ( $items && apply_filters_ref_array( 'tarkva_ait_worker_items', array( false, $chain, $source, $target, $items, $jobs_by_id, &$stats ) ) ) {
			return;
		}

		$out_of_time = false;
		$deadline    = (int) apply_filters( 'tarkva_ait_worker_deadline', 0 );
		foreach ( $chain as $engine ) {
			if ( ! $items ) {
				break;
			}
			foreach ( $this->batches( $items, $engine ) as $batch ) {
				if ( isset( $this->down[ $engine->id() ] ) ) {
					break;
				}
				if ( $deadline && time() >= $deadline ) {
					$out_of_time = true;
					break 2;
				}
				if ( $this->budget->would_exceed( array_sum( array_column( $batch, 'words' ) ) ) ) {
					$stats['limit'] = true;
					foreach ( $batch as $id => $item ) {
						$jid = (int) $item['job']->id;
						if ( isset( $jobs_by_id[ $jid ] ) ) {
							$this->queue->defer( $jid );
							unset( $jobs_by_id[ $jid ] );
							++$stats['deferred'];
						}
						unset( $items[ $id ] );
					}
					continue;
				}
				$this->translate_batch( $engine, $source, $target, $batch, $items, $jobs_by_id, $stats );
			}
		}

		$answered = array();
		foreach ( $items as $item ) {
			if ( ! empty( $item['answered'] ) ) {
				$answered[ (int) $item['job']->id ] = true;
			}
		}
		foreach ( $items as $item ) {
			$jid = (int) $item['job']->id;
			if ( ! isset( $jobs_by_id[ $jid ] ) ) {
				continue;
			}
			if ( isset( $answered[ $jid ] ) ) {
				$this->queue->fail( $jid, $item['error'] ?: 'No valid translation', self::MAX_TRIES );
				++$stats['failed'];
			} else {
				$wait = $out_of_time ? 0 : max( 300, (int) max( $this->down ?: array( 0 ) ) );
				$this->queue->release( $jid, $wait, $item['error'] ?: '' );
				$stats['released'] = ( $stats['released'] ?? 0 ) + 1;
			}
			unset( $jobs_by_id[ $jid ] );
		}
	}

	/**
	 * @param string[] $dnt
	 * @param array<int, mixed> $glossary
	 * @param array<string, mixed> $context
	 * @return array<string, array<string, mixed>>
	 */
	private function item( object $job, string $part, string $text, int $format, array $dnt, array $glossary, array $context ): array {
		$prot  = Placeholders::protect( $text, $format, $dnt );
		$id    = 'q' . $job->id . $part;
		$slots = Placeholders::slots( $prot['map'] );
		if ( '' !== $slots ) {
			$context['slots'] = $slots;
		}
		return array(
			$id => array(
				'job'      => $job,
				'part'     => $part,
				'source'   => $text,
				'segment'  => new Segment( $id, $prot['text'], self::item_type( $context ), $context ),
				'map'      => $prot['map'],
				'glossary' => $glossary,
				'chars'    => mb_strlen( $text ),
				'words'    => Budget::words( $text ),
				'format'   => $format,
				'error'    => '',
			),
		);
	}

	/**
	 * @param array<string, array> $batch
	 * @param array<string, array> $items
	 * @param array<int, array> $jobs_by_id
	 */
	private function translate_batch( EngineAdapter $engine, Language $source, Language $target, array $batch, array &$items, array &$jobs_by_id, array &$stats ): void {
		$request = $this->request( $source, $target, $batch );
		$result  = $engine->translate( $request );
		$job_id  = $this->log_job( $engine, $target, $request, $result );
		if ( $result->unavailable ) {
			$this->down[ $engine->id() ] = max( $this->down[ $engine->id() ] ?? 0, Engine\EngineHealth::mark_down( $engine->id(), $result->retry_after ) );
		} elseif ( $result->texts ) {
			Engine\EngineHealth::mark_up( $engine->id() );
		}
		$words = 0;
		foreach ( $batch as $id => $item ) {
			$words += isset( $result->texts[ $id ] ) ? (int) $item['words'] : 0;
		}
		if ( $result->texts || ! $result->unavailable ) {
			$this->budget->record( $engine->id(), $target->id, $request->chars(), $result->cost_micros, $words, $result->tokens_in, $result->tokens_out );
		}
		$this->apply_result( $engine, $target, $batch, $result, $job_id, $items, $jobs_by_id, $stats );
	}

	/** @param array<string, array> $batch */
	public function request( Language $source, Language $target, array $batch ): TranslationRequest {
		$glossary = array();
		foreach ( $batch as $item ) {
			foreach ( $item['glossary'] as $g ) {
				$glossary[ $g['term'] ] = $g;
			}
		}
		return new TranslationRequest(
			$source->locale,
			$target->locale,
			$source->full_name(),
			$target->full_name(),
			array_values( array_column( $batch, 'segment' ) ),
			array_values( $glossary ),
			Brief::site(),
			array( 'name' => (string) get_bloginfo( 'name' ), 'description' => (string) get_bloginfo( 'description' ), 'about' => (string) get_option( 'tarkva_ait_site_about', '' ) ),
			(string) $target->setting( Brief::LANGUAGE_SETTING, '' )
		);
	}

	/**
	 * @param array<string, array> $batch
	 * @param array<string, array> $items
	 * @param array<int, array> $jobs_by_id
	 */
	public function apply_result( EngineAdapter $engine, Language $target, array $batch, TranslationResult $result, int $job_id, array &$items, array &$jobs_by_id, array &$stats ): void {
		foreach ( $batch as $id => $item ) {
			$jid = (int) $item['job']->id;
			$out = $result->texts[ $id ] ?? null;
			if ( null === $out ) {
				if ( ! $result->unavailable || '' === $items[ $id ]['error'] ) {
					$items[ $id ]['error'] = $engine->id() . ': ' . ( $result->errors[ $id ] ?? $result->errors['*'] ?? 'no output' );
				}
				if ( ! $result->unavailable ) {
					$items[ $id ]['answered'] = true;
				}
				continue;
			}
			$items[ $id ]['answered'] = true;
			$check_glossary = $engine instanceof Engine\UsesGlossary && in_array( $item['part'][0], array( 'm', 'f', 'b' ), true );
			$glossary       = $check_glossary ? (array) $item['glossary'] : array();
			$errors = Validator::check( $item['segment']->text, $out, $target->locale, array_filter( $glossary, static fn( array $g ): bool => ! empty( $g['dnt'] ) ), $engine instanceof Engine\UsesGlossary, str_starts_with( (string) ( $item['segment']->context['fix'] ?? '' ), 'Output is identical' ) );
			$unsure = ! $errors && Validator::glossary_misses( $out, $glossary );
			if ( $errors ) {
				$items[ $id ]['error'] = $engine->id() . ': ' . implode( '; ', $errors );
				continue;
			}
			if ( \TarkvaAit\Store\Text::FORMAT_HTML === (int) $item['format'] ) {
				$out = Placeholders::escape_text( $out );
			}
			$text = Placeholders::restore( $out, $item['map'] );
			unset( $items[ $id ] );
			if ( 'b' === $item['part'][0] ) {
				$this->save_block( $item, $text, $target, $unsure ? Status::REVIEW : Status::MACHINE, $engine->id(), $job_id );
			}
			if ( ! isset( $jobs_by_id[ $jid ] ) ) {
				continue;
			}
			if ( $unsure ) {
				$jobs_by_id[ $jid ]['review'] = true;
			}
			$jobs_by_id[ $jid ]['done'][ $id ] = array( 'part' => $item['part'], 'source' => $item['source'], 'text' => $text );
			if ( count( $jobs_by_id[ $jid ]['done'] ) === count( $jobs_by_id[ $jid ]['parts'] ) ) {
				$this->finish_job( $jobs_by_id[ $jid ], $target, $engine->id(), $job_id );
				unset( $jobs_by_id[ $jid ] );
				++$stats['translated'];
				$stats['engines'][ $engine->id() ] = ( $stats['engines'][ $engine->id() ] ?? 0 ) + 1;
			}
		}
	}

	/** @param array<string, mixed> $item */
	private function save_block( array $item, string $text, Language $target, int $status, string $engine, int $job_id ): void {
		$source = $this->store->source( (int) $item['job']->source_id );
		if ( $source ) {
			$id    = $this->store->source_id( (string) $item['source'], \TarkvaAit\Store\Text::FORMAT_HTML, (int) $source->lang_id );
			$force = ! empty( ( json_decode( (string) $item['job']->context, true ) ?: array() )['retranslate'] );
			$this->store->save_translation( $id, $target->id, $text, $status, $engine, $job_id, 0, 0, $force );
			$this->store->add_object_strings( TextStore::OBJ_EXT, (int) crc32( 'long-text-blocks' ), \TarkvaAit\Html\PageCapture::KIND, array( $id ) );
		}
	}

	/**
	 * @param string[] $blocks
	 * @return array<string, string>
	 */
	private function block_texts( array $blocks, int $source_lang_id, int $target_id ): array {
		return $this->store->translations_any_format( $blocks, $source_lang_id, $target_id );
	}

	public function reuse( Language $target, object $job ): bool {
		$src = $this->store->source( (int) $job->source_id );
		if ( ! $src || QueueStore::KIND_TEXT !== (int) $job->kind ) {
			return false;
		}
		$context = json_decode( (string) ( $job->context ?? '' ), true ) ?: array();
		if ( ! empty( $context['retranslate'] ) ) {
			return false;
		}
		$existing = $this->store->translation( (int) $src->id, $target->id );
		if ( $existing && ! in_array( (int) $existing->status, Status::MT_OVERWRITABLE, true ) ) {
			$this->queue->complete( (int) $job->id );
			return true;
		}
		$source = 0 === (int) $src->lang_id ? self::msgid_language() : ( $this->registry->by_id( (int) $src->lang_id ) ?? $this->registry->source() );
		if ( ! $source ) {
			return false;
		}
		$text = $this->memory( $src, $source, $target ) ?? ( $this->store->number_variants( array( (string) $src->text ), (int) $src->format, (int) $src->lang_id, $target )[ (string) $src->text ] ?? null ) ?? $this->shown_memory( $src, $target );
		if ( null === $text ) {
			$blocks = LongText::blocks( (string) $src->text, (int) $src->format );
			$text   = $blocks ? LongText::join( (string) $src->text, $this->block_texts( $blocks, (int) $src->lang_id, $target->id ) ) : null;
			if ( null !== $text && \TarkvaAit\Store\Text::FORMAT_HTML === (int) $src->format ) {
				$attrs = self::attribute_texts( (string) $src->text );
				$known = $attrs ? $this->store->translations_any_format( $attrs, (int) $src->lang_id, $target->id ) : array();
				foreach ( $attrs as $attr ) {
					if ( ! isset( $known[ \TarkvaAit\Store\Text::normalize( $attr, \TarkvaAit\Store\Text::FORMAT_HTML ) ] ) ) {
						return false;
					}
				}
				$text = $attrs ? self::replace_attribute_texts( $text, array_combine( $attrs, array_map( static fn( string $a ): string => $known[ \TarkvaAit\Store\Text::normalize( $a, \TarkvaAit\Store\Text::FORMAT_HTML ) ], $attrs ) ) ) : $text;
			}
		}
		if ( null === $text || '' === $text ) {
			return false;
		}
		$this->store->save_translation( (int) $src->id, $target->id, $text, Status::MACHINE, 'memory' );
		$this->queue->complete( (int) $job->id );
		return true;
	}

	/** @param array<string, true> $sending */
	public function estimate( Language $target, object $job, array &$sending ): int {
		$src = $this->store->source( (int) $job->source_id );
		if ( ! $src || ! in_array( (int) $job->kind, array( QueueStore::KIND_TEXT, QueueStore::KIND_PLURAL ), true ) ) {
			return 0;
		}
		$context = json_decode( (string) ( $job->context ?? '' ), true ) ?: array();
		$again   = ! empty( $context['retranslate'] );
		if ( ! $again && ! apply_filters( 'tarkva_ait_queue_text', true, $target->id, $context ) ) {
			return 0;
		}
		$existing = $this->store->translation( (int) $src->id, $target->id );
		if ( $existing && ! in_array( (int) $existing->status, Status::MT_OVERWRITABLE, true ) && ! $again ) {
			return 0;
		}
		$source = 0 === (int) $src->lang_id ? self::msgid_language() : ( $this->registry->by_id( (int) $src->lang_id ) ?? $this->registry->source() );
		if ( ! $source ) {
			return 0;
		}
		if ( QueueStore::KIND_TEXT === (int) $job->kind && ! $again && null !== ( $this->memory( $src, $source, $target ) ?? ( $this->store->number_variants( array( (string) $src->text ), (int) $src->format, (int) $src->lang_id, $target )[ (string) $src->text ] ?? null ) ?? $this->shown_memory( $src, $target ) ) ) {
			return 0;
		}
		$texts = array();
		if ( QueueStore::KIND_PLURAL === (int) $job->kind ) {
			foreach ( $this->plural_parts( (int) $src->id, (string) $src->text, $target ) as $part ) {
				$texts[] = (int) $src->format . "\0" . $part['text'];
			}
		} else {
			$blocks = LongText::blocks( (string) $src->text, (int) $src->format );
			if ( $blocks ) {
				$known = $again ? array() : $this->block_texts( $blocks, (int) $src->lang_id, $target->id );
				foreach ( $blocks as $block ) {
					if ( ! isset( $known[ $block ] ) ) {
						$texts[] = \TarkvaAit\Store\Text::FORMAT_HTML . "\0" . $block;
					}
				}
			} elseif ( \TarkvaAit\Store\Text::FORMAT_HTML !== (int) $src->format || preg_match( '/\p{L}/u', wp_strip_all_tags( (string) $src->text ) ) ) {
				$texts[] = (int) $src->format . "\0" . (string) $src->text;
			}
		}
		$words = 0;
		foreach ( $texts as $key ) {
			if ( ! isset( $sending[ $key ] ) ) {
				$sending[ $key ] = true;
				$words          += Budget::words( substr( $key, (int) strpos( $key, "\0" ) + 1 ) );
			}
		}
		return $words;
	}

	private static function tail( string $html ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		if ( mb_strlen( $text ) <= self::BEFORE_CHARS ) {
			return $text;
		}
		$cut = mb_substr( $text, -self::BEFORE_CHARS );
		return ltrim( (string) preg_replace( '/^\S*\s/u', '', $cut ) );
	}

	private function shown_memory( object $src, Language $target ): ?string {
		$format = (int) $src->format;
		if ( ! in_array( $format, array( \TarkvaAit\Store\Text::FORMAT_PLAIN, \TarkvaAit\Store\Text::FORMAT_HTML ), true ) || ! function_exists( 'wptexturize' ) ) {
			return null;
		}
		$found = \TarkvaAit\Store\ShownText::translate( (string) $src->text, fn( array $texts ): array => $this->store->translations_any_format( $texts, (int) $src->lang_id, $target->id ) );
		if ( null === $found || '' === $found ) {
			return null;
		}
		return \TarkvaAit\Store\Text::FORMAT_HTML === $format ? $found : html_entity_decode( $found, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** @param array<string, mixed> $open */
	private function finish_job( array $open, Language $target, string $engine, int $job_id ): void {
		$job    = $open['job'];
		$done   = $open['done'];
		$force  = ! empty( ( json_decode( (string) $job->context, true ) ?: array() )['retranslate'] );
		$status = empty( $open['review'] ) ? Status::MACHINE : Status::REVIEW;
		$source = $this->store->source( (int) $job->source_id );
		if ( ! $source ) {
			$this->queue->complete( (int) $job->id );
			return;
		}
		if ( QueueStore::KIND_PLURAL === (int) $job->kind ) {
			foreach ( $done as $d ) {
				$this->store->save_translation( (int) $job->source_id, $target->id, $d['text'], $status, $engine, $job_id, 0, (int) substr( $d['part'], 1 ), $force );
			}
		} else {
			$main   = '';
			$attrs  = array();
			foreach ( $done as $d ) {
				if ( 'm' === $d['part'] ) {
					$main = $d['text'];
				} elseif ( 'a' === $d['part'][0] ) {
					$attrs[ $d['source'] ] = $d['text'];
				}
			}
			$blocks = LongText::blocks( (string) $source->text, (int) $source->format );
			if ( $blocks ) {
				$whole = LongText::join( (string) $source->text, $this->block_texts( $blocks, (int) $source->lang_id, $target->id ) );
				if ( null === $whole ) {
					$this->queue->fail( (int) $job->id, 'A block of this text has no translation.' );
					return;
				}
				$main = $whole;
			} elseif ( ! in_array( 'm', array_column( $done, 'part' ), true ) ) {
				$main = (string) $source->text;
			}
			if ( $attrs ) {
				$main = self::replace_attribute_texts( $main, $attrs );
			}
			$this->store->save_translation( (int) $job->source_id, $target->id, $main, $status, $engine, $job_id, 0, 0, $force );
		}
		$this->queue->complete( (int) $job->id );
	}

	private const SHARED_WAIT = 120;

	private const BEFORE_CHARS = 280;

	private const MAX_TRIES = 2;

	private static function fix_hint( object $job ): string {
		$error = (string) preg_replace( '/^[a-z0-9_]+: /', '', (string) ( $job->last_error ?? '' ) );
		return (int) ( $job->attempts ?? 0 ) > 1 && Validator::is_rejection( $error ) ? mb_substr( $error, 0, 200 ) : '';
	}

	private const TEXT_ATTRIBUTES = '(?:alt|title|aria-label|placeholder)';

	private const BUTTON_VALUE = '/(<input\b(?=[^>]*\stype\s*=\s*["\']?(?:submit|button)\b)(?![^>]*\sname\s*=)[^>]*?\svalue\s*=\s*)(["\'])(.*?)\2/is';

	/** @return array<int, string> */
	public static function attribute_texts( string $html ): array {
		preg_match_all( '/\s' . self::TEXT_ATTRIBUTES . '\s*=\s*(["\'])(.*?)\1/is', $html, $m );
		preg_match_all( self::BUTTON_VALUE, $html, $b );
		$out = array();
		foreach ( array_unique( array_merge( $m[2] ?? array(), $b[3] ?? array() ) ) as $value ) {
			$plain = html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( \TarkvaAit\Store\Text::is_translatable( trim( $plain ) ) ) {
				$out[] = $plain;
			}
		}
		return $out;
	}

	/** @param array<string, string> $translations */
	public static function replace_attribute_texts( string $html, array $translations ): string {
		$html = (string) preg_replace_callback(
			self::BUTTON_VALUE,
			static function ( array $m ) use ( $translations ): string {
				$plain = html_entity_decode( $m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				return isset( $translations[ $plain ] ) ? $m[1] . $m[2] . esc_attr( $translations[ $plain ] ) . $m[2] : $m[0];
			},
			$html
		);
		return (string) preg_replace_callback(
			'/(\s' . self::TEXT_ATTRIBUTES . '\s*=\s*)(["\'])(.*?)\2/is',
			static function ( array $m ) use ( $translations ): string {
				$plain = html_entity_decode( $m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				return isset( $translations[ $plain ] ) ? $m[1] . $m[2] . esc_attr( $translations[ $plain ] ) . $m[2] : $m[0];
			},
			$html
		);
	}

	/** @return array<int, array{text: string, n: int}> */
	private function plural_parts( int $source_id, string $singular, Language $target ): array {
		global $wpdb;
		$plural_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT plural_source_id FROM %i WHERE source_id = %d AND plural_source_id IS NOT NULL LIMIT 1', Schema::table( 'gettext_keys' ), $source_id ) );
		$plural    = $plural_id ? (string) ( $this->store->source( $plural_id )->text ?? $singular ) : $singular;
		$rule      = $target->plural_rule();
		$nplurals  = max( 1, (int) $rule['nplurals'] );
		if ( ! class_exists( '\Plural_Forms' ) ) {
			require_once ABSPATH . WPINC . '/pomo/plural-forms.php';
		}
		$numbers = array();
		try {
			$pf = new \Plural_Forms( (string) $rule['plural'] );
			for ( $n = 0; $n <= 200; $n++ ) {
				$f = (int) $pf->get( $n );
				if ( $f < $nplurals ) {
					$numbers[ $f ][] = $n;
				}
			}
		} catch ( \Throwable ) {
			$numbers = array( 0 => array( 1 ), 1 => array( 0, 2 ) );
		}
		ksort( $numbers );
		$out = array();
		foreach ( $numbers as $form => $ns ) {
			$example      = (int) ( array_values( array_diff( $ns, array( 0 ) ) )[0] ?? $ns[0] );
			$out[ $form ] = array(
				'text' => ( array( 1 ) === $ns && $nplurals > 1 ) ? $singular : $plural,
				'n'    => $example,
			);
		}
		return $out;
	}

	/**
	 * @param array<string, array> $items
	 * @return array<int, array<string, array>>
	 */
	public function batches( array $items, EngineAdapter $engine ): array {
		$max     = max( 500, $engine->max_batch_chars() );
		$batches = array();
		$cur     = array();
		$size    = 0;
		$texts   = array();
		foreach ( $items as $id => $item ) {
			$texts[ (int) $item['job']->id ][ $id ] = $item;
		}
		foreach ( $texts as $group ) {
			$whole = array_sum( array_map( static fn( array $item ): int => mb_strlen( $item['segment']->text ), $group ) );
			if ( $cur && $whole <= $max && $size + $whole > $max ) {
				$batches[] = $cur;
				$cur       = array();
				$size      = 0;
			}
			foreach ( $group as $id => $item ) {
				$len = mb_strlen( $item['segment']->text );
				if ( $cur && $size + $len > $max ) {
					$batches[] = $cur;
					$cur       = array();
					$size      = 0;
				}
				$cur[ $id ] = $item;
				$size      += $len;
			}
		}
		if ( $cur ) {
			$batches[] = $cur;
		}
		return $batches;
	}

	private function log_job( EngineAdapter $engine, Language $target, TranslationRequest $req, TranslationResult $res ): int {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'jobs' ),
			array(
				'engine'        => $engine->id(),
				'model'         => mb_substr( $res->model, 0, 100 ),
				'prompt_ver'    => class_exists( Prompt::class ) ? (string) Prompt::VERSION : '',
				'glossary_hash' => $this->glossary->version( (int) $this->registry->source()?->id ),
				'lang_id'       => $target->id,
				'items'         => count( $req->segments ),
				'chars_in'      => $req->chars(),
				'tokens_in'     => $res->tokens_in,
				'tokens_out'    => $res->tokens_out,
				'tokens_cached' => $res->tokens_cached,
				'cost_micros'   => $res->cost_micros,
				'status'        => $res->errors ? 2 : 1,
				'error'         => $res->errors ? mb_substr( implode( '; ', $res->errors ), 0, 250 ) : null,
				'raw_output'    => (bool) apply_filters( 'tarkva_ait_store_raw_output', true ) ? $res->raw : null,
				'created_at'    => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	public static function item_type( array $context ): string {
		$field = (string) ( $context['field'] ?? '' );
		if ( ! empty( $context['item'] ) && is_string( $context['item'] ) ) {
			return $context['item'];
		}
		return match ( true ) {
			'term' === ( $context['type'] ?? '' ) && 'name' === $field => 'term',
			'post_title' === $field                                    => ( 'nav_menu_item' === ( $context['post_type'] ?? '' ) ? 'ui' : 'title' ),
			in_array( $field, array( 'post_content', 'post_excerpt', 'description' ), true ) => 'description',
			'gettext' === ( $context['type'] ?? '' )                   => 'ui',
			default                                                    => 'text',
		};
	}
}
