/**
 * Inquiry Warden: Settings screen (privacy and retention).
 * Plain JavaScript; values travel through the REST API.
 */
( function () {
	'use strict';

	var cfg = window.INQW_SETTINGS || { canDelete: false, i18n: {} };
	var t = cfg.i18n;
	var root = document.querySelector( '[data-inqw="app"]' );
	if ( ! root || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	var $ = function ( n ) {
		return root.querySelector( '[data-inqw="' + n + '"]' );
	};
	var form = $( 'form' );
	var notice = $( 'notice' );
	var preview = $( 'retention-preview' );
	var actions = $( 'retention-actions' );
	var saveBtn = $( 'save' );
	var timer;
	var seq = 0;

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
	function day( iso ) {
		return window.INQW_UI.fmtDate( new Date( iso ), { dateStyle: 'medium' } );
	}
	function show( kind, msg ) {
		window.INQW_UI.toast( kind, msg );
	}
	function values() {
		return {
			ip_mode: form.elements.ip_mode.value,
			store_user_agent: form.elements.store_user_agent.checked,
			mask_private: form.elements.mask_private.checked,
			retention_days: Math.max( 0, Math.min( 36500, parseInt( form.elements.retention_days.value || '0', 10 ) || 0 ) ),
			retention_keep_starred: form.elements.retention_keep_starred.checked,
			duplicate_window_minutes: Math.max( 1, Math.min( 1440, parseInt( form.elements.duplicate_window_minutes.value || '10', 10 ) || 10 ) ),
			delete_on_uninstall: form.elements.delete_on_uninstall.checked
		};
	}
	function fill( s ) {
		form.elements.ip_mode.value = s.ip_mode;
		form.elements.store_user_agent.checked = !! s.store_user_agent;
		form.elements.mask_private.checked = !! s.mask_private;
		form.elements.retention_days.value = String( s.retention_days );
		form.elements.retention_keep_starred.checked = !! s.retention_keep_starred;
		form.elements.duplicate_window_minutes.value = String( s.duplicate_window_minutes );
		form.elements.delete_on_uninstall.checked = !! s.delete_on_uninstall;
	}

	function renderPreview( p ) {
		actions.textContent = '';
		var lines = [];
		if ( ! p.enabled ) {
			lines.push( t.retentionOff );
		} else if ( 0 === p.count ) {
			lines.push( fmt( t.retentionNone, p.days ) );
		} else {
			lines.push( fmt( t.retentionCount, p.count, p.days, day( p.oldest ), day( p.newest ) ) );
		}
		if ( p.enabled && p.keep_starred && p.kept_starred > 0 ) {
			lines.push( fmt( t.retentionStar, p.kept_starred ) );
		}
		preview.textContent = '';
		lines.forEach( function ( l ) {
			preview.appendChild( el( 'p', 'inqw-notice__text', l ) );
		} );
		if ( cfg.canDelete && p.enabled && p.count > 0 ) {
			var btn = el( 'button', 'inqw-button', t.deleteNow );
			btn.type = 'button';
			btn.addEventListener( 'click', function () {
				if ( ! btn.dataset.confirm ) {
					btn.dataset.confirm = '1';
					btn.textContent = t.deleteConfirm;
					return;
				}
				btn.disabled = true;
				btn.textContent = t.deleting;
				// The saved settings are the ones that are used for deletion.
				window.wp.apiFetch( { path: '/inquiry-warden/v1/retention/run', method: 'POST' } ).then( function ( r ) {
					show( 'success', fmt( t.deleted, r.deleted ) );
					renderPreview( r.preview );
				} ).catch( function () {
					show( 'error', t.deleteError );
					btn.disabled = false;
					btn.textContent = t.deleteNow;
				} );
			} );
			actions.appendChild( btn );
		}
	}
	function loadPreview() {
		var id = ++seq;
		var v = values();
		var q = '?days=' + v.retention_days + '&keep_starred=' + ( v.retention_keep_starred ? 'true' : 'false' );
		window.wp.apiFetch( { path: '/inquiry-warden/v1/retention/preview' + q } ).then( function ( p ) {
			if ( id === seq ) {
				renderPreview( p );
			}
		} ).catch( function () {
			preview.textContent = t.previewError;
		} );
	}

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		saveBtn.disabled = true;
		saveBtn.textContent = t.saving;
		// Alerts go first: they are the only part the server can refuse (for example an invalid address), and a
		// refusal there must not leave the other parts half saved.
		var testingData = { post_update_tests: form.elements.post_update_tests.checked, history_days: Math.max( 0, Math.min( 3650, parseInt( form.elements.history_days.value || '90', 10 ) || 0 ) ), retest_enabled: form.elements.retest_enabled.checked, retest_delay_minutes: Math.max( 1, Math.min( 60, parseInt( form.elements.retest_delay_minutes.value || '5', 10 ) || 5 ) ), retest_max: Math.max( 1, Math.min( 3, parseInt( form.elements.retest_max.value || '2', 10 ) || 2 ) ) };
		var alertsData = { enabled: form.elements.alerts_enabled.checked, recovery: form.elements.alerts_recovery.checked, recipients: form.elements.alert_recipients.value.split( /\r?\n/ ).map( function ( x ) { return x.trim(); } ).filter( Boolean ) };
		window.wp.apiFetch( { path: '/inquiry-warden/v1/settings/alerts', method: 'POST', data: alertsData } ).then( function () {
			return window.wp.apiFetch( { path: '/inquiry-warden/v1/settings/privacy', method: 'POST', data: values() } );
		} ).then( function ( s ) {
			fill( s );
			return window.wp.apiFetch( { path: '/inquiry-warden/v1/settings/testing', method: 'POST', data: testingData } );
		} ).then( function () {
			show( 'success', t.saved );
			loadPreview();
		} ).catch( function ( err ) {
			show( 'error', err && err.message ? t.saveError + ' ' + err.message : t.saveError );
		} ).finally( function () {
			saveBtn.disabled = false;
			saveBtn.textContent = t.save;
		} );
	} );
	[ 'retention_days', 'retention_keep_starred' ].forEach( function ( n ) {
		form.elements[ n ].addEventListener( 'input', function () {
			window.clearTimeout( timer );
			timer = window.setTimeout( loadPreview, 300 );
		} );
		form.elements[ n ].addEventListener( 'change', loadPreview );
	} );

	/* ---------- alert channels (Feature 43) ---------- */
	( function () {
		var box = root.querySelector( '[data-inqw="channels"]' );
		if ( ! box ) {
			return;
		}
		var listEl = box.querySelector( '[data-inqw="channels-list"]' );
		var msg = box.querySelector( '[data-inqw="channels-msg"]' );
		var api = '/inquiry-warden/v1/settings/alert-channels';
		function say( text ) {
			msg.textContent = text;
		}
		function render( rows ) {
			listEl.textContent = '';
			if ( ! rows.length ) {
				listEl.appendChild( el( 'p', 'inqw-settings__help', t.chNone ) );
				return;
			}
			var ul = el( 'ul', 'inqw-detail__links' );
			rows.forEach( function ( c ) {
				var li = el( 'li' );
				li.appendChild( el( 'span', 'inqw-badge' + ( c.enabled ? ' inqw-badge--success' : '' ), c.enabled ? t.chOn : t.chOff ) );
				li.appendChild( document.createTextNode( ' ' + ( t.chTypes[ c.type ] || c.type ) + ' · ' + c.name + ' · ' + c.address + ' ' ) );
				var test = el( 'button', 'inqw-button inqw-button--link', t.chTest );
				test.type = 'button';
				test.addEventListener( 'click', function () {
					test.disabled = true;
					window.wp.apiFetch( { path: api + '/' + c.id + '/test', method: 'POST' } ).then( function ( r ) {
						say( 'ok' === r.status ? t.chTestOk : t.chTestFail + ' ' + window.INQW_UI.reason( r.reason ) );
					} ).catch( function ( e ) {
						say( ( e && e.message ) ? e.message : t.chError );
					} ).finally( function () {
						test.disabled = false;
					} );
				} );
				li.appendChild( test );
				li.appendChild( document.createTextNode( ' ' ) );
				var tog = el( 'button', 'inqw-button inqw-button--link', c.enabled ? t.chToggleOff : t.chToggleOn );
				tog.type = 'button';
				tog.addEventListener( 'click', function () {
					window.wp.apiFetch( { path: api + '/' + c.id, method: 'POST', data: { enabled: ! c.enabled } } ).then( render ).then( function () {
						window.INQW_UI.toast( 'success', c.enabled ? t.chNowOff : t.chNowOn );
					} );
				} );
				li.appendChild( tog );
				li.appendChild( document.createTextNode( ' ' ) );
				var rm = el( 'button', 'inqw-button inqw-button--link', t.chRemove );
				rm.type = 'button';
				rm.addEventListener( 'click', function () {
					window.INQW_UI.confirmBox( { title: t.chRemoveTitle, text: t.chRemoveText, yes: t.chRemove }, function () {
						window.wp.apiFetch( { path: api + '/' + c.id, method: 'DELETE' } ).then( render );
					} );
				} );
				li.appendChild( rm );
				ul.appendChild( li );
			} );
			listEl.appendChild( ul );
		}
		box.querySelector( '[data-inqw="ch-add"]' ).addEventListener( 'click', function () {
			var url = box.querySelector( '[data-inqw="ch-url"]' );
			var name = box.querySelector( '[data-inqw="ch-name"]' );
			window.wp.apiFetch( { path: api, method: 'POST', data: { type: box.querySelector( '[data-inqw="ch-type"]' ).value, name: name.value, url: url.value } } ).then( function ( r ) {
				url.value = '';
				name.value = '';
				say( t.chAdded + ( r.secret ? ' ' + t.chSecret + r.secret : '' ) );
				return window.wp.apiFetch( { path: api } );
			} ).then( render ).catch( function ( e ) {
				say( ( e && e.message ) ? e.message : t.chError );
			} );
		} );
		window.wp.apiFetch( { path: api } ).then( render ).catch( function () {} );
	}() );
	/* ---------- automatic issue detection (Feature 78) ---------- */
	( function () {
		var box = root.querySelector( '[data-inqw="issues"]' );
		if ( ! box ) {
			return;
		}
		var api = '/inquiry-warden/v1/settings/issue-detection';
		var q = function ( n ) {
			return box.querySelector( '[data-inqw="' + n + '"]' );
		};
		q( 'iss-save' ).addEventListener( 'click', function () {
			window.wp.apiFetch( { path: api, method: 'POST', data: { enabled: q( 'iss-enabled' ).checked } } ).then( function () {
				q( 'iss-msg' ).textContent = t.issSaved;
			} ).catch( function () {
				q( 'iss-msg' ).textContent = t.issError;
			} );
		} );
		q( 'iss-run' ).addEventListener( 'click', function () {
			window.wp.apiFetch( { path: '/inquiry-warden/v1/issues/detect', method: 'POST' } ).then( function ( r ) {
				var ul = q( 'iss-list' );
				ul.textContent = '';
				r.issues.forEach( function ( i ) {
					ul.appendChild( el( 'li', 'inqw-stats__item', i.form + ': ' + i.title ) );
				} );
				q( 'iss-msg' ).textContent = ! r.enabled ? t.issOff : ( r.issues.length ? t.issFound.replace( '%d', r.issues.length ) : t.issNone );
			} ).catch( function ( e ) {
				q( 'iss-msg' ).textContent = ( e && e.message ) ? e.message : t.issError;
			} );
		} );
		window.wp.apiFetch( { path: api } ).then( function ( r ) {
			q( 'iss-enabled' ).checked = !! r.enabled;
		} ).catch( function () {} );
	}() );
	/* ---------- public status page (Feature 75) ---------- */
	( function () {
		var box = root.querySelector( '[data-inqw="statuspage"]' );
		if ( ! box ) {
			return;
		}
		var api = '/inquiry-warden/v1/settings/status-page';
		var q = function ( n ) {
			return box.querySelector( '[data-inqw="' + n + '"]' );
		};
		function fill( s ) {
			q( 'sp-enabled' ).checked = !! s.enabled;
			q( 'sp-title' ).value = s.title;
			q( 'sp-names' ).checked = !! s.show_names;
			q( 'sp-code' ).textContent = s.shortcode;
			q( 'sp-json' ).textContent = s.json_url;
			q( 'sp-msg' ).textContent = s.enabled ? t.spOn : t.spOff;
		}
		q( 'sp-save' ).addEventListener( 'click', function () {
			window.wp.apiFetch( { path: api, method: 'POST', data: { enabled: q( 'sp-enabled' ).checked, title: q( 'sp-title' ).value, show_names: q( 'sp-names' ).checked } } ).then( function ( s ) {
				fill( s );
				q( 'sp-msg' ).textContent = t.spSaved + ' ' + q( 'sp-msg' ).textContent;
			} ).catch( function ( e ) {
				q( 'sp-msg' ).textContent = ( e && e.message ) ? e.message : t.spError;
			} );
		} );
		window.wp.apiFetch( { path: api } ).then( fill ).catch( function () {} );
	}() );
	/* ---------- access control (Feature 67) ---------- */
	( function () {
		var box = root.querySelector( '[data-inqw="access"]' );
		if ( ! box ) {
			return;
		}
		var api = '/inquiry-warden/v1/settings/access';
		var q = function ( n ) {
			return box.querySelector( '[data-inqw="' + n + '"]' );
		};
		var data = null;
		var checks = {};
		var capBox = q( 'access-caps' );
		function label( key ) {
			var c = data.capabilities.filter( function ( x ) {
				return x.key === key;
			} )[ 0 ];
			return c ? c.label : key;
		}
		function paint() {
			var role = data.roles.filter( function ( r ) {
				return r.role === q( 'access-role' ).value;
			} )[ 0 ];
			if ( ! role ) {
				return;
			}
			Object.keys( checks ).forEach( function ( k ) {
				checks[ k ].checked = role.capabilities.indexOf( k ) !== -1;
				checks[ k ].disabled = role.is_admin;
			} );
			q( 'access-save' ).disabled = role.is_admin;
			q( 'access-reset' ).disabled = role.is_admin;
			q( 'access-msg' ).textContent = role.is_admin ? t.accAdmin : ( role.is_default ? '' : t.accCustom );
		}
		function build( d ) {
			var keep = q( 'access-role' ).value;
			data = d;
			var sel = q( 'access-role' );
			sel.textContent = '';
			d.roles.forEach( function ( r ) {
				var o = document.createElement( 'option' );
				o.value = r.role;
				o.textContent = r.name;
				sel.appendChild( o );
			} );
			if ( keep ) {
				sel.value = keep;
			}
			if ( ! Object.keys( checks ).length ) {
				d.capabilities.forEach( function ( c ) {
					var lab = el( 'label', 'inqw-settings__check' );
					var cb = document.createElement( 'input' );
					cb.type = 'checkbox';
					cb.value = c.key;
					lab.appendChild( cb );
					lab.appendChild( document.createTextNode( ' ' + c.label + ( c.sensitive ? ' (' + t.accSensitive + ')' : '' ) ) );
					lab.title = c.description;
					capBox.appendChild( lab );
					checks[ c.key ] = cb;
				} );
			}
			paint();
			var ul = q( 'access-log' );
			ul.textContent = '';
			d.log.forEach( function ( l ) {
				ul.appendChild( el( 'li', 'inqw-stats__item', window.INQW_UI.fmtDate( new Date( l.at ), { dateStyle: 'medium', timeStyle: 'short' } ) + ' · ' + t.accLog.replace( '%1$s', l.user ).replace( '%2$s', l.role ).replace( '%3$s', l.added.map( label ).join( ', ' ) || '-' ).replace( '%4$s', l.removed.map( label ).join( ', ' ) || '-' ) ) );
			} );
		}
		function err( e ) {
			q( 'access-msg' ).textContent = ( e && e.message ) ? e.message : t.accError;
		}
		q( 'access-role' ).addEventListener( 'change', paint );
		q( 'access-save' ).addEventListener( 'click', function () {
			var caps = Object.keys( checks ).filter( function ( k ) {
				return checks[ k ].checked;
			} );
			window.wp.apiFetch( { path: api + '/' + q( 'access-role' ).value, method: 'POST', data: { capabilities: caps } } ).then( function ( d ) {
				build( d );
				q( 'access-msg' ).textContent = t.accSaved + ' ' + q( 'access-msg' ).textContent;
			} ).catch( err );
		} );
		q( 'access-reset' ).addEventListener( 'click', function () {
			window.wp.apiFetch( { path: api + '/' + q( 'access-role' ).value, method: 'DELETE' } ).then( function ( d ) {
				build( d );
				q( 'access-msg' ).textContent = t.accReset;
			} ).catch( err );
		} );
		window.wp.apiFetch( { path: api } ).then( build ).catch( function () {} );
	}() );
	/* ---------- conversion tracking (Feature 59) ---------- */
	( function () {
		var box = root.querySelector( '[data-inqw="conversion"]' );
		if ( ! box ) {
			return;
		}
		var api = '/inquiry-warden/v1/settings/conversion-tracking';
		var cb = box.querySelector( '[data-inqw="conv-enabled"]' );
		var msg = box.querySelector( '[data-inqw="conv-msg"]' );
		function show( on ) {
			cb.checked = !! on;
			msg.textContent = on ? t.convOn : t.convOff;
		}
		box.querySelector( '[data-inqw="conv-save"]' ).addEventListener( 'click', function () {
			window.wp.apiFetch( { path: api, method: 'POST', data: { enabled: cb.checked } } ).then( function ( r ) {
				show( r.enabled );
				msg.textContent = t.convSaved + ' ' + msg.textContent;
			} ).catch( function () {
				msg.textContent = t.convError;
			} );
		} );
		window.wp.apiFetch( { path: api } ).then( function ( r ) {
			show( r.enabled );
		} ).catch( function () {} );
	}() );
	/* ---------- quiet hours (Feature 48) ---------- */
	( function () {
		var box = root.querySelector( '[data-inqw="quiet"]' );
		if ( ! box ) {
			return;
		}
		var api = '/inquiry-warden/v1/settings/quiet-hours';
		var q = function ( n ) {
			return box.querySelector( '[data-inqw="' + n + '"]' );
		};
		var dayBox = q( 'q-days' );
		var checks = t.qDays.map( function ( name, i ) {
			var lab = el( 'label', 'inqw-settings__check' );
			var c = document.createElement( 'input' );
			c.type = 'checkbox';
			c.value = String( i );
			lab.appendChild( c );
			lab.appendChild( document.createTextNode( ' ' + name ) );
			dayBox.appendChild( lab );
			return c;
		} );
		function fillQ( s ) {
			q( 'q-enabled' ).checked = !! s.enabled;
			q( 'q-start' ).value = s.start;
			q( 'q-end' ).value = s.end;
			q( 'q-bypass' ).checked = !! s.critical_bypass;
			checks.forEach( function ( c ) {
				c.checked = s.days.indexOf( parseInt( c.value, 10 ) ) !== -1;
			} );
			q( 'q-msg' ).textContent = fmt( t.qZone, s.timezone || '' ) + ( s.active_now ? ' ' + t.qNow : '' );
		}
		q( 'q-save' ).addEventListener( 'click', function () {
			window.wp.apiFetch( { path: api, method: 'POST', data: { enabled: q( 'q-enabled' ).checked, start: q( 'q-start' ).value, end: q( 'q-end' ).value, critical_bypass: q( 'q-bypass' ).checked, days: checks.filter( function ( c ) { return c.checked; } ).map( function ( c ) { return parseInt( c.value, 10 ); } ) } } ).then( function ( s ) {
				fillQ( s );
				q( 'q-msg' ).textContent = t.qSaved + ' ' + q( 'q-msg' ).textContent;
			} ).catch( function ( e ) {
				q( 'q-msg' ).textContent = ( e && e.message ) ? e.message : t.qError;
			} );
		} );
		window.wp.apiFetch( { path: api } ).then( fillQ ).catch( function () {} );
	}() );
	/* ---------- escalation (Feature 46) ---------- */
	( function () {
		var box = root.querySelector( '[data-inqw="escalation"]' );
		if ( ! box ) {
			return;
		}
		var api = '/inquiry-warden/v1/settings/escalation';
		var q = function ( n ) {
			return box.querySelector( '[data-inqw="' + n + '"]' );
		};
		function fillEsc( s ) {
			q( 'esc-enabled' ).checked = !! s.enabled;
			q( 'esc-l1' ).value = String( s.level1_minutes );
			q( 'esc-l2' ).value = String( s.level2_minutes );
			q( 'esc-rc' ).value = s.recipients.join( '\n' );
		}
		q( 'esc-save' ).addEventListener( 'click', function () {
			window.wp.apiFetch( { path: api, method: 'POST', data: { enabled: q( 'esc-enabled' ).checked, level1_minutes: parseInt( q( 'esc-l1' ).value || '30', 10 ), level2_minutes: parseInt( q( 'esc-l2' ).value || '120', 10 ), recipients: q( 'esc-rc' ).value.split( /\r?\n/ ).map( function ( x ) { return x.trim(); } ).filter( Boolean ) } } ).then( function ( s ) {
				fillEsc( s );
				q( 'esc-msg' ).textContent = t.escSaved;
			} ).catch( function ( e ) {
				q( 'esc-msg' ).textContent = ( e && e.message ) ? e.message : t.escError;
			} );
		} );
		window.wp.apiFetch( { path: api } ).then( fillEsc ).catch( function () {} );
	}() );
	/* ---------- alert rules (Feature 44) ---------- */
	( function () {
		var box = root.querySelector( '[data-inqw="rules"]' );
		if ( ! box ) {
			return;
		}
		var api = '/inquiry-warden/v1/settings/alert-rules';
		var listEl = box.querySelector( '[data-inqw="rules-list"]' );
		var msg = box.querySelector( '[data-inqw="rules-msg"]' );
		var kinds = box.querySelector( '[data-inqw="rule-kinds"]' );
		var sev = box.querySelector( '[data-inqw="rule-sev"]' );
		var chs = box.querySelector( '[data-inqw="rule-channels"]' );
		var chNames = {};
		Object.keys( t.ruKinds ).forEach( function ( k ) {
			var o = el( 'option', null, t.ruKinds[ k ] );
			o.value = k;
			kinds.appendChild( o );
		} );
		Object.keys( t.ruSev ).forEach( function ( k ) {
			var o = el( 'option', null, t.ruSev[ k ] );
			o.value = k;
			sev.appendChild( o );
		} );
		function loadChannels() {
			chs.textContent = '';
			var e = el( 'option', null, t.ruEmail );
			e.value = 'email';
			chs.appendChild( e );
			chNames.email = t.ruEmail;
			return window.wp.apiFetch( { path: '/inquiry-warden/v1/settings/alert-channels' } ).then( function ( rows ) {
				rows.forEach( function ( c ) {
					var o = el( 'option', null, c.name );
					o.value = 'ch_' + c.id;
					chs.appendChild( o );
					chNames[ 'ch_' + c.id ] = c.name;
				} );
			} ).catch( function () {} );
		}
		function render( rows ) {
			listEl.textContent = '';
			if ( ! rows.length ) {
				listEl.appendChild( el( 'p', 'inqw-settings__help', t.ruNone ) );
				return;
			}
			var ul = el( 'ul', 'inqw-detail__links' );
			rows.forEach( function ( r ) {
				var li = el( 'li' );
				li.appendChild( el( 'span', 'inqw-badge' + ( r.enabled ? ' inqw-badge--success' : '' ), r.enabled ? t.chOn : t.chOff ) );
				var summary = fmt( t.ruSummary, r.kinds.length ? r.kinds.map( function ( k ) { return t.ruKinds[ k ] || k; } ).join( ', ' ) : t.ruAll, t.ruSev[ r.min_severity ] || r.min_severity, r.min_occurrences, r.channels.length ? r.channels.map( function ( c ) { return chNames[ c ] || c; } ).join( ', ' ) : t.ruAllCh );
				li.appendChild( document.createTextNode( ' ' + r.name + ' — ' + summary + ' ' ) );
				var tog = el( 'button', 'inqw-button inqw-button--link', r.enabled ? t.chToggleOff : t.chToggleOn );
				tog.type = 'button';
				tog.addEventListener( 'click', function () {
					window.wp.apiFetch( { path: api + '/' + r.id, method: 'POST', data: { enabled: ! r.enabled } } ).then( render ).then( function () {
						window.INQW_UI.toast( 'success', r.enabled ? t.ruleNowOff : t.ruleNowOn );
					} );
				} );
				li.appendChild( tog );
				li.appendChild( document.createTextNode( ' ' ) );
				var rm = el( 'button', 'inqw-button inqw-button--link', t.chRemove );
				rm.type = 'button';
				rm.addEventListener( 'click', function () {
					window.INQW_UI.confirmBox( { title: t.ruleRemoveTitle, text: t.ruleRemoveText, yes: t.chRemove }, function () {
						window.wp.apiFetch( { path: api + '/' + r.id, method: 'DELETE' } ).then( render );
					} );
				} );
				li.appendChild( rm );
				ul.appendChild( li );
			} );
			listEl.appendChild( ul );
		}
		function picked( sel ) {
			return Array.prototype.filter.call( sel.options, function ( o ) { return o.selected; } ).map( function ( o ) { return o.value; } );
		}
		box.querySelector( '[data-inqw="rule-add"]' ).addEventListener( 'click', function () {
			var name = box.querySelector( '[data-inqw="rule-name"]' );
			window.wp.apiFetch( { path: api, method: 'POST', data: { name: name.value, kinds: picked( kinds ), min_severity: sev.value, min_occurrences: parseInt( box.querySelector( '[data-inqw="rule-min"]' ).value || '1', 10 ), channels: picked( chs ) } } ).then( function ( rows ) {
				name.value = '';
				msg.textContent = t.ruAdded;
				render( rows );
			} ).catch( function ( e ) {
				msg.textContent = ( e && e.message ) ? e.message : t.ruError;
			} );
		} );
		loadChannels().then( function () {
			return window.wp.apiFetch( { path: api } );
		} ).then( render ).catch( function () {} );
	}() );
	/* ---------- mail setup (Feature 32) ---------- */
	( function () {
		var body = root.querySelector( '[data-inqw="mailsetup-body"]' );
		if ( ! body ) {
			return;
		}
		window.wp.apiFetch( { path: '/inquiry-warden/v1/mail-setup' } ).then( function ( m ) {
			body.textContent = '';
			body.appendChild( el( 'p', 'inqw-settings__help', t.msPlugins + ' ' + ( m.plugins.length ? m.plugins.map( function ( p ) { return p.name; } ).join( ', ' ) : t.msNone ) ) );
			var ul = el( 'ul', 'inqw-detail__links' );
			m.findings.forEach( function ( f ) {
				var li = el( 'li' );
				var kind = { pass: 'success', warn: 'warning', fail: 'danger' }[ f.status ] || '';
				li.appendChild( el( 'span', 'inqw-badge' + ( kind ? ' inqw-badge--' + kind : '' ), { pass: t.msOk, warn: t.msWarn, fail: t.msProblem }[ f.status ] || f.status ) );
				li.appendChild( document.createTextNode( ' ' + f.title + ': ' + f.message ) );
				ul.appendChild( li );
			} );
			body.appendChild( ul );
		} ).catch( function () {
			body.textContent = t.msError;
		} );
	}() );
	/* ---------- DNS check (Feature 38) ---------- */
	( function () {
		var domain = root.querySelector( '[data-inqw="dns-domain"]' );
		var run = root.querySelector( '[data-inqw="dns-run"]' );
		var out = root.querySelector( '[data-inqw="dns-result"]' );
		if ( ! domain || ! run ) {
			return;
		}
		domain.value = t.dnsDefault || '';
		run.disabled = ! t.dnsCanRun;
		function render( r ) {
			out.textContent = '';
			if ( ! r ) {
				return;
			}
			out.appendChild( el( 'p', 'inqw-settings__help', r.domain + ' · ' + day( r.checked_at ) ) );
			var ul = el( 'ul', 'inqw-detail__links' );
			r.findings.forEach( function ( f ) {
				var li = el( 'li' );
				var kind = { pass: 'success', warn: 'warning', fail: 'danger' }[ f.status ] || '';
				li.appendChild( el( 'span', 'inqw-badge' + ( kind ? ' inqw-badge--' + kind : '' ), { pass: t.msOk, warn: t.msWarn, fail: t.msProblem }[ f.status ] || f.status ) );
				li.appendChild( document.createTextNode( ' ' + f.title + ': ' + f.message ) );
				ul.appendChild( li );
			} );
			out.appendChild( ul );
		}
		run.addEventListener( 'click', function () {
			run.disabled = true;
			out.textContent = t.dnsChecking;
			window.wp.apiFetch( { path: '/inquiry-warden/v1/mail-dns', method: 'POST', data: { domain: domain.value } } ).then( render ).catch( function ( e ) {
				out.textContent = ( e && e.message ) ? e.message : t.dnsError;
			} ).finally( function () {
				run.disabled = false;
			} );
		} );
		window.wp.apiFetch( { path: '/inquiry-warden/v1/mail-dns' } ).then( function ( r ) {
			if ( r ) {
				render( r );
			}
		} ).catch( function () {} );
	}() );
	/* ---------- email test (Feature 31) ---------- */
	( function () {
		var box = root.querySelector( '[data-inqw="mailtest"]' );
		if ( ! box ) {
			return;
		}
		var to = box.querySelector( '[data-inqw="mailtest-to"]' );
		var btn = box.querySelector( '[data-inqw="mailtest-send"]' );
		var out = box.querySelector( '[data-inqw="mailtest-result"]' );
		var hist = box.querySelector( '[data-inqw="mailtest-history"]' );
		to.value = t.mtMine || '';
		btn.disabled = ! t.mtCanSend;
		function transport( x ) {
			return x.type + ( x.host ? ' (' + x.host + ':' + x.port + ( x.encryption ? ', ' + x.encryption : '' ) + ')' : '' );
		}
		function receiptText( x ) {
			if ( ! x ) {
				return '';
			}
			if ( 'confirmed' === x.state ) {
				return fmt( t.mtConfirmed, x.minutes );
			}
			return 'expired' === x.state ? t.mtExpired : t.mtPending;
		}
		function showResult( r ) {
			out.textContent = '';
			var n = el( 'div', 'inqw-notice inqw-notice--' + ( 'accepted' === r.status ? 'success' : 'error' ) );
			n.appendChild( el( 'p', 'inqw-notice__text', 'accepted' === r.status ? t.mtAccepted : t.mtFailed ) );
			n.appendChild( el( 'p', 'inqw-notice__text', r.advice ) );
			n.appendChild( el( 'p', 'inqw-settings__help', t.mtVia + ' ' + transport( r.transport ) ) );
			if ( 'accepted' === r.status ) {
				n.appendChild( el( 'p', 'inqw-settings__help', receiptText( r.receipt ) ) );
			}
			if ( r.error ) {
				n.appendChild( el( 'p', 'inqw-settings__help', t.mtTechnical + ' ' + r.error ) );
			}
			out.appendChild( n );
		}
		function loadHistory() {
			window.wp.apiFetch( { path: '/inquiry-warden/v1/mail-test' } ).then( function ( list ) {
				hist.textContent = '';
				hist.appendChild( el( 'h3', 'inqw-settings__title', t.mtHistory ) );
				if ( ! list.length ) {
					hist.appendChild( el( 'p', 'inqw-settings__help', t.mtNone ) );
					return;
				}
				var ul = el( 'ul', 'inqw-detail__links' );
				list.forEach( function ( r ) {
					ul.appendChild( el( 'li', null, day( r.created_at ) + ' · ' + r.recipient + ' · ' + ( 'accepted' === r.status ? t.mtAccepted : t.mtFailed ) + ' · ' + transport( r.transport ) + ( 'accepted' === r.status ? ' · ' + receiptText( r.receipt ) : '' ) ) );
				} );
				hist.appendChild( ul );
			} ).catch( function () {} );
		}
		btn.addEventListener( 'click', function () {
			btn.disabled = true;
			out.textContent = t.mtSending;
			window.wp.apiFetch( { path: '/inquiry-warden/v1/mail-test', method: 'POST', data: { recipient: to.value } } ).then( function ( r ) {
				showResult( r );
				loadHistory();
			} ).catch( function ( e ) {
				out.textContent = ( e && e.message ) ? e.message : t.mtError;
			} ).finally( function () {
				btn.disabled = false;
			} );
		} );
		loadHistory();
	}() );
	window.wp.apiFetch( { path: '/inquiry-warden/v1/settings/storage-check' } ).then( function ( r ) {
		if ( ! r.tested || ! r.exposed ) {
			return;
		}
		var box = el( 'div', 'inqw-notice inqw-notice--error' );
		box.appendChild( el( 'p', 'inqw-notice__text', t.storageExposed ) );
		box.appendChild( el( 'code', 'inqw-settings__code', r.rule ) );
		$( 'storage-notice' ).appendChild( box );
	} ).catch( function () {} );

	window.wp.apiFetch( { path: '/inquiry-warden/v1/settings/testing' } ).then( function ( s ) {
		form.elements.post_update_tests.checked = !! s.post_update_tests;
		form.elements.history_days.value = String( s.history_days );
		form.elements.retest_enabled.checked = !! s.retest_enabled;
		form.elements.retest_delay_minutes.value = String( s.retest_delay_minutes );
		form.elements.retest_max.value = String( s.retest_max );
	} ).catch( function () {} );
	window.wp.apiFetch( { path: '/inquiry-warden/v1/settings/alerts' } ).then( function ( a ) {
		form.elements.alerts_enabled.checked = !! a.enabled;
		form.elements.alerts_recovery.checked = !! a.recovery;
		form.elements.alert_recipients.value = a.recipients.join( '\n' );
	} ).catch( function () {} );
	window.wp.apiFetch( { path: '/inquiry-warden/v1/settings/privacy' } ).then( function ( s ) {
		fill( s );
		loadPreview();
	} ).catch( function () {
		show( 'error', t.loadError );
	} );
}() );
