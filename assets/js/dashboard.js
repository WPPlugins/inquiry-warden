/**
 * Inquiry Warden: Overview screen. Plain JavaScript; textContent only.
 */
( function () {
	'use strict';

	var cfg = window.INQW_DASHBOARD || { i18n: {}, urls: {} };
	var t = cfg.i18n;
	var root = document.querySelector( '[data-inqw="app"]' );
	if ( ! root || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	var content = root.querySelector( '[data-inqw="content"]' );
	var refreshBtn = root.querySelector( '[data-inqw="refresh"]' );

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
	function fmt( tpl ) {
		var a = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return tpl.replace( /%(\d+\$)?[ds]/g, function ( m, p ) {
			return String( a[ p ? parseInt( p, 10 ) - 1 : i++ ] );
		} );
	}
	function date( iso ) {
		return iso ? window.INQW_UI.fmtDate( new Date( iso ), { dateStyle: 'medium', timeStyle: 'short' } ) : '';
	}
	function badge( text, kind ) {
		return el( 'span', 'inqw-badge' + ( kind ? ' inqw-badge--' + kind : '' ), text );
	}
	function formLink( id, name ) {
		var a = el( 'a', 'inqw-stats__link', name );
		a.href = cfg.urls.forms + '&form=' + encodeURIComponent( id );
		return a;
	}
	function tile( kind, label, value, text ) {
		var box = el( 'div', 'inqw-stats__tile' + ( kind ? ' inqw-stats__tile--' + kind : '' ) );
		box.appendChild( el( 'span', 'inqw-stats__value', String( value ) ) );
		if ( window.INQW_UI ) {
			box.appendChild( window.INQW_UI.tileIcon( kind ) );
		}
		box.appendChild( el( 'span', 'inqw-stats__label', label ) );
		if ( text ) {
			box.appendChild( el( 'span', 'inqw-stats__text', text ) );
		}
		return box;
	}
	function card( title ) {
		var c = el( 'section', 'inqw-app__card inqw-stats__card' );
		c.appendChild( el( 'h2', 'inqw-stats__heading', title ) );
		return c;
	}

	function render( d ) {
		content.textContent = '';
		if ( ! d.forms.active ) {
			var empty = el( 'div', 'inqw-app__card inqw-empty' );
			empty.appendChild( el( 'h2', 'inqw-empty__title', t.emptyTitle ) );
			empty.appendChild( el( 'p', 'inqw-empty__text', t.emptyText ) );
			content.appendChild( empty );
			return;
		}
		var tiles = el( 'div', 'inqw-stats__grid' );
		tiles.setAttribute( 'data-inqw', 'health-tiles' );
		tiles.appendChild( tile( 'success', t.tHealthy, d.forms.healthy ) );
		tiles.appendChild( tile( 'warning', t.tWarning, d.forms.warning ) );
		tiles.appendChild( tile( 'danger', t.tFailing, d.forms.failing ) );
		tiles.appendChild( tile( '', t.tUnknown, d.forms.unknown ) );
		content.appendChild( tiles );

		var info = el( 'div', 'inqw-stats__grid' );
		info.appendChild( tile( '', t.monitoring, d.monitoring.active, fmt( t.monText, d.monitoring.active, d.monitoring.paused, d.monitoring.off ) ) );
		info.appendChild( tile( '', t.submissions, d.submissions.today, fmt( t.subText, d.submissions.today, d.submissions.week, d.submissions.month ) ) );
		var cap = tile( d.capture.waiting ? 'danger' : '', t.capture, d.capture.waiting, d.capture.waiting ? fmt( t.captureText, d.capture.waiting ) : t.captureNone );
		if ( d.capture.waiting && cfg.canRecover ) {
			var rec = el( 'a', 'inqw-stats__link', t.openRecovery );
			rec.href = cfg.urls.recovery;
			cap.appendChild( rec );
		}
		info.appendChild( cap );
		if ( d.unsupported ) {
			info.appendChild( tile( 'warning', t.unsupported, d.unsupported ) );
		}
		content.appendChild( info );

		var att = card( t.attention );
		att.setAttribute( 'data-inqw', 'attention' );
		if ( ! d.attention.length ) {
			att.appendChild( el( 'p', 'inqw-stats__text', t.allGood ) );
		} else {
			var ul = el( 'ul', 'inqw-stats__list' );
			d.attention.forEach( function ( a ) {
				var li = el( 'li', 'inqw-stats__item' );
				li.appendChild( badge( { failing: t.tFailing, warning: t.tWarning, unknown: t.tUnknown }[ a.health ] || a.health, { failing: 'danger', warning: 'warning' }[ a.health ] || '' ) );
				li.appendChild( document.createTextNode( ' ' ) );
				li.appendChild( formLink( a.form_id, a.name ) );
				li.appendChild( el( 'span', 'inqw-stats__text', ' ' + ( t.reasons[ a.reason ] || '' ) + ( a.at ? ' (' + date( a.at ) + ')' : '' ) ) );
				ul.appendChild( li );
			} );
			att.appendChild( ul );
		}
		content.appendChild( att );

		var rc = card( t.recent );
		rc.setAttribute( 'data-inqw', 'recent' );
		if ( ! d.recent.length ) {
			rc.appendChild( el( 'p', 'inqw-stats__text', t.noRecent ) );
		} else {
			var ul2 = el( 'ul', 'inqw-stats__list' );
			d.recent.forEach( function ( r ) {
				var li = el( 'li', 'inqw-stats__item' );
				li.appendChild( badge( t.results[ r.status ] || r.status, { passed: 'success', warning: 'warning', failed: 'danger' }[ r.status ] || '' ) );
				li.appendChild( document.createTextNode( ' ' ) );
				li.appendChild( formLink( r.form_id, r.form_name ) );
				li.appendChild( el( 'span', 'inqw-stats__text', ' · ' + ( 'browser' === r.engine ? t.engineBrowser : t.engineBasic ) + ' · ' + date( r.at ) ) );
				ul2.appendChild( li );
			} );
			rc.appendChild( ul2 );
		}
		var all = el( 'a', 'inqw-button', t.allForms );
		all.href = cfg.urls.forms;
		rc.appendChild( all );
		content.appendChild( rc );
	}

	function load() {
		refreshBtn.disabled = true;
		window.wp.apiFetch( { path: '/inquiry-warden/v1/dashboard' } ).then( render ).catch( function () {
			content.textContent = '';
			var box = el( 'div', 'inqw-notice inqw-notice--error' );
			box.appendChild( el( 'p', 'inqw-notice__text', t.loadError ) );
			content.appendChild( box );
		} ).finally( function () {
			refreshBtn.disabled = false;
		} );
	}
	var scoreBox = root.querySelector( '[data-inqw="healthscore"]' );
	function loadScore() {
		if ( ! scoreBox ) {
			return;
		}
		window.wp.apiFetch( { path: '/inquiry-warden/v1/diagnostics/health-score' } ).then( function ( s ) {
			scoreBox.textContent = '';
			scoreBox.appendChild( el( 'h2', 'inqw-stats__heading', t.scoreTitle ) );
			if ( null === s.score ) {
				scoreBox.appendChild( el( 'p', 'inqw-stats__text', t.scoreNone ) );
				return;
			}
			var top = el( 'div', 'inqw-stats__grid' );
			top.appendChild( tile( 'good' === s.grade || 'excellent' === s.grade ? 'success' : ( 'attention' === s.grade ? 'warning' : 'danger' ), t.grades[ s.grade ], s.score, fmt( t.scoreForms, s.forms_scored, s.forms_total ) ) );
			scoreBox.appendChild( top );
			scoreBox.appendChild( el( 'h3', 'inqw-stats__subheading', t.scoreWeak ) );
			var ul = el( 'ul', 'inqw-stats__list' );
			s.weakest.forEach( function ( w ) {
				var li = el( 'li', 'inqw-stats__item' );
				li.appendChild( formLink( w.form_id, w.name ) );
				li.appendChild( document.createTextNode( ' ' ) );
				li.appendChild( badge( String( w.score ) + ' · ' + t.grades[ w.grade ], 'excellent' === w.grade || 'good' === w.grade ? 'success' : ( 'attention' === w.grade ? 'warning' : 'danger' ) ) );
				if ( w.reason ) {
					li.appendChild( el( 'span', 'inqw-stats__text', ' ' + w.reason ) );
				}
				ul.appendChild( li );
			} );
			scoreBox.appendChild( ul );
		} ).catch( function () {
			scoreBox.textContent = t.loadError;
		} );
	}
	refreshBtn.addEventListener( 'click', function () {
		load();
		loadScore();
	} );
	load();
	loadScore();
	/* ---------- email delivery report (Feature 40) ---------- */
	var mr = root.querySelector( '[data-inqw="mailreport"]' );
	if ( mr ) {
		var mrDays = mr.querySelector( '[data-inqw="mailreport-days"]' );
		var mrBody = mr.querySelector( '[data-inqw="mailreport-body"]' );
		var loadReport = function () {
			window.wp.apiFetch( { path: '/inquiry-warden/v1/reports/email?days=' + encodeURIComponent( mrDays.value ) } ).then( function ( r ) {
				mrBody.textContent = '';
				var tt = r.totals;
				if ( ! r.forms.length ) {
					mrBody.appendChild( el( 'p', 'inqw-stats__text', t.mrNone ) );
					return;
				}
				mrBody.appendChild( el( 'p', null, fmt( t.mrTotals, tt.submissions, tt.handed_off, tt.failed, tt.missing ) ) );
				mrBody.appendChild( el( 'p', 'inqw-stats__text', fmt( t.mrTests, tt.mail_tests, tt.mail_tests_accepted, tt.mail_tests_confirmed ) ) );
				var table = el( 'table', 'inqw-table' );
				var head = el( 'tr' );
				[ t.mrForm, t.mrSubs, t.mrOk, t.mrFailed, t.mrMissing ].forEach( function ( h ) {
					var th = el( 'th', 'inqw-table__heading', h );
					th.scope = 'col';
					head.appendChild( th );
				} );
				table.appendChild( el( 'thead' ) ).appendChild( head );
				var tb = el( 'tbody' );
				r.forms.forEach( function ( f ) {
					var tr = el( 'tr', 'inqw-table__row' );
					[ f.name, f.submissions, f.handed_off, f.failed, f.missing ].forEach( function ( v ) {
						tr.appendChild( el( 'td', 'inqw-table__cell', String( v ) ) );
					} );
					tb.appendChild( tr );
				} );
				table.appendChild( tb );
				mrBody.appendChild( table );
				if ( r.reasons.length ) {
					mrBody.appendChild( el( 'p', 'inqw-stats__text', t.mrReasons + ' ' + r.reasons.map( function ( x ) { return x.label + ' (' + x.count + ')'; } ).join( ', ' ) ) );
				}
				var csv = el( 'a', 'inqw-button', t.mrCsv );
				csv.href = r.csv_url;
				mrBody.appendChild( csv );
			} ).catch( function () {
				mrBody.textContent = t.mrError;
			} );
		};
		mrDays.addEventListener( 'change', loadReport );
		loadReport();
	}
}() );
