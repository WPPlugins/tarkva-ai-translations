<?php

namespace TarkvaAit\Language;

defined( 'ABSPATH' ) || exit;

final class Context {

	/** @var Language[] */
	private array $stack = array();

	private ?Language $request = null;

	public function __construct( private readonly Registry $registry ) {}

	public function set_request_language( ?Language $lang ): void {
		$this->request = $lang;
	}

	public function request_language(): ?Language {
		return $this->request;
	}

	public function current(): ?Language {
		if ( $this->stack ) {
			return end( $this->stack );
		}
		return $this->request ?? $this->registry->source();
	}

	public function is_translating(): bool {
		$cur = $this->current();
		return null !== $cur && ! $cur->is_source();
	}

	/** @var bool[] */
	private array $pushed = array();

	public function switch_to( Language $lang ): void {
		$this->stack[]  = $lang;
		$this->pushed[] = (bool) switch_to_locale( $lang->locale );
		do_action( 'tarkva_ait_switched_language', $lang );
	}

	public function restore(): void {
		if ( ! $this->stack ) {
			return;
		}
		array_pop( $this->stack );
		if ( array_pop( $this->pushed ) ) {
			restore_previous_locale();
		}
		do_action( 'tarkva_ait_switched_language', $this->current() );
	}

	/**
	 * @template T
	 * @param callable():T $fn
	 * @return T
	 */
	public function with_data_language( Language $lang, callable $fn ): mixed {
		$this->stack[]  = $lang;
		$this->pushed[] = false;
		try {
			return $fn();
		} finally {
			array_pop( $this->stack );
			array_pop( $this->pushed );
		}
	}

	/**
	 * @template T
	 * @param callable():T $fn
	 * @return T
	 */
	public function with( Language $lang, callable $fn ): mixed {
		$this->switch_to( $lang );
		try {
			return $fn();
		} finally {
			$this->restore();
		}
	}
}
