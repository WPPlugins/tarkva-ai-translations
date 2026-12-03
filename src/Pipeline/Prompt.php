<?php

namespace TarkvaAit\Pipeline;

defined( 'ABSPATH' ) || exit;

final class Prompt {

	public const VERSION = '6';

	private const CONTEXT_KEYS = array( 'post_type', 'taxonomy', 'field', 'domain', 'context', 'note', 'example_number', 'slots', 'part', 'before', 'fix' );

	public static function system( TranslationRequest $r ): string {
		$source = self::language( $r->source_name, $r->source_locale );
		$target = self::language( $r->target_name, $r->target_locale );

		$lines   = array();
		$lines[] = "You are a professional website translator and localizer. Translate website content from {$source} into {$target}.";
		$lines[] = 'Keep the meaning, facts, numbers, units and names exact. Do not add, omit or summarize content.';
		$lines[] = '';
		$lines[] = 'Rules:';
		$lines[] = '- Text contains placeholders: paired <g1>…</g1> wrap formatted text, single <x2/> stand for links, codes, names or markup that must not change.';
		$lines[] = '- Keep every placeholder exactly as written, each exactly once. You may move placeholders to where the grammar of ' . $r->target_name . ' needs them, but keep paired placeholders properly nested and around the matching words.';
		$lines[] = '- Never add HTML tags, Markdown or new placeholders. Keep line breaks.';
		$lines[] = '- Each segment has a type (title, description, ui, term, slug, notice, meta…) and optional context; use them to choose wording. Titles and UI strings stay short.';
		$lines[] = '- A "part" context such as "2/5" means the segment is one part of a longer text whose parts come in order: translate the parts as one text, with the same terms throughout and pronouns, gender and agreement that fit the neighbouring parts.';
		$lines[] = '- A "before" context is the already translated text just before this part. Use it only to fit meaning and agreement; never translate it or include it in your reply.';
		$lines[] = '- A "fix" context says why an earlier translation of this segment was rejected. Do not repeat that mistake.';
		$lines[] = '- The "slots" context of a segment says what a single placeholder stands for (a number or another value the site fills in later). Keep the placeholder exactly as written, but choose the words around it (case, plural, agreement) so they fit that value.';
		$lines[] = '- A segment can be written in a language other than ' . $r->source_name . ', for example a theme or plugin text the site owner typed in their own language. Translate it into ' . $r->target_name . ' from the language it is written in.';
		$lines[] = '- If a segment is already in ' . $r->target_name . ' or is only a brand name or code, return it unchanged. In a name made of ordinary words, keep the brand names and translate the rest: "Connector for Acme and Globex" keeps Acme and Globex.';
		$lines[] = '- Output strictly one JSON object and nothing else: {"segments":[{"id":"…","text":"…"}]} with one entry per input segment and the same ids. No explanations, no comments, no code fences.';

		if ( '' !== trim( $r->brief ) ) {
			$lines[] = '';
			$lines[] = 'Translation brief from the site owner (follow it; the rules above take precedence):';
			$lines[] = trim( $r->brief );
		}
		if ( '' !== trim( $r->instructions ) ) {
			$lines[] = '';
			$lines[] = 'Instructions for ' . $r->target_name . ':';
			$lines[] = trim( $r->instructions );
		}

		$site = array_filter( array_map( 'trim', array_map( 'strval', $r->site ) ) );
		if ( $site ) {
			$lines[] = '';
			$lines[] = 'Website:';
			foreach ( $site as $key => $value ) {
				$lines[] = '- ' . $key . ': ' . $value;
			}
		}

		return implode( "\n", $lines );
	}

	public static function user( TranslationRequest $r ): string {
		$segments = array();
		foreach ( $r->segments as $s ) {
			$item    = array(
				'id'   => $s->id,
				'type' => $s->type,
			);
			$context = array_filter( array_intersect_key( $s->context, array_flip( self::CONTEXT_KEYS ) ), static fn( $v ) => '' !== $v && null !== $v );
			if ( $context ) {
				$item['context'] = $context;
			}
			$item['text'] = $s->text;
			$segments[]   = $item;
		}
		$json  = json_encode( array( 'segments' => $segments ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		$terms = self::glossary( $r );
		return 'Translate each segment from ' . $r->source_name . ' into ' . $r->target_name . '. Reply with the JSON object only.' . ( '' !== $terms ? "\n\n" . $terms : '' ) . "\n\n" . (string) $json;
	}

	private static function glossary( TranslationRequest $r ): string {
		$lines = array();
		$dnt   = array();
		$terms = array();
		foreach ( $r->glossary as $entry ) {
			$term = trim( (string) ( $entry['term'] ?? '' ) );
			if ( '' === $term ) {
				continue;
			}
			if ( ! empty( $entry['dnt'] ) ) {
				$dnt[ $term ] = $term;
				continue;
			}
			$target_term = trim( (string) ( $entry['target'] ?? '' ) );
			if ( '' === $target_term ) {
				continue;
			}
			$note           = trim( (string) ( $entry['note'] ?? '' ) );
			$terms[ $term ] = '- ' . $term . ' → ' . $target_term . ( '' !== $note ? ' (' . $note . ')' : '' );
		}
		if ( $dnt ) {
			$lines[] = 'Never translate these names; keep them exactly as written: ' . implode( ', ', $dnt );
		}
		if ( $terms ) {
			$lines[] = '';
			$lines[] = 'Glossary (always use these translations; inflect them grammatically, e.g. case, number and gender, to fit the sentence):';
			foreach ( $terms as $line ) {
				$lines[] = $line;
			}
		}

		return trim( implode( "\n", $lines ) );
	}

	/** @return array<string, string> */
	public static function parse( string $output ): array {
		$text = trim( $output );
		if ( preg_match( '/```(?:json)?\s*(.*?)```/is', $text, $m ) ) {
			$text = trim( $m[1] );
		}

		$data = json_decode( $text, true );
		if ( ! is_array( $data ) ) {
			$start = strpos( $text, '{' );
			$end   = strrpos( $text, '}' );
			$data  = false === $start || false === $end || $end <= $start ? null : json_decode( substr( $text, $start, $end - $start + 1 ), true );
			if ( ! is_array( $data ) ) {
				return self::salvage( $text );
			}
		}

		$list = $data['segments'] ?? $data['translations'] ?? $data;
		if ( ! is_array( $list ) ) {
			return array();
		}

		$out = array();
		foreach ( $list as $key => $item ) {
			if ( is_array( $item ) && isset( $item['id'] ) && isset( $item['text'] ) && is_scalar( $item['id'] ) && is_string( $item['text'] ) ) {
				$out[ (string) $item['id'] ] = $item['text'];
			} elseif ( is_string( $key ) && is_string( $item ) ) {
				$out[ $key ] = $item;
			}
		}
		return $out;
	}

	/** @return array<string, string> */
	private static function salvage( string $text ): array {
		preg_match_all( '/\{\s*"id"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"\s*,\s*"text"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"\s*\}/s', $text, $m, PREG_SET_ORDER );
		$out = array();
		foreach ( $m as $one ) {
			$id   = json_decode( '"' . $one[1] . '"' );
			$body = json_decode( '"' . $one[2] . '"' );
			if ( is_string( $id ) && is_string( $body ) ) {
				$out[ $id ] = $body;
			}
		}
		return $out;
	}

	private static function language( string $name, string $locale ): string {
		return '' !== $name && $name !== $locale ? $name . ' (' . $locale . ')' : $locale;
	}
}
