( function () {
	'use strict';
	const cfg = window.tarkvaAitEditor;
	if ( ! cfg ) {
		return;
	}
	const t = cfg.i18n;
	const INLINE = new Set( [ 'a', 'abbr', 'b', 'bdi', 'bdo', 'cite', 'data', 'dfn', 'em', 'font', 'i', 'img', 'ins', 'kbd', 'label', 'mark', 'q', 's', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'br', 'wbr' ] );
	const SKIP = 'script,style,noscript,template,textarea,select,option,svg,iframe,object,canvas,code,pre,#wpadminbar,#tarkva-ait-editor,.notranslate,[translate="no"],[data-no-translation]';
	const items = [];
	const byElement = new WeakMap();
	let current = null;

	function el( tag, attrs, ...children ) {
		const node = document.createElement( tag );
		Object.entries( attrs || {} ).forEach( ( [ k, v ] ) => {
			if ( 'on' === k.slice( 0, 2 ) ) {
				node.addEventListener( k.slice( 2 ), v );
			} else if ( null !== v && undefined !== v ) {
				node.setAttribute( k, v );
			}
		} );
		children.forEach( ( c ) => node.append( c ) );
		return node;
	}

	const words = ( text ) => /\p{L}/u.test( text );
	const squeeze = ( text ) => text.replace( /\s+/g, ' ' ).trim();

	function keyOf( node ) {
		if ( ! node.children.length ) {
			return squeeze( node.textContent );
		}
		const copy = node.cloneNode( true );
		copy.querySelectorAll( '*' ).forEach( ( c ) => [ ...c.attributes ].forEach( ( a ) => c.removeAttribute( a.name ) ) );
		return squeeze( copy.innerHTML.replace( /&amp;/g, '&' ).replace( /&nbsp;/g, ' ' ) );
	}

	function peel( node ) {
		let inner = node;
		while ( 1 === inner.children.length && squeeze( inner.textContent ) === squeeze( inner.children[ 0 ].textContent ) && ! inner.children[ 0 ].matches( 'img,br' ) ) {
			inner = inner.children[ 0 ];
		}
		return inner;
	}

	function add( item ) {
		if ( item.key && words( item.key ) && 5000 > item.key.length ) {
			items.push( item );
			if ( item.node ) {
				byElement.set( item.node, item );
			}
		}
	}

	function visit( node ) {
		if ( node.matches( SKIP ) ) {
			return;
		}
		[ 'alt', 'placeholder', 'title' ].forEach( ( attr ) => {
			if ( node.hasAttribute( attr ) ) {
				add( { node: 'alt' === attr ? node : null, attr: attr, key: squeeze( node.getAttribute( attr ) ), host: node } );
			}
		} );
		if ( node.matches( 'input[type=submit],input[type=button],input[type=reset]' ) && ! node.name ) {
			add( { node: node, attr: 'value', key: squeeze( node.value ), host: node } );
		}
		const kids = [ ...node.children ];
		if ( kids.every( ( c ) => INLINE.has( c.tagName.toLowerCase() ) ) && squeeze( node.textContent ) ) {
			const text = peel( node );
			add( { node: text, key: keyOf( text ), host: text } );
			if ( text !== node ) {
				byElement.set( node, byElement.get( text ) );
			}
			kids.forEach( ( c ) => c.matches( 'img' ) && visit( c ) );
			return;
		}
		kids.forEach( visit );
	}

	function post( action, data ) {
		const body = new URLSearchParams( Object.assign( { action: action, nonce: cfg.nonce, lang: cfg.lang }, data ) );
		return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( ( r ) => r.json() );
	}

	const status = el( 'p', { class: 'tarkva-ait-e-status', role: 'status' } );
	const count = el( 'p', { class: 'tarkva-ait-e-count' } );
	const original = el( 'div', { class: 'tarkva-ait-e-original', lang: '' } );
	const rowsBox = el( 'div', { class: 'tarkva-ait-e-rows' } );
	let rows = [];
	const saveAll = el( 'button', { type: 'button', class: 'tarkva-ait-e-primary', onclick: () => run( rows.filter( ( row ) => row.area.value !== row.text && ( row.area.value.trim() || row.text ) ), saveRow ) }, t.saveAll );
	const aiAll = el( 'button', { type: 'button', onclick: () => run( rows.filter( ( row ) => ! row.area.value.trim() ), aiRow ) }, t.aiEmpty );
	const list = el( 'ul', { class: 'tarkva-ait-e-list' } );
	const follow = el( 'input', { type: 'checkbox', class: 'tarkva-ait-e-switch' } );
	const search = el( 'input', { type: 'search', placeholder: t.find, 'aria-label': t.find, oninput: fill } );
	const detail = el(
		'div',
		{ class: 'tarkva-ait-e-detail', hidden: '' },
		el(
			'div',
			{ class: 'tarkva-ait-e-cardhead' },
			el( 'h3', {}, t.original ),
			el( 'span', { class: 'tarkva-ait-e-move' }, el( 'button', { type: 'button', onclick: () => step( -1 ) }, '‹ ' + t.previous ), el( 'button', { type: 'button', onclick: () => step( 1 ) }, t.next + ' ›' ) )
		),
		original,
		el( 'h3', {}, t.translated ),
		rowsBox,
		el( 'p', { class: 'tarkva-ait-e-actions' }, saveAll, aiAll )
	);
	const pick = el( 'p', { class: 'tarkva-ait-e-pick' }, t.pick );

	function fill() {
		const q = search.value.toLowerCase();
		const seen = new Set();
		list.replaceChildren(
			...items
				.filter( ( item ) => {
					if ( ! item.info || seen.has( item.key ) || ( q && ! item.key.toLowerCase().includes( q ) && ! item.info.source.toLowerCase().includes( q ) ) ) {
						return false;
					}
					seen.add( item.key );
					return true;
				} )
				.slice( 0, 500 )
				.map( ( item ) => el( 'li', { class: ( item === current ? 'is-current ' : '' ) + ( item.info.translation ? '' : 'is-open' ) }, el( 'button', { type: 'button', onclick: () => select( item, true ) }, item.key.replace( /<[^>]*>/g, '' ).slice( 0, 80 ) ) ) )
		);
		const open = new Set( items.filter( ( item ) => item.info && ! item.info.translation ).map( ( item ) => item.key ) ).size;
		count.textContent = t.count.replace( '%d', new Set( items.map( ( item ) => item.key ) ).size ) + ( open ? ' · ' + t.open.replace( '%d', open ) : '' );
	}

	function select( item, scroll ) {
		if ( current && current.host ) {
			current.host.classList.remove( 'tarkva-ait-e-selected' );
		}
		current = item;
		item.host.classList.add( 'tarkva-ait-e-selected' );
		if ( scroll ) {
			item.host.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		}
		pick.hidden = true;
		detail.hidden = false;
		status.textContent = '';
		original.textContent = item.info.source;
		fill();
		if ( 'part' === item.info.kind ) {
			const page = cfg.languages.find( ( l ) => l.current );
			showRows( item, [ { lang: cfg.lang, name: page ? page.name : '', text: item.info.translation || '', status: item.info.translation ? 1 : 0 } ], t.partOnly );
			return;
		}
		rows = [];
		rowsBox.replaceChildren( el( 'p', { class: 'tarkva-ait-e-hint' }, t.working ) );
		post( 'tarkva_ait_editor_all', payload( item ) )
			.then( ( r ) => {
				if ( current === item ) {
					showRows( item, r.success ? r.data : [], r.success ? '' : t.error );
				}
			} )
			.catch( () => {
				if ( current === item ) {
					showRows( item, [], t.error );
				}
			} );
	}

	function showRows( item, data, note ) {
		rows = data.map( makeRow ).sort( ( a, b ) => Number( b.page ) - Number( a.page ) );
		rowsBox.replaceChildren( ...( note ? [ el( 'p', { class: 'tarkva-ait-e-hint' }, note ) ] : [] ), ...rows.map( ( row ) => row.box ) );
		const waiting = 'part' === item.info.kind && ! item.info.translation;
		rows.forEach( ( row ) => {
			row.area.disabled = waiting;
			row.save.disabled = waiting;
		} );
		saveAll.disabled = waiting;
		aiAll.disabled = ! rows.length;
		if ( waiting ) {
			status.textContent = t.whole;
		} else if ( rows[ 0 ] ) {
			rows[ 0 ].area.focus();
		}
	}

	function makeRow( info ) {
		const row = { lang: info.lang, text: info.text, page: String( info.lang ) === String( cfg.lang ) };
		row.state = el( 'span', { class: 'tarkva-ait-e-state' } );
		row.area = el( 'textarea', { rows: '3', 'aria-label': info.name, oninput: () => mark( row ) } );
		row.area.value = info.text;
		row.save = el( 'button', { type: 'button', onclick: () => run( [ row ], saveRow ) }, t.save );
		row.ai = el( 'button', { type: 'button', onclick: () => run( [ row ], aiRow ) }, t.ai );
		row.box = el(
			'div',
			{ class: 'tarkva-ait-e-row' + ( row.page ? ' is-page' : '' ) },
			el( 'div', { class: 'tarkva-ait-e-rowhead' }, el( 'strong', {}, info.name + ( row.page ? ' · ' + t.thisPage : '' ) ), row.state ),
			row.area,
			el( 'div', { class: 'tarkva-ait-e-rowactions' }, row.save, row.ai )
		);
		setState( row, info.status );
		return row;
	}

	function setState( row, code ) {
		row.code = code;
		row.state.textContent = t.states[ code ] || '';
		row.state.className = 'tarkva-ait-e-state ' + ( code ? 'is-done' : 'is-open' );
	}

	function mark( row ) {
		row.state.textContent = row.area.value !== row.text ? t.unsaved : t.states[ row.code ] || '';
	}

	function step( by ) {
		const known = items.filter( ( item ) => item.info );
		const next = known[ known.indexOf( current ) + by ];
		if ( next ) {
			select( next, true );
		}
	}

	function show( item, text ) {
		const before = item.key;
		if ( item.attr ) {
			item.host.setAttribute( item.attr, text );
		} else if ( item.node.children.length ) {
			window.location.reload();
			return;
		} else {
			item.node.textContent = text;
		}
		item.key = text;
		item.info.translation = text;
		items.forEach( ( other ) => {
			if ( other !== item && other.info && other.key === before && ! other.attr && ! other.node.children.length ) {
				other.node.textContent = text;
				other.key = text;
				other.info.translation = text;
			}
		} );
	}

	function payload( item ) {
		return { kind: item.info.kind, ids: item.info.ids.join( ',' ), key: item.key };
	}

	function call( action, item, row, data, code ) {
		row.save.disabled = true;
		row.ai.disabled = true;
		return post( action, Object.assign( payload( item ), data, { lang: row.lang } ) )
			.catch( () => ( { success: false } ) )
			.then( ( r ) => {
				row.save.disabled = false;
				row.ai.disabled = false;
				if ( ! r.success ) {
					return Promise.reject( ( r.data && r.data.message ) || t.error );
				}
				if ( r.data.reload ) {
					window.location.reload();
					return r;
				}
				if ( 'new' === item.info.kind ) {
					item.info.kind = 'text';
					item.info.ids = r.data.ids;
				}
				row.text = r.data.text;
				row.area.value = r.data.text;
				setState( row, r.data.deleted ? 0 : code );
				if ( row.page ) {
					show( item, r.data.deleted ? item.info.source : r.data.text );
				}
				return r;
			} );
	}

	const saveRow = ( item, row ) => call( 'tarkva_ait_editor_save', item, row, { text: row.area.value }, 2 );
	const aiRow = ( item, row ) => call( 'tarkva_ait_editor_ai', item, row, {}, 1 );

	function run( todo, fn ) {
		const item = current;
		if ( ! todo.length || ! item ) {
			return;
		}
		saveAll.disabled = true;
		aiAll.disabled = true;
		status.textContent = t.working;
		let failed = '';
		todo
			.reduce( ( chain, row ) => chain.then( () => fn( item, row ).catch( ( message ) => {
				failed = message;
			} ) ), Promise.resolve() )
			.then( () => {
				saveAll.disabled = false;
				aiAll.disabled = false;
				status.textContent = failed || t.saved;
				fill();
			} );
	}

	const languages = el( 'select', { id: 'tarkva-ait-e-lang', onchange: ( e ) => ( window.location.href = e.target.value ) }, ...cfg.languages.map( ( l ) => el( 'option', Object.assign( { value: l.url }, l.current ? { selected: '' } : {} ), l.name ) ) );
	const root = el(
		'aside',
		{ id: 'tarkva-ait-editor', class: 'notranslate', 'aria-label': t.title },
		el( 'header', {}, el( 'h2', {}, t.title ), el( 'a', { href: cfg.closeUrl, class: 'tarkva-ait-e-close', 'aria-label': t.close, title: t.close }, '×' ) ),
		el(
			'div',
			{ class: 'tarkva-ait-e-section' },
			el( 'label', { class: 'tarkva-ait-e-label', for: 'tarkva-ait-e-lang' }, t.showIn ),
			languages,
			el( 'label', { class: 'tarkva-ait-e-follow' }, follow, t.links ),
			el( 'p', { class: 'tarkva-ait-e-hint' }, t.linksHint )
		),
		pick,
		detail,
		status,
		el( 'div', { class: 'tarkva-ait-e-section tarkva-ait-e-texts' }, search, count, list )
	);

	function owner( target ) {
		for ( let node = target; node && node !== document.body; node = node.parentElement ) {
			if ( byElement.has( node ) ) {
				return byElement.get( node );
			}
		}
		return null;
	}

	document.addEventListener(
		'click',
		( e ) => {
			if ( root.contains( e.target ) || e.target.closest( '#wpadminbar' ) ) {
				return;
			}
			const link = e.target.closest( 'a[href]' );
			if ( follow.checked ) {
				if ( link && link.origin === window.location.origin ) {
					link.href = link.href + ( link.search ? '&' : '?' ) + cfg.param + '=1';
				}
				return;
			}
			const item = owner( e.target );
			e.preventDefault();
			e.stopPropagation();
			if ( item && item.info ) {
				select( item, false );
			}
		},
		true
	);
	document.addEventListener( 'mouseover', ( e ) => {
		const item = root.contains( e.target ) ? null : owner( e.target );
		document.querySelectorAll( '.tarkva-ait-e-hover' ).forEach( ( n ) => n.classList.remove( 'tarkva-ait-e-hover' ) );
		if ( item && item.info && ! follow.checked ) {
			item.host.classList.add( 'tarkva-ait-e-hover' );
		}
	} );

	document.body.classList.add( 'tarkva-ait-editing' );
	document.body.append( root );
	[ ...document.body.children ].forEach( visit );
	const PART = 300;
	const parts = [];
	for ( let at = 0; at < items.length; at += PART ) {
		parts.push( at );
	}
	Promise.all(
		parts.map( ( at ) => {
			const body = new URLSearchParams( { action: 'tarkva_ait_editor_texts', nonce: cfg.nonce, lang: cfg.lang, object_type: cfg.objectType, object_id: cfg.objectId } );
			items.slice( at, at + PART ).forEach( ( item ) => body.append( 'texts[]', item.key ) );
			return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
				.then( ( r ) => r.json() )
				.then( ( r ) => {
					if ( ! r.success ) {
						throw new Error( 'texts' );
					}
					items.slice( at, at + PART ).forEach( ( item, i ) => {
						item.info = r.data[ i ];
					} );
				} );
		} )
	)
		.then( fill )
		.catch( () => {
			status.textContent = t.error;
		} );
}() );
