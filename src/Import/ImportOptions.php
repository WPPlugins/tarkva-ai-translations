<?php

namespace TarkvaAit\Import;

defined( 'ABSPATH' ) || exit;

final class ImportOptions {
	public const STEPS = array( 'settings', 'dictionary', 'gettext', 'slugs', 'markers', 'elementor' );

	public const SYNC_MISSING = 'missing';
	public const SYNC_ALL     = 'all';
	public const SYNC_NONE    = 'none';

	/**
	 * @param bool $dry_run
	 * @param string[] $langs
	 * @param int $limit
	 * @param bool $force
	 * @param string[] $steps
	 * @param int $examples
	 * @param string $sync
	 * @param int $run_id
	 */
	public function __construct(
		public readonly bool $dry_run = false,
		public readonly array $langs = array(),
		public readonly int $limit = 0,
		public readonly bool $force = false,
		public readonly array $steps = self::STEPS,
		public readonly int $examples = 5,
		public readonly string $sync = self::SYNC_MISSING,
		public readonly int $run_id = 0,
	) {}

	/** @param array<string, mixed> $a */
	public static function from_array( array $a ): self {
		$list  = static fn( mixed $v ): array => array_values( array_filter( array_map( 'trim', is_array( $v ) ? array_map( 'strval', $v ) : explode( ',', (string) $v ) ) ) );
		$steps = isset( $a['steps'] ) ? array_values( array_intersect( $list( $a['steps'] ), self::STEPS ) ) : self::STEPS;
		$sync  = (string) ( $a['sync'] ?? self::SYNC_MISSING );
		return new self(
			! empty( $a['dry_run'] ),
			isset( $a['langs'] ) ? $list( $a['langs'] ) : array(),
			max( 0, (int) ( $a['limit'] ?? 0 ) ),
			! empty( $a['force'] ),
			$steps ?: self::STEPS,
			max( 0, (int) ( $a['examples'] ?? 5 ) ),
			in_array( $sync, array( self::SYNC_MISSING, self::SYNC_ALL, self::SYNC_NONE ), true ) ? $sync : self::SYNC_MISSING,
			(int) ( $a['run_id'] ?? 0 ),
		);
	}

	public function with_run_id( int $run_id ): self {
		return new self( $this->dry_run, $this->langs, $this->limit, $this->force, $this->steps, $this->examples, $this->sync, $run_id );
	}

	public function has_step( string $step ): bool {
		return in_array( $step, $this->steps, true );
	}

	public function wants_lang( string $locale ): bool {
		return ! $this->langs || in_array( $locale, $this->langs, true );
	}

	/** @return array<string, mixed> */
	public function to_array(): array {
		return array(
			'dry_run'  => $this->dry_run,
			'langs'    => $this->langs,
			'limit'    => $this->limit,
			'force'    => $this->force,
			'steps'    => $this->steps,
			'examples' => $this->examples,
			'sync'     => $this->sync,
			'run_id'   => $this->run_id,
		);
	}
}
