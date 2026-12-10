/**
 * Inquiry Warden: Analytics screen (Features 56-60). Plain JavaScript; textContent only; charts are plain elements.
 */
( function () {
	'use strict';

	var cfg = window.INQW_ANALYTICS || { i18n: {}, urls: {} };
	var t = cfg.i18n;
	var root = document.querySelector( '[data-inqw="app"]' );
	if ( ! root || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	var bar = root.querySelector( '[data-inqw="filters"]' );
	var content = root.querySelector( '[data-inqw="content"]' );
	var state = { days: '30', form_id: '' };
	var sections = [];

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
	function card( title ) {
		var c = el( 'section', 'inqw-app__card inqw-stats__card' );
		c.appendChild( el( 'h2', 'inqw-stats__heading', title ) );
		return c;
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
	/** Bars: items = [ { label, value } ]; every bar has an accessible text, height/width set through a CSS custom property. */
	function bars( items, cls ) {
		var max = Math.max.apply( null, items.map( function ( i ) {
			return i.value;
		} ).concat( [ 1 ] ) );
		var wrap = el( 'ol', 'inqw-chart ' + ( cls || '' ) );
		items.forEach( function ( i ) {
			var li = el( 'li', 'inqw-chart__item' );
			li.title = i.label + ': ' + i.value;
			var b = el( 'span', 'inqw-chart__bar' );
			b.style.setProperty( '--inqw-bar', ( 100 * i.value / max ).toFixed( 1 ) + '%' );
			li.appendChild( b );
			li.appendChild( el( 'span', 'inqw-chart__label', i.label ) );
			li.appendChild( el( 'span', 'inqw-chart__value', String( i.value ) ) );
			wrap.appendChild( li );
		} );
		return wrap;
	}
	function table( heads, rows ) {
		var tb = el( 'table', 'inqw-table' );
		var th = el( 'thead', 'inqw-table__head' );
		var hr = el( 'tr' );
		heads.forEach( function ( h ) {
			var c = el( 'th', 'inqw-table__heading', h );
			c.scope = 'col';
			hr.appendChild( c );
		} );
		th.appendChild( hr );
		tb.appendChild( th );
		var body = el( 'tbody' );
		rows.forEach( function ( r ) {
			var tr = el( 'tr', 'inqw-table__row' );
			r.forEach( function ( v ) {
				var td = el( 'td', 'inqw-table__cell' );
				if ( v instanceof Node ) {
					td.appendChild( v );
				} else {
					td.textContent = String( v );
				}
				tr.appendChild( td );
			} );
			body.appendChild( tr );
		} );
		tb.appendChild( body );
		return tb;
	}
	function listOf( map ) {
		var ul = el( 'ul', 'inqw-stats__list' );
		Object.keys( map ).forEach( function ( k ) {
			ul.appendChild( el( 'li', 'inqw-stats__item', k + ': ' + map[ k ] ) );
		} );
		return ul;
	}

	/* ---------- Feature 56: submissions ---------- */
	sections.push( {
		path: function () {
			return '/inquiry-warden/v1/analytics/submissions?days=' + state.days + ( state.form_id ? '&form_id=' + state.form_id : '' );
		},
		render: function ( d ) {
			var c = card( t.subsTitle );
			c.setAttribute( 'data-inqw', 'sec-submissions' );
			var grid = el( 'div', 'inqw-stats__grid' );
			grid.appendChild( tile( '', t.tTotal, d.total, fmt( t.prevWas, d.previous_total ) ) );
			grid.appendChild( tile( '', t.tAvg, d.avg_per_day ) );
			grid.appendChild( tile( null === d.change_pct ? '' : ( d.change_pct < 0 ? 'danger' : 'success' ), t.tChange, null === d.change_pct ? '—' : ( d.change_pct > 0 ? '+' : '' ) + d.change_pct + '%', null === d.change_pct ? t.noPrev : '' ) );
			grid.appendChild( tile( '', t.tPeak, null === d.peak_hour ? '—' : ( d.peak_hour < 10 ? '0' : '' ) + d.peak_hour + ':00' ) );
			c.appendChild( grid );
			if ( ! d.total ) {
				c.appendChild( el( 'p', 'inqw-stats__text', t.empty ) );
				c.appendChild( el( 'p', 'inqw-stats__text', fmt( t.zone, d.timezone ) ) );
				return c;
			}
			c.appendChild( el( 'h3', 'inqw-stats__subheading', t.daily ) );
			c.appendChild( bars( d.daily.map( function ( x ) {
				return { label: x.date.slice( 5 ), value: x.count };
			} ), 'inqw-chart--daily' ) );
			c.appendChild( el( 'h3', 'inqw-stats__subheading', t.byHour ) );
			c.appendChild( bars( d.by_hour.map( function ( v, h ) {
				return { label: ( h < 10 ? '0' : '' ) + h, value: v };
			} ), 'inqw-chart--hours' ) );
			c.appendChild( el( 'h3', 'inqw-stats__subheading', t.byWeekday ) );
			c.appendChild( bars( d.by_weekday.map( function ( v, w ) {
				return { label: t.weekdays[ w ], value: v };
			} ), 'inqw-chart--weekdays' ) );
			c.appendChild( el( 'h3', 'inqw-stats__subheading', t.topForms ) );
			c.appendChild( table( [ t.colForm, t.colCount, t.colShare ], d.by_form.map( function ( f ) {
				var a = el( 'a', 'inqw-stats__link', f.name );
				a.href = cfg.urls.forms + '&form=' + encodeURIComponent( f.form_id );
				return [ a, f.count, f.share + '%' ];
			} ) ) );
			c.appendChild( el( 'h3', 'inqw-stats__subheading', t.byStatus ) );
			c.appendChild( listOf( d.by_status ) );
			c.appendChild( el( 'h3', 'inqw-stats__subheading', t.byProc ) );
			c.appendChild( listOf( d.by_processing ) );
			c.appendChild( el( 'p', 'inqw-stats__text', fmt( t.zone, d.timezone ) ) );
			return c;
		}
	} );

	/* ---------- Feature 57: form failures ---------- */
	function dur( s ) {
		return null === s ? '—' : ( s >= 3600 ? fmt( t.durHm, Math.floor( s / 3600 ), Math.floor( ( s % 3600 ) / 60 ) ) : fmt( t.durM, Math.max( 1, Math.round( s / 60 ) ) ) );
	}
	sections.push( {
		path: function () {
			return '/inquiry-warden/v1/analytics/failures?days=' + state.days + ( state.form_id ? '&form_id=' + state.form_id : '' );
		},
		render: function ( d ) {
			var c = card( t.failTitle );
			c.setAttribute( 'data-inqw', 'sec-failures' );
			if ( ! d.runs ) {
				c.appendChild( el( 'p', 'inqw-stats__text', t.fNone ) );
				return c;
			}
			var grid = el( 'div', 'inqw-stats__grid' );
			grid.appendChild( tile( d.failed ? 'danger' : 'success', t.fRate, d.failure_rate_pct + '%', fmt( t.fRuns, d.failed, d.runs ) ) );
			grid.appendChild( tile( '', t.colFailed, String( d.failed ), fmt( t.fPrev, d.previous_failed ) ) );
			grid.appendChild( tile( d.outages.open ? 'danger' : '', t.fOutages, d.outages.count, d.outages.open ? fmt( t.fOpen, d.outages.open ) : '' ) );
			grid.appendChild( tile( '', t.fMttr, dur( d.outages.mean_seconds ), null === d.outages.longest_seconds ? '' : fmt( t.fLongest, dur( d.outages.longest_seconds ) ) ) );
			c.appendChild( grid );
			c.appendChild( el( 'h3', 'inqw-stats__subheading', t.fDaily ) );
			c.appendChild( bars( d.daily.map( function ( x ) {
				return { label: x.date.slice( 5 ), value: x.failed };
			} ), 'inqw-chart--daily' ) );
			if ( d.by_form.length ) {
				c.appendChild( el( 'h3', 'inqw-stats__subheading', t.fForms ) );
				c.appendChild( table( [ t.colForm, t.colRuns, t.colFailed, t.colRate ], d.by_form.map( function ( f ) {
					var a = el( 'a', 'inqw-stats__link', f.name );
					a.href = cfg.urls.forms + '&form=' + encodeURIComponent( f.form_id );
					return [ a, f.runs, f.failed, f.rate_pct + '%' ];
				} ) ) );
			}
			if ( d.by_category.length ) {
				c.appendChild( el( 'h3', 'inqw-stats__subheading', t.fCats ) );
				c.appendChild( table( [ t.colCategory || 'Category', t.colCount ], d.by_category.map( function ( x ) {
					return [ x.label, x.count ];
				} ) ) );
			}
			if ( d.by_check.length ) {
				c.appendChild( el( 'h3', 'inqw-stats__subheading', t.fChecks ) );
				c.appendChild( table( [ t.colCheck, t.colFailed ], d.by_check.map( function ( x ) {
					return [ x.title, x.count ];
				} ) ) );
			}
			if ( d.outages.list.length ) {
				c.appendChild( el( 'h3', 'inqw-stats__subheading', t.fOutageList ) );
				c.appendChild( table( [ t.colForm, t.colStarted, t.colDuration ], d.outages.list.map( function ( o ) {
					return [ o.name, window.INQW_UI.fmtDate( new Date( o.started_at ), { dateStyle: 'medium', timeStyle: 'short' } ), dur( o.duration_seconds ) + ( o.ended_at ? '' : ' (' + t.stillOpen + ')' ) ];
				} ) ) );
			}
			return c;
		}
	} );
	/* ---------- Feature 58: email failures ---------- */
	sections.push( {
		path: function () {
			return '/inquiry-warden/v1/analytics/email?days=' + state.days + ( state.form_id ? '&form_id=' + state.form_id : '' );
		},
		render: function ( d ) {
			var c = card( t.mailTitle );
			c.setAttribute( 'data-inqw', 'sec-email' );
			if ( ! d.handoffs.total && ! d.mail_tests.total && ! d.problems.count ) {
				c.appendChild( el( 'p', 'inqw-stats__text', t.mNone ) );
				return c;
			}
			var grid = el( 'div', 'inqw-stats__grid' );
			var rc = d.rate_change_points;
			grid.appendChild( tile( d.handoffs.failed ? 'danger' : 'success', t.mRate, null === d.handoffs.failure_rate_pct ? '—' : d.handoffs.failure_rate_pct + '%', fmt( t.mCounts, d.handoffs.failed, d.handoffs.total ) + ( null === rc ? '' : ' · ' + fmt( t.mChange, ( rc > 0 ? '+' : '' ) + rc ) ) ) );
			grid.appendChild( tile( '', t.mTests, d.mail_tests.accepted, fmt( t.mTestsText, d.mail_tests.accepted, d.mail_tests.total, d.mail_tests.confirmed ) ) );
			grid.appendChild( tile( d.problems.open ? 'danger' : '', t.mProblems, d.problems.count, d.problems.open ? fmt( t.fOpen, d.problems.open ) : '' ) );
			grid.appendChild( tile( '', t.mFix, dur( d.problems.mean_seconds ), null === d.problems.longest_seconds ? '' : fmt( t.fLongest, dur( d.problems.longest_seconds ) ) ) );
			c.appendChild( grid );
			c.appendChild( el( 'h3', 'inqw-stats__subheading', t.mDaily ) );
			c.appendChild( bars( d.daily.map( function ( x ) {
				return { label: x.date.slice( 5 ), value: x.failed };
			} ), 'inqw-chart--daily' ) );
			if ( d.reasons.length ) {
				c.appendChild( el( 'h3', 'inqw-stats__subheading', t.mReasons ) );
				c.appendChild( table( [ t.colReason, t.colCount, t.colBefore, t.colTrend ], d.reasons.map( function ( r ) {
					return [ r.label, r.count, r.previous, t.trends[ r.trend ] ];
				} ) ) );
			}
			if ( d.by_form.some( function ( f ) {
				return f.failed;
			} ) ) {
				c.appendChild( el( 'h3', 'inqw-stats__subheading', t.mForms ) );
				c.appendChild( table( [ t.colForm, t.colFailed, t.colRate ], d.by_form.filter( function ( f ) {
					return f.failed;
				} ).map( function ( f ) {
					var a = el( 'a', 'inqw-stats__link', f.name );
					a.href = cfg.urls.forms + '&form=' + encodeURIComponent( f.form_id );
					return [ a, f.failed + ' / ' + ( f.ok + f.failed ), f.rate_pct + '%' ];
				} ) ) );
			}
			if ( d.problems.list.length ) {
				c.appendChild( el( 'h3', 'inqw-stats__subheading', t.mProblems ) );
				c.appendChild( table( [ t.colForm, t.colProblem, t.colStarted, t.colDuration ], d.problems.list.map( function ( p ) {
					return [ p.name, t.kinds[ p.kind ] || p.kind, window.INQW_UI.fmtDate( new Date( p.started_at ), { dateStyle: 'medium', timeStyle: 'short' } ), dur( p.duration_seconds ) + ( p.resolved_at ? '' : ' (' + t.stillOpen + ')' ) ];
				} ) ) );
			}
			return c;
		}
	} );
	/* ---------- Feature 59: conversion ---------- */
	sections.push( {
		path: function () {
			return '/inquiry-warden/v1/analytics/conversion?days=' + state.days + ( state.form_id ? '&form_id=' + state.form_id : '' );
		},
		render: function ( d ) {
			var c = card( t.convTitle );
			c.setAttribute( 'data-inqw', 'sec-conversion' );
			if ( ! d.enabled && ! d.views ) {
				c.appendChild( el( 'p', 'inqw-stats__text', t.convOff ) );
				var a = el( 'a', 'inqw-button', t.convSettings );
				a.href = cfg.urls.settings;
				c.appendChild( a );
				return c;
			}
			var grid = el( 'div', 'inqw-stats__grid' );
			grid.appendChild( tile( '', t.cViews, d.views ) );
			grid.appendChild( tile( '', t.tTotal, d.submissions ) );
			var rc = d.rate_change_points;
			grid.appendChild( tile( '', t.cRate, null === d.conversion_rate_pct ? '—' : d.conversion_rate_pct + '%', fmt( t.cText, d.submissions, d.views ) + ( null === rc ? '' : ' · ' + fmt( t.cChange, ( rc > 0 ? '+' : '' ) + rc ) ) ) );
			c.appendChild( grid );
			if ( ! d.views ) {
				c.appendChild( el( 'p', 'inqw-stats__text', t.cNoViews ) );
				return c;
			}
			if ( d.incomplete ) {
				c.appendChild( el( 'p', 'inqw-stats__text', t.cIncomplete ) );
			}
			c.appendChild( el( 'h3', 'inqw-stats__subheading', t.cDaily ) );
			c.appendChild( bars( d.daily.map( function ( x ) {
				return { label: x.date.slice( 5 ), value: null === x.rate_pct ? 0 : x.rate_pct };
			} ), 'inqw-chart--daily' ) );
			if ( d.by_form.length ) {
				c.appendChild( el( 'h3', 'inqw-stats__subheading', t.cForms ) );
				c.appendChild( table( [ t.colForm, t.colViews, t.colCount, t.cRate ], d.by_form.map( function ( f ) {
					var l = el( 'a', 'inqw-stats__link', f.name );
					l.href = cfg.urls.forms + '&form=' + encodeURIComponent( f.form_id );
					return [ l, f.views, f.submissions, null === f.rate_pct ? '—' : f.rate_pct + '%' ];
				} ) ) );
			}
			if ( d.tracking_since ) {
				c.appendChild( el( 'p', 'inqw-stats__text', fmt( t.cSince, d.tracking_since ) ) );
			}
			return c;
		}
	} );
	/* ---------- Feature 60: performance ---------- */
	sections.push( {
		path: function () {
			return '/inquiry-warden/v1/analytics/performance?days=' + state.days + ( state.form_id ? '&form_id=' + state.form_id : '' );
		},
		render: function ( d ) {
			var c = card( t.perfTitle );
			c.setAttribute( 'data-inqw', 'sec-performance' );
			var have = d.measures.filter( function ( m ) {
				return m.samples;
			} );
			if ( ! have.length ) {
				c.appendChild( el( 'p', 'inqw-stats__text', t.perfNone ) );
				return c;
			}
			var grid = el( 'div', 'inqw-stats__grid' );
			have.forEach( function ( m ) {
				var kind = m.slow_pct >= 50 ? 'danger' : ( m.slow_pct > 0 ? 'warning' : 'success' );
				var text = fmt( t.pText, m.median_ms, m.p95_ms ) + ( null === m.change_pct ? '' : ' · ' + fmt( t.pChange, ( m.change_pct > 0 ? '+' : '' ) + m.change_pct ) );
				var tl = tile( kind, m.label, m.avg_ms + ' ms', text );
				tl.setAttribute( 'data-measure', m.key );
				grid.appendChild( tl );
			} );
			c.appendChild( grid );
			var series = d.daily.page_response.some( function ( x ) {
				return x.samples;
			} ) ? d.daily.page_response : d.daily.page_load;
			c.appendChild( el( 'h3', 'inqw-stats__subheading', t.pDaily ) );
			c.appendChild( bars( series.map( function ( x ) {
				return { label: x.date.slice( 5 ), value: null === x.avg_ms ? 0 : x.avg_ms };
			} ), 'inqw-chart--daily' ) );
			if ( d.slowest_pages.length ) {
				c.appendChild( el( 'h3', 'inqw-stats__subheading', t.pPages ) );
				c.appendChild( table( [ t.colPage, t.colSamples, t.colAvg, t.colP95, t.colMax ], d.slowest_pages.map( function ( p ) {
					return [ p.page, p.samples, p.avg_ms, p.p95_ms, p.max_ms ];
				} ) ) );
			}
			if ( d.by_form.length ) {
				c.appendChild( el( 'h3', 'inqw-stats__subheading', t.pForms ) );
				c.appendChild( table( [ t.colForm, t.colSamples, t.colAvg, t.colP95 ], d.by_form.map( function ( f ) {
					var a = el( 'a', 'inqw-stats__link', f.name );
					a.href = cfg.urls.forms + '&form=' + encodeURIComponent( f.form_id );
					return [ a, f.samples, f.avg_ms, f.p95_ms ];
				} ) ) );
			}
			return c;
		}
	} );
	function load() {
		content.textContent = '';
		sections.forEach( function ( s ) {
			var slot = el( 'div' );
			content.appendChild( slot );
			window.wp.apiFetch( { path: s.path() } ).then( function ( d ) {
				slot.appendChild( s.render( d ) );
			} ).catch( function () {
				slot.appendChild( el( 'p', 'inqw-compare__error', t.loadError ) );
			} );
		} );
	}

	function field( label, ctl ) {
		var w = el( 'div', 'inqw-field' );
		var l = el( 'label', 'inqw-field__label', label );
		ctl.id = 'inqw-an-' + ctl.name;
		l.setAttribute( 'for', ctl.id );
		w.appendChild( l );
		w.appendChild( ctl );
		bar.appendChild( w );
	}
	var per = el( 'select', 'inqw-field__control' );
	per.name = 'days';
	[ 7, 30, 90, 365 ].forEach( function ( d ) {
		var o = el( 'option', null, fmt( t.lastDays, d ) );
		o.value = String( d );
		per.appendChild( o );
	} );
	per.value = state.days;
	per.addEventListener( 'change', function () {
		state.days = per.value;
		load();
	} );
	field( t.period, per );
	var frm = el( 'select', 'inqw-field__control' );
	frm.name = 'form_id';
	var all = el( 'option', null, t.allForms );
	all.value = '';
	frm.appendChild( all );
	frm.addEventListener( 'change', function () {
		state.form_id = frm.value;
		load();
	} );
	field( t.form, frm );
	window.wp.apiFetch( { path: '/inquiry-warden/v1/forms?per_page=100' } ).then( function ( forms ) {
		( Array.isArray( forms ) ? forms : [] ).forEach( function ( f ) {
			var o = el( 'option', null, f.name );
			o.value = String( f.id );
			frm.appendChild( o );
		} );
	} ).catch( function () {} );
	window.INQW_ANALYTICS_API = { el: el, fmt: fmt, card: card, table: table, state: state, bar: bar, sections: sections, reload: load };
	/* Add-ons register sections while the deferred scripts run; the first load happens once they are all in. */
	if ( 'complete' === document.readyState ) {
		load();
	} else {
		document.addEventListener( 'DOMContentLoaded', load );
	}
}() );
