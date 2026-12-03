( function () {
	'use strict';
	const cfg = window.tarkvaAitAdmin || {};

	function post( action, data ) {
		const body = new URLSearchParams( Object.assign( { action: action, nonce: cfg.nonce }, data ) );
		return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( ( r ) => r.json() );
	}

	document.addEventListener( 'click', function ( e ) {
		const ask = e.target.closest( '[data-tarkva-ait-confirm]' );
		if ( ask && ! window.confirm( ask.dataset.tarkvaAitConfirm ) ) {
			e.preventDefault();
			e.stopImmediatePropagation();
		}
	}, true );

	document.addEventListener( 'focusin', function ( e ) {
		if ( e.target.matches && e.target.matches( '[data-tarkva-ait-select]' ) ) {
			e.target.select();
		}
	} );

	function setStatus( cell, code, engine ) {
		const row = cell.closest( 'tr' );
		const col = cell.querySelector( '.tarkva-ait-tr-status' ) || ( row && row.querySelector( 'td.column-status' ) );
		if ( col && cfg.statuses && cfg.statuses[ code ] ) {
			const badge = document.createElement( 'span' );
			badge.className = 'tarkva-ait-badge tarkva-ait-badge--' + code;
			badge.textContent = cfg.statuses[ code ];
			col.replaceChildren( badge );
			if ( engine ) {
				const note = document.createElement( 'span' );
				note.className = 'description';
				note.textContent = engine;
				col.append( ' ', note );
			}
		}
		const area = cell.querySelector( 'textarea' );
		const chip = row && area && row.querySelector( '.tarkva-ait-lang-chip[data-lang="' + area.dataset.lang + '"]' );
		if ( chip ) {
			chip.classList.remove( 'is-open', 'is-review', 'is-locked' );
			chip.classList.add( 'is-done' );
			chip.classList.toggle( 'is-locked', 3 === code );
		}
		if ( cell.dataset ) {
			cell.dataset.status = String( code );
		}
		const now = cell.querySelector( '.tarkva-ait-translate-now' );
		if ( now && cfg.i18n.retranslate ) {
			now.textContent = cfg.i18n.retranslate;
		}
	}

	function setUntranslated( cell ) {
		const row = cell.closest( 'tr' );
		const col = cell.querySelector( '.tarkva-ait-tr-status' );
		if ( col ) {
			const badge = document.createElement( 'span' );
			badge.className = 'tarkva-ait-badge tarkva-ait-badge--none';
			badge.textContent = cfg.i18n.untranslated;
			col.replaceChildren( badge );
		}
		const area = cell.querySelector( 'textarea' );
		const chip = row && area && row.querySelector( '.tarkva-ait-lang-chip[data-lang="' + area.dataset.lang + '"]' );
		if ( chip ) {
			chip.classList.remove( 'is-done', 'is-review', 'is-locked' );
			chip.classList.add( 'is-open' );
		}
		cell.dataset.status = '0';
		const lock = cell.querySelector( '.tarkva-ait-lock' );
		if ( lock ) {
			lock.checked = false;
			lock.defaultChecked = false;
		}
		const now = cell.querySelector( '.tarkva-ait-translate-now' );
		if ( now ) {
			now.textContent = cfg.i18n.translate;
			now.removeAttribute( 'data-confirm' );
		}
	}

	function changed( cell ) {
		const area = cell.querySelector( 'textarea' );
		const lock = cell.querySelector( '.tarkva-ait-lock' );
		return area.value !== area.defaultValue || ( lock && lock.checked !== lock.defaultChecked );
	}

	function saveCell( cell ) {
		const save = cell.querySelector( '.tarkva-ait-save' );
		const area = cell.querySelector( 'textarea' );
		const msg = cell.querySelector( '.tarkva-ait-msg' );
		const lock = cell.querySelector( '.tarkva-ait-lock' );
		msg.classList.remove( 'is-error' );
		msg.textContent = '…';
		return post( 'tarkva_ait_save_translation', { source: save.dataset.source, lang: save.dataset.lang, text: area.value, lock: lock && lock.checked ? 1 : '' } )
			.then( ( r ) => {
				msg.classList.toggle( 'is-error', ! r.success );
				if ( ! r.success ) {
					msg.textContent = ( r.data && r.data.message ) || cfg.i18n.error;
					return false;
				}
				if ( r.data.deleted ) {
					msg.textContent = cfg.i18n.removed;
					area.value = '';
					setUntranslated( cell );
				} else {
					msg.textContent = cfg.i18n.saved + ' · ' + r.data.status;
					setStatus( cell, lock && lock.checked ? 3 : 2, '' );
					if ( lock ) {
						lock.defaultChecked = lock.checked;
					}
				}
				area.defaultValue = area.value;
				return true;
			} )
			.catch( () => { msg.textContent = cfg.i18n.error; msg.classList.add( 'is-error' ); return false; } );
	}

	function translateAll( button ) {
		const panel = document.getElementById( button.dataset.panel );
		const row = panel && panel.closest( 'td' );
		if ( ! row ) { return; }
		const buttons = row.querySelectorAll( '.tarkva-ait-translate-all' );
		const msgs = [ row.querySelector( '.tarkva-ait-all-msg' ), panel.querySelector( '.tarkva-ait-tr-saveall .tarkva-ait-msg' ) ].filter( Boolean );
		const say = ( text, error ) => msgs.forEach( ( m ) => { m.textContent = text; m.classList.toggle( 'is-error', !! error ); } );
		const cells = Array.from( panel.querySelectorAll( '.tarkva-ait-tr-lang' ) );
		const todo = cells.filter( ( c ) => [ 0, 1, 5 ].includes( Number( c.dataset.status || 0 ) ) );
		const kept = cells.length - todo.length;
		if ( ! todo.length ) {
			say( cfg.i18n.allKept );
			return;
		}
		const replacing = todo.filter( ( c ) => Number( c.dataset.status || 0 ) > 0 ).length;
		if ( replacing && ! window.confirm( cfg.i18n.confirmAll.replace( '%d', replacing ) ) ) { return; }
		buttons.forEach( ( b ) => { b.disabled = true; } );
		let done = 0;
		let lastError = '';
		const next = ( i ) => {
			if ( i >= todo.length ) {
				buttons.forEach( ( b ) => { b.disabled = false; } );
				let text = cfg.i18n.allDone.replace( '%1$d', done ).replace( '%2$d', todo.length );
				if ( kept ) { text += ' ' + cfg.i18n.allSkipped.replace( '%d', kept ); }
				if ( lastError ) { text += ' ' + lastError; }
				say( text, done < todo.length );
				return;
			}
			say( cfg.i18n.allRunning.replace( '%1$d', i + 1 ).replace( '%2$d', todo.length ) );
			const cell = todo[ i ];
			const now = cell.querySelector( '.tarkva-ait-translate-now' );
			const msg = cell.querySelector( '.tarkva-ait-msg' );
			post( 'tarkva_ait_translate_now', { source: now.dataset.source, lang: now.dataset.lang } )
				.then( ( r ) => {
					msg.classList.toggle( 'is-error', ! r.success );
					if ( r.success ) {
						const area = cell.querySelector( 'textarea' );
						area.value = r.data.text;
						area.defaultValue = r.data.text;
						msg.textContent = '';
						setStatus( cell, 1, String( r.data.status ).split( ' · ' )[ 1 ] || '' );
						now.removeAttribute( 'data-confirm' );
						done++;
					} else {
						lastError = ( r.data && r.data.message ) || cfg.i18n.error;
						msg.textContent = lastError;
					}
				} )
				.catch( () => { lastError = cfg.i18n.error; } )
				.then( () => next( i + 1 ) );
		};
		next( 0 );
	}

	document.addEventListener( 'change', function ( e ) {
		if ( e.target.matches( '[data-tarkva-ait-autosave]' ) ) {
			e.target.form.requestSubmit();
		}
	} );

	document.addEventListener( 'click', function ( e ) {
		const toggler = e.target.closest( '[data-tarkva-ait-toggle]' );
		if ( toggler ) {
			const panel = document.getElementById( toggler.dataset.tarkvaAitToggle );
			if ( panel ) { panel.hidden = ! panel.hidden; }
			return;
		}
		const mover = e.target.closest( '[data-tarkva-ait-move]' );
		if ( mover ) {
			const item = mover.closest( '[data-tarkva-ait-item]' );
			const sibling = 'up' === mover.dataset.tarkvaAitMove ? item.previousElementSibling : item.nextElementSibling;
			if ( sibling && sibling.hasAttribute( 'data-tarkva-ait-item' ) ) {
				'up' === mover.dataset.tarkvaAitMove ? sibling.before( item ) : sibling.after( item );
			}
			return;
		}
		const all = e.target.closest( '.tarkva-ait-save-all' );
		if ( all ) {
			const panel = all.closest( '.tarkva-ait-tr-all' );
			const msg = all.parentElement.querySelector( '.tarkva-ait-msg' );
			const cells = Array.from( panel.querySelectorAll( '.tarkva-ait-tr-lang' ) ).filter( changed );
			msg.classList.remove( 'is-error' );
			if ( ! cells.length ) {
				msg.textContent = cfg.i18n.noChanges;
				return;
			}
			msg.textContent = '…';
			all.disabled = true;
			Promise.all( cells.map( saveCell ) ).then( ( done ) => {
				all.disabled = false;
				const ok = done.filter( Boolean ).length;
				msg.textContent = ok === cells.length ? cfg.i18n.savedCount.replace( '%d', ok ) : cfg.i18n.error;
				msg.classList.toggle( 'is-error', ok !== cells.length );
			} );
			return;
		}
		const every = e.target.closest( '.tarkva-ait-translate-all' );
		if ( every ) {
			translateAll( every );
			return;
		}
		const save = e.target.closest( '.tarkva-ait-save' );
		if ( save ) {
			saveCell( save.closest( '.tarkva-ait-tr-lang, td' ) );
			return;
		}
		const now = e.target.closest( '.tarkva-ait-translate-now' );
		if ( now ) {
			if ( now.dataset.confirm && ! window.confirm( now.dataset.confirm ) ) { return; }
			const cell = now.closest( '.tarkva-ait-tr-lang, td' );
			const msg = cell.querySelector( '.tarkva-ait-msg' );
			msg.classList.remove( 'is-error' );
			msg.textContent = cfg.i18n.running;
			now.disabled = true;
			post( 'tarkva_ait_translate_now', { source: now.dataset.source, lang: now.dataset.lang } )
				.then( ( r ) => {
					now.disabled = false;
					if ( r.success ) {
						const area = cell.querySelector( 'textarea' );
						area.value = r.data.text;
						area.defaultValue = r.data.text;
						msg.textContent = r.data.status;
						setStatus( cell, 1, String( r.data.status ).split( ' · ' )[ 1 ] || '' );
						now.removeAttribute( 'data-confirm' );
					} else {
						msg.textContent = ( r.data && r.data.message ) || cfg.i18n.error;
						msg.classList.add( 'is-error' );
					}
				} )
				.catch( () => { now.disabled = false; msg.textContent = cfg.i18n.error; msg.classList.add( 'is-error' ); } );
			return;
		}
	} );

	document.addEventListener( 'input', function ( e ) {
		const box = e.target.closest( '[data-tarkva-ait-filter]' );
		const list = box && document.getElementById( box.dataset.tarkvaAitFilter );
		if ( ! list ) { return; }
		const q = box.value.trim().toLowerCase();
		list.querySelectorAll( 'label' ).forEach( function ( label ) {
			label.classList.toggle( 'is-hidden', '' !== q && ! label.textContent.toLowerCase().includes( q ) && ! label.querySelector( 'input' ).checked );
		} );
	} );

	document.addEventListener( 'change', function ( e ) {
		const show = e.target.dataset && e.target.dataset.tarkvaAitShow;
		const hide = e.target.dataset && e.target.dataset.tarkvaAitHide;
		const panel = document.getElementById( show || hide || '' );
		if ( panel && e.target.checked ) { panel.hidden = ! show; }
	} );

	document.addEventListener( 'keydown', function ( e ) {
		if ( ( e.ctrlKey || e.metaKey ) && 'Enter' === e.key && e.target.classList.contains( 'tarkva-ait-tr' ) ) {
			const btn = e.target.closest( '.tarkva-ait-tr-lang, td' ).querySelector( '.tarkva-ait-save' );
			if ( btn ) { btn.click(); }
		}
	} );

	document.querySelectorAll( '[data-tarkva-ait-paged]' ).forEach( ( list ) => {
		const size  = Number( list.dataset.tarkvaAitPaged );
		const items = Array.from( list.children );
		const pager = list.nextElementSibling;
		if ( items.length <= size || ! pager ) {
			return;
		}
		const pages = Math.ceil( items.length / size );
		let page    = 0;
		const show  = () => {
			items.forEach( ( item, i ) => {
				item.hidden = Math.floor( i / size ) !== page;
			} );
			list.start = page * size + 1;
			pager.querySelector( 'span' ).textContent = ( page + 1 ) + ' / ' + pages;
			pager.querySelectorAll( 'button' ).forEach( ( button ) => {
				const next = page + Number( button.dataset.go );
				button.disabled = next < 0 || next >= pages;
			} );
		};
		pager.hidden = false;
		pager.addEventListener( 'click', ( e ) => {
			const go = e.target.dataset && e.target.dataset.go;
			if ( go ) {
				page += Number( go );
				show();
			}
		} );
		show();
	} );

	if ( document.querySelector( '[data-tarkva-ait-progress]' ) ) {
		const bar = document.querySelector( '.tarkva-ait-progress' );
		const set = ( selector, text ) => {
			const el = bar && bar.querySelector( selector );
			if ( el ) {
				el.textContent = text;
			}
		};
		const tick = () => post( 'tarkva_ait_import_status', {} ).then( ( res ) => {
			const data = res && res.data;
			if ( ! data ) {
				return;
			}
			if ( 'running' !== data.state && ! data.export ) {
				const url = new URL( window.location.href );
				url.searchParams.delete( 'tarkva_ait_notice' );
				url.searchParams.delete( 'tarkva_ait_type' );
				window.location.replace( url.toString() );
				return;
			}
			set( '.tarkva-ait-progress-step', data.step );
			set( '.tarkva-ait-progress-count', data.count );
			const meter = bar && bar.querySelector( 'progress' );
			if ( meter ) {
				meter.max = Math.max( 1, data.total );
				meter.value = data.done;
			}
		} ).catch( () => {} );
		window.setInterval( tick, 3000 );
	}

	const langs = document.querySelector( '.tarkva-ait-langlist' );
	if ( langs ) {
		const rows = () => Array.from( langs.querySelectorAll( '[data-tarkva-ait-lang]' ) );
		const order = () => rows().map( ( row ) => row.dataset.tarkvaAitLang ).join( ',' );
		const save = () => post( 'tarkva_ait_language_order', { order: order() } ).then( ( res ) => {
			if ( ! res || ! res.success ) {
				window.location.reload();
			}
		} ).catch( () => window.location.reload() );
		let dragged = null;
		let before = '';
		const drop = () => {
			if ( ! dragged ) {
				return;
			}
			dragged.classList.remove( 'is-dragging' );
			langs.classList.remove( 'is-sorting' );
			dragged = null;
			if ( order() !== before ) {
				save();
			}
		};
		langs.addEventListener( 'pointerdown', ( e ) => {
			const grip = e.target.closest( '.tarkva-ait-drag' );
			if ( ! grip ) {
				return;
			}
			e.preventDefault();
			dragged = grip.closest( '[data-tarkva-ait-lang]' );
			before = order();
			dragged.classList.add( 'is-dragging' );
			langs.classList.add( 'is-sorting' );
		} );
		document.addEventListener( 'pointermove', ( e ) => {
			if ( ! dragged ) {
				return;
			}
			const others = rows().filter( ( row ) => row !== dragged );
			const next = others.find( ( row ) => {
				const box = row.getBoundingClientRect();
				return e.clientY < box.top + box.height / 2;
			} );
			if ( next && next !== dragged.nextElementSibling ) {
				next.before( dragged );
			} else if ( ! next && others.length ) {
				others[ others.length - 1 ].after( dragged );
			}
		} );
		document.addEventListener( 'pointerup', drop );
		document.addEventListener( 'pointercancel', drop );
		langs.addEventListener( 'keydown', ( e ) => {
			const grip = e.target.closest( '.tarkva-ait-drag' );
			if ( ! grip || ( 'ArrowUp' !== e.key && 'ArrowDown' !== e.key ) ) {
				return;
			}
			e.preventDefault();
			const row = grip.closest( '[data-tarkva-ait-lang]' );
			const all = rows();
			const to = all[ all.indexOf( row ) + ( 'ArrowUp' === e.key ? -1 : 1 ) ];
			if ( ! to ) {
				return;
			}
			if ( 'ArrowUp' === e.key ) {
				to.before( row );
			} else {
				to.after( row );
			}
			grip.focus();
			save();
		} );
	}

	function blank( el ) {
		if ( el.getBoundingClientRect().height < 12 ) {
			return true;
		}
		const copy = el.cloneNode( true );
		copy.querySelectorAll( '.notice-dismiss, .screen-reader-text, script, style, template' ).forEach( ( n ) => n.remove() );
		return '' === copy.textContent.trim() && ! copy.querySelector( 'img, svg, iframe, input, select, textarea, a, button' );
	}

	function tidyNotices() {
		const bar = document.querySelector( '.tarkva-ait-bar' );
		if ( ! bar ) {
			return;
		}
		for ( let el = bar.previousElementSibling; el; el = el.previousElementSibling ) {
			if ( el.matches( '.notice, .update-nag, .updated, .error' ) && blank( el ) ) {
				el.style.display = 'none';
			}
		}
	}

	window.addEventListener( 'load', function () {
		tidyNotices();
		setTimeout( tidyNotices, 1500 );
	} );
}() );
