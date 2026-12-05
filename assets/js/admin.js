/**
 * PriceRules for WooCommerce, WooCommerce → Settings → PriceRules: the "Test connection" button
 * and the export check. Answers are shown as text, never as HTML.
 *
 * window.pricerulesWcAdmin (printed before this file) holds the element IDs and the export kinds.
 */
( function () {
	'use strict';

	var config = window.pricerulesWcAdmin || {};

	/**
	 * Test connection: one POST to admin-ajax with the typed key, if any. The field itself is
	 * left as it is.
	 *
	 * @param {Object} c Button and result element IDs, and the POST field for the typed key.
	 */
	function testConnection( c ) {
		var b = c ? document.getElementById( c.button ) : null,
			o = c ? document.getElementById( c.result ) : null;
		if ( ! b || ! o || ! window.fetch ) {
			return;
		}
		b.addEventListener( 'click', function () {
			var f = new FormData();
			f.append( 'action', b.dataset.action );
			f.append( '_ajax_nonce', b.dataset.nonce );
			var k = document.getElementById( b.dataset.keyField ),
				v = k ? k.value.replace( /\s+/g, '' ) : '';
			if ( v ) {
				f.append( c.keyField, v );
			}
			b.disabled = true;
			o.style.color = '';
			o.textContent = b.dataset.testing;
			fetch( b.dataset.url, { method: 'POST', credentials: 'same-origin', body: f } )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( j ) {
					var d = j && j.data ? j.data : {};
					o.textContent = d.message || b.dataset.failed;
					o.style.color = j && j.success && 'ok' === d.status ? '#008a20' : '#b32d2e';
				} )
				.catch( function () {
					o.textContent = b.dataset.failed;
					o.style.color = '#b32d2e';
				} )
				.finally( function () {
					b.disabled = false;
				} );
		} );
	}

	/**
	 * Export check: counts each kind page by page (admin-ajax), then shows the download buttons;
	 * a kind's skipped-rows button only when rows were skipped.
	 *
	 * @param {Object} c Button, result and downloads element IDs, and the kinds to count.
	 */
	function exportCheck( c ) {
		var b = c ? document.getElementById( c.button ) : null,
			o = c ? document.getElementById( c.result ) : null,
			d = c ? document.getElementById( c.downloads ) : null,
			kinds = c && Array.isArray( c.kinds ) ? c.kinds : [];
		if ( ! b || ! o || ! d || ! window.fetch ) {
			return;
		}
		function show( lines, el ) {
			el.textContent = '';
			lines.forEach( function ( t ) {
				var p = document.createElement( 'p' );
				p.textContent = t;
				el.appendChild( p );
			} );
		}
		function fail( m ) {
			show( [ m || b.dataset.failed ], o );
			o.style.color = '#b32d2e';
			b.disabled = false;
		}
		b.addEventListener( 'click', function () {
			b.disabled = true;
			d.hidden = true;
			o.style.color = '';
			o.textContent = '';
			var done = [],
				i = 0;
			function step( page ) {
				var f = new FormData();
				f.append( 'action', b.dataset.action );
				f.append( '_ajax_nonce', b.dataset.nonce );
				f.append( 'kind', kinds[ i ] );
				f.append( 'page', page );
				fetch( b.dataset.url, { method: 'POST', credentials: 'same-origin', body: f } )
					.then( function ( r ) {
						return r.json();
					} )
					.then( function ( j ) {
						if ( ! j || ! j.success ) {
							fail( j && j.data && j.data.message );
							return;
						}
						var r = j.data;
						if ( ! r.done ) {
							show( done.concat( r.lines ), o );
							step( r.next );
							return;
						}
						done = done.concat( r.lines );
						var s = d.querySelector( '[data-file="' + r.kind + '-skipped"]' );
						if ( s ) {
							// display too: WordPress's .button CSS overrides the hidden attribute.
							s.hidden = r.skipped < 1;
							s.style.display = r.skipped < 1 ? 'none' : '';
						}
						if ( ++i < kinds.length ) {
							show( done, o );
							step( 1 );
							return;
						}
						show( done, o );
						d.hidden = false;
						b.disabled = false;
					} )
					.catch( function () {
						fail();
					} );
			}
			step( 1 );
		} );
	}

	testConnection( config.testConnection );
	exportCheck( config.exportCheck );
}() );
