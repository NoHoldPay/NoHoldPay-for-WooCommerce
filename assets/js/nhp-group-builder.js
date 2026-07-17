/* global jQuery, window, document */
( function ( $ ) {
	'use strict';

	var cfg = window.nhpBuilder || {};
	var L = cfg.i18n || {};

	$( function () {
		var $hidden = $( '#nhp-token-groups' );
		var $container = $( '#nhp-groups' );
		var $addBtn = $( '#nhp-add-group' );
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
			$container.find( '.nhp-group' ).each( function ( idx ) {
				var $g = $( this );
				out.push( {
					id: $g.attr( 'data-gid' ),
					name: $.trim( $g.find( '.nhp-name' ).val() || '' ),
					description: $.trim( $g.find( '.nhp-desc' ).val() || '' ),
					image: $.trim( $g.find( '.nhp-image' ).val() || '' ),
					tokens: ( $g.data( 'tokens' ) || [] ).slice(),
					default_token: $g.find( '.nhp-default' ).val() || '',
					enabled: $g.find( '.nhp-enabled' ).is( ':checked' ),
					restrict: $g.find( '.nhp-restrict' ).is( ':checked' ),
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
				? '<img class="nhp-chip-img" alt="" decoding="async" src="' + esc( iconUrl ) + '">'
				: '';
			return (
				'<button type="button" class="nhp-chip' + ( on ? ' is-on' : '' ) + '"' +
				' data-value="' + esc( t.value ) + '" data-filter="' + esc( filter ) + '"' +
				' title="' + esc( t.name + ' (' + t.chain_name + ')' ) + '">' +
				'<span class="nhp-chip-ic"><span class="nhp-chip-mono">' + mono + '</span>' + img + '</span>' +
				'<span class="nhp-chip-sym">' + esc( t.symbol ) + '</span>' +
				'<span class="nhp-chip-net">' + esc( t.chain_name ) + ( t.stable ? ' &middot; stable' : '' ) + '</span>' +
				'</button>'
			);
		}

		function coinPickerHtml( selected ) {
			if ( ! coinsLoaded ) {
				var saved =
					selected && selected.length
						? '<div class="nhp-coin-saved">' + esc( L.savedCoins ) + ': ' + esc( selected.join( ', ' ) ) + '</div>'
						: '';
				return '<div class="nhp-coin-msg">' + esc( coinsError || L.loading ) + '</div>' + saved;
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
				'<div class="nhp-coin-searchwrap">' +
				'<input type="text" class="nhp-coin-search" placeholder="' + esc( L.search ) + '" />' +
				'</div>' +
				'<div class="nhp-coin-scroll">';
			order.forEach( function ( chain ) {
				var c = byChain[ chain ];
				html += '<div class="nhp-chain"><div class="nhp-chain-name">' + esc( c.name ) + '</div><div class="nhp-chain-coins">';
				c.coins.forEach( function ( t ) {
					html += chipHtml( t, selected.indexOf( t.value ) !== -1 );
				} );
				html += '</div></div>';
			} );
			html += '<div class="nhp-coin-nomatch" style="display:none;">' + esc( L.noMatch ) + '</div>';
			html += '</div>';
			return html;
		}

		// Swap the monogram for the real icon once it loads; drop broken images so
		// the monogram stays. Do not treat complete+naturalWidth===0 as broken up
		// front - that wrongly removes SVGs that have not decoded yet.
		function bindIcons( $scope ) {
			$scope.find( '.nhp-chip-img' ).each( function () {
				var img = this;
				var $img = $( img );
				var reveal = function () {
					$img.closest( '.nhp-chip-ic' ).addClass( 'has-icon' );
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
			$g.find( '.nhp-coins-count' ).text( n + ' ' + ( L.selected || 'selected' ) );
			$g.toggleClass( 'has-coins', n > 0 );
		}

		function refreshDefault( $g ) {
			var $sel = $g.find( '.nhp-default' );
			var cur = $sel.val();
			var tokens = $g.data( 'tokens' ) || [];
			var html = '<option value="">' + esc( L.defaultNone ) + '</option>';
			tokens.forEach( function ( v ) {
				html += '<option value="' + esc( v ) + '"' + ( v === cur ? ' selected' : '' ) + '>' + esc( v ) + '</option>';
			} );
			$sel.html( html );
		}

		// Reflect whether the group logo URL resolves to a real image: show it and
		// hide the monogram on success, fall back to the monogram on failure.
		// (load/error do not bubble, so this is bound per element, not delegated.)
		function bindLogo( $g ) {
			var $img = $g.find( '.nhp-image-preview' );
			var $logo = $g.find( '.nhp-group-logo' );
			var hasUrl = function () {
				return $.trim( $g.find( '.nhp-image' ).val() || '' ) !== '';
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
			if ( $container.find( '.nhp-empty' ).length ) {
				$container.empty();
			}
			var $g = $( '<div class="nhp-group"></div>' );
			$g.attr( 'data-gid', group.id || uid() );
			$g.data( 'tokens', ( group.tokens || [] ).slice() );

			var enabledChecked = group.enabled === false ? '' : ' checked';
			var restrictChecked = group.restrict === false ? '' : ' checked';
			var imgShown = group.image ? '' : ' style="display:none;"';
			var logoClass = group.image ? ' has-img' : '';

			$g.html(
				'<div class="nhp-group-head">' +
					'<span class="nhp-group-logo' + logoClass + '"><img class="nhp-image-preview" alt=""' + imgShown + ' src="' + esc( group.image || '' ) + '"><span class="nhp-group-logo-ph">' + esc( ( group.name || 'G' ).charAt( 0 ).toUpperCase() ) + '</span></span>' +
					'<input type="text" class="nhp-name" placeholder="' + esc( L.name ) + '" value="' + esc( group.name || '' ) + '">' +
					'<label class="nhp-switch"><input type="checkbox" class="nhp-enabled"' + enabledChecked + '><span>' + esc( L.enabled ) + '</span></label>' +
					'<button type="button" class="button-link nhp-remove" title="' + esc( L.remove ) + '"><span class="dashicons dashicons-trash"></span></button>' +
				'</div>' +
				'<div class="nhp-group-body">' +
					'<div class="nhp-row">' +
						'<label class="nhp-lbl">' + esc( L.desc ) + '<input type="text" class="nhp-desc" value="' + esc( group.description || '' ) + '"></label>' +
					'</div>' +
					'<div class="nhp-row nhp-logo-row">' +
						'<label class="nhp-lbl">' + esc( L.image ) + '<input type="text" class="nhp-image" placeholder="https://..." value="' + esc( group.image || '' ) + '"></label>' +
						'<span class="nhp-hint">' + esc( L.imageHint ) + '</span>' +
					'</div>' +
					'<div class="nhp-coins-head"><strong>' + esc( L.coinsHeading ) + '</strong><span class="nhp-coins-count"></span></div>' +
					'<div class="nhp-coins"></div>' +
					'<div class="nhp-group-foot">' +
						'<label class="nhp-lbl nhp-lbl-inline">' + esc( L.def ) + '<select class="nhp-default"></select></label>' +
						'<label class="nhp-switch"><input type="checkbox" class="nhp-restrict"' + restrictChecked + '><span>' + esc( L.restrict ) + '</span></label>' +
						'<span class="nhp-order"><button type="button" class="button nhp-up" title="Move up"><span class="dashicons dashicons-arrow-up-alt2"></span></button><button type="button" class="button nhp-down" title="Move down"><span class="dashicons dashicons-arrow-down-alt2"></span></button></span>' +
					'</div>' +
				'</div>'
			);
			$container.append( $g );
			var $coins = $g.find( '.nhp-coins' );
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
				$container.html( '<p class="nhp-empty">' + esc( L.noGroups ) + '</p>' );
				return;
			}
			groups.forEach( addGroupCard );
		}

		$container.on( 'change keyup', '.nhp-name, .nhp-desc', function () {
			var $g = $( this ).closest( '.nhp-group' );
			var nm = $.trim( $g.find( '.nhp-name' ).val() || '' );
			$g.find( '.nhp-group-logo-ph' ).text( ( nm || 'G' ).charAt( 0 ).toUpperCase() );
			serialize();
		} );
		$container.on( 'change', '.nhp-enabled, .nhp-restrict', function () {
			$( this ).closest( '.nhp-group' ).toggleClass( 'is-disabled', ! $( this ).closest( '.nhp-group' ).find( '.nhp-enabled' ).is( ':checked' ) );
			serialize();
		} );
		$container.on( 'keyup change', '.nhp-image', function () {
			var url = $.trim( $( this ).val() || '' );
			var $logo = $( this ).closest( '.nhp-group' ).find( '.nhp-group-logo' );
			var $img = $logo.find( '.nhp-image-preview' );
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
		$container.on( 'click', '.nhp-chip', function () {
			var $chip = $( this );
			$chip.toggleClass( 'is-on' );
			var $g = $chip.closest( '.nhp-group' );
			var tokens = [];
			$g.find( '.nhp-chip.is-on' ).each( function () {
				tokens.push( $( this ).attr( 'data-value' ) );
			} );
			$g.data( 'tokens', tokens );
			refreshDefault( $g );
			updateCount( $g );
			serialize();
		} );
		$container.on( 'change', '.nhp-default', serialize );

		// Filter chips as the merchant types.
		$container.on( 'keyup', '.nhp-coin-search', function () {
			var q = ( $( this ).val() || '' ).toLowerCase().replace( /\s+/g, ' ' ).trim();
			var $scroll = $( this ).closest( '.nhp-coins' ).find( '.nhp-coin-scroll' );
			var anyVisible = false;
			$scroll.find( '.nhp-chain' ).each( function () {
				var $chain = $( this );
				var shown = 0;
				$chain.find( '.nhp-chip' ).each( function () {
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
			$scroll.find( '.nhp-coin-nomatch' ).toggle( ! anyVisible );
		} );

		$container.on( 'click', '.nhp-remove', function () {
			$( this ).closest( '.nhp-group' ).remove();
			if ( ! $container.find( '.nhp-group' ).length ) {
				$container.html( '<p class="nhp-empty">' + esc( L.noGroups ) + '</p>' );
			}
			serialize();
		} );
		$container.on( 'click', '.nhp-up', function () {
			var $g = $( this ).closest( '.nhp-group' ),
				$p = $g.prev( '.nhp-group' );
			if ( $p.length ) {
				$g.insertBefore( $p );
				serialize();
			}
		} );
		$container.on( 'click', '.nhp-down', function () {
			var $g = $( this ).closest( '.nhp-group' ),
				$n = $g.next( '.nhp-group' );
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
			$container.find( '.nhp-group' ).each( function () {
				var nm = $.trim( $( this ).find( '.nhp-name' ).val() || '' );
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
		$container.html( '<p class="nhp-loading">' + esc( L.loading ) + '</p>' );
		$.ajax( {
			url: cfg.ajaxUrl,
			type: 'post',
			dataType: 'json',
			data: {
				action: 'nhp_coins',
				nonce: cfg.nonce,
				api_key: $( '#woocommerce_' + 'noholdpay_api_key' ).val(),
				api_url: $( '#woocommerce_' + 'noholdpay_api_url' ).val(),
			},
			success: function ( res ) {
				if ( res && res.tokens && res.tokens.length ) {
					allTokens = res.tokens;
					coinsLoaded = true;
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
