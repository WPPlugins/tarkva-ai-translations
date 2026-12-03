<?php

namespace TarkvaAit\Import\Linked;

defined( 'ABSPATH' ) || exit;

interface LinkedData {
	public function id(): string;

	public function label(): string;

	public function detect(): bool;

	public function is_active(): bool;

	/** @return array<string, array{locale:string, name:string}> */
	public function languages(): array;

	public function default_code(): string;

	/** @return array{post_types: string[], taxonomies: string[]} */
	public function kept(): array;

	/** @return array{directory:bool, default_in_directory:bool} */
	public function url_mode(): array;

	/** @return array<int, array<string, int>> */
	public function post_groups( int $after, int $limit ): array;

	/** @return array<int, array<string, int>> */
	public function term_groups(): array;

	/** @return array<string, array<int, array{0:string, 1:string}>> */
	public function strings(): array;

	/** @return array<int, array<string, int>> */
	public function menus(): array;

	/** @return int[] */
	public function other_language_posts(): array;

	/** @return array<string, mixed> */
	public function describe(): array;
}
