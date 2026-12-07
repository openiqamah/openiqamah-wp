/**
 * The block in the editor: a preview rendered by the server, and the number of days. Plain JavaScript on the
 * editor's own packages, so that the plugin needs no build step.
 */
( function ( blocks, element, blockEditor, components, ServerSideRender, i18n ) {
	var el = element.createElement;
	var __ = i18n.__;

	blocks.registerBlockType( 'openiqamah/times', {
		edit: function ( props ) {
			var days = props.attributes.days;
			return el(
				element.Fragment,
				null,
				el(
					blockEditor.InspectorControls,
					null,
					el(
						components.PanelBody,
						{ title: __( 'Iqamah times', 'openiqamah' ) },
						el( components.RangeControl, {
							label: __( 'Days', 'openiqamah' ),
							min: 1,
							max: 14,
							value: days,
							onChange: function ( value ) {
								props.setAttributes( { days: value || 1 } );
							},
						} )
					)
				),
				el(
					'div',
					blockEditor.useBlockProps(),
					el( ServerSideRender, { block: 'openiqamah/times', attributes: props.attributes } )
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.serverSideRender, window.wp.i18n );
