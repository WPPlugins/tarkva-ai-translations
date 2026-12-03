<?php

namespace TarkvaAit\Export;

defined( 'ABSPATH' ) || exit;

interface ExportFormat {
	public function id(): string;

	public function label(): string;

	public function extension(): string;

	public function mime(): string;

	/**
	 * @param callable(string): void $out
	 * @param array<string, mixed> $meta
	 */
	public function begin( callable $out, array $meta ): void;

	/** @param callable(string): void $out */
	public function unit( callable $out, Unit $unit ): void;

	/** @param callable(string): void $out */
	public function end( callable $out ): void;

	public function accepts( string $extension, string $head ): bool;

	/** @return \Generator<int, Unit> */
	public function read( string $path ): \Generator;
}
