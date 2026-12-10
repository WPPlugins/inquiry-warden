/**
 * Inquiry Warden: Forms inventory screen.
 * Plain JavaScript, no build step. Data comes from the REST API through
 * wp.apiFetch (which adds the nonce). All text is inserted with textContent
 * so nothing from the database is ever interpreted as HTML.
 */
( function () {
	'use strict';

	var cfg = window.INQW_FORMS || { builders: {}, canManage: false, i18n: {} };
	var t = cfg.i18n;
	var root = document.querySelector( '[data-inqw="app"]' );
	if ( ! root || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}

	var $ = function ( name ) {
		return root.querySelector( '[data-inqw="' + name + '"]' );
	};
	var els = {
		rows: $( 'rows' ),
		state: $( 'state' ),
		pagination: $( 'pagination' ),
		summary: $( 'summary' ),
		pageinfo: $( 'pageinfo' ),
		prev: $( 'prev' ),
		next: $( 'next' ),
		notice: $( 'notice' ),
		live: $( 'live' ),
		filters: $( 'filters' ),
		rescan: $( 'rescan' ),
		clear: $( 'clear' ),
		dialog: $( 'dialog' ),
		dialogTitle: $( 'dialog-title' ),
		dialogBody: $( 'dialog-body' ),
		dialogClose: $( 'dialog-close' ),
		table: $( 'table' )
	};
	var searchInput = els.filters.elements.search;
	var builderSelect = els.filters.elements.builder;
	var statusSelect = els.filters.elements.status;
	var PER_PAGE = 20;

	var state = { page: 1, search: '', builder: '', status: '', orderby: 'name', order: 'asc' };
	var requestId = 0;
	var lastFocus = null;

	/* ---------- helpers ---------- */
	function el( tag, cls, text ) {
		var n = document.createElement( tag );
		if ( cls ) {
			n.className = cls;
		}
		if ( undefined !== text && null !== text ) {
			n.textContent = text;
		}
		return n;
	}

	function fmt( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return template.replace( /%(\d+\$)?d|%(\d+\$)?s/g, function ( m, p1 ) {
			var idx = p1 ? parseInt( p1, 10 ) - 1 : i++;
			return String( args[ idx ] );
		} );
	}

	function date( iso ) {
		if ( ! iso ) {
			return t.none;
		}
		return window.INQW_UI.fmtDate( new Date( iso ), { dateStyle: 'medium', timeStyle: 'short' } );
	}

	function announce( msg ) {
		els.live.textContent = '';
		window.setTimeout( function () {
			els.live.textContent = msg;
		}, 50 );
	}

	function showNotice( kind, msg ) {
		window.INQW_UI.toast( kind, msg );
	}

	function badge( text, kind ) {
		return el( 'span', 'inqw-badge' + ( kind ? ' inqw-badge--' + kind : '' ), text );
	}

	function statusBadge( status ) {
		var map = {
			active: [ t.statusActive, 'success' ],
			draft: [ t.statusDraft, 'warning' ],
			trashed: [ t.statusTrashed, 'danger' ],
			deleted: [ t.statusDeleted, 'danger' ]
		};
		var m = map[ status ] || [ status, '' ];
		return badge( m[ 0 ], m[ 1 ] );
	}

	function cell( cls ) {
		return el( 'td', 'inqw-table__cell' + ( cls ? ' ' + cls : '' ) );
	}

	function locationNode( locations ) {
		if ( ! locations.length ) {
			return document.createTextNode( t.notDetected );
		}
		var wrap = el( 'span' );
		var a = el( 'a', null, locations[ 0 ].url.replace( /^https?:\/\//, '' ) );
		a.href = locations[ 0 ].url;
		a.rel = 'noopener';
		a.target = '_blank';
		wrap.appendChild( a );
		if ( locations.length > 1 ) {
			wrap.appendChild( document.createTextNode( ' ' ) );
			wrap.appendChild( el( 'span', 'inqw-table__cell--muted', fmt( t.more, locations.length - 1 ) ) );
		}
		return wrap;
	}

	/* ---------- rendering ---------- */
	function renderSkeleton() {
		els.rows.textContent = '';
		for ( var i = 0; i < 5; i++ ) {
			var tr = el( 'tr', 'inqw-table__row' );
			for ( var c = 0; c < 10; c++ ) {
				var td = cell( [ 1, 3, 5, 7, 8 ].indexOf( c ) > -1 ? 'inqw-table__cell--optional' : '' );
				td.appendChild( el( 'span', 'inqw-skeleton' ) );
				tr.appendChild( td );
			}
			els.rows.appendChild( tr );
		}
		els.state.hidden = true;
		els.pagination.hidden = true;
	}

	function renderState( title, text, withRetry ) {
		els.rows.textContent = '';
		els.state.textContent = '';
		var box = el( 'div', 'inqw-empty' );
		box.appendChild( el( 'h2', 'inqw-empty__title', title ) );
		box.appendChild( el( 'p', 'inqw-empty__text', text ) );
		if ( withRetry ) {
			var b = el( 'button', 'inqw-button', t.retry );
			b.type = 'button';
			b.addEventListener( 'click', load );
			box.appendChild( b );
		}
		els.state.appendChild( box );
		els.state.hidden = false;
		els.pagination.hidden = true;
	}

	function renderRows( items ) {
		els.rows.textContent = '';
		els.state.hidden = true;
		items.forEach( function ( f ) {
			var tr = el( 'tr', 'inqw-table__row' );

			var nameCell = cell();
			var open = el( 'button', 'inqw-button inqw-button--link', f.name || '(' + f.external_id + ')' );
			open.type = 'button';
			open.addEventListener( 'click', function () {
				openDetails( f.id, open );
			} );
			nameCell.appendChild( open );
			if ( f.recent_changes > 0 ) {
				nameCell.appendChild( document.createElement( 'br' ) );
				nameCell.appendChild( badge( t.changedRecently, 'info' ) );
			}
			if ( ! f.builder_active ) {
				nameCell.appendChild( document.createElement( 'br' ) );
				nameCell.appendChild( el( 'small', 'inqw-table__cell--muted', t.builderInactive ) );
			}
			tr.appendChild( nameCell );

			tr.appendChild( ( function () {
				var c = cell( 'inqw-table__cell--optional inqw-table__cell--muted' );
				c.textContent = f.external_id;
				return c;
			}() ) );
			var b = cell();
			b.textContent = f.builder_label;
			tr.appendChild( b );
			var loc = cell( 'inqw-table__cell--optional' );
			loc.appendChild( locationNode( f.locations ) );
			tr.appendChild( loc );
			var st = cell();
			st.appendChild( statusBadge( f.status ) );
			tr.appendChild( st );
			var mon = cell( 'inqw-table__cell--optional' );
			mon.appendChild( badge( monText( f.monitoring_status, f.monitor_interval ), 'active' === f.monitoring_status ? 'info' : '' ) );
			tr.appendChild( mon );
			var sc = cell( 'inqw-table__cell--number' );
			sc.textContent = String( f.submission_count );
			tr.appendChild( sc );
			var ls = cell( 'inqw-table__cell--optional' );
			ls.textContent = date( f.last_submission_at );
			tr.appendChild( ls );
			var lt = cell( 'inqw-table__cell--optional' );
			lt.textContent = date( f.last_successful_test_at );
			tr.appendChild( lt );
			var h = cell();
			h.appendChild( healthBadge( f.health ) );
			if ( cfg.canManage ) {
				h.appendChild( document.createElement( 'br' ) );
				var tb = el( 'button', 'inqw-button inqw-button--link', t.testNow );
				tb.type = 'button';
				tb.addEventListener( 'click', function () {
					runTest( f, tb );
				} );
				h.appendChild( tb );
			}
			tr.appendChild( h );

			els.rows.appendChild( tr );
		} );
	}

	function renderPagination( total, pages ) {
		if ( total < 1 ) {
			els.pagination.hidden = true;
			return;
		}
		var first = ( state.page - 1 ) * PER_PAGE + 1;
		var last = Math.min( total, state.page * PER_PAGE );
		els.summary.textContent = fmt( t.showing, first, last, total );
		els.pageinfo.textContent = fmt( t.pageOf, state.page, pages );
		els.prev.disabled = state.page <= 1;
		els.next.disabled = state.page >= pages;
		els.pagination.hidden = false;
	}

	function renderSortState() {
		els.table.querySelectorAll( '[data-sort-th]' ).forEach( function ( th ) {
			var key = th.getAttribute( 'data-sort-th' );
			th.setAttribute( 'aria-sort', key === state.orderby ? ( 'asc' === state.order ? 'ascending' : 'descending' ) : 'none' );
		} );
	}

	/* ---------- data ---------- */
	function query() {
		var p = new URLSearchParams();
		p.set( 'page', String( state.page ) );
		p.set( 'per_page', String( PER_PAGE ) );
		p.set( 'orderby', state.orderby );
		p.set( 'order', state.order );
		if ( state.search ) {
			p.set( 'search', state.search );
		}
		if ( state.builder ) {
			p.set( 'builder', state.builder );
		}
		if ( state.status ) {
			p.set( 'status', state.status );
		}
		return p;
	}

	function syncUrl() {
		var p = new URLSearchParams( window.location.search );
		[ 'search', 'builder', 'status', 'orderby', 'order', 'paged' ].forEach( function ( k ) {
			p.delete( k );
		} );
		if ( state.search ) {
			p.set( 'search', state.search );
		}
		if ( state.builder ) {
			p.set( 'builder', state.builder );
		}
		if ( state.status ) {
			p.set( 'status', state.status );
		}
		if ( 'name' !== state.orderby ) {
			p.set( 'orderby', state.orderby );
		}
		if ( 'asc' !== state.order ) {
			p.set( 'order', state.order );
		}
		if ( state.page > 1 ) {
			p.set( 'paged', String( state.page ) );
		}
		window.history.replaceState( null, '', window.location.pathname + '?' + p.toString() );
	}

	function load() {
		var id = ++requestId;
		renderSkeleton();
		renderSortState();
		syncUrl();
		els.table.setAttribute( 'aria-busy', 'true' );
		window.wp.apiFetch( { path: '/inquiry-warden/v1/forms?' + query().toString(), parse: false } )
			.then( function ( res ) {
				var total = parseInt( res.headers.get( 'X-WP-Total' ) || '0', 10 );
				var pages = parseInt( res.headers.get( 'X-WP-TotalPages' ) || '1', 10 );
				return res.json().then( function ( items ) {
					if ( id !== requestId ) {
						return;
					}
					if ( state.page > pages && total > 0 ) {
						state.page = pages;
						return load();
					}
					if ( ! items.length ) {
						var filtered = state.search || state.builder || state.status;
						renderState( filtered ? t.noMatches : t.noForms, filtered ? t.noMatchesText : t.noFormsText, false );
						announce( filtered ? t.noMatches : t.noForms );
					} else {
						renderRows( items );
						renderPagination( total, pages );
						announce( t.loaded );
					}
				} );
			} )
			.catch( function () {
				if ( id !== requestId ) {
					return;
				}
				renderState( t.loadError, '', true );
				announce( t.loadError );
			} )
			.finally( function () {
				if ( id === requestId ) {
					els.table.removeAttribute( 'aria-busy' );
				}
			} );
	}

	/* ---------- builders panels ---------- */
	function capList( caps ) {
		return caps.map( function ( c ) {
			return t[ 'cap_' + c ] || c;
		} ).join( ', ' );
	}

	function renderBuilders( data ) {
		var sup = $( 'supported' );
		var uns = $( 'unsupported' );
		sup.textContent = '';
		uns.textContent = '';
		data.supported.forEach( function ( b ) {
			var li = el( 'li', 'inqw-builders__item' );
			var name = el( 'span', 'inqw-builders__name', b.label );
			name.appendChild( badge( b.available ? t.bActive : t.bInactive, b.available ? 'success' : 'warning' ) );
			li.appendChild( name );
			if ( b.version ) {
				li.appendChild( el( 'p', 'inqw-builders__meta', fmt( t.bVersion, b.version ) ) );
			}
			li.appendChild( el( 'p', 'inqw-builders__meta', fmt( t.bCan, capList( b.capabilities ) ) ) );
			sup.appendChild( li );
		} );
		data.unsupported.forEach( function ( b ) {
			var li = el( 'li', 'inqw-builders__item' );
			var name = el( 'span', 'inqw-builders__name', b.label );
			name.appendChild( badge( t.notSupported, 'warning' ) );
			if ( b.premium ) {
				name.appendChild( badge( t.bPremium ) );
			}
			li.appendChild( name );
			if ( b.version ) {
				li.appendChild( el( 'p', 'inqw-builders__meta', fmt( t.bVersion, b.version ) ) );
			}
			li.appendChild( el( 'p', 'inqw-builders__meta', b.reason ) );
			li.appendChild( el( 'p', 'inqw-builders__meta', fmt( t.bCannot, capList( b.unavailable_capabilities ) ) ) );
			li.appendChild( el( 'p', 'inqw-builders__meta', b.manual_monitoring ? t.bManualYes : t.bManualNo ) );
			li.appendChild( el( 'p', 'inqw-builders__meta', b.integration_planned ? t.bPlannedYes : t.bPlannedNo ) );
			uns.appendChild( li );
		} );
		$( 'unsupported-wrap' ).hidden = ! data.unsupported.length;
		$( 'builders' ).hidden = ! ( data.supported.length || data.unsupported.length );
	}

	function loadBuilders() {
		window.wp.apiFetch( { path: '/inquiry-warden/v1/builders' } ).then( renderBuilders ).catch( function () {
			$( 'builders' ).hidden = true;
		} );
	}

	/* ---------- monitoring ---------- */
	function intervalText( i ) {
		return { hourly: t.intHourly, six_hours: t.intSix, daily: t.intDaily }[ i ] || i;
	}
	function monText( status, interval ) {
		if ( 'active' === status ) {
			return t.monActive + ' · ' + intervalText( interval );
		}
		return 'paused' === status ? t.monPaused : t.monOff;
	}
	/** Add-ons (Inquiry Warden Pro) add sections to the form details by pushing a function( box, formId, api ) here. */
	var detailHooks = ( window.INQW_FORM_HOOKS = window.INQW_FORM_HOOKS || [] );

	function renderMonitoring( box, formId, state ) {
		box.textContent = '';
		box.appendChild( el( 'h3', 'inqw-detail__heading', t.monTitle ) );
		var pairs = [ [ t.monState, monText( state.status, state.interval ) ] ];
		if ( 'active' === state.status ) {
			pairs.push( [ t.monNext, date( state.next_test_at ) ] );
		}
		box.appendChild( dl( pairs ) );
		if ( cfg.canManage ) {
			var sel = el( 'select', 'inqw-field__control' );
			sel.setAttribute( 'aria-label', t.monInterval );
			[ [ 'hourly', t.intHourly ], [ 'six_hours', t.intSix ], [ 'daily', t.intDaily ] ].forEach( function ( o ) {
				var op = el( 'option', null, o[ 1 ] );
				op.value = o[ 0 ];
				sel.appendChild( op );
			} );
			sel.value = state.interval;
			var row = el( 'div', 'inqw-modal__toolbar' );
			row.appendChild( sel );
			var send = function ( action, extra ) {
				var data = { action: action };
				if ( extra ) {
					data.interval = extra;
				}
				row.querySelectorAll( 'button,select' ).forEach( function ( c ) {
					c.disabled = true;
				} );
				window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + formId + '/monitoring', method: 'POST', data: data } ).then( function ( s ) {
					testDirty = true;
					renderMonitoring( box, formId, s );
				} ).catch( function ( err ) {
					row.querySelectorAll( 'button,select' ).forEach( function ( c ) {
						c.disabled = false;
					} );
					box.appendChild( el( 'p', 'inqw-note__meta', ( err && err.message ) ? err.message : t.monError ) );
				} );
			};
			var mk = function ( label, action ) {
				var b = el( 'button', 'inqw-button', label );
				b.type = 'button';
				b.addEventListener( 'click', function () {
					send( action, sel.value );
				} );
				row.appendChild( b );
			};
			if ( 'off' === state.status ) {
				mk( t.monStart, 'start' );
			} else if ( 'active' === state.status ) {
				mk( t.monPause, 'pause' );
				mk( t.monStop, 'stop' );
			} else {
				mk( t.monResume, 'resume' );
				mk( t.monStop, 'stop' );
			}
			sel.addEventListener( 'change', function () {
				if ( 'off' !== state.status ) {
					send( 'interval', sel.value );
				}
			} );
			box.appendChild( row );
		}
		box.appendChild( el( 'p', 'inqw-note__meta', t.monLocalNote ) );
	}

	/* ---------- health and tests ---------- */
	function healthText( h ) {
		return { healthy: t.hHealthy, warning: t.hWarning, failing: t.hFailing }[ h ] || t.notTested;
	}
	function healthBadge( h ) {
		var kind = { healthy: 'success', warning: 'warning', failing: 'danger' }[ h ] || '';
		return badge( healthText( h ), kind );
	}
	var testDirty = false;

	function runBadge( status ) {
		var m = { passed: [ t.resPassed, 'success' ], failed: [ t.resFailed, 'danger' ], warning: [ t.resWarning, 'warning' ], error: [ t.resError, 'warning' ], running: [ t.testing, '' ] }[ status ] || [ status, '' ];
		return badge( m[ 0 ], m[ 1 ] );
	}
	function checkBadge( s ) {
		var m = { pass: [ t.chPass, 'success' ], fail: [ t.chFail, 'danger' ], warn: [ t.chWarn, 'warning' ], skip: [ t.chSkip, '' ] }[ s ] || [ s, '' ];
		return badge( m[ 0 ], m[ 1 ] );
	}
	function renderRun( run ) {
		els.dialogBody.textContent = '';
		var note = el( 'div', 'inqw-notice inqw-notice--info' );
		note.appendChild( el( 'p', 'inqw-notice__text', 'browser' === run.engine ? t.browserNote : t.basicNote ) );
		els.dialogBody.appendChild( note );
		var info = el( 'div', 'inqw-detail__section' );
		info.appendChild( dl( [
			[ t.runResult, runBadge( run.status ) ],
			[ t.runEngine, 'browser' === run.engine ? t.engineBrowser : t.engineBasic ],
			[ t.runWhy, run.trigger && run.trigger.label ? run.trigger.label + ( run.regressed ? ' - ' + t.brokeAfter : '' ) : ( 'scheduled' === run.run_type ? t.whyScheduled : t.whyManual ) + ( run.confirmation && t.conf[ run.confirmation ] ? ' - ' + t.conf[ run.confirmation ] : '' ) ],

			[ t.runStarted, date( run.started_at ) ],
			[ t.runCompleted, date( run.finished_at ) ],
			[ t.runDuration, null === run.duration_ms ? t.none : fmt( t.ms, run.duration_ms ) ]
		] ) );
		if ( run.error_message ) {
			info.appendChild( el( 'p', null, run.error_message ) );
		}
		els.dialogBody.appendChild( info );
		var sec = el( 'div', 'inqw-detail__section' );
		var table = el( 'table', 'inqw-table' );
		var head = el( 'thead', 'inqw-table__head' );
		var hr = el( 'tr' );
		[ t.runResult, t.colCheck, t.colPage, t.colDetails ].forEach( function ( h ) {
			var th = el( 'th', 'inqw-table__heading', h );
			th.scope = 'col';
			hr.appendChild( th );
		} );
		head.appendChild( hr );
		table.appendChild( head );
		var body = el( 'tbody' );
		run.checks.forEach( function ( c ) {
			var tr = el( 'tr', 'inqw-table__row' );
			var s = el( 'td', 'inqw-table__cell' );
			s.appendChild( checkBadge( c.status ) );
			tr.appendChild( s );
			tr.appendChild( el( 'td', 'inqw-table__cell', c.title ) );
			tr.appendChild( el( 'td', 'inqw-table__cell inqw-table__cell--muted', ( c.location_url || '' ).replace( /^https?:\/\//, '' ) ) );
			var det = el( 'td', 'inqw-table__cell', c.message );
			var ev = c.evidence || {};
			if ( ev.screenshot_url ) {
				det.appendChild( document.createTextNode( ' ' ) );
				var a = el( 'a', null, t.screenshot );
				a.href = ev.screenshot_url;
				a.target = '_blank';
				a.rel = 'noopener';
				det.appendChild( a );
			}
			tr.appendChild( det );
			body.appendChild( tr );
		} );
		table.appendChild( body );
		sec.appendChild( table );
		els.dialogBody.appendChild( sec );
	}
	function runTest( f, trigger ) {
		lastFocus = trigger;
		els.dialogTitle.textContent = t.testTitle + ': ' + ( f.name || f.external_id );
		els.dialogBody.textContent = '';
		els.dialogBody.appendChild( el( 'p', null, t.testing ) );
		trigger.disabled = true;
		if ( ! els.dialog.open ) {
			els.dialog.showModal();
		}
		window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + f.id + '/test', method: 'POST' } ).then( function ( run ) {
			testDirty = true;
			renderRun( run );
		} ).catch( function ( err ) {
			els.dialogBody.textContent = ( err && err.message ) ? err.message : t.testError;
		} ).finally( function () {
			trigger.disabled = false;
		} );
	}
	function showRun( id, trigger ) {
		lastFocus = trigger;
		els.dialogBody.textContent = '';
		els.dialogBody.appendChild( window.INQW_UI.loader( 'lg', t.loading ) );
		window.wp.apiFetch( { path: '/inquiry-warden/v1/tests/' + id } ).then( renderRun ).catch( function () {
			els.dialogBody.textContent = t.loadError;
		} );
	}
	/* ---------- details dialog ---------- */
	function dl( pairs ) {
		var list = el( 'dl', 'inqw-detail__list' );
		pairs.forEach( function ( p ) {
			list.appendChild( el( 'dt', 'inqw-detail__term', p[ 0 ] ) );
			var dd = el( 'dd', 'inqw-detail__value' );
			if ( p[ 1 ] instanceof Node ) {
				dd.appendChild( p[ 1 ] );
			} else {
				dd.textContent = p[ 1 ];
			}
			list.appendChild( dd );
		} );
		return list;
	}

	/* ---------- full test history (Feature 27) ---------- */
	var histState = { id: 0, page: 1, trigger: null, compareFrom: null };
	function selectEl( name, label, options ) {
		var wrap = el( 'div', 'inqw-field' );
		wrap.appendChild( el( 'label', 'inqw-field__label', label ) );
		var s = el( 'select', 'inqw-field__control' );
		s.name = name;
		options.forEach( function ( o ) {
			var op = el( 'option', null, o[ 1 ] );
			op.value = o[ 0 ];
			s.appendChild( op );
		} );
		wrap.appendChild( s );
		return { wrap: wrap, ctl: s };
	}
	function inputEl( name, label ) {
		var wrap = el( 'div', 'inqw-field' );
		wrap.appendChild( el( 'label', 'inqw-field__label', label ) );
		var i = el( 'input', 'inqw-field__control' );
		i.type = 'date';
		i.name = name;
		wrap.appendChild( i );
		return { wrap: wrap, ctl: i };
	}
	function showHistory( id, trigger ) {
		histState = { id: id, page: 1, trigger: trigger, compareFrom: null };
		els.dialogTitle.textContent = t.histTitle;
		els.dialogBody.textContent = '';
		var back = el( 'button', 'inqw-button inqw-button--link', t.histBack );
		back.type = 'button';
		back.addEventListener( 'click', function () {
			openDetails( id, trigger );
		} );
		els.dialogBody.appendChild( back );
		var quick = el( 'div', 'inqw-toolbar' );
		[ [ 'previous', t.cmpLatestPrev ], [ 'last_passing', t.cmpLatestPass ] ].forEach( function ( q ) {
			var qb = el( 'button', 'inqw-button', q[ 1 ] );
			qb.type = 'button';
			qb.setAttribute( 'data-baseline', q[ 0 ] );
			qb.addEventListener( 'click', function () {
				showBaseline( id, q[ 0 ] );
			} );
			quick.appendChild( qb );
		} );
		els.dialogBody.appendChild( quick );
		var stats = el( 'p', 'inqw-note__meta', t.loading || '' );
		stats.setAttribute( 'data-inqw', 'hist-stats' );
		els.dialogBody.appendChild( stats );
		var bar = el( 'div', 'inqw-toolbar' );
		var fStatus = selectEl( 'status', t.histResult, [ [ '', t.histAll ], [ 'passed', t.resPassed ], [ 'warning', t.resWarning ], [ 'failed', t.resFailed ], [ 'error', t.resError ] ] );
		var fType = selectEl( 'run_type', t.histType, [ [ '', t.histAll ], [ 'manual', t.whyManual ], [ 'scheduled', t.whyScheduled ], [ 'post_update', t.whyUpdate ] ] );
		var fEngine = selectEl( 'engine', t.runEngine, [ [ '', t.histAll ], [ 'basic', t.engineBasic ], [ 'browser', t.engineBrowser ] ] );
		var fFrom = inputEl( 'from', t.histFrom );
		var fTo = inputEl( 'to', t.histTo );
		[ fStatus, fType, fEngine, fFrom, fTo ].forEach( function ( f ) {
			bar.appendChild( f.wrap );
			f.ctl.addEventListener( 'change', function () {
				histState.page = 1;
				loadHistory( { status: fStatus.ctl.value, run_type: fType.ctl.value, engine: fEngine.ctl.value, from: fFrom.ctl.value, to: fTo.ctl.value } );
			} );
		} );
		els.dialogBody.appendChild( bar );
		var list = el( 'div' );
		list.setAttribute( 'data-inqw', 'hist-list' );
		els.dialogBody.appendChild( list );
		window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + id + '/tests/stats' } ).then( function ( s ) {
			if ( ! s.total ) {
				stats.textContent = t.noTests;
				return;
			}
			var streak = s.streak.kind ? ( 'fail' === s.streak.kind ? t.histFailStreak : t.histPassStreak ) : '';
			stats.textContent = fmt( t.histStats, s.total, s.pass_rate, s.avg_duration_ms || 0 ) + ( streak ? ' ' + fmt( streak, s.streak.length ) : '' ) + ( s.last_failure ? ' ' + fmt( t.histLastFail, date( s.last_failure.at ) ) : '' );
		} ).catch( function () {
			stats.textContent = t.loadError;
		} );
		histState.filters = function () {
			return { status: fStatus.ctl.value, run_type: fType.ctl.value, engine: fEngine.ctl.value, from: fFrom.ctl.value, to: fTo.ctl.value };
		};
		loadHistory( histState.filters() );
	}
	function loadHistory( f ) {
		var list = els.dialogBody.querySelector( '[data-inqw="hist-list"]' );
		var q = [ 'per_page=10', 'page=' + histState.page ];
		Object.keys( f ).forEach( function ( k ) {
			if ( f[ k ] ) {
				q.push( k + '=' + encodeURIComponent( f[ k ] ) );
			}
		} );
		window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + histState.id + '/tests?' + q.join( '&' ), parse: false } ).then( function ( resp ) {
			var pages = parseInt( resp.headers.get( 'X-WP-TotalPages' ) || '1', 10 );
			return resp.json().then( function ( runs ) {
				list.textContent = '';
				if ( ! runs.length ) {
					list.appendChild( el( 'p', null, t.histNone ) );
					return;
				}
				var table = el( 'table', 'inqw-table' );
				var body = el( 'tbody' );
				runs.forEach( function ( r, i ) {
					var tr = el( 'tr', 'inqw-table__row' );
					tr.appendChild( el( 'td', 'inqw-table__cell', date( r.finished_at || r.started_at ) ) );
					var s = el( 'td', 'inqw-table__cell' );
					s.appendChild( runBadge( r.status ) );
					if ( r.confirmation && t.conf[ r.confirmation ] ) {
						s.appendChild( document.createTextNode( ' ' ) );
						s.appendChild( badge( t.conf[ r.confirmation ], 'confirmed' === r.confirmation ? 'danger' : ( 'transient' === r.confirmation ? 'success' : '' ) ) );
					}
					tr.appendChild( s );
					tr.appendChild( el( 'td', 'inqw-table__cell', ( 'browser' === r.engine ? t.engineBrowser : t.engineBasic ) + ' · ' + ( r.trigger && r.trigger.label ? r.trigger.label : ( 'scheduled' === r.run_type ? t.whyScheduled : t.whyManual ) ) ) );
					var act = el( 'td', 'inqw-table__cell' );
					var v = el( 'button', 'inqw-button inqw-button--link', t.viewTest );
					v.type = 'button';
					v.addEventListener( 'click', function () {
						showRun( r.id, v );
					} );
					act.appendChild( v );
					if ( runs[ i + 1 ] ) {
						act.appendChild( document.createTextNode( ' ' ) );
						var c = el( 'button', 'inqw-button inqw-button--link', t.histCompare );
						c.type = 'button';
						c.addEventListener( 'click', function () {
							showCompare( runs[ i + 1 ].id, r.id );
						} );
						act.appendChild( c );
					}
					tr.appendChild( act );
					body.appendChild( tr );
				} );
				table.appendChild( body );
				list.appendChild( table );
				if ( pages > 1 ) {
					var nav = el( 'div', 'inqw-toolbar' );
					var prev = el( 'button', 'inqw-button', t.prev );
					prev.type = 'button';
					prev.disabled = histState.page <= 1;
					prev.addEventListener( 'click', function () {
						histState.page--;
						loadHistory( histState.filters() );
					} );
					var next = el( 'button', 'inqw-button', t.next );
					next.type = 'button';
					next.disabled = histState.page >= pages;
					next.addEventListener( 'click', function () {
						histState.page++;
						loadHistory( histState.filters() );
					} );
					nav.appendChild( prev );
					nav.appendChild( el( 'span', null, fmt( t.pageOf, histState.page, pages ) ) );
					nav.appendChild( next );
					list.appendChild( nav );
				}
			} );
		} ).catch( function () {
			list.textContent = t.loadError;
		} );
	}
	function renderCompare( c ) {
		var body = els.dialogBody;
		var vk = { regression: 'danger', improvement: 'success', mixed: 'warning', changed: 'warning', same: '' }[ c.verdict ];
		var head = el( 'p', 'inqw-compare__verdict' );
		head.appendChild( el( 'span', 'inqw-badge' + ( vk ? ' inqw-badge--' + vk : '' ), t.cmpVerdict[ c.verdict ] ) );
		head.setAttribute( 'data-inqw', 'cmp-verdict' );
		body.appendChild( head );
		body.appendChild( el( 'p', null, fmt( t.histCompareSummary, date( c.a.started_at ), date( c.b.started_at ), c.counts.newly_failing, c.counts.fixed, c.counts.changed, c.counts.unchanged ) ) );
		if ( c.duration && null !== c.duration.delta_ms ) {
			body.appendChild( el( 'p', 'inqw-compare__meta', fmt( t.cmpDuration, c.duration.a_ms, c.duration.b_ms ) ) );
		}
		if ( ! c.changes.length ) {
			body.appendChild( el( 'p', null, t.histNoChange ) );
		}
		var ul = el( 'ul', 'inqw-detail__links' );
		c.changes.forEach( function ( x ) {
			var li = el( 'li', 'inqw-compare__change' );
			li.appendChild( el( 'strong', null, x.title ) );
			li.appendChild( document.createTextNode( ' (' + ( x.location_url || '' ).replace( /^https?:\/\//, '' ) + '): ' + ( x.from || '—' ) + ' → ' + ( x.to || '—' ) ) );
			if ( x.category ) {
				li.appendChild( document.createTextNode( ' · ' ) );
				li.appendChild( el( 'span', 'inqw-badge', x.category_label || x.category ) );
			}
			if ( x.message_from || x.message_to ) {
				li.appendChild( el( 'div', 'inqw-compare__meta', t.cmpBefore + ' ' + ( x.message_from || '—' ) ) );
				li.appendChild( el( 'div', 'inqw-compare__meta', t.cmpAfter + ' ' + ( x.message_to || '—' ) ) );
			}
			[ [ 'from', t.cmpShotBefore ], [ 'to', t.cmpShotAfter ] ].forEach( function ( p ) {
				if ( x.screenshots && x.screenshots[ p[ 0 ] ] ) {
					var a = el( 'a', 'inqw-compare__shot', p[ 1 ] );
					a.href = x.screenshots[ p[ 0 ] ];
					a.target = '_blank';
					a.rel = 'noopener';
					li.appendChild( document.createTextNode( ' ' ) );
					li.appendChild( a );
				}
			} );
			ul.appendChild( li );
		} );
		body.appendChild( ul );
		if ( c.timing && c.timing.length ) {
			body.appendChild( el( 'h3', 'inqw-detail__heading', t.cmpTiming ) );
			var tl = el( 'ul', 'inqw-detail__links' );
			c.timing.forEach( function ( x ) {
				tl.appendChild( el( 'li', null, x.title + ' (' + ( x.location_url || '' ).replace( /^https?:\/\//, '' ) + '): ' + x.from_ms + ' ms → ' + x.to_ms + ' ms (' + ( x.delta_ms > 0 ? '+' : '' ) + x.delta_ms + ' ms)' ) );
			} );
			body.appendChild( tl );
		}
	}
	function compareShell( path ) {
		els.dialogBody.textContent = '';
		var back = el( 'button', 'inqw-button inqw-button--link', t.histBack );
		back.type = 'button';
		back.addEventListener( 'click', function () {
			showHistory( histState.id, histState.trigger );
		} );
		els.dialogBody.appendChild( back );
		window.wp.apiFetch( { path: path } ).then( renderCompare ).catch( function ( e ) {
			els.dialogBody.appendChild( el( 'p', 'inqw-compare__error', ( e && e.message ) ? e.message : t.loadError ) );
		} );
	}
	function showCompare( a, b ) {
		compareShell( '/inquiry-warden/v1/tests/' + a + '/compare/' + b );
	}
	function showBaseline( formId, baseline ) {
		compareShell( '/inquiry-warden/v1/forms/' + formId + '/compare-latest?baseline=' + baseline );
	}
	function openDetails( id, trigger ) {
		lastFocus = trigger;
		els.dialogTitle.textContent = t.detailsOf;
		els.dialogBody.textContent = '';
		els.dialogBody.appendChild( el( 'span', 'inqw-skeleton' ) );
		if ( ! els.dialog.open ) {
			els.dialog.showModal();
		}
		window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + id } ).then( function ( f ) {
			els.dialogTitle.textContent = f.name || f.external_id;
			els.dialogBody.textContent = '';

			var info = el( 'div', 'inqw-detail__section' );
			info.appendChild( dl( [
				[ t.dId, f.external_id ],
				[ t.dBuilder, f.builder_label ],
				[ t.dStatus, statusBadge( f.status ) ],
				[ t.dMonitoring, 'off' === f.monitoring_status ? t.monitoringOff : f.monitoring_status ],
				[ t.dSubmissions, String( f.submission_count ) ],
				[ t.dLastSubmission, date( f.last_submission_at ) ],
				[ t.dLastTest, date( f.last_successful_test_at ) ],
				[ t.dHealth, healthText( f.health ) ],
				[ t.dFirstSeen, date( f.first_seen_at ) ],
				[ t.dLastScan, date( f.last_seen_at ) ]
			] ) );
			els.dialogBody.appendChild( info );

			var locs = el( 'div', 'inqw-detail__section' );
			locs.appendChild( el( 'h3', 'inqw-detail__heading', t.dPages ) );
			if ( f.locations.length ) {
				var ul = el( 'ul', 'inqw-detail__links' );
				f.locations.forEach( function ( l ) {
					var li = el( 'li' );
					var a = el( 'a', null, l.url );
					a.href = l.url;
					a.rel = 'noopener';
					a.target = '_blank';
					li.appendChild( a );
					ul.appendChild( li );
				} );
				locs.appendChild( ul );
			} else {
				locs.appendChild( el( 'p', null, t.notDetected ) );
			}
			els.dialogBody.appendChild( locs );

			var fields = el( 'div', 'inqw-detail__section' );
			fields.appendChild( el( 'h3', 'inqw-detail__heading', t.dFields ) );
			if ( f.fields.length ) {
				var table = el( 'table', 'inqw-table' );
				var head = el( 'thead', 'inqw-table__head' );
				var hr = el( 'tr' );
				[ t.fieldKey, t.fieldType, t.fieldRequired ].forEach( function ( h ) {
					var th = el( 'th', 'inqw-table__heading', h );
					th.scope = 'col';
					hr.appendChild( th );
				} );
				head.appendChild( hr );
				table.appendChild( head );
				var body = el( 'tbody' );
				f.fields.forEach( function ( fld ) {
					var tr = el( 'tr', 'inqw-table__row' );
					[ fld.label && fld.label !== fld.key ? fld.label : fld.key, fld.type, fld.required ? t.yes : t.no ].forEach( function ( v ) {
						tr.appendChild( el( 'td', 'inqw-table__cell', v ) );
					} );
					body.appendChild( tr );
				} );
				table.appendChild( body );
				fields.appendChild( table );
			} else {
				fields.appendChild( el( 'p', null, t.noFields ) );
			}
			els.dialogBody.appendChild( fields );

			var changes = el( 'div', 'inqw-detail__section' );
			changes.appendChild( el( 'h3', 'inqw-detail__heading', t.dChanges ) );
			els.dialogBody.appendChild( changes );
			window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + id + '/changes' } ).then( function ( list ) {
				if ( ! list.length ) {
					changes.appendChild( el( 'p', null, t.noChanges ) );
					return;
				}
				var ul2 = el( 'ul', 'inqw-detail__links' );
				list.forEach( function ( c ) {
					var li = el( 'li' );
					li.appendChild( el( 'span', null, date( c.created_at ) + ': ' + c.summary + ' ' ) );
					if ( c.affects_monitoring ) {
						li.appendChild( badge( t.mayAffect, 'warning' ) );
					}
					ul2.appendChild( li );
				} );
				changes.appendChild( ul2 );
			} ).catch( function () {
				changes.appendChild( el( 'p', null, t.loadError ) );
			} );
			var mon = el( 'div', 'inqw-detail__section' );
			els.dialogBody.appendChild( mon );
			window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + id + '/monitoring' } ).then( function ( st ) {
				renderMonitoring( mon, id, st );
			} ).catch( function () {
				mon.appendChild( el( 'p', null, t.loadError ) );
			} );
			var flowsBox = el( 'div', 'inqw-detail__section' );
			els.dialogBody.appendChild( flowsBox );
			detailHooks.forEach( function ( hook ) {
				hook( flowsBox, id, { el: el, badge: badge, showNotice: showNotice, canManage: !! cfg.canManage } );
			} );
			var pages = el( 'div', 'inqw-detail__section' );
			pages.appendChild( el( 'h3', 'inqw-detail__heading', t.dAvail ) );
			els.dialogBody.appendChild( pages );
			window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + id + '/availability' } ).then( function ( av ) {
				if ( ! av.pages.length ) {
					pages.appendChild( el( 'p', null, t.noPageChecks ) );
					return;
				}
				var ulp = el( 'ul', 'inqw-detail__links' );
				av.pages.forEach( function ( p ) {
					var li = el( 'li' );
					var kind = 'ok' === p.category ? 'success' : ( 'skipped' === p.category ? '' : ( 'slow' === p.category || 'redirected' === p.category ? 'warning' : 'danger' ) );
					li.appendChild( badge( ( t.cat && t.cat[ p.category ] ) || p.category, kind ) );
					li.appendChild( document.createTextNode( ' ' + p.url.replace( /^https?:\/\//, '' ) + ( p.http_status ? ' · HTTP ' + p.http_status : '' ) + ( p.response_ms ? ' · ' + fmt( t.ms, p.response_ms ) : '' ) ) );
					li.appendChild( el( 'br' ) );
					li.appendChild( el( 'span', 'inqw-note__meta', p.advice ) );
					ulp.appendChild( li );
				} );
				pages.appendChild( ulp );
			} ).catch( function () {
				pages.appendChild( el( 'p', null, t.loadError ) );
			} );
			var mail = el( 'div', 'inqw-detail__section' );
			mail.appendChild( el( 'h3', 'inqw-detail__heading', t.dEmail ) );
			els.dialogBody.appendChild( mail );
			window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + id + '/email-config' } ).then( function ( m ) {
				if ( ! m.supported ) {
					mail.appendChild( el( 'p', null, m.reason ) );
					return;
				}
				mail.appendChild( el( 'p', 'inqw-note__meta', fmt( t.emailSummary, m.summary.pass, m.summary.warn, m.summary.fail ) ) );
				var ulm = el( 'ul', 'inqw-detail__links' );
				m.items.forEach( function ( i ) {
					var li = el( 'li' );
					li.appendChild( badge( { pass: t.chPass, warn: t.chWarn, fail: t.emailProblem }[ i.status ] || i.status, { pass: 'success', warn: 'warning', fail: 'danger' }[ i.status ] || '' ) );
					li.appendChild( document.createTextNode( ' ' + i.title + ': ' + i.message ) );
					ulm.appendChild( li );
				} );
				mail.appendChild( ulm );
			} ).catch( function () {
				mail.appendChild( el( 'p', null, t.loadError ) );
			} );
			var own = el( 'div', 'inqw-detail__section' );
			own.appendChild( el( 'h3', 'inqw-detail__heading', t.dOwner ) );
			els.dialogBody.appendChild( own );
			Promise.all( [ window.wp.apiFetch( { path: '/inquiry-warden/v1/alerts/assignees' } ), window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + id + '/alert-owner' } ) ] ).then( function ( r ) {
				var sel = el( 'select', 'inqw-field__control' );
				sel.setAttribute( 'data-inqw', 'alert-owner' );
				var o0 = el( 'option', null, t.ownerNone );
				o0.value = '';
				sel.appendChild( o0 );
				r[ 0 ].forEach( function ( u ) {
					var o = el( 'option', null, u.name );
					o.value = String( u.id );
					if ( r[ 1 ].user_id === u.id ) {
						o.selected = true;
					}
					sel.appendChild( o );
				} );
				sel.disabled = ! cfg.canManage;
				sel.addEventListener( 'change', function () {
					window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + id + '/alert-owner', method: 'POST', data: { user_id: sel.value ? parseInt( sel.value, 10 ) : null } } ).then( function () {
						note.textContent = t.ownerSaved;
					} );
				} );
				own.appendChild( sel );
				var note = el( 'p', 'inqw-note__meta', t.ownerHelp );
				own.appendChild( note );
			} ).catch( function () {
				own.appendChild( el( 'p', null, t.loadError ) );
			} );
			var mev = el( 'div', 'inqw-detail__section' );
			mev.appendChild( el( 'h3', 'inqw-detail__heading', t.dMailEvents ) );
			els.dialogBody.appendChild( mev );
			window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + id + '/mail-status' } ).then( function ( ms ) {
				var line = el( 'p', 'inqw-note__meta' );
				line.setAttribute( 'data-inqw', 'mail-status' );
				line.appendChild( badge( t.mstat[ ms.status ] || ms.status, { ok: 'success', failing: 'danger', missing: 'danger' }[ ms.status ] || '' ) );
				line.appendChild( document.createTextNode( ' ' + ( 'missing' === ms.status ? fmt( t.mstatMissing, ms.missing_7d ) : ( 'failing' === ms.status ? fmt( t.mstatFailing, ms.failed_24h ) : '' ) ) ) );
				mev.insertBefore( line, mev.children[ 1 ] || null );
			} ).catch( function () {} );
			window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + id + '/mail-events?per_page=5' } ).then( function ( d ) {
				mev.appendChild( el( 'p', 'inqw-note__meta', fmt( t.mailCounts, d.counts.ok_30d, d.counts.failed_30d ) ) );
				if ( ! d.events.length ) {
					mev.appendChild( el( 'p', null, t.mailNone ) );
					return;
				}
				var ulx = el( 'ul', 'inqw-detail__links' );
				d.events.forEach( function ( e ) {
					var li = el( 'li' );
					li.appendChild( badge( 'handed_off' === e.status ? t.mailOk : t.mailFailed, 'handed_off' === e.status ? 'success' : 'danger' ) );
					li.appendChild( document.createTextNode( ' ' + date( e.created_at ) + ( e.recipient ? ' · ' + e.recipient : '' ) + ( 'failed' === e.status ? ' · ' + e.advice + ( e.error ? ' (' + e.error + ')' : '' ) : '' ) ) );
					ulx.appendChild( li );
				} );
				mev.appendChild( ulx );
			} ).catch( function () {
				mev.appendChild( el( 'p', null, t.loadError ) );
			} );
			var prot = el( 'div', 'inqw-detail__section' );
			prot.appendChild( el( 'h3', 'inqw-detail__heading', t.dProtect ) );
			els.dialogBody.appendChild( prot );
			window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + id + '/protection' } ).then( function ( pr ) {
				var ulc = el( 'ul', 'inqw-detail__links' );
				var li0 = el( 'li' );
				li0.appendChild( el( 'strong', null, t.protConfigured + ' ' ) );
				li0.appendChild( document.createTextNode( pr.configured.length ? pr.configured.map( function ( c ) { return c.label; } ).join( ', ' ) : t.protNone ) );
				ulc.appendChild( li0 );
				var li1 = el( 'li' );
				li1.appendChild( el( 'strong', null, t.protSeen + ' ' ) );
				if ( ! pr.run_id ) {
					li1.appendChild( document.createTextNode( t.protNotTested ) );
				} else if ( ! pr.seen.length ) {
					li1.appendChild( document.createTextNode( t.protNone ) );
				} else {
					pr.seen.forEach( function ( s ) {
						li1.appendChild( badge( s.label + ( false === s.loaded ? ' · ' + t.protNotLoaded : '' ), false === s.loaded ? 'danger' : 'success' ) );
						li1.appendChild( document.createTextNode( ' ' ) );
					} );
				}
				ulc.appendChild( li1 );
				prot.appendChild( ulc );
			} ).catch( function () {
				prot.appendChild( el( 'p', null, t.loadError ) );
			} );
			var tests = el( 'div', 'inqw-detail__section' );
			tests.appendChild( el( 'h3', 'inqw-detail__heading', t.dTests ) );
			els.dialogBody.appendChild( tests );
			window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + id + '/tests?per_page=5' } ).then( function ( runs ) {
				if ( ! runs.length ) {
					tests.appendChild( el( 'p', null, t.noTests ) );
					return;
				}
				var ul3 = el( 'ul', 'inqw-detail__links' );
				runs.forEach( function ( r ) {
					var li = el( 'li' );
					li.appendChild( document.createTextNode( date( r.finished_at || r.started_at ) + ' · ' ) );
					li.appendChild( runBadge( r.status ) );
					if ( r.trigger && r.trigger.label ) {
						li.appendChild( document.createTextNode( ' ' + r.trigger.label + ' ' ) );
						if ( r.regressed ) {
							li.appendChild( badge( t.brokeAfter, 'danger' ) );
						}
					}
					if ( r.confirmation && t.conf[ r.confirmation ] ) {
						li.appendChild( document.createTextNode( ' ' ) );
						li.appendChild( badge( t.conf[ r.confirmation ], 'confirmed' === r.confirmation ? 'danger' : ( 'transient' === r.confirmation ? 'success' : '' ) ) );
					}
					li.appendChild( document.createTextNode( ' ' ) );
					var v = el( 'button', 'inqw-button inqw-button--link', t.viewTest );
					v.type = 'button';
					v.addEventListener( 'click', function () {
						showRun( r.id, v );
					} );
					li.appendChild( v );
					ul3.appendChild( li );
				} );
				tests.appendChild( ul3 );
				var all = el( 'button', 'inqw-button', t.histViewAll );
				all.type = 'button';
				all.addEventListener( 'click', function () {
					showHistory( id, trigger );
				} );
				tests.appendChild( all );
			} ).catch( function () {
				tests.appendChild( el( 'p', null, t.loadError ) );
			} );
		} ).catch( function () {
			els.dialogBody.textContent = t.loadError;
		} );
	}

	els.dialogClose.addEventListener( 'click', function () {
		els.dialog.close();
	} );
	els.dialog.addEventListener( 'click', function ( e ) {
		if ( e.target === els.dialog ) {
			els.dialog.close();
		}
	} );
	els.dialog.addEventListener( 'close', function () {
		if ( testDirty ) {
			testDirty = false;
			load();
		}
		if ( lastFocus && document.body.contains( lastFocus ) ) {
			lastFocus.focus();
		}
	} );

	/* ---------- events ---------- */
	var debounceTimer;
	els.filters.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
	} );
	searchInput.addEventListener( 'input', function () {
		window.clearTimeout( debounceTimer );
		debounceTimer = window.setTimeout( function () {
			state.search = searchInput.value.trim();
			state.page = 1;
			load();
		}, 250 );
	} );
	builderSelect.addEventListener( 'change', function () {
		state.builder = builderSelect.value;
		state.page = 1;
		load();
	} );
	statusSelect.addEventListener( 'change', function () {
		state.status = statusSelect.value;
		state.page = 1;
		load();
	} );
	els.clear.addEventListener( 'click', function () {
		searchInput.value = '';
		builderSelect.value = '';
		statusSelect.value = '';
		state.search = '';
		state.builder = '';
		state.status = '';
		state.page = 1;
		load();
	} );
	els.prev.addEventListener( 'click', function () {
		if ( state.page > 1 ) {
			state.page--;
			load();
		}
	} );
	els.next.addEventListener( 'click', function () {
		state.page++;
		load();
	} );
	els.table.querySelectorAll( '[data-sort]' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var key = btn.getAttribute( 'data-sort' );
			if ( state.orderby === key ) {
				state.order = 'asc' === state.order ? 'desc' : 'asc';
			} else {
				state.orderby = key;
				state.order = 'asc';
			}
			state.page = 1;
			load();
		} );
	} );

	if ( els.rescan ) {
		els.rescan.addEventListener( 'click', function () {
			els.rescan.disabled = true;
			els.rescan.classList.add( 'inqw-button--loading' );
			els.rescan.textContent = t.rescanning;
			els.notice.textContent = '';
			window.wp.apiFetch( { path: '/inquiry-warden/v1/discovery/run', method: 'POST' } )
				.then( function ( r ) {
					showNotice( 'success', fmt( t.rescanDone, r.created, r.updated, r.deleted ) );
					load();
					loadBuilders();
				} )
				.catch( function () {
					showNotice( 'error', t.rescanError );
				} )
				.finally( function () {
					els.rescan.disabled = false;
					els.rescan.classList.remove( 'inqw-button--loading' );
					els.rescan.textContent = t.rescan;
				} );
		} );
	}

	/* ---------- init ---------- */
	Object.keys( cfg.builders ).forEach( function ( slug ) {
		var o = el( 'option', null, cfg.builders[ slug ] );
		o.value = slug;
		builderSelect.appendChild( o );
	} );
	var init = new URLSearchParams( window.location.search );
	state.search = ( init.get( 'search' ) || '' ).slice( 0, 200 );
	state.builder = init.get( 'builder' ) || '';
	state.status = init.get( 'status' ) || '';
	state.orderby = init.get( 'orderby' ) || 'name';
	state.order = 'desc' === init.get( 'order' ) ? 'desc' : 'asc';
	state.page = Math.max( 1, parseInt( init.get( 'paged' ) || '1', 10 ) || 1 );
	searchInput.value = state.search;
	builderSelect.value = state.builder;
	statusSelect.value = state.status;
	loadBuilders();
	load();
	var openId = parseInt( init.get( 'form' ) || '0', 10 );
	if ( openId > 0 ) {
		openDetails( openId, null );
	}
}() );
