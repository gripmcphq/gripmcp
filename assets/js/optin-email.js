/**
 * GripMCP — the email field on Freemius's opt-in screen.
 *
 * Shows the field when Freemius's form posts an email (input user_email),
 * and copies what is typed into that input as Allow & Continue is pressed.
 * When the form instead opts in with a Freemius account this site already
 * has (fs_action ..._activate_existing, no email), it shows the line that
 * names that email. Otherwise, and without this script, nothing changes.
 * Printed by Admin\Optin_Email::field().
 */
( function () {
	'use strict';

	var text = window.gripmcpOptinEmail || { invalid: 'Enter a valid email address, such as name@example.com.' };

	function valid( value ) {
		return value.length <= 100 && /^[^\s@<>"',;]+@[^\s@<>"',;]+\.[^\s@<>"',;.]+$/.test( value );
	}

	function init() {
		var connect  = document.getElementById( 'fs_connect' );
		var box      = document.getElementById( 'gripmcp-optin-email' );
		var existing = document.getElementById( 'gripmcp-optin-email-existing' );

		if ( ! connect || ! box || ! existing ) {
			return;
		}

		var form = connect.querySelector( '.fs-actions form' );

		if ( ! form ) {
			return;
		}

		var target = form.querySelector( 'input[name="user_email"]' );

		if ( ! target ) {
			var action = form.querySelector( 'input[name="fs_action"]' );
			if ( action && /_activate_existing$/.test( action.value ) ) {
				existing.hidden = false;
			}
			return;
		}

		var input  = document.getElementById( 'gripmcp-optin-email-input' );
		var error  = document.getElementById( 'gripmcp-optin-email-error' );
		var button = form.querySelector( 'button[type="submit"]' );

		if ( ! input || ! error || ! button ) {
			return;
		}

		box.hidden = false;

		function clearError() {
			error.hidden      = true;
			error.textContent = '';
			input.removeAttribute( 'aria-invalid' );
		}

		// Checked before Freemius's own click handler (this runs in the
		// capture phase), so a refused address never puts the button into
		// Freemius's loading state.
		function check( event ) {
			var value = input.value.trim();

			if ( ! valid( value ) ) {
				event.preventDefault();
				event.stopPropagation();
				error.textContent = text.invalid;
				error.hidden      = false;
				input.setAttribute( 'aria-invalid', 'true' );
				input.focus();
				return;
			}

			input.value  = value;
			target.value = value;
			clearError();
		}

		document.addEventListener( 'click', function ( event ) {
			if ( event.target instanceof Element && event.target.closest( 'button[type="submit"]' ) === button ) {
				check( event );
			}
		}, true );

		// Any other way the form is sent (the keyboard, another script).
		form.addEventListener( 'submit', function ( event ) {
			check( event );
		}, true );

		input.addEventListener( 'input', clearError );

		// Enter in the field acts as the button does.
		input.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				button.click();
			}
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
