/* global jQuery, window, document */
( function ( $ ) {
	'use strict';

	var cfg = window.noholdpayBuilder || {};
	var L = cfg.i18n || {};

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

		function serialize() {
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
					restrict: $g.find( '.noholdpay-restrict' ).is( ':checked' ),
					sort_order: idx,
				} );
			} );
			$hidden.val( JSON.stringify( out ) );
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
				' data-value="' + esc( t.value ) + '" data-filter="' + esc( filter ) + '"' +
				' title="' + esc( t.name + ' (' + t.chain_name + ')' ) + '">' +
				'<span class="noholdpay-chip-ic"><span class="noholdpay-chip-mono">' + mono + '</span>' + img + '</span>' +
				'<span class="noholdpay-chip-sym">' + esc( t.symbol ) + '</span>' +
				'<span class="noholdpay-chip-net">' + esc( t.chain_name ) + ( t.stable ? ' &middot; ' + esc( L.stable ) : '' ) + '</span>' +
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
				order = [];
			allTokens.forEach( function ( t ) {
				if ( ! byChain[ t.chain ] ) {
					byChain[ t.chain ] = { name: t.chain_name, coins: [] };
					order.push( t.chain );
				}
				byChain[ t.chain ].coins.push( t );
			} );

			var html =
				'<div class="noholdpay-coin-searchwrap">' +
				'<input type="text" class="noholdpay-coin-search" placeholder="' + esc( L.search ) + '" />' +
				'</div>' +
				'<div class="noholdpay-coin-scroll">';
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

		function updateCount( $g ) {
			var n = ( $g.data( 'tokens' ) || [] ).length;
			$g.find( '.noholdpay-coins-count' ).text( n + ' ' + ( L.selected || 'selected' ) );
			$g.toggleClass( 'has-coins', n > 0 );
		}

		function refreshDefault( $g ) {
			var $sel = $g.find( '.noholdpay-default' );
			var cur = $sel.val();
			var tokens = $g.data( 'tokens' ) || [];
			var html = '<option value="">' + esc( L.defaultNone ) + '</option>';
			tokens.forEach( function ( v ) {
				html += '<option value="' + esc( v ) + '"' + ( v === cur ? ' selected' : '' ) + '>' + esc( v ) + '</option>';
			} );
			$sel.html( html );
			refreshDefaultHint( $g );
		}

		// The default coin only takes effect on an unrestricted group: a
		// restricted group sends its whole coin set as the hard filter, and
		// NoHoldPay picks which of them the checkout opens on. Say so rather
		// than leaving a control that silently does nothing.
		function refreshDefaultHint( $g ) {
			var restricted = $g.find( '.noholdpay-restrict' ).is( ':checked' );
			var picked = $.trim( $g.find( '.noholdpay-default' ).val() || '' ) !== '';
			$g.find( '.noholdpay-def-hint' ).toggle( restricted && picked );
		}

		// Reflect whether the group logo URL resolves to a real image: show it and
		// hide the monogram on success, fall back to the monogram on failure.
		// (load/error do not bubble, so this is bound per element, not delegated.)
		function bindLogo( $g ) {
			var $img = $g.find( '.noholdpay-image-preview' );
			var $logo = $g.find( '.noholdpay-group-logo' );
			var hasUrl = function () {
				return $.trim( $g.find( '.noholdpay-image' ).val() || '' ) !== '';
			};
			$img.on( 'load', function () {
				if ( hasUrl() && this.naturalWidth > 0 ) {
					$logo.addClass( 'has-img' );
					$( this ).show();
				}
			} ).on( 'error', function () {
				$( this ).hide();
				$logo.removeClass( 'has-img' );
			} );
			var el = $img.get( 0 );
			if ( el && el.getAttribute( 'src' ) && el.complete ) {
				if ( el.naturalWidth > 0 && hasUrl() ) {
					$logo.addClass( 'has-img' );
				} else {
					$img.hide();
					$logo.removeClass( 'has-img' );
				}
			}
		}

		function addGroupCard( group ) {
			if ( $container.find( '.noholdpay-empty' ).length ) {
				$container.empty();
			}
			var $g = $( '<div class="noholdpay-group"></div>' );
			$g.attr( 'data-gid', group.id || uid() );
			$g.data( 'tokens', ( group.tokens || [] ).slice() );

			var enabledChecked = group.enabled === false ? '' : ' checked';
			var restrictChecked = group.restrict === false ? '' : ' checked';
			var imgShown = group.image ? '' : ' style="display:none;"';
			var logoClass = group.image ? ' has-img' : '';

			$g.html(
				'<div class="noholdpay-group-head">' +
					'<span class="noholdpay-group-logo' + logoClass + '"><img class="noholdpay-image-preview" alt=""' + imgShown + ' src="' + esc( group.image || '' ) + '"><span class="noholdpay-group-logo-ph">' + esc( ( group.name || 'G' ).charAt( 0 ).toUpperCase() ) + '</span></span>' +
					'<input type="text" class="noholdpay-name" placeholder="' + esc( L.name ) + '" value="' + esc( group.name || '' ) + '">' +
					'<label class="noholdpay-switch"><input type="checkbox" class="noholdpay-enabled"' + enabledChecked + '><span>' + esc( L.enabled ) + '</span></label>' +
					'<button type="button" class="button-link noholdpay-remove" title="' + esc( L.remove ) + '"><span class="dashicons dashicons-trash"></span></button>' +
				'</div>' +
				'<div class="noholdpay-group-body">' +
					'<div class="noholdpay-row">' +
						'<label class="noholdpay-lbl">' + esc( L.desc ) + '<input type="text" class="noholdpay-desc" value="' + esc( group.description || '' ) + '"></label>' +
					'</div>' +
					'<div class="noholdpay-row noholdpay-logo-row">' +
						'<label class="noholdpay-lbl">' + esc( L.image ) + '<input type="text" class="noholdpay-image" placeholder="https://..." value="' + esc( group.image || '' ) + '"></label>' +
						'<span class="noholdpay-hint">' + esc( L.imageHint ) + '</span>' +
					'</div>' +
					'<div class="noholdpay-coins-head"><strong>' + esc( L.coinsHeading ) + '</strong><span class="noholdpay-coins-count"></span></div>' +
					'<div class="noholdpay-coins"></div>' +
					'<div class="noholdpay-group-foot">' +
						'<label class="noholdpay-lbl noholdpay-lbl-inline">' + esc( L.def ) + '<select class="noholdpay-default"></select></label>' +
						'<span class="noholdpay-hint noholdpay-def-hint" style="display:none;">' + esc( L.defRestricted ) + '</span>' +
						'<label class="noholdpay-switch"><input type="checkbox" class="noholdpay-restrict"' + restrictChecked + '><span>' + esc( L.restrict ) + '</span></label>' +
						'<span class="noholdpay-order"><button type="button" class="button noholdpay-up" title="' + esc( L.moveUp ) + '"><span class="dashicons dashicons-arrow-up-alt2"></span></button><button type="button" class="button noholdpay-down" title="' + esc( L.moveDown ) + '"><span class="dashicons dashicons-arrow-down-alt2"></span></button></span>' +
					'</div>' +
				'</div>'
			);
			$container.append( $g );
			var $coins = $g.find( '.noholdpay-coins' );
			$coins.html( coinPickerHtml( $g.data( 'tokens' ) ) );
			bindIcons( $coins );
			bindLogo( $g );
			refreshDefault( $g );
			updateCount( $g );
		}

		function renderAll() {
			rendered = true;
			$container.empty();
			if ( ! groups.length ) {
				$container.html( '<p class="noholdpay-empty">' + esc( L.noGroups ) + '</p>' );
				return;
			}
			groups.forEach( addGroupCard );
		}

		$container.on( 'change keyup', '.noholdpay-name, .noholdpay-desc', function () {
			var $g = $( this ).closest( '.noholdpay-group' );
			var nm = $.trim( $g.find( '.noholdpay-name' ).val() || '' );
			$g.find( '.noholdpay-group-logo-ph' ).text( ( nm || 'G' ).charAt( 0 ).toUpperCase() );
			serialize();
		} );
		$container.on( 'change', '.noholdpay-enabled, .noholdpay-restrict', function () {
			var $g = $( this ).closest( '.noholdpay-group' );
			$g.toggleClass( 'is-disabled', ! $g.find( '.noholdpay-enabled' ).is( ':checked' ) );
			refreshDefaultHint( $g );
			serialize();
		} );
		$container.on( 'keyup change', '.noholdpay-image', function () {
			var url = $.trim( $( this ).val() || '' );
			var $logo = $( this ).closest( '.noholdpay-group' ).find( '.noholdpay-group-logo' );
			var $img = $logo.find( '.noholdpay-image-preview' );
			// Update the src and let the per-card load/error handler decide whether
			// to show the image or fall back to the monogram.
			if ( url ) {
				$img.attr( 'src', url );
			} else {
				$img.hide().removeAttr( 'src' );
				$logo.removeClass( 'has-img' );
			}
			serialize();
		} );

		// Toggle a coin chip.
		$container.on( 'click', '.noholdpay-chip', function () {
			var $chip = $( this );
			$chip.toggleClass( 'is-on' );
			var $g = $chip.closest( '.noholdpay-group' );
			var tokens = [];
			$g.find( '.noholdpay-chip.is-on' ).each( function () {
				tokens.push( $( this ).attr( 'data-value' ) );
			} );
			$g.data( 'tokens', tokens );
			refreshDefault( $g );
			updateCount( $g );
			serialize();
		} );
		$container.on( 'change', '.noholdpay-default', function () {
			refreshDefaultHint( $( this ).closest( '.noholdpay-group' ) );
			serialize();
		} );

		// Filter chips as the merchant types.
		$container.on( 'keyup', '.noholdpay-coin-search', function () {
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
			$( this ).closest( '.noholdpay-group' ).remove();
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
			addGroupCard( { id: uid(), name: '', description: '', image: '', tokens: [], default_token: '', enabled: true, restrict: true } );
			serialize();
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

		// Load the coin catalogue, then render the group cards.
		$addBtn.prop( 'disabled', true );
		$container.html( '<p class="noholdpay-loading">' + esc( L.loading ) + '</p>' );
		$.ajax( {
			url: cfg.ajaxUrl,
			type: 'post',
			dataType: 'json',
			data: {
				action: 'noholdpay_coins',
				nonce: cfg.nonce,
				api_key: $( '#woocommerce_' + 'noholdpay_api_key' ).val(),
				api_url: $( '#woocommerce_' + 'noholdpay_api_url' ).val(),
			},
			success: function ( res ) {
				if ( res && res.tokens && res.tokens.length ) {
					allTokens = res.tokens;
					coinsLoaded = true;
				} else if ( res && res.noCoins ) {
					// The key worked; the account just has no wallet on it.
					coinsError = res.noCoins;
				} else {
					coinsError = res && res.error ? res.error : L.coinsError;
				}
			},
			error: function () {
				coinsError = L.coinsError;
			},
			complete: function () {
				$addBtn.prop( 'disabled', false );
				renderAll();
				serialize();
			},
		} );
	} );
} )( jQuery );
