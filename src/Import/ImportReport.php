<?php

namespace TarkvaAit\Import;

defined( 'ABSPATH' ) || exit;

final class ImportReport {
	public const MAPPED = 'mapped_to_objects';
	public const GETTEXT = 'gettext';
	public const TM_ONLY = 'tm_only';
	public const UNASSIGNED = 'unassigned';
	public const SLUGS = 'slugs';
	public const SLUG_CONFLICTS = 'slug_conflicts';
	public const FIELDS_ASSEMBLED = 'fields_assembled';
	public const FIELDS_PARTIAL   = 'fields_partial';
	public const UNCHANGED = 'unchanged';
	public const WRITTEN = 'written';
	public const KEPT_LOCAL_EDIT = 'kept_local_edit';

	public const REJECTED = 'rejected';
	public const SKIPPED  = 'skipped';

	/** @var array<string, array<string, array<string, mixed>>> */
	private array $langs = array();

	/** @var array<string, mixed> */
	private array $sections = array();

	/** @var string[] */
	private array $warnings = array();

	/** @var string[] */
	private array $errors = array();

	private ?string $finished_at = null;

	public function __construct(
		public readonly string $source,
		public readonly bool $dry_run,
		private readonly int $max_examples = 5,
		private ?string $started_at = null,
	) {
		$this->started_at ??= gmdate( 'Y-m-d H:i:s' );
	}

	public function add( string $lang, string $bucket, int $n = 1, ?string $example = null ): void {
		$this->ensure( $lang );
		$this->langs[ $lang ]['counts'][ $bucket ] = ( $this->langs[ $lang ]['counts'][ $bucket ] ?? 0 ) + $n;
		if ( null !== $example ) {
			$this->example( $lang, $bucket, $example );
		}
	}

	public function reject( string $lang, string $reason, ?string $example = null ): void {
		$this->ensure( $lang );
		$this->langs[ $lang ]['rejected'][ $reason ] = ( $this->langs[ $lang ]['rejected'][ $reason ] ?? 0 ) + 1;
		if ( null !== $example ) {
			$this->example( $lang, self::REJECTED . ':' . $reason, $example );
		}
	}

	public function skip( string $lang, string $reason, int $n = 1, ?string $example = null ): void {
		$this->ensure( $lang );
		$this->langs[ $lang ]['skipped'][ $reason ] = ( $this->langs[ $lang ]['skipped'][ $reason ] ?? 0 ) + $n;
		if ( null !== $example ) {
			$this->example( $lang, self::SKIPPED . ':' . $reason, $example );
		}
	}

	public function example( string $lang, string $bucket, string $example ): void {
		$this->ensure( $lang );
		$list = $this->langs[ $lang ]['examples'][ $bucket ] ?? array();
		if ( count( $list ) < $this->max_examples ) {
			$list[] = mb_substr( $example, 0, 200 );
			$this->langs[ $lang ]['examples'][ $bucket ] = $list;
		}
	}

	public function count( string $lang, string $bucket ): int {
		return (int) ( $this->langs[ $lang ]['counts'][ $bucket ] ?? 0 );
	}

	public function total( string $bucket ): int {
		$n = 0;
		foreach ( $this->langs as $data ) {
			$n += (int) ( $data['counts'][ $bucket ] ?? 0 );
		}
		return $n;
	}

	public function total_rejected(): int {
		$n = 0;
		foreach ( $this->langs as $data ) {
			$n += array_sum( $data['rejected'] );
		}
		return $n;
	}

	/** @return string[] */
	public function languages(): array {
		return array_keys( $this->langs );
	}

	/** @return array<string, mixed> */
	public function language( string $lang ): array {
		return $this->langs[ $lang ] ?? array();
	}

	public function set( string $section, mixed $value ): void {
		$this->sections[ $section ] = $value;
	}

	public function push( string $section, mixed $item ): void {
		$list   = is_array( $this->sections[ $section ] ?? null ) ? $this->sections[ $section ] : array();
		$list[] = $item;
		$this->sections[ $section ] = $list;
	}

	public function get( string $section ): mixed {
		return $this->sections[ $section ] ?? null;
	}

	public function warn( string $message ): void {
		$this->warnings[] = $message;
	}

	public function error( string $message ): void {
		$this->errors[] = $message;
	}

	/** @return string[] */
	public function warnings(): array {
		return $this->warnings;
	}

	/** @return string[] */
	public function errors(): array {
		return $this->errors;
	}

	public function has_errors(): bool {
		return array() !== $this->errors;
	}

	public function finish(): void {
		$this->finished_at = gmdate( 'Y-m-d H:i:s' );
	}

	/** @return array<string, mixed> */
	public function to_array(): array {
		$langs = $this->langs;
		ksort( $langs );
		return array(
			'source'      => $this->source,
			'dry_run'     => $this->dry_run,
			'started_at'  => $this->started_at,
			'finished_at' => $this->finished_at,
			'totals'      => array(
				self::MAPPED         => $this->total( self::MAPPED ),
				self::GETTEXT        => $this->total( self::GETTEXT ),
				self::TM_ONLY        => $this->total( self::TM_ONLY ),
				self::UNASSIGNED     => $this->total( self::UNASSIGNED ),
				self::SLUGS          => $this->total( self::SLUGS ),
				self::SLUG_CONFLICTS => $this->total( self::SLUG_CONFLICTS ),
				self::REJECTED       => $this->total_rejected(),
				self::WRITTEN        => $this->total( self::WRITTEN ),
			),
			'languages'   => $langs,
			'sections'    => $this->sections,
			'warnings'    => $this->warnings,
			'errors'      => $this->errors,
		);
	}

	/** @param array<string, mixed> $a */
	public static function from_array( array $a, int $max_examples = 5 ): self {
		$r              = new self( (string) ( $a['source'] ?? '' ), ! empty( $a['dry_run'] ), $max_examples, isset( $a['started_at'] ) ? (string) $a['started_at'] : null );
		$r->langs       = is_array( $a['languages'] ?? null ) ? $a['languages'] : array();
		$r->sections    = is_array( $a['sections'] ?? null ) ? $a['sections'] : array();
		$r->warnings    = array_map( 'strval', (array) ( $a['warnings'] ?? array() ) );
		$r->errors      = array_map( 'strval', (array) ( $a['errors'] ?? array() ) );
		$r->finished_at = isset( $a['finished_at'] ) ? (string) $a['finished_at'] : null;
		return $r;
	}

	private function ensure( string $lang ): void {
		$this->langs[ $lang ] ??= array(
			'counts'   => array(),
			'rejected' => array(),
			'skipped'  => array(),
			'examples' => array(),
		);
	}
}
