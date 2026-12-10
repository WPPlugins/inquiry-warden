/**
 * Inquiry Warden: Settings screen, one Save button per tab.
 * - The Save button at the top saves the settings of the tab that is open, and is disabled while nothing changed.
 * - A tab with unsaved changes shows a dot. Leaving it (another tab, another screen) asks first, with the custom alert.
 * It drives the save buttons of the sections (settings.js) and hides them, so every section keeps its own save request.
 */
( function () {
	'use strict';

	var cfg = window.INQW_SETTINGS || { i18n: {} };
	var t = cfg.i18n;
	var root = document.querySelector( '[data-inqw="app"]' );
	var ui = window.INQW_UI;
	if ( ! root || ! ui || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	var btn = root.querySelector( '[data-inqw="tab-save"]' );
	var bar = root.querySelector( '[data-inqw="tabs"]' );
	var form = root.querySelector( '[data-inqw="form"]' );
	if ( ! btn || ! bar || ! form ) {
		return;
	}
	function $( n ) {
		return root.querySelector( '[data-inqw="' + n + '"]' );
	}

	// What a tab holds: its settings sections, and the buttons that save them.
	var GROUPS = {
		general: [ 'form' ],
		alerts: [ 'quiet', 'escalation' ],
		detection: [ 'issues', 'statuspage', 'conversion' ],
		access: [ 'access' ]
	};
	var SAVE_BUTTONS = {
		alerts: [ 'q-save', 'esc-save' ],
		detection: [ 'iss-save', 'sp-save', 'conv-save' ],
		access: [ 'access-save' ]
	};
	var base = {};
	var dirty = {};
	var saving = false;
	var leaving = false;
	var inflight = 0;
	var started = 0;
	var failed = false;

	function controls( tab ) {
		var list = [];
		( GROUPS[ tab ] || [] ).forEach( function ( n ) {
			var box = $( n );
			if ( box ) {
				Array.prototype.forEach.call( box.querySelectorAll( 'input, select, textarea' ), function ( c ) {
					if ( ! c.hasAttribute( 'data-inqw-nodirty' ) && 'hidden' !== c.type && 'submit' !== c.type ) {
						list.push( c );
					}
				} );
			}
		} );
		return list;
	}
	function snapshot( tab ) {
		return controls( tab ).map( function ( c ) {
			return 'checkbox' === c.type || 'radio' === c.type ? c.checked : c.value;
		} );
	}
	function restore( tab ) {
		var vals = base[ tab ] || [];
		controls( tab ).forEach( function ( c, i ) {
			if ( i >= vals.length ) {
				return;
			}
			if ( 'checkbox' === c.type || 'radio' === c.type ) {
				c.checked = vals[ i ];
			} else {
				c.value = vals[ i ];
			}
			c.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
		dirty[ tab ] = false;
		refresh();
	}
	function active() {
		var on = bar.querySelector( '[aria-selected="true"]' );
		return on ? on.getAttribute( 'data-inqw-tab-btn' ) : '';
	}
	function anyDirty() {
		return Object.keys( dirty ).some( function ( k ) {
			return dirty[ k ];
		} );
	}
	function refresh() {
		var tab = active();
		btn.disabled = saving || ! ( GROUPS[ tab ] && dirty[ tab ] );
		Array.prototype.forEach.call( bar.querySelectorAll( '[data-inqw-tab-btn]' ), function ( b ) {
			b.classList.toggle( 'inqw-tabs__tab--dirty', !! dirty[ b.getAttribute( 'data-inqw-tab-btn' ) ] );
		} );
	}
	var roleBusy = false;
	function check( tab ) {
		if ( ! base[ tab ] || ( 'access' === tab && roleBusy ) ) {
			return;
		}
		dirty[ tab ] = JSON.stringify( snapshot( tab ) ) !== JSON.stringify( base[ tab ] );
		refresh();
	}

	// The first touch of a section records how its tab looked before; later edits are compared with that.
	function wireSection( tab, n ) {
		var box = $( n );
		if ( ! box ) {
			return;
		}
		[ 'focusin', 'pointerdown' ].forEach( function ( type ) {
			box.addEventListener( type, function () {
				if ( ! base[ tab ] ) {
					base[ tab ] = snapshot( tab );
				}
			}, true );
		} );
		[ 'input', 'change' ].forEach( function ( type ) {
			box.addEventListener( type, function () {
				check( tab );
			} );
		} );
	}

	// The save buttons of the sections are driven from the top: hide them, and any footer left empty.
	function hideSaveButtons( names ) {
		names.forEach( function ( n ) {
			var b = $( n );
			if ( b ) {
				b.hidden = true;
			}
		} );
		Array.prototype.forEach.call( root.querySelectorAll( '.inqw-settings__footer' ), function ( f ) {
			var kids = Array.prototype.slice.call( f.children );
			if ( kids.length && kids.every( function ( k ) {
				return k.hidden;
			} ) ) {
				f.hidden = true;
			}
		} );
	}

	Object.keys( GROUPS ).forEach( function ( tab ) {
		GROUPS[ tab ].forEach( function ( n ) {
			wireSection( tab, n );
		} );
	} );
	Object.keys( SAVE_BUTTONS ).forEach( function ( tab ) {
		hideSaveButtons( SAVE_BUTTONS[ tab ] );
	} );

	// Add-ons put their own settings sections under the top Save button:
	// INQW_SETTINGS_TABS.register( tab, [ section data-inqw names ], [ their save button data-inqw names ] ).
	window.INQW_SETTINGS_TABS = {
		register: function ( tab, sections, buttons ) {
			GROUPS[ tab ] = ( GROUPS[ tab ] || [] ).concat( sections );
			SAVE_BUTTONS[ tab ] = ( SAVE_BUTTONS[ tab ] || [] ).concat( buttons );
			sections.forEach( function ( n ) {
				wireSection( tab, n );
			} );
			hideSaveButtons( buttons );
			refresh();
		}
	};

	// The role picker only loads another role; it is not an edit. Its own handler (settings.js) has already
	// painted the new role, so the new look is the new starting point.
	var role = $( 'access-role' );
	if ( role ) {
		role.setAttribute( 'data-inqw-nodirty', '1' );
		role.addEventListener( 'change', function () {
			roleBusy = true;
			window.setTimeout( function () {
				roleBusy = false;
				base.access = snapshot( 'access' );
				dirty.access = false;
				refresh();
			}, 0 );
		} );
	}

	// Watch the requests, to know when a save has finished and whether it worked.
	window.wp.apiFetch.use( function ( options, next ) {
		inflight++;
		started++;
		var p = next( options );
		p.then( function () {
			inflight--;
		}, function () {
			inflight--;
			failed = true;
		} );
		return p;
	} );

	function waitIdle( cb ) {
		var quiet = 0;
		var waited = 0;
		( function tick() {
			waited += 100;
			quiet = 0 === inflight ? quiet + 1 : 0;
			if ( quiet >= 3 || waited > 20000 ) {
				cb();
				return;
			}
			window.setTimeout( tick, 100 );
		}() );
	}

	function saveTab( tab, done ) {
		if ( saving || ! GROUPS[ tab ] ) {
			return;
		}
		saving = true;
		failed = false;
		started = 0;
		btn.disabled = true;
		btn.textContent = t.saving;
		if ( 'general' === tab ) {
			form.requestSubmit();
		} else {
			SAVE_BUTTONS[ tab ].forEach( function ( n ) {
				var b = $( n );
				if ( b && ! b.disabled ) {
					b.click();
				}
			} );
		}
		window.setTimeout( function () {
			waitIdle( function () {
				var ok = ! failed && started > 0;
				saving = false;
				btn.textContent = t.save;
				if ( ok ) {
					base[ tab ] = snapshot( tab );
					dirty[ tab ] = false;
				}
				refresh();
				if ( done ) {
					done( ok );
				}
			} );
		}, 50 );
	}

	btn.addEventListener( 'click', function () {
		saveTab( active() );
	} );

	function ask( goOn ) {
		var tab = active();
		ui.alertBox( {
			title: t.unsavedTitle,
			text: t.unsavedText,
			actions: [
				{ label: t.unsavedDiscard, value: 'discard', kind: 'discard', start: true },
				{ label: t.unsavedStay, value: 'stay', safe: true },
				{ label: t.unsavedSave, value: 'save', kind: 'primary' }
			]
		}, function ( choice ) {
			if ( 'discard' === choice ) {
				restore( tab );
				goOn();
			} else if ( 'save' === choice ) {
				saveTab( tab, function ( ok ) {
					if ( ok ) {
						goOn();
					}
				} );
			}
		} );
	}

	// Another tab.
	bar.addEventListener( 'inqw:tabchange', function ( e ) {
		var from = e.detail.from;
		if ( ! dirty[ from ] ) {
			window.setTimeout( refresh, 0 );
			return;
		}
		e.preventDefault();
		ask( function () {
			ui.showTab( e.detail.to );
			refresh();
		} );
	} );

	// Another screen (a link) or a closed or reloaded page.
	document.addEventListener( 'click', function ( e ) {
		var a = e.target.closest ? e.target.closest( 'a[href]' ) : null;
		if ( ! a || leaving || ! anyDirty() || a.target === '_blank' || e.defaultPrevented || e.ctrlKey || e.metaKey || e.shiftKey ) {
			return;
		}
		var href = a.getAttribute( 'href' );
		if ( ! href || 0 === href.indexOf( '#' ) || 0 === href.indexOf( 'javascript:' ) ) {
			return;
		}
		e.preventDefault();
		ask( function () {
			leaving = true;
			window.location.href = a.href;
		} );
	}, true );
	window.addEventListener( 'beforeunload', function ( e ) {
		if ( ! leaving && anyDirty() ) {
			e.preventDefault();
			e.returnValue = '';
		}
	} );

	refresh();
}() );
