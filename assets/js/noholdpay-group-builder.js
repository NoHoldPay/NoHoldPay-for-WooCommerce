/* global jQuery, window, document */
( function ( $ ) {
	'use strict';

	var cfg = window.noholdpayBuilder || {};
	var L = cfg.i18n || {};
	var ui = window.noholdpaySettingsUi || {};

	$( function () {
		var $hidden = $( '#noholdpay-token-groups' );
		var $container = $( '#noholdpay-groups' );
		var $addBtn = $( '#noholdpay-add-group' );
		if ( ! $hidden.length || ! $container.length ) {
			return;
		}

		var groups = [];
		try {
			groups = JSON.parse( $hidden.val() || '[]' );
		} catch ( e ) {
			groups = [];
		}
		if ( ! Array.isArray( groups ) ) {
			groups = [];
		}

		var SEARCH_FROM = 10;
		var allTokens = [];
		var coinsLoaded = false;
		var coinsError = '';
		// renderAll() builds the cards, and it runs only after the coins AJAX
		// completes. serialize() must not run before that or it would write [] and
		// wipe the stored groups when the settings form is saved during load.
		var rendered = false;

		function esc( s ) {
			return ( '' + ( s == null ? '' : s ) )
				.replace( /&/g, '&amp;' )
				.replace( /</g, '&lt;' )
				.replace( />/g, '&gt;' )
				.replace( /"/g, '&quot;' );
		}
		function uid() {
			return 'g' + Math.random().toString( 36 ).slice( 2, 10 );
		}

		// Pass silent when nothing was edited, so the form is not marked changed.
		function serialize( silent ) {
			if ( ! rendered ) {
				return;
			}
			var out = [];
			$container.find( '.noholdpay-group' ).each( function ( idx ) {
				var $g = $( this );
				out.push( {
					id: $g.attr( 'data-gid' ),
					name: $.trim( $g.find( '.noholdpay-name' ).val() || '' ),
					description: $.trim( $g.find( '.noholdpay-desc' ).val() || '' ),
					image: $.trim( $g.find( '.noholdpay-image' ).val() || '' ),
					tokens: ( $g.data( 'tokens' ) || [] ).slice(),
					default_token: $g.find( '.noholdpay-default' ).val() || '',
					enabled: $g.find( '.noholdpay-enabled' ).is( ':checked' ),
					restrict: ! $g.find( '.noholdpay-switching' ).is( ':checked' ),
					adjust: $g.find( '.noholdpay-adjust' ).val() || 'default',
					adjust_percent: $g.find( '.noholdpay-adjust-percent' ).val() || 0,
					adjust_fixed: $g.find( '.noholdpay-adjust-fixed' ).val() || 0,
					sort_order: idx,
				} );
			} );
			var json = JSON.stringify( out );
			var changed = json !== $hidden.val();
			$hidden.val( json );
			// Without a group that is on, the default method is always shown, so
			// switching it off would do nothing.
			$( '#woocommerce_noholdpay_show_all_coins' ).closest( 'tr' ).toggle( $container.find( '.noholdpay-group:not(.is-disabled)' ).length > 0 );
			$( document ).trigger( 'noholdpay:groups-changed' );
			// Coins and ordering are not form fields, so WooCommerce would leave
			// its Save button disabled after editing only those.
			if ( changed && silent !== true ) {
				$hidden.trigger( 'change' );
			}
		}

		function currentTokens( $g ) {
			return $g.data( 'tokens' ) || [];
		}

		// "USDC (Ethereum)" for the picker's CHAIN:SYMBOL.
		function tokenLabel( value ) {
			for ( var i = 0; i < allTokens.length; i++ ) {
				if ( allTokens[ i ].value === value ) {
					return L.coinOn
						.replace( '%1$s', function () { return allTokens[ i ].symbol; } )
						.replace( '%2$s', function () { return allTokens[ i ].chain_name; } );
				}
			}
			return value;
		}

		// {coins} as the checkout will write it. Keep in step with
		// NoHoldPay_Coins::fill().
		function fillCoins( text, tokens ) {
			var symbols = [];
			tokens.forEach( function ( value ) {
				var symbol = value.slice( value.lastIndexOf( ':' ) + 1 );
				if ( symbol && symbols.indexOf( symbol ) === -1 ) {
					symbols.push( symbol );
				}
			} );
			var first = ( cfg.coinsFirst || [] ).filter( function ( symbol ) {
				return symbols.indexOf( symbol ) !== -1;
			} );
			symbols = first.concat( symbols.filter( function ( symbol ) {
				return first.indexOf( symbol ) === -1;
			} ) );

			var named = cfg.coinsNamed || 5;
			var list = symbols[ 0 ] || L.crypto;
			if ( symbols.length > named ) {
				var rest = symbols.length - named;
				var tens = rest - ( rest % 10 );
				list = ( rest === 1 ? L.coinsMoreOne : L.coinsMore )
					.replace( '%1$s', symbols.slice( 0, named ).join( ', ' ) )
					.replace( '%2$s', rest > 10 && rest !== tens ? tens + '+' : rest );
			} else if ( symbols.length > 1 ) {
				list = L.coinsOr
					.replace( '%1$s', symbols.slice( 0, -1 ).join( ', ' ) )
					.replace( '%2$s', symbols[ symbols.length - 1 ] );
			}
			return text.split( '{coins}' ).join( list );
		}

		// Everything on the card that follows from its fields: the summary in the
		// header, the checkout preview, and which options apply.
		function refreshSummary( $g ) {
			var name = $.trim( $g.find( '.noholdpay-name' ).val() || '' );
			var n = currentTokens( $g ).length;
			var mode = $g.find( '.noholdpay-adjust' ).val();
			var own = mode === 'discount' || mode === 'fee';
			var switching = $g.find( '.noholdpay-switching' ).is( ':checked' );
			var enabled = $g.find( '.noholdpay-enabled' ).is( ':checked' );
			var tag = '';
			var type = mode;
			if ( own ) {
				tag = ui.summary( mode, $g.find( '.noholdpay-adjust-percent' ).val(), $g.find( '.noholdpay-adjust-fixed' ).val() );
			} else if ( mode === 'default' ) {
				tag = ui.defaultSummary();
				type = $( '#woocommerce_noholdpay_adjust_type' ).val();
			}

			$g.find( '.noholdpay-group-title' ).text( name || L.untitled );
			$g.find( '.noholdpay-sum-coins' )
				.text( n === 0 ? L.coinNone : n === 1 ? L.coinOne : L.coinMany.replace( '%d', n ) )
				.toggleClass( 'is-warn', n === 0 );
			$g.find( '.noholdpay-sum-adjust' )
				.text( tag )
				.prop( 'hidden', ! tag )
				.toggleClass( 'is-ok', type === 'discount' )
				.toggleClass( 'is-warn', type === 'fee' );

			var text = fillCoins( $.trim( $g.find( '.noholdpay-desc' ).val() || '' ), currentTokens( $g ) );
			$g.find( '.noholdpay-preview-cap' ).text( enabled ? L.preview : L.previewOff );
			$g.find( '.noholdpay-preview-desc' ).text( text ).prop( 'hidden', ! text );

			$g.toggleClass( 'is-disabled', ! enabled );
			$g.toggleClass( 'has-own-adjust', own );
			$g.find( '.noholdpay-adjust-amounts' ).prop( 'hidden', ! own );
			$g.find( '.noholdpay-adjust-switch' ).prop( 'hidden', ! ( own && switching ) );
			// Only a group that allows switching opens on a chosen coin. Otherwise
			// NoHoldPay picks, so the choice would do nothing. Nor with one coin.
			$g.find( '.noholdpay-def-wrap' ).prop( 'hidden', ! switching || n < 2 );
			$g.find( '.noholdpay-coins-count' ).text( n + ' ' + L.selected );
			$g.find( '.noholdpay-clear' ).prop( 'hidden', n === 0 );
		}

		function setOpen( $g, open ) {
			$g.toggleClass( 'is-open', open );
			$g.find( '.noholdpay-group-body' ).prop( 'hidden', ! open );
			$g.find( '.noholdpay-toggle' ).attr( 'aria-expanded', open ? 'true' : 'false' ).text( open ? L.close : L.edit );
		}

		// A coin chip: icon (or a monogram fallback) + symbol + network.
		// Prefer t.icon; also accept icon_url if an older payload uses that key.
		function chipHtml( t, on ) {
			var filter = ( t.symbol + ' ' + t.name + ' ' + t.chain + ' ' + t.chain_name ).toLowerCase();
			var mono = esc( ( t.symbol || '?' ).charAt( 0 ).toUpperCase() );
			var iconUrl = t.icon || t.icon_url || '';
			var img = iconUrl
				? '<img class="noholdpay-chip-img" alt="" decoding="async" src="' + esc( iconUrl ) + '">'
				: '';
			return (
				'<button type="button" class="noholdpay-chip' + ( on ? ' is-on' : '' ) + '"' +
				( t.stable ? ' data-stable="1"' : '' ) +
				' data-value="' + esc( t.value ) + '" data-filter="' + esc( filter ) + '"' +
				' aria-pressed="' + ( on ? 'true' : 'false' ) + '" title="' + esc( t.name + ' (' + t.chain_name + ')' ) + '">' +
				'<span class="noholdpay-chip-ic"><span class="noholdpay-chip-mono">' + mono + '</span>' + img + '</span>' +
				'<span class="noholdpay-chip-sym">' + esc( t.symbol ) + '</span>' +
				'</button>'
			);
		}

		function coinPickerHtml( selected ) {
			if ( ! coinsLoaded ) {
				var saved =
					selected && selected.length
						? '<div class="noholdpay-coin-saved">' + esc( L.savedCoins ) + ': ' + esc( selected.join( ', ' ) ) + '</div>'
						: '';
				return '<div class="noholdpay-coin-msg">' + esc( coinsError || L.loading ) + '</div>' + saved;
			}

			var byChain = {},
				order = [],
				known = {},
				hasStable = false;
			allTokens.forEach( function ( t ) {
				if ( ! byChain[ t.chain ] ) {
					byChain[ t.chain ] = { name: t.chain_name, coins: [] };
					order.push( t.chain );
				}
				byChain[ t.chain ].coins.push( t );
				known[ t.value ] = true;
				hasStable = hasStable || t.stable;
			} );

			// A handful of coins needs no search.
			var html =
				'<div class="noholdpay-coin-tools">' +
				( allTokens.length > SEARCH_FROM ? '<input type="search" class="noholdpay-coin-search" placeholder="' + esc( L.search ) + '" aria-label="' + esc( L.search ) + '" />' : '' ) +
				( hasStable ? '<button type="button" class="button noholdpay-pick-stable">' + esc( L.pickStable ) + '</button>' : '' ) +
				'<button type="button" class="button-link noholdpay-clear">' + esc( L.clear ) + '</button>' +
				'</div>' +
				'<div class="noholdpay-coin-scroll">';

			// Saved coins this API key does not offer, for example after going from
			// test to live. Shown so they are a choice to drop, not lost unseen.
			var missing = selected.filter( function ( value ) {
				return ! known[ value ];
			} );
			if ( missing.length ) {
				html += '<div class="noholdpay-chain is-missing"><div class="noholdpay-chain-name">' + esc( L.missing ) + '</div><div class="noholdpay-chain-coins">';
				missing.forEach( function ( value ) {
					html += chipHtml( { value: value, symbol: value, name: value, chain: '', chain_name: L.missing }, true );
				} );
				html += '</div></div>';
			}
			order.forEach( function ( chain ) {
				var c = byChain[ chain ];
				html += '<div class="noholdpay-chain"><div class="noholdpay-chain-name">' + esc( c.name ) + '</div><div class="noholdpay-chain-coins">';
				c.coins.forEach( function ( t ) {
					html += chipHtml( t, selected.indexOf( t.value ) !== -1 );
				} );
				html += '</div></div>';
			} );
			html += '<div class="noholdpay-coin-nomatch" style="display:none;">' + esc( L.noMatch ) + '</div>';
			html += '</div>';
			return html;
		}

		// Swap the monogram for the real icon once it loads; drop broken images so
		// the monogram stays. Do not treat complete+naturalWidth===0 as broken up
		// front - that wrongly removes SVGs that have not decoded yet.
		function bindIcons( $scope ) {
			$scope.find( '.noholdpay-chip-img' ).each( function () {
				var img = this;
				var $img = $( img );
				var reveal = function () {
					$img.closest( '.noholdpay-chip-ic' ).addClass( 'has-icon' );
				};
				var fail = function () {
					$img.remove();
				};
				$img.on( 'load', reveal ).on( 'error', fail );
				if ( img.complete ) {
					if ( img.naturalWidth > 0 ) {
						reveal();
					} else if ( ! img.currentSrc && ! img.src ) {
						fail();
					}
					// else: still decoding, or a broken cached image that will fire error.
					// If already broken with no pending error, decode() rejects.
					else if ( typeof img.decode === 'function' ) {
						img.decode().then( reveal ).catch( fail );
					}
				}
			} );
		}

		function refreshDefault( $g ) {
			var $sel = $g.find( '.noholdpay-default' );
			var cur = $sel.val() || $g.data( 'default' ) || '';
			var tokens = currentTokens( $g );
			var html = '<option value="">' + esc( L.defaultNone ) + '</option>';
			tokens.forEach( function ( v ) {
				html += '<option value="' + esc( v ) + '"' + ( v === cur ? ' selected' : '' ) + '>' + esc( tokenLabel( v ) ) + '</option>';
			} );
			$sel.html( html );
		}

		// Show the group's own logo, or the NoHoldPay one the checkout falls back
		// to. A URL that does not load is said so rather than left to be noticed
		// at checkout.
		function refreshLogo( $g ) {
			var url = $.trim( $g.find( '.noholdpay-image' ).val() || '' );
			$g.find( '.noholdpay-image-reset' ).prop( 'hidden', ! url );
			$g.find( '.noholdpay-image-bad' ).prop( 'hidden', true );
			$g.find( '.noholdpay-logo-img' ).attr( 'src', url || cfg.markUrl );
		}

		function addGroupCard( group, open ) {
			if ( $container.find( '.noholdpay-empty' ).length ) {
				$container.empty();
			}
			var $g = $( '<div class="noholdpay-group"></div>' );
			$g.attr( 'data-gid', group.id || uid() );
			$g.data( 'tokens', ( group.tokens || [] ).slice() );
			$g.data( 'default', group.default_token || '' );

			var adjust = [ 'none', 'discount', 'fee' ].indexOf( group.adjust ) === -1 ? 'default' : group.adjust;
			var symbol = ( ui.price && ui.price.symbol ) || '';
			function option( value, label ) {
				return '<option value="' + value + '"' + ( adjust === value ? ' selected' : '' ) + '>' + esc( label ) + '</option>';
			}
			var logo = '<img class="noholdpay-logo-img" alt="">';

			$g.html(
				'<div class="noholdpay-group-head">' +
					'<span class="noholdpay-group-logo">' + logo + '</span>' +
					'<strong class="noholdpay-group-title"></strong>' +
					'<span class="noholdpay-badge noholdpay-sum-coins"></span>' +
					'<span class="noholdpay-badge noholdpay-sum-adjust" hidden></span>' +
					'<span class="noholdpay-group-actions">' +
						'<label class="noholdpay-switch"><input type="checkbox" class="noholdpay-enabled"' + ( group.enabled === false ? '' : ' checked' ) + '><span>' + esc( L.enabled ) + '</span></label>' +
						'<button type="button" class="button noholdpay-up" title="' + esc( L.moveUp ) + '" aria-label="' + esc( L.moveUp ) + '"><span class="dashicons dashicons-arrow-up-alt2"></span></button>' +
						'<button type="button" class="button noholdpay-down" title="' + esc( L.moveDown ) + '" aria-label="' + esc( L.moveDown ) + '"><span class="dashicons dashicons-arrow-down-alt2"></span></button>' +
						'<button type="button" class="button noholdpay-toggle" aria-expanded="false"></button>' +
					'</span>' +
				'</div>' +
				'<div class="noholdpay-group-body">' +
					'<div class="noholdpay-preview">' +
						'<span class="noholdpay-preview-cap"></span>' +
						'<div class="noholdpay-preview-card">' +
							'<span class="noholdpay-preview-radio" aria-hidden="true"></span>' +
							'<div><div class="noholdpay-preview-line">' + logo + '<span class="noholdpay-group-title"></span><span class="noholdpay-badge noholdpay-sum-adjust" hidden></span></div>' +
							'<div class="noholdpay-preview-desc"></div></div>' +
						'</div>' +
					'</div>' +

					'<div class="noholdpay-section noholdpay-cols">' +
						'<label class="noholdpay-lbl">' + esc( L.name ) + '<input type="text" class="noholdpay-name" maxlength="50" placeholder="' + esc( L.nameHint ) + '" value="' + esc( group.name || '' ) + '"></label>' +
						'<label class="noholdpay-lbl">' + esc( L.desc ) + '<input type="text" class="noholdpay-desc" maxlength="200" value="' + esc( group.description || '' ) + '"><span class="noholdpay-hint">' + esc( L.descHint ) + '</span></label>' +
						'<div class="noholdpay-logo-row"><span class="noholdpay-lbl">' + esc( L.image ) + '</span>' +
							'<div class="noholdpay-inline"><span class="noholdpay-group-logo">' + logo + '</span>' +
							'<button type="button" class="button noholdpay-image-choose">' + esc( L.imageChoose ) + '</button>' +
							'<button type="button" class="button-link noholdpay-image-url">' + esc( L.imageUrl ) + '</button>' +
							'<button type="button" class="button-link noholdpay-image-reset" hidden>' + esc( L.imageReset ) + '</button></div>' +
							'<input type="text" class="noholdpay-image" placeholder="https://..." aria-label="' + esc( L.imageUrl ) + '" value="' + esc( group.image || '' ) + '" hidden>' +
							'<p class="noholdpay-image-bad" hidden>' + esc( L.imageBad ) + '</p>' +
						'</div>' +
					'</div>' +

					'<div class="noholdpay-section">' +
						'<div class="noholdpay-coins-head"><span class="noholdpay-lbl">' + esc( L.coinsHeading ) + '</span><span class="noholdpay-badge noholdpay-coins-count"></span></div>' +
						'<div class="noholdpay-coins"></div>' +
						'<label class="noholdpay-check"><input type="checkbox" class="noholdpay-switching"' + ( group.restrict === false ? ' checked' : '' ) + '> ' + esc( L.switching ) + '</label>' +
						'<label class="noholdpay-def-wrap">' + esc( L.def ) + ' <select class="noholdpay-default"></select><span class="noholdpay-hint">' + esc( L.defHint ) + '</span></label>' +
					'</div>' +

					'<div class="noholdpay-section">' +
						'<span class="noholdpay-lbl">' + esc( L.adjust ) + '</span>' +
						'<div class="noholdpay-inline">' +
							'<select class="noholdpay-adjust" aria-label="' + esc( L.adjust ) + '">' +
								option( 'default', L.adjustDefault ) + option( 'none', L.adjustNone ) + option( 'discount', L.adjustOff ) + option( 'fee', L.adjustFee ) +
							'</select>' +
							'<span class="noholdpay-inline noholdpay-adjust-amounts">' +
								'<input type="number" min="0" max="100" step="0.01" class="noholdpay-adjust-percent" aria-label="' + esc( L.percent ) + '" value="' + esc( group.adjust_percent || 0 ) + '"> % + ' +
								'<input type="number" min="0" step="any" class="noholdpay-adjust-fixed" aria-label="' + esc( L.fixed ) + '" value="' + esc( group.adjust_fixed || 0 ) + '"> ' + esc( symbol ) +
							'</span>' +
						'</div>' +
						'<p class="noholdpay-adjust-switch">' + esc( L.adjustSwitch ) + ' <button type="button" class="button-link noholdpay-lock">' + esc( L.adjustLock ) + '</button></p>' +
					'</div>' +

					'<button type="button" class="button-link noholdpay-remove">' + esc( L.remove ) + '</button>' +
				'</div>'
			);
			$container.append( $g );
			var $coins = $g.find( '.noholdpay-coins' );
			$coins.html( coinPickerHtml( $g.data( 'tokens' ) ) );
			bindIcons( $coins );
			// error does not bubble, so it is bound here and not delegated.
			$g.find( '.noholdpay-logo-img' ).on( 'error', function () {
				if ( $( this ).attr( 'src' ) !== cfg.markUrl ) {
					$g.find( '.noholdpay-image-bad' ).prop( 'hidden', false );
					$( this ).attr( 'src', cfg.markUrl );
				}
			} );
			refreshLogo( $g );
			refreshDefault( $g );
			refreshSummary( $g );
			setOpen( $g, !! open );
			return $g;
		}

		function renderAll( openIds ) {
			rendered = true;
			$container.empty();
			if ( ! groups.length ) {
				$container.html( '<p class="noholdpay-empty">' + esc( L.noGroups ) + '</p>' );
				return;
			}
			groups.forEach( function ( group ) {
				addGroupCard( group, ( openIds || [] ).indexOf( group.id ) !== -1 );
			} );
		}

		$container.on( 'input change', '.noholdpay-name, .noholdpay-desc, .noholdpay-enabled, .noholdpay-switching, .noholdpay-adjust, .noholdpay-adjust-percent, .noholdpay-adjust-fixed', function () {
			refreshSummary( $( this ).closest( '.noholdpay-group' ) );
			serialize();
		} );
		// The one-click way out of the warning about switching coins.
		$container.on( 'click', '.noholdpay-lock', function () {
			$( this ).closest( '.noholdpay-group' ).find( '.noholdpay-switching' ).prop( 'checked', false ).trigger( 'change' );
		} );
		// Groups that follow the default show it in their summary.
		$( document ).on( 'noholdpay:default-adjust', function () {
			$container.find( '.noholdpay-group' ).each( function () {
				refreshSummary( $( this ) );
			} );
		} );
		$container.on( 'click', '.noholdpay-toggle', function () {
			var $g = $( this ).closest( '.noholdpay-group' );
			setOpen( $g, ! $g.hasClass( 'is-open' ) );
		} );
		$container.on( 'click', '.noholdpay-image-choose', function () {
			var $input = $( this ).closest( '.noholdpay-group' ).find( '.noholdpay-image' );
			if ( ! window.wp || ! window.wp.media ) {
				$input.prop( 'hidden', false ).trigger( 'focus' );
				return;
			}
			var frame = window.wp.media( {
				title: L.imageTitle,
				button: { text: L.imageUse },
				library: { type: 'image' },
				multiple: false,
			} );
			frame.on( 'select', function () {
				var file = frame.state().get( 'selection' ).first().toJSON();
				$input.val( file.url ).trigger( 'change' );
			} );
			frame.open();
		} );
		$container.on( 'click', '.noholdpay-image-url', function () {
			$( this ).closest( '.noholdpay-group' ).find( '.noholdpay-image' ).prop( 'hidden', false ).trigger( 'focus' );
		} );
		$container.on( 'click', '.noholdpay-image-reset', function () {
			$( this ).closest( '.noholdpay-group' ).find( '.noholdpay-image' ).val( '' ).prop( 'hidden', true ).trigger( 'change' );
		} );
		$container.on( 'change', '.noholdpay-image', function () {
			refreshLogo( $( this ).closest( '.noholdpay-group' ) );
			serialize();
		} );

		// Picking coins.
		function setChips( $g, $chips, on ) {
			$chips.toggleClass( 'is-on', on ).attr( 'aria-pressed', on ? 'true' : 'false' );
			$g.data( 'tokens', $g.find( '.noholdpay-chip.is-on' ).map( function () {
				return $( this ).attr( 'data-value' );
			} ).get() );
			refreshDefault( $g );
			refreshSummary( $g );
			serialize();
		}
		$container.on( 'click', '.noholdpay-chip', function () {
			setChips( $( this ).closest( '.noholdpay-group' ), $( this ), ! $( this ).hasClass( 'is-on' ) );
		} );
		$container.on( 'click', '.noholdpay-pick-stable', function () {
			var $g = $( this ).closest( '.noholdpay-group' );
			setChips( $g, $g.find( '.noholdpay-chip[data-stable]' ), true );
		} );
		$container.on( 'click', '.noholdpay-clear', function () {
			var $g = $( this ).closest( '.noholdpay-group' );
			setChips( $g, $g.find( '.noholdpay-chip' ), false );
		} );
		$container.on( 'change', '.noholdpay-default', function () {
			$( this ).closest( '.noholdpay-group' ).data( 'default', $( this ).val() || '' );
			serialize();
		} );

		// Filter chips as the merchant types.
		$container.on( 'input', '.noholdpay-coin-search', function () {
			var q = ( $( this ).val() || '' ).toLowerCase().replace( /\s+/g, ' ' ).trim();
			var $scroll = $( this ).closest( '.noholdpay-coins' ).find( '.noholdpay-coin-scroll' );
			var anyVisible = false;
			$scroll.find( '.noholdpay-chain' ).each( function () {
				var $chain = $( this );
				var shown = 0;
				$chain.find( '.noholdpay-chip' ).each( function () {
					var match = ! q || ( $( this ).attr( 'data-filter' ) || '' ).indexOf( q ) !== -1;
					$( this ).toggle( match );
					if ( match ) {
						shown++;
					}
				} );
				$chain.toggle( shown > 0 );
				if ( shown > 0 ) {
					anyVisible = true;
				}
			} );
			$scroll.find( '.noholdpay-coin-nomatch' ).toggle( ! anyVisible );
		} );

		$container.on( 'click', '.noholdpay-remove', function () {
			var $g = $( this ).closest( '.noholdpay-group' );
			var name = $.trim( $g.find( '.noholdpay-name' ).val() || '' );
			if ( ( name || ( $g.data( 'tokens' ) || [] ).length ) && ! window.confirm( L.removeConfirm.replace( '%s', function () { return name || L.untitled; } ) ) ) {
				return;
			}
			$g.remove();
			if ( ! $container.find( '.noholdpay-group' ).length ) {
				$container.html( '<p class="noholdpay-empty">' + esc( L.noGroups ) + '</p>' );
			}
			serialize();
		} );
		$container.on( 'click', '.noholdpay-up', function () {
			var $g = $( this ).closest( '.noholdpay-group' ),
				$p = $g.prev( '.noholdpay-group' );
			if ( $p.length ) {
				$g.insertBefore( $p );
				serialize();
			}
		} );
		$container.on( 'click', '.noholdpay-down', function () {
			var $g = $( this ).closest( '.noholdpay-group' ),
				$n = $g.next( '.noholdpay-group' );
			if ( $n.length ) {
				$g.insertAfter( $n );
				serialize();
			}
		} );
		$addBtn.on( 'click', function () {
			var $g = addGroupCard( { id: uid(), name: '', description: L.descDefault, image: '', tokens: [], default_token: '', enabled: true, restrict: true, adjust: 'default' }, true );
			serialize();
			$g.find( '.noholdpay-name' ).trigger( 'focus' );
		} );

		// Warn (instead of silently dropping) when a named group has no coins.
		$( '#mainform' ).on( 'submit', function ( e ) {
			serialize();
			var empty = [];
			$container.find( '.noholdpay-group' ).each( function () {
				var nm = $.trim( $( this ).find( '.noholdpay-name' ).val() || '' );
				if ( nm && ! ( $( this ).data( 'tokens' ) || [] ).length ) {
					empty.push( nm );
				}
			} );
			if ( empty.length && ! window.confirm( ( L.noCoins || '%s' ).replace( '%s', empty.join( ', ' ) ) ) ) {
				e.preventDefault();
			}
		} );

		// Load the coin catalogue, then render the group cards. Runs again from
		// Test connection, so a new key's coins appear without saving first.
		function loadCoins( done ) {
			var typedKey = $.trim( $( '#woocommerce_noholdpay_api_key' ).val() || '' );
			var problem = '';
			$addBtn.prop( 'disabled', true );
			$.ajax( {
				url: cfg.ajaxUrl,
				type: 'post',
				dataType: 'json',
				data: {
					action: 'noholdpay_coins',
					nonce: cfg.nonce,
					api_key: typedKey,
					api_url: $( '#woocommerce_noholdpay_api_url' ).val(),
				},
				success: function ( res ) {
					if ( res && res.status ) {
						$( '.noholdpay-summary' ).text( res.status.summary );
						// Built and escaped by the server.
						$( '.noholdpay-issues' ).html( res.status.issues );
					}
					if ( res && res.tokens && res.tokens.length ) {
						allTokens = res.tokens;
						coinsLoaded = true;
					} else if ( res && res.noCoins ) {
						// The key worked; the account just has no wallet on it.
						problem = res.noCoins;
					} else {
						problem = res && res.error ? res.error : L.coinsError;
					}
				},
				error: function () {
					problem = L.coinsError;
				},
				complete: function () {
					$addBtn.prop( 'disabled', false );
					if ( problem ) {
						allTokens = [];
						coinsLoaded = false;
						coinsError = problem;
					}
					// Keep whatever is being edited, including which are open.
					var open = [];
					if ( rendered ) {
						serialize( true );
						groups = JSON.parse( $hidden.val() || '[]' );
						$container.find( '.noholdpay-group.is-open' ).each( function () {
							open.push( $( this ).attr( 'data-gid' ) );
						} );
					}
					renderAll( open );
					serialize( true );
					if ( done ) {
						done( problem, allTokens.length, typedKey !== '' );
					}
				},
			} );
		}

		$( '#noholdpay-test' ).on( 'click', function () {
			var $button = $( this ).prop( 'disabled', true );
			var $result = $( '#noholdpay-test-result' ).removeClass( 'is-ok is-bad' ).text( L.testing );
			loadCoins( function ( problem, count, unsaved ) {
				$button.prop( 'disabled', false );
				$result
					.addClass( problem ? 'is-bad' : 'is-ok' )
					.text( problem || ( unsaved ? L.testOkUnsaved : L.testOk ).replace( '%d', count ) );
			} );
		} );

		$container.html( '<p class="noholdpay-loading">' + esc( L.loading ) + '</p>' );
		loadCoins();
	} );
} )( jQuery );
