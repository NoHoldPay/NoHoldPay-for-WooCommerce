/* global window */
( function () {
	'use strict';

	var data = window.noholdpayBlocksData || { methods: [] };
	var wc = window.wc || {};
	var registry = wc.wcBlocksRegistry;
	var el = window.wp && window.wp.element;

	if ( ! registry || ! registry.registerPaymentMethod || ! el ) {
		return;
	}

	var decode =
		( window.wp && window.wp.htmlEntities && window.wp.htmlEntities.decodeEntities ) ||
		function ( s ) {
			return s;
		};

	var wpData = window.wp && window.wp.data;
	var CART_STORE = 'wc/store/cart';

	// What the server last reported for this cart: the method its totals were
	// calculated for, and the discount or fee tag of each method.
	function cartInfo( select ) {
		var store = select( CART_STORE );
		var cart = store && store.getCartData ? store.getCartData() : null;
		return ( cart && cart.extensions && cart.extensions.noholdpay ) || null;
	}

	function tagFor( info, method ) {
		var tags = ( info && info.tags ) || [];
		for ( var i = 0; i < tags.length; i++ ) {
			if ( tags[ i ].method === method ) {
				return tags[ i ];
			}
		}
		return null;
	}

	// Kept as its own component so only the tag re-renders when the cart does.
	function AdjustTag( props ) {
		var tag = wpData.useSelect(
			function ( select ) {
				return tagFor( cartInfo( select ), props.method );
			},
			[ props.method ]
		);
		if ( ! tag ) {
			return null;
		}
		return el.createElement(
			'span',
			{
				className: 'noholdpay-adjust-tag noholdpay-adjust-' + tag.type,
				style: {
					marginLeft: '8px',
					padding: '2px 8px',
					borderRadius: '4px',
					fontSize: '12px',
					fontWeight: 600,
					lineHeight: 1.5,
					whiteSpace: 'nowrap',
					background: tag.type === 'fee' ? '#fcf0d9' : '#e3f3e6',
					color: tag.type === 'fee' ? '#6b4300' : '#14532d',
				},
			},
			decode( tag.text )
		);
	}

	( data.methods || [] ).forEach( function ( m ) {
		var Label = function () {
			var children = [ el.createElement( 'span', { key: 'title' }, decode( m.title || '' ) ) ];
			if ( m.icon ) {
				children.unshift(
					el.createElement( 'img', {
						key: 'icon',
						src: m.icon,
						alt: '',
						style: {
							maxHeight: '24px',
							marginRight: '8px',
							verticalAlign: 'middle',
						},
					} )
				);
			}
			if ( wpData && wpData.useSelect ) {
				children.push( el.createElement( AdjustTag, { key: 'tag', method: m.name } ) );
			}
			return el.createElement(
				'span',
				{ style: { display: 'flex', alignItems: 'center', flexWrap: 'wrap' } },
				children
			);
		};

		var Content = function () {
			return el.createElement( 'div', null, decode( m.description || '' ) );
		};

		registry.registerPaymentMethod( {
			name: m.name,
			label: el.createElement( Label, null ),
			content: el.createElement( Content, null ),
			edit: el.createElement( Content, null ),
			canMakePayment: function () {
				return true;
			},
			ariaLabel: decode( m.title || '' ),
			supports: {
				features: [ 'products' ],
			},
		} );
	} );

	/*
	 * Keep the totals in step with the chosen method. Recent WooCommerce sends the
	 * method to the server by itself; older versions do not. So wait, and ask for
	 * an update only if the totals still belong to another method.
	 */
	var adjusted = data.adjusted || [];
	if ( ! wpData || ! wpData.subscribe || ! adjusted.length ) {
		return;
	}

	var WAIT_MS = 2500;
	var timer = null;
	var attempted = null;

	function methodToSync() {
		var payment = wpData.select( 'wc/store/payment' );
		var info = cartInfo( wpData.select );
		if ( ! info || ! payment || ! payment.getActivePaymentMethod ) {
			return '';
		}
		var active = payment.getActivePaymentMethod();
		if ( ! active || active === info.method ) {
			attempted = null;
			return '';
		}
		if ( adjusted.indexOf( active ) === -1 && adjusted.indexOf( info.method ) === -1 ) {
			return '';
		}
		// One request per change, so a method the server refuses cannot loop.
		return active === attempted ? '' : active;
	}

	wpData.subscribe( function () {
		if ( timer || ! methodToSync() ) {
			return;
		}
		timer = window.setTimeout( function () {
			timer = null;
			var checkout = wpData.select( 'wc/store/checkout' );
			var method = methodToSync();
			// The cart block has no payment method list, and an order already
			// being placed is checked by the server.
			if (
				! method ||
				! window.document.querySelector( '.wp-block-woocommerce-checkout' ) ||
				( checkout && checkout.isIdle && ! checkout.isIdle() )
			) {
				return;
			}
			attempted = method;
			var cart = wpData.dispatch( CART_STORE );
			if ( cart && cart.applyExtensionCartUpdate ) {
				Promise.resolve(
					cart.applyExtensionCartUpdate( {
						namespace: 'noholdpay',
						data: { payment_method: method },
					} )
				).catch( function () {} );
			}
		}, WAIT_MS );
	} );
} )();
