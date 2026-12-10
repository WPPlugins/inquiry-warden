/**
 * Inquiry Warden: Troubleshooting guide (Feature 53). Plain JavaScript; textContent only.
 */
( function () {
	'use strict';

	var cfg = window.INQW_GUIDE || { i18n: {} };
	var t = cfg.i18n;
	var root = document.querySelector( '[data-inqw="app"]' );
	if ( ! root || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	var bar = root.querySelector( '[data-inqw="categories"]' );
	var box = root.querySelector( '[data-inqw="guide"]' );
	var notice = root.querySelector( '[data-inqw="notice"]' );
	var api = '/inquiry-warden/v1/guides';

	function el( tag, cls, text ) {
		var n = document.createElement( tag );
		if ( cls ) {
			n.className = cls;
		}
		if ( undefined !== text ) {
			n.textContent = text;
		}
		return n;
	}

	function show( cat ) {
		box.textContent = '';
		box.appendChild( window.INQW_UI.loader( 'lg' ) );
		window.wp.apiFetch( { path: api + '/' + cat } ).then( function ( g ) {
			box.textContent = '';
			box.setAttribute( 'data-category', g.category );
			var head = el( 'div', 'inqw-guide__head' );
			var lead = el( 'div', 'inqw-guide__lead' );
			lead.appendChild( el( 'h2', 'inqw-guide__title', g.label ) );
			lead.appendChild( el( 'p', 'inqw-guide__intro', g.description ) );
			head.appendChild( lead );
			var side = el( 'div', 'inqw-guide__side' );
			var line = el( 'p', 'inqw-guide__progress' );
			line.setAttribute( 'data-inqw', 'progress' );
			var meter = el( 'span', 'inqw-guide__meter' );
			meter.setAttribute( 'aria-hidden', 'true' );
			var fill = el( 'span', 'inqw-guide__meter-fill' );
			meter.appendChild( fill );
			var done = g.progress.done.slice();
			function paint() {
				line.textContent = t.progress.replace( '%1$d', done.length ).replace( '%2$d', g.progress.total );
				fill.style.width = ( g.progress.total ? Math.round( done.length / g.progress.total * 100 ) : 0 ) + '%';
				box.classList.toggle( 'inqw-guide--complete', g.progress.total > 0 && done.length >= g.progress.total );
			}
			side.appendChild( line );
			side.appendChild( meter );
			var reset = el( 'button', 'inqw-button', t.reset );
			reset.type = 'button';
			reset.setAttribute( 'data-inqw', 'reset' );
			side.appendChild( reset );
			head.appendChild( side );
			box.appendChild( head );
			paint();
			box.appendChild( el( 'h3', 'inqw-guide__subtitle', t.causes ) );
			var boxes = [];
			var busy = false;
			var dirty = false;
			function save() {
				// One request at a time, always carrying the latest ticks, so answers can never arrive out of order.
				if ( busy ) {
					dirty = true;
					return;
				}
				busy = true;
				dirty = false;
				window.wp.apiFetch( { path: api + '/' + cat + '/progress', method: 'POST', data: { done: done } } ).then( function () {
					notice.textContent = '';
				} ).catch( function () {
					notice.textContent = t.saveError;
				} ).finally( function () {
					busy = false;
					if ( dirty ) {
						save();
					}
				} );
			}
			g.causes.forEach( function ( c, i ) {
				var sec = el( 'section', 'inqw-guide__cause' );
				var ct = el( 'h4', 'inqw-guide__cause-title' );
				ct.appendChild( el( 'span', 'inqw-guide__cause-num', String( i + 1 ) ) );
				ct.appendChild( el( 'span', 'inqw-guide__cause-text', c.title ) );
				sec.appendChild( ct );
				var ul = el( 'ul', 'inqw-guide__steps' );
				c.steps.forEach( function ( s ) {
					var li = el( 'li', 'inqw-guide__step' );
					var lab = el( 'label', 'inqw-check' );
					var cb = document.createElement( 'input' );
					cb.type = 'checkbox';
					cb.value = s.key;
					cb.checked = done.indexOf( s.key ) !== -1;
					cb.addEventListener( 'change', function () {
						done = boxes.filter( function ( b ) {
							return b.checked;
						} ).map( function ( b ) {
							return b.value;
						} );
						paint();
						save();
					} );
					boxes.push( cb );
					cb.className = 'inqw-check__input';
					lab.appendChild( cb );
					lab.appendChild( el( 'span', 'inqw-check__text', s.text ) );
					li.appendChild( lab );
					ul.appendChild( li );
				} );
				sec.appendChild( ul );
				box.appendChild( sec );
			} );
			reset.addEventListener( 'click', function () {
				window.wp.apiFetch( { path: api + '/' + cat + '/progress', method: 'DELETE' } ).then( function () {
					show( cat );
				} ).catch( function () {
					notice.textContent = t.saveError;
				} );
			} );
		} ).catch( function () {
			box.textContent = t.loadError;
		} );
	}

	box.appendChild( window.INQW_UI.loader( 'lg' ) );
	window.wp.apiFetch( { path: api } ).then( function ( list ) {
		var buttons = [];
		function choose( cat, focus ) {
			buttons.forEach( function ( b ) {
				var on = b.getAttribute( 'data-category' ) === cat;
				b.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				b.setAttribute( 'tabindex', on ? '0' : '-1' );
				if ( on && focus ) {
					b.focus();
				}
			} );
			try {
				window.history.replaceState( null, '', '#' + cat );
			} catch ( e ) {}
			show( cat );
		}
		list.forEach( function ( g, i ) {
			var b = el( 'button', 'inqw-tabs__tab', g.label );
			b.type = 'button';
			b.setAttribute( 'role', 'tab' );
			b.setAttribute( 'data-category', g.category );
			b.addEventListener( 'click', function () {
				choose( g.category, false );
			} );
			b.addEventListener( 'keydown', function ( e ) {
				var step = 'ArrowDown' === e.key || 'ArrowRight' === e.key ? 1 : ( 'ArrowUp' === e.key || 'ArrowLeft' === e.key ? -1 : 0 );
				if ( step ) {
					e.preventDefault();
					choose( list[ ( i + step + list.length ) % list.length ].category, true );
				}
			} );
			buttons.push( b );
			bar.appendChild( b );
		} );
		// A category from the address (#javascript, or ?category=javascript from a link), otherwise the first one.
		var params = new URLSearchParams( window.location.search );
		var wanted = [ window.location.hash.replace( '#', '' ), params.get( 'category' ) ].filter( function ( c ) {
			return c && list.some( function ( g ) {
				return g.category === c;
			} );
		} );
		if ( list.length ) {
			choose( wanted.length ? wanted[ 0 ] : list[ 0 ].category, false );
		}
	} ).catch( function () {
		box.textContent = t.loadError;
	} );
}() );
