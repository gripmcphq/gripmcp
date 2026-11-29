/**
 * GripMCP — Freemius's Account page.
 *
 * The IDs Freemius lists (user, product and site IDs) matter only to
 * support, so they fold behind one button. Without this script every row
 * stays on screen. The install's public and secret keys are removed on the
 * server (Admin\Freemius_Screens::without_install_keys()).
 */
( function () {
	'use strict';

	var TECHNICAL = [ 'user_id', 'product_id', 'site_id' ];
	var text      = window.gripmcpFreemiusScreens || { show: 'Show technical details', hide: 'Hide technical details' };

	function init() {
		var table = document.querySelector( '.gripmcp-fs-account #fs_account_details' );

		if ( ! table ) {
			return;
		}

		var rows = [];
		TECHNICAL.forEach( function ( id ) {
			var row = table.querySelector( 'tr.fs-field-' + id );
			if ( row ) {
				rows.push( row );
			}
		} );

		if ( ! rows.length ) {
			return;
		}

		var button       = document.createElement( 'button' );
		button.type      = 'button';
		button.className = 'gripmcp-fs-tech-toggle';
		button.setAttribute( 'aria-expanded', 'false' );

		function show( open ) {
			rows.forEach( function ( row ) {
				row.hidden = ! open;
			} );
			button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			button.textContent = open ? text.hide : text.show;
		}

		button.addEventListener( 'click', function () {
			show( 'true' !== button.getAttribute( 'aria-expanded' ) );
		} );

		table.parentNode.insertBefore( button, table.nextSibling );
		show( false );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
