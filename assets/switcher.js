( function () {
	'use strict';

	function setOpen( box, open ) {
		box.classList.toggle( 'is-open', open );
		box.querySelector( '.tarkva-ait-ls__toggle' ).setAttribute( 'aria-expanded', open ? 'true' : 'false' );
	}

	function closeAll( except ) {
		document.querySelectorAll( '.tarkva-ait-ls.is-open' ).forEach( function ( box ) {
			if ( box !== except ) { setOpen( box, false ); }
		} );
	}

	function links( box ) {
		return Array.prototype.slice.call( box.querySelectorAll( '.tarkva-ait-ls__link' ) );
	}

	function init() {
		document.querySelectorAll( '.tarkva-ait-ls--dropdown' ).forEach( function ( box ) {
			box.classList.add( 'tarkva-ait-ls--js' );
		} );
	}

	document.addEventListener( 'click', function ( e ) {
		const toggle = e.target.closest( '.tarkva-ait-ls__toggle' );
		const box = toggle ? toggle.closest( '.tarkva-ait-ls' ) : null;
		closeAll( box );
		if ( box ) {
			setOpen( box, ! box.classList.contains( 'is-open' ) );
		}
	} );

	document.addEventListener( 'keydown', function ( e ) {
		const box = e.target.closest ? e.target.closest( '.tarkva-ait-ls--dropdown' ) : null;
		if ( 'Escape' === e.key ) {
			const open = document.querySelector( '.tarkva-ait-ls.is-open' );
			if ( open ) {
				const inside = open.contains( document.activeElement );
				setOpen( open, false );
				if ( inside ) {
					open.querySelector( '.tarkva-ait-ls__toggle' ).focus();
				}
			}
			return;
		}
		if ( ! box || ( 'ArrowDown' !== e.key && 'ArrowUp' !== e.key ) ) {
			return;
		}
		e.preventDefault();
		const list = links( box );
		if ( ! list.length ) { return; }
		setOpen( box, true );
		const at = list.indexOf( document.activeElement );
		const next = 'ArrowDown' === e.key ? ( at + 1 ) % list.length : ( at <= 0 ? list.length - 1 : at - 1 );
		list[ next ].focus();
	} );

	document.addEventListener( 'focusout', function ( e ) {
		const box = e.target.closest ? e.target.closest( '.tarkva-ait-ls.is-open' ) : null;
		if ( box && ( ! e.relatedTarget || ! box.contains( e.relatedTarget ) ) ) {
			setOpen( box, false );
		}
	} );

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
