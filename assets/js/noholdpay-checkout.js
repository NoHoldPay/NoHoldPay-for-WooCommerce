/* global jQuery, window, document */
/*
 * Classic checkout: refresh the totals when the buyer switches to or from a
 * NoHoldPay method that has a discount or fee. WooCommerce does not do this by
 * itself on a payment method change.
 */
( function ( $ ) {
	'use strict';

	var methods = ( window.noholdpayCheckout && window.noholdpayCheckout.methods ) || [];

	$( function () {
		var $form = $( 'form.checkout' );
		if ( ! $form.length || ! methods.length ) {
			return;
		}

		// The method the totals on screen were calculated for. Unknown until the
		// first refresh, which WooCommerce always runs when the page loads.
		var synced = null;

		function affectsTotal( method ) {
			return methods.indexOf( method ) !== -1;
		}

		function check() {
			var chosen = $form.find( 'input[name="payment_method"]:checked' ).val() || '';
			if ( synced === null || chosen === synced ) {
				return;
			}
			if ( affectsTotal( chosen ) || affectsTotal( synced ) ) {
				$( document.body ).trigger( 'update_checkout' );
			}
		}

		$( document.body ).on( 'payment_method_selected', check );
		$( document.body ).on( 'updated_checkout', function ( e, data ) {
			var reported = data && data.fragments && data.fragments[ 'noholdpay-synced-method' ];
			if ( typeof reported === 'string' ) {
				synced = reported;
			}
			// Also catches a method that dropped out of the list, which leaves a
			// different one selected than the totals were calculated for.
			check();
		} );
	} );
} )( jQuery );
