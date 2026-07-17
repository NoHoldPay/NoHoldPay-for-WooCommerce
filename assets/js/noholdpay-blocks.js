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

	( data.methods || [] ).forEach( function ( m ) {
		var Label = function () {
			var children = [ decode( m.title || '' ) ];
			if ( m.icon ) {
				children.unshift(
					el.createElement( 'img', {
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
			return el.createElement(
				'span',
				{ style: { display: 'flex', alignItems: 'center' } },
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
} )();
