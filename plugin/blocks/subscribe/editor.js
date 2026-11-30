/**
 * Editor preview for the subscribe block.
 * Licensed under the MIT License.
 */
( function ( wp ) {
	var el = wp.element.createElement;
	wp.blocks.registerBlockType( 'sesan/subscribe', {
		edit: function () {
			return el(
				'div',
				wp.blockEditor.useBlockProps(),
				el( wp.serverSideRender, { block: 'sesan/subscribe' } )
			);
		},
		save: function () {
			return null;
		}
	} );
}( window.wp ) );
