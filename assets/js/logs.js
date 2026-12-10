/**
 * Inquiry Warden: Logs screen (Feature 49). Plain JavaScript; textContent only.
 */
( function () {
	'use strict';

	var cfg = window.INQW_LOGS || { i18n: {} };
	var t = cfg.i18n;
	var root = document.querySelector( '[data-inqw="app"]' );
	if ( ! root || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	var list = root.querySelector( '[data-inqw="list"]' );
	var notice = root.querySelector( '[data-inqw="notice"]' );
	var page = 1;
	var per = 20;
	var filters = { level: '', category: '', form_id: '', from: '', to: '', search: '' };
	var LEVEL_BADGE = { debug: '', info: 'info', warning: 'warning', error: 'danger', critical: 'danger' };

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
	function date( iso ) {
		return iso ? window.INQW_UI.fmtDate( new Date( iso.replace( ' ', 'T' ) + 'Z' ), { dateStyle: 'medium', timeStyle: 'medium' } ) : '';
	}
	function params() {
		var q = [ 'per_page=' + per, 'page=' + page ];
		Object.keys( filters ).forEach( function ( k ) {
			if ( filters[ k ] ) {
				q.push( k + '=' + encodeURIComponent( filters[ k ] ) );
			}
		} );
		return q;
	}
	function filtered() {
		return Object.keys( filters ).some( function ( k ) {
			return !! filters[ k ];
		} );
	}

	function causeList( problems ) {
		var wrap = el( 'div', 'inqw-causes' );
		problems.forEach( function ( p ) {
			var box = el( 'section', 'inqw-causes__problem' );
			box.appendChild( el( 'h3', 'inqw-causes__heading', ( p.problem.title || p.problem.message || '' ).slice( 0, 200 ) ) );
			box.appendChild( el( 'p', 'inqw-causes__meta', p.problem.category_label ) );
			if ( ! p.causes.length ) {
				box.appendChild( el( 'p', null, t.noCauses ) );
			}
			p.causes.forEach( function ( c ) {
				var item = el( 'article', 'inqw-causes__cause' );
				var head = el( 'div', 'inqw-causes__title', c.title + ' ' );
				head.appendChild( el( 'span', 'inqw-badge' + ( 'high' === c.likelihood ? ' inqw-badge--danger' : ( 'medium' === c.likelihood ? ' inqw-badge--warning' : '' ) ), t.likelihood[ c.likelihood ] ) );
				item.appendChild( head );
				if ( c.why.length ) {
					item.appendChild( el( 'p', 'inqw-causes__label', t.why ) );
					var wl = el( 'ul', 'inqw-causes__list inqw-causes__list--bullets' );
					c.why.forEach( function ( w ) {
						wl.appendChild( el( 'li', null, w ) );
					} );
					item.appendChild( wl );
				}
				item.appendChild( el( 'p', 'inqw-causes__label', t.steps ) );
				var sl = el( 'ol', 'inqw-causes__list' );
				c.steps.forEach( function ( s ) {
					sl.appendChild( el( 'li', null, s ) );
				} );
				item.appendChild( sl );
				box.appendChild( item );
			} );
			wrap.appendChild( box );
		} );
		return wrap;
	}
	function row( item ) {
		var tr = el( 'tr', 'inqw-table__row' );
		tr.setAttribute( 'data-log-id', String( item.id ) );
		var c = el( 'td', 'inqw-table__cell', date( item.created_at ) );
		tr.appendChild( c );
		c = el( 'td', 'inqw-table__cell' );
		c.appendChild( el( 'span', 'inqw-badge' + ( LEVEL_BADGE[ item.level ] ? ' inqw-badge--' + LEVEL_BADGE[ item.level ] : '' ), t.levels[ item.level ] || item.level ) );
		tr.appendChild( c );
		tr.appendChild( el( 'td', 'inqw-table__cell', item.category_label || item.category ) );
		tr.appendChild( el( 'td', 'inqw-table__cell', item.source ) );
		tr.appendChild( el( 'td', 'inqw-table__cell', item.form_name || '' ) );
		c = el( 'td', 'inqw-table__cell' );
		var msg = item.message.length > 500 ? item.message.slice( 0, 500 ) + '…' : item.message;
		c.appendChild( el( 'div', 'inqw-logs__message', msg ) );
		var det = el( 'pre', 'inqw-logs__details' );
		det.hidden = true;
		det.textContent = ( item.message.length > 500 ? item.message + '\n\n' : '' ) + ( item.context ? JSON.stringify( item.context, null, 2 ) : t.noContext );
		var btn = el( 'button', 'inqw-button inqw-button--link', t.details );
		btn.type = 'button';
		btn.setAttribute( 'aria-expanded', 'false' );
		var cbox = el( 'div', 'inqw-logs__causes' );
		cbox.hidden = true;
		var cbtn = el( 'button', 'inqw-button inqw-button--link', t.causes );
		cbtn.type = 'button';
		cbtn.setAttribute( 'data-inqw', 'causes' );
		cbtn.hidden = true;
		var loaded = false;
		cbtn.addEventListener( 'click', function () {
			cbox.hidden = ! cbox.hidden;
			if ( loaded || cbox.hidden ) {
				return;
			}
			loaded = true;
			cbox.textContent = '';
			cbox.appendChild( window.INQW_UI.loader( 'sm' ) );
			window.wp.apiFetch( { path: '/inquiry-warden/v1/logs/' + item.id + '/causes' } ).then( function ( r ) {
				cbox.textContent = '';
				cbox.appendChild( causeList( r.problems ) );
			} ).catch( function () {
				cbox.textContent = t.loadError;
			} );
		} );
		btn.addEventListener( 'click', function () {
			det.hidden = ! det.hidden;
			cbtn.hidden = det.hidden;
			if ( det.hidden ) {
				cbox.hidden = true;
			}
			btn.textContent = det.hidden ? t.details : t.hideDetails;
			btn.setAttribute( 'aria-expanded', det.hidden ? 'false' : 'true' );
		} );
		c.appendChild( btn );
		c.appendChild( det );
		c.appendChild( cbtn );
		c.appendChild( cbox );
		tr.appendChild( c );
		return tr;
	}

	function render( items, total ) {
		list.textContent = '';
		if ( ! items.length ) {
			var e = el( 'div', 'inqw-empty' );
			e.appendChild( el( 'h2', 'inqw-empty__title', filtered() ? t.noMatch : t.emptyTitle ) );
			e.appendChild( el( 'p', 'inqw-empty__text', filtered() ? '' : t.emptyText ) );
			list.appendChild( e );
			return;
		}
		list.appendChild( el( 'p', 'inqw-logs__total', t.total.replace( '%d', total ) ) );
		var table = el( 'table', 'inqw-table' );
		var thead = el( 'thead', 'inqw-table__head' );
		var hr = el( 'tr' );
		[ t.colTime, t.colLevel, t.colCategory, t.colSource, t.colForm, t.colMessage ].forEach( function ( h ) {
			var th = el( 'th', 'inqw-table__heading', h );
			th.scope = 'col';
			hr.appendChild( th );
		} );
		thead.appendChild( hr );
		table.appendChild( thead );
		var tb = el( 'tbody' );
		items.forEach( function ( i ) {
			tb.appendChild( row( i ) );
		} );
		table.appendChild( tb );
		list.appendChild( table );
		var pages = Math.max( 1, Math.ceil( total / per ) );
		if ( pages > 1 ) {
			var nav = el( 'div', 'inqw-toolbar' );
			var prev = el( 'button', 'inqw-button', t.prev );
			prev.type = 'button';
			prev.disabled = page <= 1;
			prev.addEventListener( 'click', function () {
				page--;
				load();
			} );
			var next = el( 'button', 'inqw-button', t.next );
			next.type = 'button';
			next.disabled = page >= pages;
			next.addEventListener( 'click', function () {
				page++;
				load();
			} );
			nav.appendChild( prev );
			nav.appendChild( el( 'span', null, t.pageOf.replace( '%1$d', page ).replace( '%2$d', pages ) ) );
			nav.appendChild( next );
			list.appendChild( nav );
		}
	}

	function csvLink() {
		var a = root.querySelector( '[data-inqw="csv"]' );
		if ( ! a ) {
			return;
		}
		var rep = root.querySelectorAll( '[data-inqw="report"]' );
		for ( var i = 0; i < rep.length; i++ ) {
			rep[ i ].href = cfg.reportBase.replace( 'format=md', 'format=' + rep[ i ].getAttribute( 'data-format' ) ) + ( filters.form_id ? '&form_id=' + encodeURIComponent( filters.form_id ) : '' );
		}
		var u = cfg.csvBase;
		Object.keys( filters ).forEach( function ( k ) {
			if ( filters[ k ] ) {
				u += '&' + k + '=' + encodeURIComponent( filters[ k ] );
			}
		} );
		a.href = u;
	}

	function load() {
		window.wp.apiFetch( { path: '/inquiry-warden/v1/logs?' + params().join( '&' ), parse: false } ).then( function ( resp ) {
			var total = parseInt( resp.headers.get( 'X-WP-Total' ) || '0', 10 );
			return resp.json().then( function ( items ) {
				render( items, total );
				csvLink();
			} );
		} ).catch( function () {
			list.textContent = t.loadError;
		} );
	}

	var defs = {};
	function buildSummary( sum ) {
		var box = root.querySelector( '[data-inqw="summary"]' );
		box.textContent = '';
		box.appendChild( el( 'h2', 'inqw-logs__summary-title', t.summaryTitle ) );
		if ( ! sum.categories.length ) {
			box.appendChild( el( 'p', 'inqw-logs__summary-none', t.summaryNone ) );
			return;
		}
		var ul = el( 'ul', 'inqw-logs__chips' );
		sum.categories.forEach( function ( c ) {
			var li = el( 'li' );
			var b = el( 'button', 'inqw-button', c.label + ': ' + c.count );
			b.type = 'button';
			b.setAttribute( 'data-category', c.category );
			if ( defs[ c.category ] ) {
				b.title = defs[ c.category ].description;
			}
			b.addEventListener( 'click', function () {
				filters.category = c.category;
				var sel = root.querySelector( 'select[name="category"]' );
				if ( sel ) {
					sel.value = c.category;
				}
				page = 1;
				load();
			} );
			li.appendChild( b );
			ul.appendChild( li );
		} );
		box.appendChild( ul );
	}

	function buildFilters( facets, forms ) {
		var bar = root.querySelector( '[data-inqw="filters"]' );
		function field( label, ctl ) {
			var w = el( 'div', 'inqw-field' );
			var l = el( 'label', 'inqw-field__label', label );
			ctl.id = 'inqw-logs-' + ctl.name;
			l.setAttribute( 'for', ctl.id );
			w.appendChild( l );
			w.appendChild( ctl );
			bar.appendChild( w );
		}
		function on( ctl, name, evt ) {
			ctl.addEventListener( evt || 'change', function () {
				filters[ name ] = ctl.value;
				page = 1;
				load();
			} );
		}
		function select( name, opts ) {
			var s = el( 'select', 'inqw-field__control' );
			s.name = name;
			var o0 = el( 'option', null, t.fAny );
			o0.value = '';
			s.appendChild( o0 );
			opts.forEach( function ( o ) {
				var op = el( 'option', null, o[ 1 ] );
				op.value = o[ 0 ];
				s.appendChild( op );
			} );
			on( s, name );
			return s;
		}
		field( t.fLevel, select( 'level', Object.keys( t.levels ).map( function ( k ) {
			return [ k, t.levels[ k ] + ( facets.levels && facets.levels[ k ] ? ' (' + facets.levels[ k ] + ')' : '' ) ];
		} ) ) );
		field( t.fCategory, select( 'category', ( facets.categories || [] ).map( function ( c ) {
			return [ c, defs[ c ] ? defs[ c ].label : c ];
		} ) ) );
		field( t.fForm, select( 'form_id', forms.map( function ( f ) {
			return [ String( f.id ), f.name ];
		} ) ) );
		[ [ 'from', t.fFrom ], [ 'to', t.fTo ] ].forEach( function ( d ) {
			var i = el( 'input', 'inqw-field__control' );
			i.type = 'date';
			i.name = d[ 0 ];
			on( i, d[ 0 ] );
			field( d[ 1 ], i );
		} );
		var s = el( 'input', 'inqw-field__control' );
		s.type = 'search';
		s.name = 'search';
		s.maxLength = 200;
		var timer = null;
		s.addEventListener( 'input', function () {
			clearTimeout( timer );
			timer = setTimeout( function () {
				filters.search = s.value;
				page = 1;
				load();
			}, 300 );
		} );
		field( t.fSearch, s );
		var csv = el( 'a', 'inqw-button', t.csv );
		csv.href = cfg.csvBase;
		csv.setAttribute( 'data-inqw', 'csv' );
		bar.appendChild( csv );
		if ( cfg.canReport ) {
			[ [ 'md', t.reportMd ], [ 'json', t.reportJson ] ].forEach( function ( r ) {
				var ra = el( 'a', 'inqw-button', r[ 1 ] );
				ra.href = cfg.reportBase.replace( 'format=md', 'format=' + r[ 0 ] );
				ra.setAttribute( 'data-inqw', 'report' );
				ra.setAttribute( 'data-format', r[ 0 ] );
				bar.appendChild( ra );
			} );
		}
		if ( cfg.canClear ) {
			buildClear( bar );
		}
	}

	function buildClear( bar ) {
		var wrap = el( 'div', 'inqw-field' );
		var l = el( 'label', 'inqw-field__label', t.clearOlder );
		var sel = el( 'select', 'inqw-field__control' );
		sel.id = 'inqw-logs-clear-age';
		l.setAttribute( 'for', sel.id );
		Object.keys( t.clearOpts ).forEach( function ( k ) {
			var o = el( 'option', null, t.clearOpts[ k ] );
			o.value = k;
			sel.appendChild( o );
		} );
		var btn = el( 'button', 'inqw-button', t.clear );
		btn.type = 'button';
		btn.setAttribute( 'data-inqw', 'clear' );
		var box = el( 'span' );
		box.hidden = true;
		box.setAttribute( 'data-inqw', 'clear-confirm' );
		box.appendChild( el( 'span', null, t.clearConfirm + ' ' ) );
		var yes = el( 'button', 'inqw-button inqw-button--danger', t.clearYes );
		yes.type = 'button';
		yes.setAttribute( 'data-inqw', 'clear-yes' );
		var no = el( 'button', 'inqw-button', t.cancel );
		no.type = 'button';
		box.appendChild( yes );
		box.appendChild( no );
		btn.addEventListener( 'click', function () {
			box.hidden = false;
			btn.hidden = true;
		} );
		no.addEventListener( 'click', function () {
			box.hidden = true;
			btn.hidden = false;
		} );
		yes.addEventListener( 'click', function () {
			window.wp.apiFetch( { path: '/inquiry-warden/v1/logs?older_than_days=' + encodeURIComponent( sel.value ), method: 'DELETE' } ).then( function ( r ) {
				notice.textContent = t.cleared.replace( '%d', r.deleted );
				box.hidden = true;
				btn.hidden = false;
				page = 1;
				load();
			} ).catch( function () {
				notice.textContent = t.loadError;
			} );
		} );
		wrap.appendChild( l );
		wrap.appendChild( sel );
		bar.appendChild( wrap );
		bar.appendChild( btn );
		bar.appendChild( box );
	}

	Promise.all( [
		window.wp.apiFetch( { path: '/inquiry-warden/v1/logs/facets' } ).catch( function () {
			return { levels: {}, categories: [] };
		} ),
		window.wp.apiFetch( { path: '/inquiry-warden/v1/forms?per_page=100' } ).catch( function () {
			return [];
		} ),
		window.wp.apiFetch( { path: '/inquiry-warden/v1/logs/categories?days=7' } ).catch( function () {
			return { categories: [], definitions: {} };
		} )
	] ).then( function ( r ) {
		defs = r[ 2 ].definitions || {};
		buildSummary( r[ 2 ] );
		buildFilters( r[ 0 ], Array.isArray( r[ 1 ] ) ? r[ 1 ] : [] );
		load();
	} );
}() );
