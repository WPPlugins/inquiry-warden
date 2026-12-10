/**
 * Inquiry Warden: shared interface helpers. Plain JavaScript; textContent only.
 * - window.INQW_UI.tileIcon( kind ): the round icon of an overview tile.
 * - window.INQW_UI.loader( size, label ): the loading indicator ('lg' panel loader with the logo, 'sm' inline spinner).
 * - While any REST request runs, a thin progress line shows under the top bar.
 * - Every native select.inqw-field__control is upgraded to the design-system dropdown. The select stays in the page
 *   (visually hidden), so code that reads select.value or listens to "change" keeps working.
 */
( function () {
	'use strict';

	var SVGNS = 'http://www.w3.org/2000/svg';
	var PATHS = {
		success: 'M5 12.5l4.5 4.5L19 7.5',
		warning: 'M12 7v6M12 17h.01',
		danger: 'M7 7l10 10M17 7L7 17',
		neutral: 'M4 19V5M4 19h16M8 15l4-4 3 3 5-6',
		chevron: 'M6 9l6 6 6-6'
	};

	function svg( cls, path ) {
		var s = document.createElementNS( SVGNS, 'svg' );
		s.setAttribute( 'viewBox', '0 0 24 24' );
		s.setAttribute( 'aria-hidden', 'true' );
		s.setAttribute( 'class', cls );
		var p = document.createElementNS( SVGNS, 'path' );
		p.setAttribute( 'd', path );
		s.appendChild( p );
		return s;
	}

	function tileIcon( kind ) {
		var wrap = document.createElement( 'span' );
		wrap.className = 'inqw-stats__icon';
		wrap.appendChild( svg( 'inqw-stats__svg', PATHS[ kind ] || PATHS.neutral ) );
		return wrap;
	}

	var cfg = window.INQW_UI_CONFIG || {};

	function loader( size, label ) {
		var box = document.createElement( 'div' );
		box.className = 'inqw-loader' + ( 'sm' === size ? ' inqw-loader--sm' : '' );
		box.setAttribute( 'role', 'status' );
		var ring = document.createElement( 'span' );
		ring.className = 'inqw-loader__ring';
		ring.setAttribute( 'aria-hidden', 'true' );
		if ( 'sm' !== size && cfg.logo ) {
			var img = document.createElement( 'img' );
			img.className = 'inqw-loader__logo';
			img.src = cfg.logo;
			img.alt = '';
			ring.appendChild( img );
		}
		box.appendChild( ring );
		var text = document.createElement( 'span' );
		text.className = 'inqw-loader__label';
		text.textContent = label || cfg.loading || '';
		box.appendChild( text );
		return box;
	}

	// Busy line under the top bar while REST requests are running.
	var pending = 0;
	function busy( delta ) {
		pending = Math.max( 0, pending + delta );
		var top = document.querySelector( '.inqw-top' );
		if ( top ) {
			top.classList.toggle( 'inqw-top--busy', pending > 0 );
		}
	}
	if ( window.wp && window.wp.apiFetch && window.wp.apiFetch.use ) {
		window.wp.apiFetch.use( function ( options, next ) {
			busy( 1 );
			var req = next( options );
			var done = function () {
				busy( -1 );
			};
			req.then( done, done );
			return req;
		} );
	}

	var valueDesc = Object.getOwnPropertyDescriptor( HTMLSelectElement.prototype, 'value' );

	function closeAll( except ) {
		var open = document.querySelectorAll( 'details.inqw-dropdown[open]' );
		for ( var i = 0; i < open.length; i++ ) {
			if ( open[ i ] !== except ) {
				open[ i ].removeAttribute( 'open' );
			}
		}
	}

	function upgrade( select ) {
		if ( select.getAttribute( 'data-inqw-dd' ) || select.multiple || select.size > 1 ) {
			return;
		}
		select.setAttribute( 'data-inqw-dd', '1' );

		var box = document.createElement( 'details' );
		box.className = 'inqw-dropdown';
		var trigger = document.createElement( 'summary' );
		trigger.className = 'inqw-dropdown__trigger';
		trigger.setAttribute( 'role', 'button' );
		trigger.setAttribute( 'aria-haspopup', 'listbox' );
		var current = document.createElement( 'span' );
		trigger.appendChild( current );
		trigger.appendChild( svg( 'inqw-dropdown__chevron', PATHS.chevron ) );
		var menu = document.createElement( 'ul' );
		menu.className = 'inqw-dropdown__menu';
		menu.setAttribute( 'role', 'listbox' );
		box.appendChild( trigger );
		box.appendChild( menu );

		function items() {
			return menu.querySelectorAll( '.inqw-dropdown__option:not([aria-disabled="true"])' );
		}
		function refresh() {
			var opt = select.options[ select.selectedIndex ];
			current.textContent = opt ? opt.text : '';
			current.className = opt && '' === opt.value && '' === opt.text ? 'inqw-dropdown__value--placeholder' : '';
			var lis = menu.children;
			for ( var i = 0; i < lis.length; i++ ) {
				lis[ i ].setAttribute( 'aria-selected', i === select.selectedIndex ? 'true' : 'false' );
			}
			trigger.setAttribute( 'aria-disabled', select.disabled ? 'true' : 'false' );
		}
		function build() {
			menu.textContent = '';
			for ( var i = 0; i < select.options.length; i++ ) {
				var o = select.options[ i ];
				var li = document.createElement( 'li' );
				li.className = 'inqw-dropdown__option';
				li.setAttribute( 'role', 'option' );
				li.setAttribute( 'tabindex', '-1' );
				li.setAttribute( 'data-index', String( i ) );
				li.textContent = o.text;
				if ( o.disabled ) {
					li.setAttribute( 'aria-disabled', 'true' );
				}
				menu.appendChild( li );
			}
			refresh();
		}
		function choose( li ) {
			if ( ! li || 'true' === li.getAttribute( 'aria-disabled' ) ) {
				return;
			}
			var idx = parseInt( li.getAttribute( 'data-index' ), 10 );
			if ( idx !== select.selectedIndex ) {
				select.selectedIndex = idx;
				refresh();
				select.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
			box.removeAttribute( 'open' );
			trigger.focus();
		}
		function focusOption( step ) {
			var list = items();
			if ( ! list.length ) {
				return;
			}
			var at = Array.prototype.indexOf.call( list, document.activeElement );
			var next = at < 0 ? ( step > 0 ? 0 : list.length - 1 ) : Math.max( 0, Math.min( list.length - 1, at + step ) );
			list[ next ].focus();
		}

		menu.addEventListener( 'click', function ( e ) {
			choose( e.target.closest( '.inqw-dropdown__option' ) );
		} );
		trigger.addEventListener( 'click', function ( e ) {
			if ( select.disabled ) {
				e.preventDefault();
				return;
			}
			closeAll( box );
			// Open upwards when the menu would not fit below (for example at the bottom of a dialog).
			window.setTimeout( function () {
				box.classList.remove( 'inqw-dropdown--up' );
				if ( ! box.open ) {
					return;
				}
				var bound = box.closest( '.inqw-modal__body' );
				var limit = bound ? bound.getBoundingClientRect().bottom : window.innerHeight;
				var need = menu.getBoundingClientRect().bottom;
				var room = box.getBoundingClientRect().top - ( bound ? bound.getBoundingClientRect().top : 0 );
				if ( need > limit && room > menu.offsetHeight ) {
					box.classList.add( 'inqw-dropdown--up' );
				}
			}, 0 );
		} );
		box.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key && box.open ) {
				box.removeAttribute( 'open' );
				trigger.focus();
			} else if ( 'ArrowDown' === e.key || 'ArrowUp' === e.key ) {
				e.preventDefault();
				if ( select.disabled ) {
					return;
				}
				if ( ! box.open ) {
					box.setAttribute( 'open', '' );
					var sel = menu.querySelector( '[aria-selected="true"]' );
					if ( sel && 'true' !== sel.getAttribute( 'aria-disabled' ) ) {
						sel.focus();
					} else {
						focusOption( 1 );
					}
				} else {
					focusOption( 'ArrowDown' === e.key ? 1 : -1 );
				}
			} else if ( ( 'Enter' === e.key || ' ' === e.key ) && e.target.classList.contains( 'inqw-dropdown__option' ) ) {
				e.preventDefault();
				choose( e.target );
			}
		} );

		Object.defineProperty( select, 'value', {
			configurable: true,
			get: function () {
				return valueDesc.get.call( this );
			},
			set: function ( v ) {
				valueDesc.set.call( this, v );
				refresh();
			}
		} );
		new MutationObserver( build ).observe( select, { childList: true, subtree: true, attributes: true, attributeFilter: [ 'disabled' ] } );
		select.addEventListener( 'change', refresh );

		select.classList.add( 'inqw-dropdown__native' );
		select.setAttribute( 'tabindex', '-1' );
		select.setAttribute( 'aria-hidden', 'true' );
		select.parentNode.insertBefore( box, select.nextSibling );
		build();
	}

	function scan( node ) {
		if ( 1 !== node.nodeType ) {
			return;
		}
		if ( node.matches && node.matches( 'select.inqw-field__control' ) ) {
			upgrade( node );
		}
		var found = node.querySelectorAll ? node.querySelectorAll( 'select.inqw-field__control' ) : [];
		for ( var i = 0; i < found.length; i++ ) {
			upgrade( found[ i ] );
		}
	}

	document.addEventListener( 'click', function ( e ) {
		if ( ! e.target.closest || ! e.target.closest( 'details.inqw-dropdown' ) ) {
			closeAll( null );
		}
	} );

	/** Tabs: buttons [data-inqw-tab-btn] show the panels [data-inqw-tab]; a card without a tab (add-on cards) belongs to "pro". */
	function initTabs() {
		// Only the real tab bar of a screen (role tablist); the Alerts and Inbox filters also use data-inqw="tabs".
		var bar = document.querySelector( '[data-inqw="tabs"][role="tablist"]' );
		if ( ! bar ) {
			return;
		}
		var scope = document.querySelector( '[data-inqw="tabs-main"]' ) || bar.parentNode;
		var buttons = bar.querySelectorAll( '[data-inqw-tab-btn]' );
		function panels() {
			var list = scope.querySelectorAll( ':scope > [data-inqw-tab], :scope > .inqw-app__card:not([data-inqw-tab])' );
			return Array.prototype.slice.call( list );
		}
		function tabOf( p ) {
			return p.getAttribute( 'data-inqw-tab' ) || 'pro';
		}
		function show( id ) {
			var known = false;
			Array.prototype.forEach.call( buttons, function ( b ) {
				var on = b.getAttribute( 'data-inqw-tab-btn' ) === id;
				known = known || on;
				b.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				b.setAttribute( 'tabindex', on ? '0' : '-1' );
			} );
			if ( ! known ) {
				if ( 'general' !== id ) {
					show( 'general' );
				}
				return;
			}
			panels().forEach( function ( p ) {
				p.hidden = tabOf( p ) !== id;
			} );
			try {
				window.history.replaceState( null, '', '#' + id );
			} catch ( e ) {}
		}
		function current() {
			var on = bar.querySelector( '[aria-selected="true"]' );
			return on ? on.getAttribute( 'data-inqw-tab-btn' ) : '';
		}
		/** A user's switch: listeners on the bar may cancel the "inqw:tabchange" event (for example to ask about unsaved changes). */
		function go( id ) {
			if ( id === current() ) {
				return;
			}
			var ev = new CustomEvent( 'inqw:tabchange', { cancelable: true, detail: { from: current(), to: id } } );
			if ( bar.dispatchEvent( ev ) ) {
				show( id );
				// "Saved" / "Rule added" notes belong to the tab they were made on; do not carry them to the next one.
				[ 'notice', 'rules-msg', 'channels-msg', 'iss-msg', 'esc-msg', 'q-msg' ].forEach( function ( n ) {
					var m = document.querySelector( '[data-inqw="' + n + '"]' );
					if ( m ) {
						m.textContent = '';
					}
				} );
			}
		}
		Array.prototype.forEach.call( buttons, function ( b, i ) {
			b.addEventListener( 'click', function () {
				go( b.getAttribute( 'data-inqw-tab-btn' ) );
			} );
			b.addEventListener( 'keydown', function ( e ) {
				var step = 'ArrowRight' === e.key || 'ArrowDown' === e.key ? 1 : ( 'ArrowLeft' === e.key || 'ArrowUp' === e.key ? -1 : 0 );
				if ( step ) {
					e.preventDefault();
					var next = buttons[ ( i + step + buttons.length ) % buttons.length ];
					next.focus();
					go( next.getAttribute( 'data-inqw-tab-btn' ) );
				}
			} );
		} );
		showTab = show;
		show( window.location.hash.replace( '#', '' ) || 'general' );
	}

	var showTab = function () {};

	/**
	 * Custom alert (replaces the browser confirm). opts: { title, text, actions: [ { label, value, kind: 'primary'|'danger'|'' } ] }.
	 * The first action is the safe one: it has the focus and Escape picks it. cb( value ) runs once.
	 */
	function alertBox( opts, cb ) {
		var opener = document.activeElement;
		var overlay = document.createElement( 'div' );
		overlay.className = 'inqw-alert';
		var panel = document.createElement( 'div' );
		panel.className = 'inqw-alert__panel';
		panel.setAttribute( 'role', 'alertdialog' );
		panel.setAttribute( 'aria-modal', 'true' );
		panel.setAttribute( 'aria-labelledby', 'inqw-alert-title' );
		panel.setAttribute( 'aria-describedby', 'inqw-alert-text' );
		var icon = document.createElement( 'span' );
		icon.className = 'inqw-alert__icon';
		icon.setAttribute( 'aria-hidden', 'true' );
		icon.textContent = '!';
		var body = document.createElement( 'div' );
		body.className = 'inqw-alert__body';
		var title = document.createElement( 'h2' );
		title.className = 'inqw-alert__title';
		title.id = 'inqw-alert-title';
		title.textContent = opts.title;
		var text = document.createElement( 'p' );
		text.className = 'inqw-alert__text';
		text.id = 'inqw-alert-text';
		text.textContent = opts.text;
		var row = document.createElement( 'div' );
		row.className = 'inqw-alert__actions';
		var btns = [];
		var done = false;
		// The safe action (flagged "safe", else the first) has the focus and answers Escape.
		var safe = opts.actions.filter( function ( a ) {
			return a.safe;
		} )[ 0 ] || opts.actions[ 0 ];
		var safeBtn = null;
		function close( value ) {
			if ( done ) {
				return;
			}
			done = true;
			document.removeEventListener( 'keydown', onKey, true );
			overlay.remove();
			if ( opener && opener.focus ) {
				opener.focus();
			}
			cb( value );
		}
		function onKey( e ) {
			if ( 'Escape' === e.key ) {
				e.preventDefault();
				close( safe.value );
			} else if ( 'Tab' === e.key ) {
				var at = btns.indexOf( document.activeElement );
				e.preventDefault();
				btns[ ( at + ( e.shiftKey ? -1 : 1 ) + btns.length ) % btns.length ].focus();
			}
		}
		opts.actions.forEach( function ( a ) {
			var b = document.createElement( 'button' );
			b.type = 'button';
			b.className = 'inqw-button' + ( a.kind ? ' inqw-button--' + a.kind : '' ) + ( a.start ? ' inqw-alert__start' : '' );
			b.textContent = a.label;
			if ( a === safe ) {
				safeBtn = b;
			}
			b.addEventListener( 'click', function () {
				close( a.value );
			} );
			btns.push( b );
			row.appendChild( b );
		} );
		var head = document.createElement( 'div' );
		head.className = 'inqw-alert__head';
		body.appendChild( title );
		body.appendChild( text );
		head.appendChild( icon );
		head.appendChild( body );
		panel.appendChild( head );
		panel.appendChild( row );
		overlay.appendChild( panel );
		document.body.appendChild( overlay );
		document.addEventListener( 'keydown', onKey, true );
		( safeBtn || btns[ 0 ] ).focus();
	}

	function start() {
		initTabs();
		watchFeedback();
		scan( document.body );
		new MutationObserver( function ( list ) {
			for ( var i = 0; i < list.length; i++ ) {
				for ( var j = 0; j < list[ i ].addedNodes.length; j++ ) {
					scan( list[ i ].addedNodes[ j ] );
				}
			}
		} ).observe( document.body, { childList: true, subtree: true } );
	}

	/**
	 * Formats a Date in the website time zone (cfg.tz: an IANA name such as "Asia/Dhaka" or an offset such as "+06:00").
	 * Falls back to the browser's zone only if the configured one cannot be used.
	 */
	function fmtDate( date, opts ) {
		var o = opts || { dateStyle: 'medium', timeStyle: 'short' };
		var tz = cfg.tz || '';
		if ( isNaN( date.getTime() ) ) {
			return '';
		}
		var m = /^([+-])(\d{2}):?(\d{2})$/.exec( tz );
		try {
			if ( m ) {
				var mins = ( '-' === m[ 1 ] ? -1 : 1 ) * ( parseInt( m[ 2 ], 10 ) * 60 + parseInt( m[ 3 ], 10 ) );
				return new Intl.DateTimeFormat( undefined, Object.assign( {}, o, { timeZone: 'UTC' } ) ).format( new Date( date.getTime() + mins * 60000 ) );
			}
			if ( tz ) {
				return new Intl.DateTimeFormat( undefined, Object.assign( {}, o, { timeZone: tz } ) ).format( date );
			}
		} catch ( e ) {
			// Unknown zone name: use the browser's.
		}
		return new Intl.DateTimeFormat( undefined, o ).format( date );
	}

	/**
	 * Snackbar: every notification of the plugin ("saved", "could not be saved", "channel added" ...) shows here,
	 * bottom centre, and goes away by itself (errors stay longer). It lives in the top layer (popover), so it is
	 * also visible above an open dialog. toast( 'success' | 'error' | 'info', text ).
	 */
	var toastBox = null;
	function toast( kind, text ) {
		if ( ! text ) {
			return;
		}
		if ( ! toastBox ) {
			toastBox = document.createElement( 'div' );
			toastBox.className = 'inqw-snackbars';
			toastBox.setAttribute( 'popover', 'manual' );
			document.body.appendChild( toastBox );
		}
		// While a modal dialog is open the rest of the page is inert: the snackbar then lives inside the dialog.
		var host = document.querySelector( 'dialog[open]' ) || document.body;
		if ( toastBox.parentNode !== host ) {
			host.appendChild( toastBox );
		}
		var item = document.createElement( 'div' );
		var k = 'error' === kind ? 'error' : ( 'info' === kind ? 'info' : 'success' );
		item.className = 'inqw-snackbar inqw-snackbar--' + k;
		item.setAttribute( 'role', 'error' === k ? 'alert' : 'status' );
		var msg = document.createElement( 'span' );
		msg.className = 'inqw-snackbar__text';
		msg.textContent = text;
		var close = document.createElement( 'button' );
		close.type = 'button';
		close.className = 'inqw-snackbar__close';
		close.setAttribute( 'aria-label', cfg.close || 'Close' );
		close.appendChild( svg( 'inqw-snackbar__x', PATHS.danger ) );
		item.appendChild( msg );
		item.appendChild( close );
		function gone() {
			if ( item.parentNode ) {
				item.parentNode.removeChild( item );
			}
			if ( toastBox && ! toastBox.children.length && toastBox.hidePopover ) {
				try {
					toastBox.hidePopover();
				} catch ( e ) {}
			}
		}
		close.addEventListener( 'click', gone );
		while ( toastBox.children.length >= 3 ) {
			toastBox.removeChild( toastBox.firstChild );
		}
		toastBox.appendChild( item );
		if ( toastBox.showPopover ) {
			try {
				// Hide and show again so it stacks above a dialog opened after the last snackbar.
				toastBox.hidePopover();
				toastBox.showPopover();
			} catch ( e ) {}
		}
		window.setTimeout( gone, 'error' === k ? 9000 : 5000 );
	}

	/** Small status regions that only ever hold a one-off result are turned into snackbars (the region stays empty). */
	var FEEDBACK = [ 'rules-msg', 'channels-msg', 'esc-msg', 'q-msg', 'iss-msg', 'wh-msg', 'api-msg', 'brand-msg' ];
	function watchFeedback() {
		if ( ! window.MutationObserver ) {
			return;
		}
		FEEDBACK.forEach( function ( n ) {
			var node = document.querySelector( '[data-inqw="' + n + '"]' );
			if ( ! node ) {
				return;
			}
			new MutationObserver( function () {
				var text = node.textContent.trim();
				if ( text ) {
					node.textContent = '';
					toast( /could not|couldn.t|not valid|invalid|must be|must |failed|error|not allowed|enter |give |choose |refused/i.test( text ) ? 'error' : 'success', text );
				}
			} ).observe( node, { childList: true, characterData: true, subtree: true } );
		} );
	}

	/**
	 * Asks before a destructive action, with the same custom alert as the rest of the plugin.
	 * confirmBox( { title, text, yes }, onYes ): "yes" is the label of the destructive button; Cancel is the safe one.
	 */
	function confirmBox( opts, onYes ) {
		alertBox( {
			title: opts.title,
			text: opts.text,
			actions: [
				{ label: cfg.cancel || 'Cancel', value: 'no', safe: true },
				{ label: opts.yes, value: 'yes', kind: 'danger' }
			]
		}, function ( choice ) {
			if ( 'yes' === choice ) {
				onYes();
			}
		} );
	}

	/** Turns a delivery reason code ("timeout", "blocked_address", "http_405" ...) into plain language. */
	function reason( code ) {
		var r = cfg.reasons || {};
		var c = String( code || '' );
		var h = /^http_(\d{3})$/.exec( c );
		if ( h && r.http ) {
			return r.http.replace( '%s', h[ 1 ] );
		}
		return r[ c ] || c;
	}

	window.INQW_UI = {
		toast: toast,
		confirmBox: confirmBox,
		reason: reason,
		fmtDate: fmtDate,
		tileIcon: tileIcon,
		loader: loader,
		alertBox: alertBox,
		showTab: function ( id ) {
			showTab( id );
		}
	};
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
