/**
 * Entry Digest for Gravity Forms - admin notice behavior.
 *
 * Wires up the dismiss buttons on the "scheduled sends may not be running" and
 * "a digest had a problem" notices, so dismissing them is remembered server-side
 * (per user).
 *
 * Data is provided by admin/enqueue.php via wp_localize_script():
 *   - window.EDFGF_NOTICE : { url, nonce, failureNonce }
 * Timestamps are read from the notices' data-earliest and data-last attributes.
 */
( function () {
	'use strict';

	var cfg = window.EDFGF_NOTICE || {};

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target;
		if ( ! btn || ! btn.classList || ! btn.classList.contains( 'notice-dismiss' ) ) {
			return;
		}
		var overdue = btn.closest( '#edfgf-overdue-notice' );
		var failure = btn.closest( '#edfgf-failure-notice' );
		if ( ! overdue && ! failure ) {
			return;
		}
		var fd = new FormData();
		if ( overdue ) {
			fd.append( 'action', 'edfgf_dismiss_overdue_notice' );
			fd.append( 'nonce', cfg.nonce || '' );
			fd.append( 'earliest', overdue.getAttribute( 'data-earliest' ) || '' );
		} else {
			fd.append( 'action', 'edfgf_dismiss_failure_notice' );
			fd.append( 'nonce', cfg.failureNonce || '' );
			fd.append( 'last', failure.getAttribute( 'data-last' ) || '' );
		}
		fetch( cfg.url, { method: 'POST', body: fd, credentials: 'same-origin' } );
	} );
}() );
