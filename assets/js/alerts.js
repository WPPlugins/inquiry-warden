/**
 * Inquiry Warden: Alerts screen. Plain JavaScript; textContent only.
 */
( function () {
	'use strict';

	var cfg = window.INQW_ALERTS || { i18n: {}, urls: {} };
	var t = cfg.i18n;
	var root = document.querySelector( '[data-inqw="app"]' );
	if ( ! root || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	var list = root.querySelector( '[data-inqw="list"]' );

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
		return iso ? window.INQW_UI.fmtDate( new Date( iso ), { dateStyle: 'medium', timeStyle: 'short' } ) : '';
	}
	function badge( text, kind ) {
		return el( 'span', 'inqw-badge' + ( kind ? ' inqw-badge--' + kind : '' ), text );
	}
	function mailText( d ) {
		var m = d && d.email;
		if ( ! m ) {
			return '';
		}
		if ( 'ok' === m.status ) {
			return t.mailOk;
		}
		if ( 'failed' === m.status ) {
			return t.mailFailed;
		}
		if ( 'quiet_hours' === m.reason ) {
			return t.held.replace( '%s', m.until ? window.INQW_UI.fmtDate( new Date( m.until ), { timeStyle: 'short' } ) : '' );
		}
		return 'rate_limit' === m.reason ? t.mailSkipLimit : t.mailSkipOff;
	}

	var status = 'open';
	function dur( s ) {
		return null === s ? '' : ( s >= 3600 ? t.durHm.replace( '%1$d', Math.floor( s / 3600 ) ).replace( '%2$d', Math.floor( ( s % 3600 ) / 60 ) ) : t.durM.replace( '%d', Math.max( 1, Math.floor( s / 60 ) ) ) );
	}
	function render( items ) {
		list.textContent = '';
		if ( ! items.length ) {
			var e = el( 'div', 'inqw-empty' );
			var filtered = filters.kind || filters.severity || filters.from || filters.to;
			e.appendChild( el( 'h2', 'inqw-empty__title', filtered ? t.noMatch : ( 'open' === status ? t.emptyTitle : t.emptyResolved ) ) );
			e.appendChild( el( 'p', 'inqw-empty__text', ! filtered && 'open' === status ? t.emptyText : '' ) );
			list.appendChild( e );
			return;
		}
		var table = el( 'table', 'inqw-table' );
		var thead = el( 'thead', 'inqw-table__head' );
		var hr = el( 'tr' );
		[ t.critical, t.colForm, t.colProblem, t.colSince, 'open' === status ? t.colSeen : t.colLasted, t.colEmail, t.colOwner ].forEach( function ( h, i ) {
			var th = el( 'th', 'inqw-table__heading', 0 === i ? '' : h );
			th.scope = 'col';
			hr.appendChild( th );
		} );
		thead.appendChild( hr );
		table.appendChild( thead );
		var tb = el( 'tbody' );
		items.forEach( function ( a ) {
			var tr = el( 'tr', 'inqw-table__row' );
			var sev = el( 'td', 'inqw-table__cell' );
			sev.appendChild( badge( t[ a.severity ] || a.severity, { critical: 'danger', warning: 'warning' }[ a.severity ] || '' ) );
			tr.appendChild( sev );
			var f = el( 'td', 'inqw-table__cell' );
			var link = el( 'a', 'inqw-stats__link', a.form_name );
			link.href = cfg.urls.forms + '&form=' + encodeURIComponent( a.form_id );
			f.appendChild( link );
			tr.appendChild( f );
			var p = el( 'td', 'inqw-table__cell', a.title );
			p.appendChild( el( 'br' ) );
			p.appendChild( el( 'span', 'inqw-note__meta', a.message ) );
			tr.appendChild( p );
			tr.appendChild( el( 'td', 'inqw-table__cell', date( a.first_at ) ) );
			tr.appendChild( el( 'td', 'inqw-table__cell', 'resolved' === a.status ? dur( a.duration_seconds ) : String( a.occurrences ) ) );
			tr.appendChild( el( 'td', 'inqw-table__cell', mailText( a.delivery ) + ( a.recovery && a.recovery.email && 'ok' === a.recovery.email.status ? ' · ' + t.recoverySent : '' ) ) );
			var own = el( 'td', 'inqw-table__cell', a.assigned_name || t.unassigned );
			if ( a.escalation_level ) {
				own.appendChild( el( 'br' ) );
				own.appendChild( badge( t.escalated.replace( '%d', a.escalation_level ), 'danger' ) );
			}
			if ( a.acknowledged_at ) {
				own.appendChild( el( 'br' ) );
				own.appendChild( el( 'span', 'inqw-note__meta', t.ackedBy.replace( '%s', a.acknowledged_name ) ) );
			}
			if ( 'open' === a.status && cfg.canManage ) {
				own.appendChild( el( 'br' ) );
				var sel = el( 'select', 'inqw-field__control' );
				sel.setAttribute( 'data-inqw', 'assignee' );
				var o0 = el( 'option', null, t.chooseUser );
				o0.value = '';
				sel.appendChild( o0 );
				assignees.forEach( function ( u ) {
					var o = el( 'option', null, u.name );
					o.value = String( u.id );
					if ( a.assigned_to === u.id ) {
						o.selected = true;
					}
					sel.appendChild( o );
				} );
				own.appendChild( sel );
				var bAssign = el( 'button', 'inqw-button', t.assign );
				bAssign.type = 'button';
				bAssign.addEventListener( 'click', function () {
					window.wp.apiFetch( { path: '/inquiry-warden/v1/alerts/' + a.id + '/assign', method: 'POST', data: { user_id: sel.value ? parseInt( sel.value, 10 ) : null } } ).then( load ).catch( function () {
						list.appendChild( el( 'p', null, t.actionError ) );
					} );
				} );
				own.appendChild( bAssign );
				if ( ! a.acknowledged_at ) {
					var bAck = el( 'button', 'inqw-button', t.ack );
					bAck.type = 'button';
					bAck.addEventListener( 'click', function () {
						window.wp.apiFetch( { path: '/inquiry-warden/v1/alerts/' + a.id + '/acknowledge', method: 'POST' } ).then( load );
					} );
					own.appendChild( bAck );
				}
			}
			own.appendChild( el( 'br' ) );
			var hb = el( 'button', 'inqw-button inqw-button--link', t.history );
			hb.type = 'button';
			hb.addEventListener( 'click', function () {
				showHistory( a );
			} );
			own.appendChild( hb );
			own.appendChild( document.createTextNode( ' ' ) );
			var cb = el( 'button', 'inqw-button inqw-button--link', t.causes );
			cb.type = 'button';
			cb.setAttribute( 'data-inqw', 'causes' );
			cb.addEventListener( 'click', function () {
				showCauses( a );
			} );
			own.appendChild( cb );
			if ( 'open' === a.status ) {
				own.appendChild( document.createTextNode( ' ' ) );
				var nb = el( 'button', 'inqw-button inqw-button--link', t.nextSteps );
				nb.type = 'button';
				nb.setAttribute( 'data-inqw', 'next-steps' );
				nb.addEventListener( 'click', function () {
					showSteps( a );
				} );
				own.appendChild( nb );
			}
			tr.appendChild( own );
			tb.appendChild( tr );
		} );
		table.appendChild( tb );
		list.appendChild( table );
	}

	var assignees = [];
	var page = 1;
	var filters = { kind: '', severity: '', from: '', to: '' };
	function query() {
		var q = [ 'status=' + status, 'per_page=10', 'page=' + page ];
		Object.keys( filters ).forEach( function ( k ) {
			if ( filters[ k ] ) {
				q.push( k + '=' + encodeURIComponent( filters[ k ] ) );
			}
		} );
		return q;
	}
	function showHistory( a ) {
		var dlg = document.createElement( 'dialog' );
		dlg.className = 'inqw-modal';
		var head = el( 'div', 'inqw-modal__header' );
		head.appendChild( el( 'h2', 'inqw-modal__title', t.historyTitle ) );
		var cl = el( 'button', 'inqw-button', t.close );
		cl.type = 'button';
		cl.addEventListener( 'click', function () {
			dlg.close();
		} );
		head.appendChild( cl );
		var wrap = el( 'div', 'inqw-modal__wrapper' );
		wrap.appendChild( head );
		var body = el( 'div', 'inqw-modal__body' );
		body.appendChild( window.INQW_UI.loader( 'lg' ) );
		body.setAttribute( 'data-inqw', 'history-body' );
		wrap.appendChild( body );
		dlg.appendChild( wrap );
		dlg.addEventListener( 'close', function () {
			dlg.remove();
		} );
		root.appendChild( dlg ); // inside .inqw-app so the CSS variables apply
		dlg.showModal();
		window.wp.apiFetch( { path: '/inquiry-warden/v1/alerts/' + a.id + '/history' } ).then( function ( rows ) {
			body.textContent = '';
			body.appendChild( el( 'p', 'inqw-note__meta', a.title ) );
			var ul = el( 'ul', 'inqw-detail__links' );
			rows.forEach( function ( r ) {
				var li = el( 'li' );
				li.appendChild( badge( t.ev[ r.event ] || r.event, { opened: 'danger', resolved: 'success', escalated: 'warning' }[ r.event ] || '' ) );
				li.appendChild( document.createTextNode( ' ' + date( r.at ) + ( r.user_name ? ' · ' + r.user_name : '' ) + ( r.detail ? ' · ' + r.detail : '' ) ) );
				ul.appendChild( li );
			} );
			body.appendChild( ul );
		} ).catch( function () {
			body.textContent = t.loadError;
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
	function changesList( c ) {
		var sec = el( 'section', 'inqw-causes__problem' );
		sec.setAttribute( 'data-inqw', 'changes' );
		sec.appendChild( el( 'h3', 'inqw-causes__heading', t.changesTitle ) );
		if ( ! c.candidates.length ) {
			sec.appendChild( el( 'p', null, c.failing_since ? t.changesNone : t.changesNotFailing ) );
			return sec;
		}
		if ( c.sitewide ) {
			sec.appendChild( el( 'p', 'inqw-causes__meta', t.changesSitewide ) );
		}
		c.pairs.forEach( function ( p ) {
			sec.appendChild( el( 'p', 'inqw-causes__meta', t.changesPair.replace( '%1$s', p.a ).replace( '%2$s', p.b ).replace( '%3$d', p.minutes_apart ) ) );
		} );
		c.candidates.forEach( function ( x ) {
			var item = el( 'article', 'inqw-causes__cause' );
			var head = el( 'div', 'inqw-causes__title', x.label + ': ' + x.name + ( x.version ? ' ' + x.version : '' ) + ' ' );
			head.appendChild( el( 'span', 'inqw-badge' + ( 'high' === x.likelihood ? ' inqw-badge--danger' : ( 'medium' === x.likelihood ? ' inqw-badge--warning' : '' ) ), t.likelihood[ x.likelihood ] ) );
			item.appendChild( head );
			var ul = el( 'ul', 'inqw-causes__list inqw-causes__list--bullets' );
			x.reasons.forEach( function ( r ) {
				ul.appendChild( el( 'li', null, r ) );
			} );
			item.appendChild( ul );
			sec.appendChild( item );
		} );
		return sec;
	}
	function showSteps( a ) {
		var dlg = document.createElement( 'dialog' );
		dlg.className = 'inqw-modal';
		var head = el( 'div', 'inqw-modal__header' );
		head.appendChild( el( 'h2', 'inqw-modal__title', t.stepsTitle ) );
		var cl = el( 'button', 'inqw-button', t.close );
		cl.type = 'button';
		cl.addEventListener( 'click', function () {
			dlg.close();
		} );
		head.appendChild( cl );
		dlg.appendChild( head );
		var body = el( 'div', 'inqw-modal__body' );
		body.appendChild( window.INQW_UI.loader( 'lg' ) );
		body.setAttribute( 'data-inqw', 'steps-body' );
		dlg.appendChild( body );
		dlg.addEventListener( 'close', function () {
			dlg.remove();
		} );
		root.appendChild( dlg );
		dlg.showModal();
		window.wp.apiFetch( { path: '/inquiry-warden/v1/alerts/' + a.id + '/next-steps' } ).then( function ( r ) {
			body.textContent = '';
			var ol = el( 'ol', 'inqw-causes__list' );
			r.steps.forEach( function ( s ) {
				var li = el( 'li', 'inqw-causes__cause' );
				li.setAttribute( 'data-step', s.id );
				li.appendChild( el( 'div', 'inqw-causes__title', s.title ) );
				li.appendChild( el( 'p', 'inqw-causes__meta', s.why ) );
				var res = el( 'p', 'inqw-causes__meta' );
				res.setAttribute( 'role', 'status' );
				if ( 'link' === s.type ) {
					var ln = el( 'a', 'inqw-button', t.stepOpen );
					ln.href = s.url;
					li.appendChild( ln );
				} else {
					var b = el( 'button', 'inqw-button inqw-button--primary', t.stepRun );
					b.type = 'button';
					b.addEventListener( 'click', function () {
						b.disabled = true;
						res.textContent = t.stepRunning;
						window.wp.apiFetch( { path: '/inquiry-warden/v1/alerts/' + a.id + '/next-steps/' + s.action, method: 'POST' } ).then( function ( o ) {
							if ( 'retest' === o.action ) {
								res.textContent = ( t.resStatus[ o.status ] || o.status ) + ( o.alert_closed ? ' ' + t.stepClosed : ' ' + t.stepStillOpen );
								if ( o.alert_closed ) {
									load();
								}
							} else {
								res.textContent = t.stepRescanned;
							}
							b.disabled = false;
						} ).catch( function ( e ) {
							res.textContent = ( e && e.message ) ? e.message : t.loadError;
							b.disabled = false;
						} );
					} );
					li.appendChild( b );
				}
				li.appendChild( res );
				ol.appendChild( li );
			} );
			body.appendChild( ol );
		} ).catch( function () {
			body.textContent = t.loadError;
		} );
	}
	function showCauses( a ) {
		var dlg = document.createElement( 'dialog' );
		dlg.className = 'inqw-modal';
		var head = el( 'div', 'inqw-modal__header' );
		head.appendChild( el( 'h2', 'inqw-modal__title', t.causesTitle ) );
		var cl = el( 'button', 'inqw-button', t.close );
		cl.type = 'button';
		cl.addEventListener( 'click', function () {
			dlg.close();
		} );
		head.appendChild( cl );
		dlg.appendChild( head );
		var body = el( 'div', 'inqw-modal__body' );
		body.appendChild( window.INQW_UI.loader( 'lg' ) );
		body.setAttribute( 'data-inqw', 'causes-body' );
		dlg.appendChild( body );
		dlg.addEventListener( 'close', function () {
			dlg.remove();
		} );
		root.appendChild( dlg );
		dlg.showModal();
		window.wp.apiFetch( { path: '/inquiry-warden/v1/alerts/' + a.id + '/causes' } ).then( function ( r ) {
			body.textContent = '';
			body.appendChild( causeList( r.problems ) );
			if ( 'test_failure' === a.kind ) {
				window.wp.apiFetch( { path: '/inquiry-warden/v1/forms/' + a.form_id + '/conflicts' } ).then( function ( c ) {
					body.appendChild( changesList( c ) );
				} ).catch( function () {} );
			}
		} ).catch( function () {
			body.textContent = t.loadError;
		} );
	}
	function pager( total ) {
		var pages = Math.max( 1, Math.ceil( total / 10 ) );
		if ( pages <= 1 ) {
			return;
		}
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
	function load() {
		window.wp.apiFetch( { path: '/inquiry-warden/v1/alerts?' + query().join( '&' ), parse: false } ).then( function ( resp ) {
			var total = parseInt( resp.headers.get( 'X-WP-Total' ) || '0', 10 );
			return resp.json().then( function ( items ) {
				render( items );
				pager( total );
				var csv = root.querySelector( '[data-inqw="csv"]' );
				if ( csv ) {
					var u = cfg.csvBase + '&status=' + status;
					Object.keys( filters ).forEach( function ( k ) {
						if ( filters[ k ] ) {
							u += '&' + k + '=' + encodeURIComponent( filters[ k ] );
						}
					} );
					csv.href = u;
				}
			} );
		} ).catch( function () {
			list.textContent = t.loadError;
		} );
	}
	( function buildFilters() {
		var bar = root.querySelector( '[data-inqw="filters"]' );
		if ( ! bar ) {
			return;
		}
		function field( label, ctl ) {
			var w = el( 'div', 'inqw-field' );
			w.appendChild( el( 'label', 'inqw-field__label', label ) );
			w.appendChild( ctl );
			bar.appendChild( w );
		}
		function select( name, opts ) {
			var s = el( 'select', 'inqw-field__control' );
			s.name = name;
			var o0 = el( 'option', null, t.fAny );
			o0.value = '';
			s.appendChild( o0 );
			Object.keys( opts ).forEach( function ( k ) {
				var o = el( 'option', null, opts[ k ] );
				o.value = k;
				s.appendChild( o );
			} );
			s.addEventListener( 'change', function () {
				filters[ name ] = s.value;
				page = 1;
				load();
			} );
			return s;
		}
		function date_( name ) {
			var i = el( 'input', 'inqw-field__control' );
			i.type = 'date';
			i.name = name;
			i.addEventListener( 'change', function () {
				filters[ name ] = i.value;
				page = 1;
				load();
			} );
			return i;
		}
		field( t.fKind, select( 'kind', t.kinds ) );
		field( t.fSeverity, select( 'severity', { critical: t.critical, warning: t.warning, info: t.info } ) );
		field( t.fFrom, date_( 'from' ) );
		field( t.fTo, date_( 'to' ) );
		var csv = el( 'a', 'inqw-button', t.csv );
		csv.href = cfg.csvBase;
		csv.setAttribute( 'data-inqw', 'csv' );
		bar.appendChild( csv );
	}() );
	var tabs = root.querySelector( '[data-inqw="tabs"]' );
	[ [ 'open', t.tabOpen ], [ 'resolved', t.tabResolved ], [ 'all', t.tabAll ] ].forEach( function ( x ) {
		var b = el( 'button', 'inqw-segmented__item', x[ 1 ] );
		b.type = 'button';
		b.setAttribute( 'aria-pressed', x[ 0 ] === status ? 'true' : 'false' );
		b.addEventListener( 'click', function () {
			status = x[ 0 ];
			page = 1;
			tabs.querySelectorAll( 'button' ).forEach( function ( o ) {
				o.setAttribute( 'aria-pressed', o === b ? 'true' : 'false' );
			} );
			load();
		} );
		tabs.appendChild( b );
	} );
	window.wp.apiFetch( { path: '/inquiry-warden/v1/alerts/assignees' } ).then( function ( u ) {
		assignees = u;
	} ).catch( function () {} ).finally( load );
}() );
