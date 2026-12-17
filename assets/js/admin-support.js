/**
 * Copy diagnostics (SPEC F8): reveals the Copy button and copies the block. Without JavaScript the
 * read-only textarea still holds it. Vanilla JS with wp.a11y and wp.i18n; no build step (AGENTS.md).
 */
( function () {
	'use strict';

	const button = document.getElementById( 'perfexport-copy-diagnostics' );
	const text = document.getElementById( 'perfexport-diagnostics' );
	if ( ! button || ! text ) {
		return;
	}
	const { __ } = wp.i18n;
	const status = document.getElementById( 'perfexport-copy-status' );

	function say( message ) {
		status.textContent = message;
		wp.a11y.speak( message );
	}

	function selectInstead() {
		text.focus();
		text.select();
		say(
			__(
				'Press Ctrl+C (Cmd+C on a Mac) to copy.',
				'performant-order-export-for-woocommerce'
			)
		);
	}

	button.hidden = false;
	button.addEventListener( 'click', () => {
		if ( ! navigator.clipboard ) {
			selectInstead();
			return;
		}
		navigator.clipboard.writeText( text.value ).then( () => {
			say(
				__(
					'Diagnostics copied.',
					'performant-order-export-for-woocommerce'
				)
			);
		}, selectInstead );
	} );
} )();
