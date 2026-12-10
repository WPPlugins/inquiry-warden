/**
 * Inquiry Warden: Recovery screen. Plain JavaScript; textContent only.
 */
( function () {
	'use strict';

	var cfg = window.INQW_RECOVERY || { canDelete: false, i18n: {} };
	var t = cfg.i18n;
	var root = document.querySelector( '[data-inqw="app"]' );
	if ( ! root || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	var list = root.querySelector( '[data-inqw="list"]' );
	var notice = root.querySelector( '[data-inqw="notice"]' );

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
	function show( kind, msg ) {
		window.INQW_UI.toast( kind, msg );
	}
	function button( label, cls, onClick ) {
		var b = el( 'button', 'inqw-button' + ( cls ? ' ' + cls : '' ), label );
		b.type = 'button';
		b.addEventListener( 'click', onClick );
		return b;
	}
	function empty() {
		list.textContent = '';
		var box = el( 'div', 'inqw-empty' );
		box.appendChild( el( 'h2', 'inqw-empty__title', t.emptyTitle ) );
		box.appendChild( el( 'p', 'inqw-empty__text', t.emptyText ) );
		list.appendChild( box );
	}
	function card( item ) {
		var box = el( 'div', 'inqw-note' );
		var head = el( 'p', 'inqw-note__meta', date( item.created_at ) + ' · ' + t.form + ' ' + item.builder + ' / ' + item.form + ' · ' + fmt( t.attempts, item.attempts ) );
		box.appendChild( head );
		var status = el( 'span', 'inqw-badge inqw-badge--' + ( 'failed' === item.status ? 'danger' : 'warning' ), 'failed' === item.status ? t.statusFailed : t.statusRetrying );
		box.appendChild( status );
		box.appendChild( el( 'p', 'inqw-note__meta', t.source ) );
		if ( item.last_error ) {
			box.appendChild( el( 'p', 'inqw-note__meta', t.reason + ': ' + item.last_error ) );
		}
		var dl = el( 'dl', 'inqw-detail__list' );
		item.fields.forEach( function ( f ) {
			dl.appendChild( el( 'dt', 'inqw-detail__term', f.label ) );
			dl.appendChild( el( 'dd', 'inqw-detail__value', f.value ) );
		} );
		box.appendChild( dl );
		var actions = el( 'div', 'inqw-note__actions' );
		var recover = button( t.recoverBtn, 'inqw-button--primary', function () {
			recover.disabled = true;
			recover.textContent = t.working;
			window.wp.apiFetch( { path: '/inquiry-warden/v1/recovery/' + item.id + '/retry', method: 'POST' } ).then( function ( r ) {
				show( 'success', fmt( r.already_stored ? t.alreadyStored : t.recovered, r.submission_id ) );
				load( true );
			} ).catch( function () {
				show( 'error', t.recoverError );
				recover.disabled = false;
				recover.textContent = t.recoverBtn;
			} );
		} );
		actions.appendChild( recover );
		if ( cfg.canDelete ) {
			var del = button( t.discard, 'inqw-button--link', function () {
				if ( ! del.dataset.confirm ) {
					del.dataset.confirm = '1';
					del.textContent = t.confirmDiscard;
					return;
				}
				del.disabled = true;
				window.wp.apiFetch( { path: '/inquiry-warden/v1/recovery/' + item.id, method: 'DELETE' } ).then( function () {
					show( 'info', t.discarded );
					load( true );
				} ).catch( function () {
					show( 'error', t.recoverError );
					del.disabled = false;
				} );
			} );
			actions.appendChild( del );
		}
		box.appendChild( actions );
		return box;
	}
	function load( keepNotice ) {
		if ( ! keepNotice ) {
			show( 'info', '' );
		}
		window.wp.apiFetch( { path: '/inquiry-warden/v1/recovery' } ).then( function ( items ) {
			if ( ! items.length ) {
				empty();
				return;
			}
			list.textContent = '';
			var wrap = el( 'div', 'inqw-app__body' );
			items.forEach( function ( i ) {
				wrap.appendChild( card( i ) );
			} );
			list.appendChild( wrap );
		} ).catch( function () {
			list.textContent = '';
			var box = el( 'div', 'inqw-empty' );
			box.appendChild( el( 'h2', 'inqw-empty__title', t.loadError ) );
			box.appendChild( button( t.retry, '', function () {
				load();
			} ) );
			list.appendChild( box );
		} );
	}
	load();
}() );
