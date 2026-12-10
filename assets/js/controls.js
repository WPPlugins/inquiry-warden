/**
 * Inquiry Warden: form controls that replace the browser's own pickers.
 * Every input[type=date|time|number|color] inside .inqw-app keeps working as an input (its value, its input and change
 * events, label, min/max/step, disabled), but is drawn by the plugin:
 * - number: a stepper with minus and plus buttons;
 * - date: a button that opens a calendar;
 * - time: a button that opens hour, minute and AM/PM columns;
 * - color: a swatch that opens a palette and a hex field.
 * Plain JavaScript; textContent only.
 */
( function () {
	'use strict';

	var cfg = window.INQW_UI_CONFIG || {};
	var L = cfg.controls || {};
	var DONE = 'data-inqw-control';
	var openPop = null;

	function t( key, fallback ) {
		return L[ key ] || fallback;
	}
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
	function btn( cls, label, text ) {
		var b = el( 'button', cls, text );
		b.type = 'button';
		if ( label ) {
			b.setAttribute( 'aria-label', label );
		}
		return b;
	}
	function pad( n ) {
		return n < 10 ? '0' + n : String( n );
	}
	function svg( path, size ) {
		var s = document.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
		s.setAttribute( 'viewBox', '0 0 24 24' );
		s.setAttribute( 'width', String( size || 16 ) );
		s.setAttribute( 'height', String( size || 16 ) );
		s.setAttribute( 'aria-hidden', 'true' );
		s.setAttribute( 'class', 'inqw-ctl__icon' );
		var p = document.createElementNS( 'http://www.w3.org/2000/svg', 'path' );
		p.setAttribute( 'd', path );
		s.appendChild( p );
		return s;
	}
	var ICON = {
		cal: 'M5 6h14a1 1 0 011 1v12a1 1 0 01-1 1H5a1 1 0 01-1-1V7a1 1 0 011-1zM4 10h16M9 4v4M15 4v4',
		clock: 'M12 4a8 8 0 100 16 8 8 0 000-16zM12 8v4l3 2',
		left: 'M15 6l-6 6 6 6',
		right: 'M9 6l6 6-6 6',
		chevron: 'M6 9l6 6 6-6'
	};

	/* ---------- shared popover ---------- */
	function closePop() {
		if ( openPop ) {
			var p = openPop;
			openPop = null;
			if ( p.node.parentNode ) {
				p.node.parentNode.removeChild( p.node );
			}
			document.removeEventListener( 'mousedown', p.outside, true );
			document.removeEventListener( 'keydown', p.key, true );
			window.removeEventListener( 'resize', p.close );
			p.trigger.setAttribute( 'aria-expanded', 'false' );
			if ( p.focus ) {
				p.trigger.focus();
			}
		}
	}
	/** Opens `node` under `trigger`. Inside an open dialog the page is inert, so the popover goes into the dialog. */
	function popover( trigger, node, label ) {
		closePop();
		node.className += ' inqw-pop';
		node.setAttribute( 'role', 'dialog' );
		node.setAttribute( 'aria-label', label );
		var host = trigger.closest( 'dialog' ) || document.body;
		host.appendChild( node );
		var r = trigger.getBoundingClientRect();
		var w = node.offsetWidth;
		var h = node.offsetHeight;
		var left = Math.max( 8, Math.min( r.left, window.innerWidth - w - 8 ) );
		var top = r.bottom + 4;
		if ( top + h > window.innerHeight - 8 && r.top - h - 4 > 8 ) {
			top = r.top - h - 4;
		}
		node.style.left = left + 'px';
		node.style.top = top + 'px';
		var state = {
			node: node,
			trigger: trigger,
			focus: true,
			close: function () {
				closePop();
			},
			outside: function ( e ) {
				if ( ! node.contains( e.target ) && ! trigger.contains( e.target ) ) {
					state.focus = false;
					closePop();
				}
			},
			key: function ( e ) {
				if ( 'Escape' === e.key ) {
					e.stopPropagation();
					closePop();
				}
			}
		};
		document.addEventListener( 'mousedown', state.outside, true );
		document.addEventListener( 'keydown', state.key, true );
		window.addEventListener( 'resize', state.close );
		trigger.setAttribute( 'aria-expanded', 'true' );
		openPop = state;
		return state;
	}

	/* ---------- keep the real input and the drawing in step ---------- */
	function track( input, refresh ) {
		// Code that sets input.value (clearing filters, filling a saved setting) must update the drawing too.
		var proto = Object.getPrototypeOf( input );
		var desc = null;
		while ( proto && ! desc ) {
			desc = Object.getOwnPropertyDescriptor( proto, 'value' );
			proto = Object.getPrototypeOf( proto );
		}
		if ( desc && desc.set ) {
			Object.defineProperty( input, 'value', {
				configurable: true,
				get: function () {
					return desc.get.call( input );
				},
				set: function ( v ) {
					desc.set.call( input, v );
					refresh();
				}
			} );
		}
		input.addEventListener( 'input', refresh );
		input.addEventListener( 'change', refresh );
	}
	function emit( input ) {
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}
	function hide( input ) {
		input.classList.add( 'inqw-ctl__native' );
		input.tabIndex = -1;
		input.setAttribute( 'aria-hidden', 'true' );
	}

	/* ---------- number ---------- */
	function number( input ) {
		var wrap = el( 'span', 'inqw-stepper' );
		input.parentNode.insertBefore( wrap, input );
		var minus = btn( 'inqw-stepper__btn', t( 'less', 'Decrease' ), '−' );
		var plus = btn( 'inqw-stepper__btn', t( 'more', 'Increase' ), '+' );
		input.classList.add( 'inqw-stepper__input' );
		wrap.appendChild( minus );
		wrap.appendChild( input );
		wrap.appendChild( plus );
		function num( v ) {
			var x = parseFloat( v );
			return isNaN( x ) ? null : x;
		}
		function step( dir ) {
			if ( input.disabled || input.readOnly ) {
				return;
			}
			var s = num( input.step ) || 1;
			var min = num( input.min );
			var max = num( input.max );
			var cur = num( input.value );
			if ( null === cur ) {
				cur = null !== min ? min - ( dir > 0 ? s : 0 ) : 0;
			}
			var next = Math.round( ( cur + dir * s ) / s ) * s;
			next = Math.round( next * 1e6 ) / 1e6;
			if ( null !== min && next < min ) {
				next = min;
			}
			if ( null !== max && next > max ) {
				next = max;
			}
			input.value = String( next );
			emit( input );
		}
		function refresh() {
			var cur = num( input.value );
			var min = num( input.min );
			var max = num( input.max );
			minus.disabled = input.disabled || ( null !== cur && null !== min && cur <= min );
			plus.disabled = input.disabled || ( null !== cur && null !== max && cur >= max );
			wrap.classList.toggle( 'inqw-stepper--disabled', input.disabled );
		}
		minus.addEventListener( 'click', function () {
			step( -1 );
		} );
		plus.addEventListener( 'click', function () {
			step( 1 );
		} );
		input.addEventListener( 'keydown', function ( e ) {
			if ( 'ArrowUp' === e.key ) {
				e.preventDefault();
				step( 1 );
			} else if ( 'ArrowDown' === e.key ) {
				e.preventDefault();
				step( -1 );
			}
		} );
		track( input, refresh );
		refresh();
	}

	/* ---------- date ---------- */
	function parseDate( v ) {
		var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec( v || '' );
		return m ? new Date( +m[ 1 ], +m[ 2 ] - 1, +m[ 3 ] ) : null;
	}
	function isoDate( d ) {
		return d.getFullYear() + '-' + pad( d.getMonth() + 1 ) + '-' + pad( d.getDate() );
	}
	function showDate( d ) {
		return new Intl.DateTimeFormat( undefined, { dateStyle: 'medium' } ).format( d );
	}
	function date( input ) {
		var wrap = el( 'span', 'inqw-picker' );
		input.parentNode.insertBefore( wrap, input );
		var trigger = btn( 'inqw-picker__btn' );
		trigger.setAttribute( 'aria-haspopup', 'dialog' );
		trigger.setAttribute( 'aria-expanded', 'false' );
		var text = el( 'span', 'inqw-picker__text' );
		trigger.appendChild( text );
		trigger.appendChild( svg( ICON.cal, 16 ) );
		wrap.appendChild( trigger );
		wrap.appendChild( input );
		hide( input );
		var label = input.id ? document.querySelector( 'label[for="' + input.id + '"]' ) : null;
		if ( label ) {
			trigger.setAttribute( 'aria-labelledby', ( label.id = label.id || input.id + '-label' ) );
		}
		function refresh() {
			var d = parseDate( input.value );
			text.textContent = d ? showDate( d ) : ( input.placeholder || t( 'pickDate', 'Select a date' ) );
			trigger.classList.toggle( 'inqw-picker__btn--empty', ! d );
			trigger.disabled = input.disabled;
		}
		function open() {
			var sel = parseDate( input.value );
			var today = new Date();
			var view = new Date( ( sel || today ).getFullYear(), ( sel || today ).getMonth(), 1 );
			var min = parseDate( input.min );
			var max = parseDate( input.max );
			var node = el( 'div', 'inqw-cal' );
			var head = el( 'div', 'inqw-cal__head' );
			var prev = btn( 'inqw-cal__nav', t( 'prevMonth', 'Previous month' ) );
			prev.appendChild( svg( ICON.left, 16 ) );
			var next = btn( 'inqw-cal__nav', t( 'nextMonth', 'Next month' ) );
			next.appendChild( svg( ICON.right, 16 ) );
			var title = el( 'span', 'inqw-cal__title' );
			title.setAttribute( 'aria-live', 'polite' );
			head.appendChild( prev );
			head.appendChild( title );
			head.appendChild( next );
			var grid = el( 'div', 'inqw-cal__grid' );
			var foot = el( 'div', 'inqw-cal__foot' );
			var clear = btn( 'inqw-cal__link', null, t( 'clear', 'Clear' ) );
			var now = btn( 'inqw-cal__link', null, t( 'today', 'Today' ) );
			foot.appendChild( clear );
			foot.appendChild( now );
			node.appendChild( head );
			node.appendChild( grid );
			node.appendChild( foot );
			function draw() {
				title.textContent = new Intl.DateTimeFormat( undefined, { month: 'long', year: 'numeric' } ).format( view );
				grid.textContent = '';
				var first = ( new Intl.Locale( navigator.language ).weekInfo || { firstDay: 7 } ).firstDay % 7; // 0 = Sunday.
				var fmt = new Intl.DateTimeFormat( undefined, { weekday: 'short' } );
				for ( var i = 0; i < 7; i++ ) {
					var wd = el( 'span', 'inqw-cal__dow', fmt.format( new Date( 2023, 0, 1 + ( ( i + first ) % 7 ) ) ).slice( 0, 2 ) );
					wd.setAttribute( 'aria-hidden', 'true' );
					grid.appendChild( wd );
				}
				var offset = ( new Date( view.getFullYear(), view.getMonth(), 1 ).getDay() - first + 7 ) % 7;
				var days = new Date( view.getFullYear(), view.getMonth() + 1, 0 ).getDate();
				for ( var b = 0; b < offset; b++ ) {
					grid.appendChild( el( 'span', 'inqw-cal__blank' ) );
				}
				for ( var d = 1; d <= days; d++ ) {
					( function ( day ) {
						var date = new Date( view.getFullYear(), view.getMonth(), day );
						var cell = btn( 'inqw-cal__day', new Intl.DateTimeFormat( undefined, { dateStyle: 'full' } ).format( date ), String( day ) );
						if ( sel && isoDate( sel ) === isoDate( date ) ) {
							cell.className += ' inqw-cal__day--selected';
							cell.setAttribute( 'aria-pressed', 'true' );
						}
						if ( isoDate( today ) === isoDate( date ) ) {
							cell.className += ' inqw-cal__day--today';
						}
						if ( ( min && date < min ) || ( max && date > max ) ) {
							cell.disabled = true;
						}
						cell.addEventListener( 'click', function () {
							input.value = isoDate( date );
							emit( input );
							closePop();
						} );
						grid.appendChild( cell );
					}( d ) );
				}
			}
			prev.addEventListener( 'click', function () {
				view = new Date( view.getFullYear(), view.getMonth() - 1, 1 );
				draw();
			} );
			next.addEventListener( 'click', function () {
				view = new Date( view.getFullYear(), view.getMonth() + 1, 1 );
				draw();
			} );
			clear.addEventListener( 'click', function () {
				input.value = '';
				emit( input );
				closePop();
			} );
			now.addEventListener( 'click', function () {
				input.value = isoDate( new Date() );
				emit( input );
				closePop();
			} );
			draw();
			popover( trigger, node, t( 'pickDate', 'Select a date' ) );
			var focus = node.querySelector( '.inqw-cal__day--selected' ) || node.querySelector( '.inqw-cal__day--today' ) || node.querySelector( '.inqw-cal__day:not(:disabled)' );
			if ( focus ) {
				focus.focus();
			}
		}
		trigger.addEventListener( 'click', function () {
			if ( openPop && openPop.trigger === trigger ) {
				closePop();
			} else {
				open();
			}
		} );
		track( input, refresh );
		refresh();
	}

	/* ---------- time ---------- */
	function parseTime( v ) {
		var m = /^(\d{1,2}):(\d{2})/.exec( v || '' );
		return m ? { h: +m[ 1 ], m: +m[ 2 ] } : null;
	}
	function showTime( tm ) {
		return new Intl.DateTimeFormat( undefined, { hour: 'numeric', minute: '2-digit' } ).format( new Date( 2000, 0, 1, tm.h, tm.m ) );
	}
	function time( input ) {
		var wrap = el( 'span', 'inqw-picker' );
		input.parentNode.insertBefore( wrap, input );
		var trigger = btn( 'inqw-picker__btn' );
		trigger.setAttribute( 'aria-haspopup', 'dialog' );
		trigger.setAttribute( 'aria-expanded', 'false' );
		var text = el( 'span', 'inqw-picker__text' );
		trigger.appendChild( text );
		trigger.appendChild( svg( ICON.clock, 16 ) );
		wrap.appendChild( trigger );
		wrap.appendChild( input );
		hide( input );
		var label = input.id ? document.querySelector( 'label[for="' + input.id + '"]' ) : null;
		if ( label ) {
			trigger.setAttribute( 'aria-labelledby', ( label.id = label.id || input.id + '-label' ) );
		}
		function refresh() {
			var tm = parseTime( input.value );
			text.textContent = tm ? showTime( tm ) : ( input.placeholder || t( 'pickTime', 'Select a time' ) );
			trigger.classList.toggle( 'inqw-picker__btn--empty', ! tm );
			trigger.disabled = input.disabled;
		}
		function open() {
			var cur = parseTime( input.value ) || { h: 9, m: 0 };
			var h12 = cur.h % 12 || 12;
			var pm = cur.h >= 12;
			var node = el( 'div', 'inqw-time' );
			var cols = el( 'div', 'inqw-time__cols' );
			function column( labelText, values, selected, onPick ) {
				var col = el( 'div', 'inqw-time__col' );
				col.setAttribute( 'role', 'listbox' );
				col.setAttribute( 'aria-label', labelText );
				values.forEach( function ( v ) {
					var b = btn( 'inqw-time__item' + ( v.value === selected ? ' inqw-time__item--selected' : '' ), null, v.label );
					b.setAttribute( 'role', 'option' );
					b.setAttribute( 'aria-selected', v.value === selected ? 'true' : 'false' );
					b.addEventListener( 'click', function () {
						onPick( v.value );
						Array.prototype.forEach.call( col.children, function ( c ) {
							var on = c === b;
							c.classList.toggle( 'inqw-time__item--selected', on );
							c.setAttribute( 'aria-selected', on ? 'true' : 'false' );
						} );
					} );
					col.appendChild( b );
				} );
				return col;
			}
			var hours = [];
			for ( var i = 1; i <= 12; i++ ) {
				hours.push( { value: i, label: pad( i ) } );
			}
			var mins = [];
			for ( var j = 0; j < 60; j += 5 ) {
				mins.push( { value: j, label: pad( j ) } );
			}
			var rawMin = cur.m;
			if ( 0 !== rawMin % 5 ) {
				mins.push( { value: rawMin, label: pad( rawMin ) } );
				mins.sort( function ( a, b ) {
					return a.value - b.value;
				} );
			}
			cols.appendChild( column( t( 'hour', 'Hour' ), hours, h12, function ( v ) {
				h12 = v;
			} ) );
			cols.appendChild( column( t( 'minute', 'Minute' ), mins, cur.m, function ( v ) {
				cur.m = v;
			} ) );
			cols.appendChild( column( 'AM / PM', [ { value: 0, label: 'AM' }, { value: 1, label: 'PM' } ], pm ? 1 : 0, function ( v ) {
				pm = 1 === v;
			} ) );
			var foot = el( 'div', 'inqw-cal__foot' );
			var clear = btn( 'inqw-cal__link', null, t( 'clear', 'Clear' ) );
			var ok = btn( 'inqw-cal__apply', null, t( 'apply', 'Apply' ) );
			foot.appendChild( clear );
			foot.appendChild( ok );
			node.appendChild( cols );
			node.appendChild( foot );
			clear.addEventListener( 'click', function () {
				input.value = '';
				emit( input );
				closePop();
			} );
			ok.addEventListener( 'click', function () {
				var hh = ( h12 % 12 ) + ( pm ? 12 : 0 );
				input.value = pad( hh ) + ':' + pad( cur.m );
				emit( input );
				closePop();
			} );
			popover( trigger, node, t( 'pickTime', 'Select a time' ) );
			Array.prototype.forEach.call( node.querySelectorAll( '.inqw-time__item--selected' ), function ( s ) {
				s.parentNode.scrollTop = Math.max( 0, s.offsetTop - 60 );
			} );
			var f = node.querySelector( '.inqw-time__item--selected' );
			if ( f ) {
				f.focus( { preventScroll: true } );
			}
		}
		trigger.addEventListener( 'click', function () {
			if ( openPop && openPop.trigger === trigger ) {
				closePop();
			} else {
				open();
			}
		} );
		track( input, refresh );
		refresh();
	}

	/* ---------- color ---------- */
	var PALETTE = [ '#e65100', '#b91c1c', '#c2410c', '#b45309', '#15803d', '#0f766e', '#1d4ed8', '#3b4fdd', '#6d28d9', '#a21caf', '#111827', '#6b7280' ];
	function color( input ) {
		var wrap = el( 'span', 'inqw-picker' );
		input.parentNode.insertBefore( wrap, input );
		var trigger = btn( 'inqw-picker__btn' );
		trigger.setAttribute( 'aria-haspopup', 'dialog' );
		trigger.setAttribute( 'aria-expanded', 'false' );
		var sw = el( 'span', 'inqw-picker__swatch' );
		var text = el( 'span', 'inqw-picker__text' );
		trigger.appendChild( sw );
		trigger.appendChild( text );
		wrap.appendChild( trigger );
		wrap.appendChild( input );
		hide( input );
		function refresh() {
			sw.style.background = input.value;
			text.textContent = input.value.toUpperCase();
			trigger.disabled = input.disabled;
		}
		function open() {
			var node = el( 'div', 'inqw-color' );
			var grid = el( 'div', 'inqw-color__grid' );
			function set( v ) {
				input.value = v;
				emit( input );
			}
			PALETTE.forEach( function ( c ) {
				var b = btn( 'inqw-color__chip' + ( c.toLowerCase() === input.value.toLowerCase() ? ' inqw-color__chip--on' : '' ), c, '' );
				b.style.background = c;
				b.addEventListener( 'click', function () {
					set( c );
					closePop();
				} );
				grid.appendChild( b );
			} );
			var row = el( 'label', 'inqw-color__row' );
			row.appendChild( el( 'span', 'inqw-color__label', t( 'hex', 'Hex code' ) ) );
			var hex = el( 'input', 'inqw-field__control inqw-color__hex' );
			hex.type = 'text';
			hex.maxLength = 7;
			hex.value = input.value;
			hex.addEventListener( 'input', function () {
				if ( /^#[0-9a-fA-F]{6}$/.test( hex.value ) ) {
					set( hex.value.toLowerCase() );
				}
			} );
			row.appendChild( hex );
			node.appendChild( grid );
			node.appendChild( row );
			popover( trigger, node, t( 'pickColor', 'Choose a colour' ) );
			hex.focus();
		}
		trigger.addEventListener( 'click', function () {
			if ( openPop && openPop.trigger === trigger ) {
				closePop();
			} else {
				open();
			}
		} );
		track( input, refresh );
		refresh();
	}

	/* ---------- wire up ---------- */
	function enhance( input ) {
		if ( input.hasAttribute( DONE ) || ! input.closest( '.inqw-app, .inqw-modal' ) ) {
			return;
		}
		input.setAttribute( DONE, '1' );
		var type = input.type;
		if ( 'number' === type ) {
			number( input );
		} else if ( 'date' === type ) {
			date( input );
		} else if ( 'time' === type ) {
			time( input );
		} else if ( 'color' === type ) {
			color( input );
		}
	}
	function scan( root ) {
		if ( 1 !== root.nodeType ) {
			return;
		}
		if ( root.matches && root.matches( 'input[type="number"],input[type="date"],input[type="time"],input[type="color"]' ) ) {
			enhance( root );
		}
		if ( root.querySelectorAll ) {
			Array.prototype.forEach.call( root.querySelectorAll( 'input[type="number"],input[type="date"],input[type="time"],input[type="color"]' ), enhance );
		}
	}
	function start() {
		scan( document.body );
		if ( window.MutationObserver ) {
			new MutationObserver( function ( list ) {
				list.forEach( function ( m ) {
					Array.prototype.forEach.call( m.addedNodes, scan );
				} );
			} ).observe( document.body, { childList: true, subtree: true } );
		}
	}
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
