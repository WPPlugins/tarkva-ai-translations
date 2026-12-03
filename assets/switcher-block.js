( function ( blocks, element, blockEditor, components, ServerSideRender, i18n ) {
	'use strict';
	const el = element.createElement;
	const __ = i18n.__;

	blocks.registerBlockType( 'tarkva-ait/language-switcher', {
		title: __( 'Language switcher', 'tarkva-ai-translations' ),
		category: 'widgets',
		icon: 'translation',
		attributes: {
			style: { type: 'string', default: '' },
			display: { type: 'string', default: '' }
		},
		edit: function ( props ) {
			const set = function ( key ) {
				return function ( value ) {
					const next = {};
					next[ key ] = value;
					props.setAttributes( next );
				};
			};
			return el(
				element.Fragment,
				null,
				el(
					blockEditor.InspectorControls,
					null,
					el(
						components.PanelBody,
						{ title: __( 'Language switcher', 'tarkva-ai-translations' ) },
						el( components.SelectControl, {
							label: __( 'Style', 'tarkva-ai-translations' ),
							value: props.attributes.style,
							options: [
								{ label: __( 'As in settings', 'tarkva-ai-translations' ), value: '' },
								{ label: __( 'Dropdown', 'tarkva-ai-translations' ), value: 'dropdown' },
								{ label: __( 'List', 'tarkva-ai-translations' ), value: 'list' }
							],
							onChange: set( 'style' )
						} ),
						el( components.SelectControl, {
							label: __( 'Show', 'tarkva-ai-translations' ),
							value: props.attributes.display,
							options: [
								{ label: __( 'As in settings', 'tarkva-ai-translations' ), value: '' },
								{ label: __( 'Flag and name', 'tarkva-ai-translations' ), value: 'flag_name' },
								{ label: __( 'Name', 'tarkva-ai-translations' ), value: 'name' },
								{ label: __( 'Flag and code', 'tarkva-ai-translations' ), value: 'flag_code' },
								{ label: __( 'Code', 'tarkva-ai-translations' ), value: 'code' },
								{ label: __( 'Flag', 'tarkva-ai-translations' ), value: 'flag' }
							],
							onChange: set( 'display' )
						} )
					)
				),
				el( 'div', blockEditor.useBlockProps(), el( ServerSideRender, { block: 'tarkva-ait/language-switcher', attributes: props.attributes } ) )
			);
		},
		save: function () {
			return null;
		}
	} );
}( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.serverSideRender, window.wp.i18n ) );
