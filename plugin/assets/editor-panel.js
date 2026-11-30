/**
 * Block editor "Don't notify subscribers" toggle.
 * Licensed under the MIT License.
 */
( function ( wp ) {
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var PluginPostStatusInfo =
		( wp.editor && wp.editor.PluginPostStatusInfo ) || wp.editPost.PluginPostStatusInfo;

	function Panel() {
		var status = wp.data.useSelect( function ( select ) {
			var post = select( 'core/editor' ).getCurrentPost();
			return post ? post.status : '';
		}, [] );
		var meta = wp.coreData.useEntityProp( 'postType', 'post', 'meta' );
		var values = meta[ 0 ] || {};
		var setMeta = meta[ 1 ];

		// Once published, the notification decision has been made.
		if ( 'publish' === status ) {
			return null;
		}

		return el(
			PluginPostStatusInfo,
			{ className: 'sesan-notify' },
			el( wp.components.CheckboxControl, {
				__nextHasNoMarginBottom: true,
				label: __( "Don't notify subscribers", 'simplest-email-subscribe-and-notify' ),
				checked: !! values._sesan_skip,
				onChange: function ( value ) {
					setMeta( Object.assign( {}, values, { _sesan_skip: !! value } ) );
				},
			} )
		);
	}

	wp.plugins.registerPlugin( 'sesan-notify', { render: Panel } );
} )( window.wp );
