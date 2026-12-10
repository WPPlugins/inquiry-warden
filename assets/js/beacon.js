/**
 * Inquiry Warden: anonymous form view beacon (only loaded when the site owner enabled conversion tracking).
 * Sends one request per form per page load, no cookies, no identifiers. Does nothing for Do Not Track / Global Privacy Control.
 */
( function () {
	'use strict';
	var cfg = window.INQW_BEACON;
	if ( ! cfg || ! cfg.url || ! cfg.forms || ! cfg.forms.length ) {
		return;
	}
	if ( '1' === navigator.doNotTrack || 'yes' === navigator.doNotTrack || window.doNotTrack === '1' || navigator.globalPrivacyControl ) {
		return;
	}
	cfg.forms.forEach( function ( id ) {
		var body = JSON.stringify( { form_id: id } );
		try {
			fetch( cfg.url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: body, keepalive: true, credentials: 'omit' } ).catch( function () {} );
		} catch ( e ) {
			/* never break the page */
		}
	} );
}() );
