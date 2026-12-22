/* global jQuery, window, document, navigator */
/*
 * NoHoldPay settings screen: tabs, saved secrets, the copy button, and a live
 * example of the discount or fee.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.noholdpaySettings || {};
	var L = cfg.i18n || {};
	var price = cfg.price || { symbol: '', format: '%1$s%2$s', decimals: 2, separator: '.' };
	var PREFIX = '#woocommerce_noholdpay_';
	var TAB_KEY = 'noholdpaySettingsTab';

	function number( value ) {
		var n = parseFloat( value );
		return isFinite( n ) && n > 0 ? n : 0;
	}
	function money( n ) {
		return price.format
			.replace( '%1$s', function () { return price.symbol; } )
			.replace( '%2$s', function () { return n.toFixed( price.decimals ).replace( '.', price.separator ); } );
	}
	// "5%", "€1.00" or "5% + €1.00".
	function amounts( percent, fixed ) {
		var parts = [];
		if ( percent ) {
			parts.push( String( Math.round( percent * 100 ) / 100 ).replace( '.', price.separator ) + '%' );
		}
		if ( fixed ) {
			parts.push( money( fixed ) );
		}
		return parts.join( ' + ' );
	}
	function summary( type, percent, fixed ) {
		var text = amounts( number( percent ), number( fixed ) );
		if ( ! text || ( type !== 'discount' && type !== 'fee' ) ) {
			return '';
		}
		return ( type === 'fee' ? L.fee : L.off ).replace( '%s', function () { return text; } );
	}

	// The store-wide default as it stands in the form, saved or not.
	function defaultSummary() {
		return summary( $( PREFIX + 'adjust_type' ).val(), $( PREFIX + 'adjust_percent' ).val(), $( PREFIX + 'adjust_fixed' ).val() );
	}

	// Shared with the coin-group builder.
	window.noholdpaySettingsUi = { summary: summary, defaultSummary: defaultSummary, price: price };

	$( function () {
		var $root = $( '.noholdpay-settings' );
		if ( ! $root.length ) {
			return;
		}

		// Tabs. The panels only hide once this runs, so nothing is unreachable
		// without it.
		var $tabs = $root.find( '.noholdpay-tabs' );
		var $buttons = $tabs.find( '[data-tab]' );
		var $panels = $root.find( '[data-panel]' );

		function remember( id ) {
			try {
				window.sessionStorage.setItem( TAB_KEY, id );
			} catch ( e ) {}
		}
		function remembered() {
			try {
				return window.sessionStorage.getItem( TAB_KEY );
			} catch ( e ) {
				return null;
			}
		}
		function show( id ) {
			if ( ! $buttons.filter( '[data-tab="' + id + '"]' ).length ) {
				id = $buttons.first().attr( 'data-tab' );
			}
			$buttons.each( function () {
				var on = $( this ).attr( 'data-tab' ) === id;
				$( this ).attr( { 'aria-selected': on ? 'true' : 'false', tabindex: on ? '0' : '-1' } );
			} );
			$panels.each( function () {
				$( this ).prop( 'hidden', $( this ).attr( 'data-panel' ) !== id );
			} );
			remember( id );
		}
		$tabs.prop( 'hidden', false );
		$root.addClass( 'has-tabs' );
		$tabs.on( 'click', '[data-tab]', function () {
			show( $( this ).attr( 'data-tab' ) );
		} );
		$tabs.on( 'keydown', '[data-tab]', function ( e ) {
			var step = { ArrowRight: 1, ArrowLeft: -1 }[ e.key ];
			if ( ! step ) {
				return;
			}
			e.preventDefault();
			var next = $buttons.get( ( $buttons.index( this ) + step + $buttons.length ) % $buttons.length );
			show( $( next ).attr( 'data-tab' ) );
			next.focus();
		} );
		show( remembered() || 'setup' );

		// Take the merchant straight to the field an issue is about.
		$root.on( 'click', '[data-fix]', function () {
			var target = document.getElementById( $( this ).attr( 'data-fix' ) );
			if ( ! target ) {
				return;
			}
			show( $( target ).closest( '[data-panel]' ).attr( 'data-panel' ) );
			$( target ).closest( '.noholdpay-secret' ).addClass( 'is-editing' );
			target.scrollIntoView( { block: 'center' } );
			target.focus();
		} );

		// The browser refuses to submit an invalid field it cannot focus, and
		// says nothing about it. Open the tab, or the folded part, it is on first.
		$root.get( 0 ).addEventListener(
			'invalid',
			function ( e ) {
				var id = $( e.target ).closest( '[data-panel]' ).attr( 'data-panel' );
				if ( id && $panels.filter( '[data-panel="' + id + '"]' ).prop( 'hidden' ) ) {
					show( id );
				}
				$( e.target ).closest( 'details' ).prop( 'open', true );
			},
			true
		);

		// Saved key and secret: replace or remove.
		$root.on( 'click', '.noholdpay-secret-replace', function () {
			var $box = $( this ).closest( '.noholdpay-secret' );
			$box.addClass( 'is-editing' ).find( '.noholdpay-secret-input' ).trigger( 'focus' );
		} );
		$root.on( 'click', '.noholdpay-secret-remove', function () {
			var $box = $( this ).closest( '.noholdpay-secret' );
			$box.addClass( 'is-editing' ).find( '.noholdpay-secret-removed' ).prop( 'hidden', false );
			$box.find( '.noholdpay-secret-clear' ).val( '1' ).trigger( 'change' );
		} );

		// Copy the webhook URL.
		$( '#noholdpay-copy-url' ).on( 'click', function () {
			var $button = $( this );
			var node = document.getElementById( 'noholdpay-webhook-url' );
			function done() {
				$button.text( L.copied );
				window.setTimeout( function () {
					$button.text( L.copy );
				}, 2000 );
			}
			function select() {
				// No clipboard access, which includes any admin not on HTTPS.
				var range = document.createRange();
				range.selectNodeContents( node );
				var selection = window.getSelection();
				selection.removeAllRanges();
				selection.addRange( range );
				try {
					if ( document.execCommand( 'copy' ) ) {
						done();
					}
				} catch ( e ) {}
			}
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( node.textContent ).then( done, select );
			} else {
				select();
			}
		} );

		// Discount or fee.
		var $type = $( PREFIX + 'adjust_type' );
		var $detail = $( [ 'adjust_percent', 'adjust_fixed', 'adjust_base', 'adjust_label' ].map( function ( key ) {
			return PREFIX + key;
		} ).join( ',' ) ).closest( 'tr' );
		var $note = $( '<p class="description noholdpay-fee-note"></p>' ).text( L.feeNote );
		var $example = $( '<p class="noholdpay-example" role="status"></p>' );
		$type.after( $example ).after( $note );

		function refreshAdjust() {
			var type = $type.val();
			var percent = number( $( PREFIX + 'adjust_percent' ).val() );
			var fixed = number( $( PREFIX + 'adjust_fixed' ).val() );
			var on = type === 'discount' || type === 'fee';
			var onTotal = $( PREFIX + 'adjust_base' ).val() === 'total';
			var base = 100;
			var change = Number( ( ( base * percent ) / 100 + fixed ).toFixed( price.decimals ) );

			$note.toggle( type === 'fee' );
			$example.toggle( on );
			if ( ! change ) {
				$example.text( L.exampleNone );
			} else if ( type === 'discount' && change >= base ) {
				$example.text( L.exampleSkip.replace( '%s', function () { return money( base ); } ) );
			} else {
				// On the total the change is final. On the subtotal the tax on it
				// follows, so name the amount instead of promising a final price.
				var text = onTotal ? L.total : type === 'fee' ? L.subtotalFee : L.subtotalOff;
				var second = ! onTotal ? change : type === 'fee' ? base + change : base - change;
				$example.text(
					text
						.replace( '%1$s', function () { return money( base ); } )
						.replace( '%2$s', function () { return money( second ); } ) + ( onTotal ? '' : L.subtotalTax )
				);
			}
			// A group can still have its own while the default is none, and
			// they share this setting.
			$detail.toggle( on );
			$( PREFIX + 'adjust_base' ).closest( 'tr' ).toggle( on || $( '.noholdpay-group.has-own-adjust' ).length > 0 );
			$( document ).trigger( 'noholdpay:default-adjust' );
		}
		$root.on( 'input change', PREFIX + 'adjust_type,' + PREFIX + 'adjust_percent,' + PREFIX + 'adjust_fixed,' + PREFIX + 'adjust_base', refreshAdjust );
		$( document ).on( 'noholdpay:groups-changed', function () {
			$( PREFIX + 'adjust_base' ).closest( 'tr' ).toggle( $type.val() !== 'none' || $( '.noholdpay-group.has-own-adjust' ).length > 0 );
		} );
		refreshAdjust();
	} );
} )( jQuery );
