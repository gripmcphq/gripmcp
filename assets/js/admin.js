/**
 * GripMCP — admin behaviours.
 *
 * Tab switching, the disclosures on the Permissions tab, click-to-copy for
 * endpoint URLs and tokens, and the Report a problem flow. No dependencies. Everything degrades: without
 * JavaScript all four panels render stacked and every control still submits.
 */
( function () {
	'use strict';

	/* ------------------------------------------------------------- copy */

	// Writes to the clipboard and calls back with true or false. navigator
	// .clipboard is absent on plain HTTP, which is exactly the case where
	// someone is most likely to be poking at this screen, so the textarea
	// fallback is not optional.
	function write( text, then ) {
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).then(
				function () {
					then( true );
				},
				function () {
					then( false );
				}
			);
			return;
		}

		var ta = document.createElement( 'textarea' );
		ta.value = text;
		ta.setAttribute( 'readonly', 'readonly' );
		ta.style.position = 'fixed';
		ta.style.opacity = '0';
		document.body.appendChild( ta );
		ta.select();
		var ok = false;
		try {
			ok = document.execCommand( 'copy' );
		} catch ( e ) {
			ok = false;
		}
		document.body.removeChild( ta );
		then( ok );
	}

	// Swaps an element's text for a confirmation, then puts it back. The
	// original is parked on the node so a second click mid-timeout cannot
	// leave "Copied" as the permanent label.
	function flash( el, message, ms ) {
		if ( ! el.hasAttribute( 'data-label' ) ) {
			el.setAttribute( 'data-label', el.textContent );
		}

		if ( el.gripMcpTimer ) {
			clearTimeout( el.gripMcpTimer );
		}

		el.textContent = message;
		el.gripMcpTimer = setTimeout( function () {
			el.textContent = el.getAttribute( 'data-label' );
			el.gripMcpTimer = null;
		}, ms || 1600 );
	}

	function announce( from, message ) {
		var card = from.closest ? from.closest( '.gripmcp-card' ) : null;
		var status = card ? card.querySelector( '.gripmcp-copy-status' ) : null;
		if ( status ) {
			status.textContent = message;
		}
	}

	function initCopy() {
		// Buttons that copy some other element's text: the value stays plain
		// selectable text and the button is the only thing that is clickable.
		var buttons = document.querySelectorAll( '.gripmcp-copy-button' );
		Array.prototype.forEach.call( buttons, function ( button ) {
			var source = document.getElementById( button.getAttribute( 'data-copy-target' ) );
			var label = button.querySelector( '.gripmcp-copy-button-label' );

			if ( ! source || ! label ) {
				return;
			}

			button.addEventListener( 'click', function () {
				// A text box holds its current text in value, including any
				// line the person added to the support email; textContent is
				// only what the page first loaded with.
				var text = 'TEXTAREA' === source.tagName || 'INPUT' === source.tagName ? source.value : source.textContent;

				write( text.trim(), function ( ok ) {
					var message = ok
						? button.getAttribute( 'data-copied-label' ) || 'Copied'
						: button.getAttribute( 'data-failed-label' ) || 'Press Ctrl+C';

					if ( ! ok ) {
						// Nothing reached the clipboard, so at least leave the
						// URL selected for the keyboard shortcut to pick up.
						selectText( source );
					} else if ( 'TEXTAREA' === source.tagName ) {
						// Copied, so a note typed into the email is safe now
						// and leaving the page need not warn about it.
						source.defaultValue = source.value;
					}

					button.classList.add( ok ? 'is-copied' : 'is-copy-failed' );
					setTimeout( function () {
						button.classList.remove( 'is-copied' );
						button.classList.remove( 'is-copy-failed' );
					}, 1600 );

					flash( label, message );
					announce( button, message );
				} );
			} );
		} );

		// Legacy click-to-copy on the value itself, still used by the one-time
		// token reveal where there is no room for a button.
		var nodes = document.querySelectorAll( '.gripmcp-copy' );
		Array.prototype.forEach.call( nodes, function ( node ) {
			var handler = function () {
				var text = node.getAttribute( 'data-label' ) || node.textContent.trim();
				write( text, function ( ok ) {
					flash( node, ok ? 'Copied!' : 'Press Ctrl+C to copy' );
				} );
			};
			node.addEventListener( 'click', handler );
			node.addEventListener( 'keydown', function ( e ) {
				if ( 'Enter' === e.key || ' ' === e.key ) {
					e.preventDefault();
					handler();
				}
			} );
		} );
	}

	function selectText( el ) {
		// A text box selects its own value; open the disclosure around it
		// first, since nothing hidden can be selected.
		if ( 'TEXTAREA' === el.tagName ) {
			var details = el.closest ? el.closest( 'details' ) : null;
			if ( details ) {
				details.open = true;
			}
			el.focus();
			el.select();
			return;
		}

		try {
			var range = document.createRange();
			range.selectNodeContents( el );
			var selection = window.getSelection();
			selection.removeAllRanges();
			selection.addRange( range );
		} catch ( e ) {}
	}

	/* ------------------------------------------------------------- tabs */

	function initTabs() {
		var tabs = document.querySelectorAll( '.gripmcp-tab' );
		// The line above the tabs that says approvals are waiting. Its
		// button opens the Approvals tab, so it is hidden while that is open.
		var waiting = document.getElementById( 'gripmcp-approvals-notice' );

		if ( ! tabs.length ) {
			return;
		}

		function select( tab ) {
			Array.prototype.forEach.call( tabs, function ( other ) {
				var panel = document.getElementById( other.getAttribute( 'aria-controls' ) );
				var isCurrent = other === tab;
				other.setAttribute( 'aria-selected', isCurrent ? 'true' : 'false' );
				if ( panel ) {
					panel.hidden = ! isCurrent;
				}
			} );

			if ( waiting ) {
				waiting.hidden = 'gripmcp-tab-approvals' === tab.id;
			}

			try {
				window.sessionStorage.setItem( 'gripMcpTab', tab.id );
			} catch ( e ) {}

			// Every form sends the tab it was on, and the page it reloads
			// into opens there (Admin::redirect() carries it back).
			Array.prototype.forEach.call( document.querySelectorAll( 'input[name="gripmcp_tab"]' ), function ( input ) {
				input.value = tab.id.replace( /^gripmcp-tab-/, '' );
			} );
		}

		Array.prototype.forEach.call( document.querySelectorAll( 'form[action*="admin-post.php"]' ), function ( form ) {
			if ( form.querySelector( 'input[name="gripmcp_tab"]' ) ) {
				return;
			}
			var field  = document.createElement( 'input' );
			field.type = 'hidden';
			field.name = 'gripmcp_tab';
			form.appendChild( field );
		} );

		Array.prototype.forEach.call( tabs, function ( tab, index ) {
			tab.addEventListener( 'click', function () {
				select( tab );
			} );

			tab.addEventListener( 'keydown', function ( e ) {
				var next = null;
				if ( 'ArrowRight' === e.key ) {
					next = tabs[ ( index + 1 ) % tabs.length ];
				} else if ( 'ArrowLeft' === e.key ) {
					next = tabs[ ( index - 1 + tabs.length ) % tabs.length ];
				}
				if ( next ) {
					e.preventDefault();
					next.focus();
					select( next );
				}
			} );
		} );

		// Restore the tab the person was last on, so saving settings does not
		// bounce them back to Setup: the one the reload names (?tab=), else
		// Approvals while something waits there (arriving from the count on
		// the menu, say), else the one this browser tab remembers.
		var remembered = null;
		var named      = /[?&]tab=([a-z]+)(?:&|$)/.exec( window.location.search );
		if ( named ) {
			remembered = 'gripmcp-tab-' + named[ 1 ];
		} else if ( waiting ) {
			remembered = 'gripmcp-tab-approvals';
		} else {
			try {
				remembered = window.sessionStorage.getItem( 'gripMcpTab' );
			} catch ( e ) {}
		}

		var initial = remembered ? document.getElementById( remembered ) : null;
		select( initial && initial.classList.contains( 'gripmcp-tab' ) ? initial : tabs[ 0 ] );
	}

	/* ------------------------------------------------------ disclosures */

	// Advanced capabilities and More settings are disclosures, not switches:
	// opening and closing one only shows or hides the switches inside and
	// never changes them. An "On" chip keeps saying whether any of them is on
	// while it is closed.
	function initDisclosure( base ) {
		var button = document.getElementById( base );
		var body = document.getElementById( base + '-body' );
		var chevron = document.getElementById( base + '-chevron' );
		var state = document.getElementById( base + '-state' );

		if ( ! button || ! body ) {
			return;
		}

		button.addEventListener( 'click', function () {
			var open = body.hidden;
			body.hidden = ! open;
			button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			if ( chevron ) {
				chevron.classList.toggle( 'is-open', open );
			}
		} );

		if ( state ) {
			var boxes = body.querySelectorAll( 'input[type="checkbox"]' );
			body.addEventListener( 'change', function () {
				state.hidden = ! Array.prototype.some.call( boxes, function ( box ) {
					return box.checked;
				} );
			} );
		}
	}

	function initGroups() {
		var button = document.getElementById( 'gripmcp-groups-toggle' );
		var panel = document.getElementById( 'gripmcp-groups' );

		if ( ! button || ! panel ) {
			return;
		}

		var label = button.querySelector( '.gripmcp-toggle-label' );

		button.addEventListener( 'click', function () {
			var open = panel.hidden;
			panel.hidden = ! open;
			button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			if ( label ) {
				label.textContent = button.getAttribute( open ? 'data-open-label' : 'data-closed-label' ) || label.textContent;
			}
		} );
	}

	/* ------------------------------------------------------- tab links */

	// A link in one panel that opens another tab, such as "Create a token
	// on the Access tab". Without JavaScript the panels are stacked and the
	// link's #anchor scrolls to the right one. A link to a card inside the
	// tab (the plan in the header) scrolls to that card.
	function initTabLinks() {
		var links = document.querySelectorAll( '.gripmcp-tab-link[data-tab]' );
		Array.prototype.forEach.call( links, function ( link ) {
			link.addEventListener( 'click', function ( e ) {
				var tab    = document.getElementById( link.getAttribute( 'data-tab' ) );
				var target = link.hash && link.hash.length > 1 ? document.getElementById( link.hash.slice( 1 ) ) : null;
				if ( ! tab ) {
					return;
				}
				e.preventDefault();
				tab.click();
				tab.focus();
				if ( target && ! target.classList.contains( 'gripmcp-panel' ) ) {
					target.scrollIntoView( { block: 'start' } );
				} else {
					window.scrollTo( 0, 0 );
				}
			} );
		} );
	}

	/* ---------------------------------------------------------- saving */

	// The endpoint switch in the header saves at once, through a form of its
	// own, so nothing else on the screen is saved with it. Its label used to
	// keep the saved state until a Save button somewhere below was pressed,
	// which on the Access and Activity tabs is not on screen at all.
	// Everything else waits for Save, and the note beside each Save button
	// says when something has changed and is not saved yet.
	function initSaving() {
		var form = document.getElementById( 'gripmcp-settings-form' );
		var endpointForm = document.getElementById( 'gripmcp-endpoint-form' );
		var master = document.getElementById( 'gripmcp-master' );
		var state = document.getElementById( 'gripmcp-master-state' );
		var description = document.getElementById( 'gripmcp-report-description' );
		var notes = document.querySelectorAll( '.gripmcp-save-note' );
		var dirty = false;
		var submitting = false;

		if ( ! form ) {
			return;
		}

		// The form's controls as one string: changed is "differs from how the
		// page loaded", so switching something on and back off again is not
		// an unsaved change. form.elements includes controls that join the
		// form through form="…".
		function snapshot() {
			return Array.prototype.map.call( form.elements, function ( el ) {
				if ( ! el.name || 'hidden' === el.type ) {
					return '';
				}
				if ( 'checkbox' === el.type || 'radio' === el.type ) {
					return el.name + '=' + el.value + ':' + ( el.checked ? 1 : 0 );
				}
				return el.name + '=' + el.value;
			} ).join( '&' );
		}

		var initial = snapshot();

		// A problem described for support is not part of any form, but it is
		// lost on leaving all the same, until it has been copied or saved.
		function reportPending() {
			return !! description && '' !== description.value.trim() && description.value !== description.defaultValue;
		}

		form.addEventListener( 'submit', function () {
			submitting = true;
		} );

		if ( master && endpointForm ) {
			master.addEventListener( 'change', function () {
				if ( ( dirty || reportPending() ) && ! window.confirm( master.getAttribute( 'data-unsaved-confirm' ) || '' ) ) {
					master.checked = ! master.checked;
					return;
				}
				if ( state ) {
					state.textContent = master.getAttribute( master.checked ? 'data-turning-on' : 'data-turning-off' ) || state.textContent;
				}
				submitting = true;
				if ( endpointForm.requestSubmit ) {
					endpointForm.requestSubmit();
				} else {
					endpointForm.submit();
				}
			} );
		}

		// Controls outside the form element join it through form="…", so
		// listen on the document and ask each control which form it is in.
		function update( e ) {
			var target = e.target;
			if ( ! target || target.form !== form ) {
				return;
			}
			dirty = snapshot() !== initial;
			Array.prototype.forEach.call( notes, function ( note ) {
				if ( ! note.hasAttribute( 'data-clean-label' ) ) {
					note.setAttribute( 'data-clean-label', note.textContent );
				}
				note.textContent = dirty
					? note.getAttribute( 'data-dirty-label' ) || note.textContent
					: note.getAttribute( 'data-clean-label' );
				note.classList.toggle( 'is-dirty', dirty );
			} );
		}

		document.addEventListener( 'change', update );
		document.addEventListener( 'input', update );

		window.addEventListener( 'beforeunload', function ( e ) {
			if ( ( dirty || reportPending() ) && ! submitting ) {
				e.preventDefault();
				e.returnValue = '';
			}
		} );
	}

	/* -------------------------------------------------- report a problem */

	// The subject's share of the description: its first words, cut at a
	// word near 60 characters, so support sees what the owner saw.
	function gist( text ) {
		var line = text.replace( /\s+/g, ' ' ).trim();
		if ( line.length <= 60 ) {
			return line;
		}
		var cut = line.slice( 0, 60 );
		var space = cut.lastIndexOf( ' ' );
		return ( space > 30 ? cut.slice( 0, space ) : cut ) + '…';
	}

	// Report a problem asks what went wrong first, then writes the email
	// around it from the template the page carries: the description in the
	// template's slot, its first words in the subject. Copying or saving the
	// email counts as keeping the description, so leaving the page no
	// longer warns about it.
	function initReport() {
		var start = document.getElementById( 'gripmcp-report-start' );
		var describe = document.getElementById( 'gripmcp-report-describe' );
		var send = document.getElementById( 'gripmcp-report-send' );
		var description = document.getElementById( 'gripmcp-report-description' );
		var need = document.getElementById( 'gripmcp-report-need' );
		var template = document.getElementById( 'gripmcp-support-template' );
		var email = document.getElementById( 'gripmcp-support-report' );
		var subject = document.getElementById( 'gripmcp-support-subject' );
		var copy = document.getElementById( 'gripmcp-report-copy' );
		var download = document.getElementById( 'gripmcp-report-download' );

		if ( ! start || ! describe || ! send || ! description || ! template || ! email || ! subject ) {
			return;
		}

		var slot = template.getAttribute( 'data-slot' ) || '';
		var baseSubject = template.getAttribute( 'data-subject' ) || subject.textContent;
		var address = template.getAttribute( 'data-email' ) || '';

		function show( part ) {
			start.hidden = part !== start;
			describe.hidden = part !== describe;
			send.hidden = part !== send;
		}

		function kept() {
			description.defaultValue = description.value;
		}

		document.getElementById( 'gripmcp-report-open' ).addEventListener( 'click', function () {
			show( describe );
			description.focus();
		} );

		document.getElementById( 'gripmcp-report-cancel' ).addEventListener( 'click', function () {
			show( start );
		} );

		description.addEventListener( 'input', function () {
			if ( need && '' !== description.value.trim() ) {
				need.hidden = true;
			}
		} );

		document.getElementById( 'gripmcp-report-write' ).addEventListener( 'click', function () {
			var text = description.value.trim();
			if ( '' === text ) {
				if ( need ) {
					need.hidden = false;
				}
				description.focus();
				return;
			}

			// A function, so a "$" in the description is never read as a
			// replacement pattern.
			email.value = template.value.replace( slot, function () {
				return text;
			} );

			// A forum post has no base subject: its title is the gist alone.
			var full = baseSubject ? baseSubject + ': ' + gist( text ) : gist( text );
			subject.textContent = full;
			Array.prototype.forEach.call( document.querySelectorAll( '.gripmcp-report-mailto' ), function ( link ) {
				link.href = 'mailto:' + address + '?subject=' + encodeURIComponent( full );
			} );

			show( send );
			if ( copy ) {
				copy.focus();
			}
		} );

		document.getElementById( 'gripmcp-report-back' ).addEventListener( 'click', function () {
			show( describe );
			description.focus();
		} );

		if ( copy ) {
			// Copying can fail and fall back to a selection the person copies
			// by hand, which keeps it all the same.
			copy.addEventListener( 'click', kept );
		}

		if ( download ) {
			download.addEventListener( 'click', function () {
				var day = new Date().toISOString().slice( 0, 10 );
				var host = ( template.getAttribute( 'data-host' ) || 'site' ).replace( /[^a-z0-9.-]+/gi, '-' );
				var url = URL.createObjectURL( new Blob( [ email.value ], { type: 'text/plain;charset=utf-8' } ) );
				var link = document.createElement( 'a' );
				link.href = url;
				link.download = 'gripmcp-report-' + host + '-' + day + '.txt';
				document.body.appendChild( link );
				link.click();
				document.body.removeChild( link );
				setTimeout( function () {
					URL.revokeObjectURL( url );
				}, 1000 );
				kept();
			} );
		}
	}

	/* ------------------------------------------------- header self-test */

	// Whether the server passes apps' Authorization header on, tested the
	// way Site Health does (see Header_Check): this browser sends the site a
	// made-up Bearer header and the site says whether it arrived, and
	// remembers the answer. When the answer changes whether the header
	// warnings apply, the page reloads once so the warnings, the report and
	// the email agree, unless the person has already started on something.
	function initHeaderTest() {
		var test = document.getElementById( 'gripmcp-header-test' );
		if ( ! test || ! window.fetch ) {
			return;
		}

		var touched = false;
		document.addEventListener( 'input', function () {
			touched = true;
		} );
		document.addEventListener( 'change', function () {
			touched = true;
		} );

		var id = test.getAttribute( 'data-id' );
		window.fetch( test.getAttribute( 'data-url' ), {
			headers: { Authorization: test.getAttribute( 'data-header' ) },
			credentials: 'same-origin',
			cache: 'no-store',
			// A redirect could drop the header on its own and read as
			// stripped; only a direct answer counts.
			redirect: 'manual'
		} ).then( function ( response ) {
			return response.ok ? response.json() : null;
		} ).then( function ( body ) {
			if ( ! body || body.check !== id || ! body.recorded ) {
				return;
			}
			var start = document.getElementById( 'gripmcp-report-start' );
			var reporting = !! start && start.hidden;
			var stripped = ! body.received;
			// A new token is shown only once; a reload would lose it.
			var newToken = !! document.getElementById( 'gripmcp-token-new' );
			if ( stripped === ( '1' === test.getAttribute( 'data-stripped' ) ) || touched || reporting || newToken ) {
				return;
			}
			// At most once a minute, in case the site cannot keep the answer
			// (a broken object cache) and every load would differ again.
			try {
				var last = parseInt( window.sessionStorage.getItem( 'gripMcpHeaderReload' ) || '0', 10 );
				if ( Date.now() - last < 60000 ) {
					return;
				}
				window.sessionStorage.setItem( 'gripMcpHeaderReload', String( Date.now() ) );
			} catch ( e ) {
				return;
			}
			window.location.reload();
		} ).catch( function () {} );
	}

	/* -------------------------------------------------------- new token */

	// A token just created is shown once, above the token form. Open its tab
	// and bring it into view, so it is the first thing seen after Create.
	function initNewToken() {
		var box = document.getElementById( 'gripmcp-token-new' );
		if ( ! box ) {
			return;
		}

		var tab = document.getElementById( 'gripmcp-tab-access' );
		if ( tab && 'true' !== tab.getAttribute( 'aria-selected' ) ) {
			tab.click();
		}

		box.scrollIntoView( { block: 'center' } );
		box.focus( { preventScroll: true } );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		initCopy();
		initTabs();
		initNewToken();
		initTabLinks();
		initSaving();
		initReport();
		initHeaderTest();
		initDisclosure( 'gripmcp-advanced' );
		initDisclosure( 'gripmcp-more' );
		initGroups();
	} );
}() );
