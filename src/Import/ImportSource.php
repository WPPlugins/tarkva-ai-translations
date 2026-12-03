<?php

namespace TarkvaAit\Import;

defined( 'ABSPATH' ) || exit;

interface ImportSource {
	public function id(): string;

	public function label(): string;

	public function detect(): bool;

	/** @return array<string, mixed> */
	public function describe(): array;

	public function plan( ImportOptions $o, ?callable $progress = null ): ImportReport;

	/** @param callable(string, int, int):void|null $progress */
	public function run( ImportOptions $o, ?callable $progress = null ): ImportReport;

	/** @return array<int, array{check:string, ok:bool, detail:string}> */
	public function verify(): array;
}
