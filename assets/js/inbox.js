/**
 * Inquiry Warden: Inbox screen (submission list, search/filter, details).
 * Plain JavaScript. All values are inserted with textContent.
 */
( function () {
	'use strict';

	var cfg = window.INQW_INBOX || { forms: [], builders: {}, canPrivate: false, i18n: {} };
	var t = cfg.i18n;
	var root = document.querySelector( '[data-inqw="app"]' );
	if ( ! root || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	var $ = function ( n ) {
		return root.querySelector( '[data-inqw="' + n + '"]' );
	};
	var els = {
		rows: $( 'rows' ), state: $( 'state' ), pagination: $( 'pagination' ), summary: $( 'summary' ),
		pageinfo: $( 'pageinfo' ), prev: $( 'prev' ), next: $( 'next' ), notice: $( 'notice' ), live: $( 'live' ),
		filters: $( 'filters' ), clear: $( 'clear' ), dialog: $( 'dialog' ), dialogTitle: $( 'dialog-title' ),
		dialogBody: $( 'dialog-body' ), dialogClose: $( 'dialog-close' ), table: $( 'table' ), tabs: $( 'tabs' )
	};
	var form = els.filters.elements;
	var PER_PAGE = 20;
	var KEYS = [ 'search', 'form_id', 'builder', 'status', 'duplicate', 'date_from', 'date_to', 'field_key', 'field_value' ];
	var state = { tab: 'inbox', page: 1, orderby: 'submitted_at', order: 'desc', search: '', form_id: '', builder: '', status: '', duplicate: '', date_from: '', date_to: '', field_key: '', field_value: '' };
	var requestId = 0;
	var lastFocus = null;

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
	function fmt( tpl ) {
		var a = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return tpl.replace( /%(\d+\$)?[ds]/g, function ( m, p ) {
			return String( a[ p ? parseInt( p, 10 ) - 1 : i++ ] );
		} );
	}
	function date( iso ) {
		return iso ? window.INQW_UI.fmtDate( new Date( iso ), { dateStyle: 'medium', timeStyle: 'short' } ) : t.none;
	}
	function announce( m ) {
		els.live.textContent = '';
		window.setTimeout( function () {
			els.live.textContent = m;
		}, 50 );
	}
	function badge( text, kind ) {
		return el( 'span', 'inqw-badge' + ( kind ? ' inqw-badge--' + kind : '' ), text );
	}
	function cell( cls, text ) {
		return el( 'td', 'inqw-table__cell' + ( cls ? ' ' + cls : '' ), text );
	}
	function showNotice( kind, msg ) {
		window.INQW_UI.toast( kind, msg );
	}

	/* ----- list rendering ----- */
	function skeleton() {
		els.rows.textContent = '';
		for ( var i = 0; i < 5; i++ ) {
			var tr = el( 'tr', 'inqw-table__row' );
			for ( var c = 0; c < 6; c++ ) {
				var td = cell( [ 1, 3 ].indexOf( c ) > -1 ? 'inqw-table__cell--optional' : '' );
				td.appendChild( el( 'span', 'inqw-skeleton' ) );
				tr.appendChild( td );
			}
			els.rows.appendChild( tr );
		}
		els.state.hidden = true;
		els.pagination.hidden = true;
	}
	function showState( title, text, retry ) {
		els.rows.textContent = '';
		els.state.textContent = '';
		var box = el( 'div', 'inqw-empty' );
		box.appendChild( el( 'h2', 'inqw-empty__title', title ) );
		box.appendChild( el( 'p', 'inqw-empty__text', text ) );
		if ( retry ) {
			var b = el( 'button', 'inqw-button', t.retry );
			b.type = 'button';
			b.addEventListener( 'click', load );
			box.appendChild( b );
		}
		els.state.appendChild( box );
		els.state.hidden = false;
		els.pagination.hidden = true;
	}
	function render( items ) {
		els.rows.textContent = '';
		els.state.hidden = true;
		items.forEach( function ( s ) {
			var tr = el( 'tr', 'inqw-table__row' + ( 'unread' === s.status ? ' inqw-table__row--unread' : '' ) );
			var from = cell();
			var open = el( 'button', 'inqw-button inqw-button--link', s.name || s.email || s.phone || '#' + s.id );
			open.type = 'button';
			open.addEventListener( 'click', function () {
				openDetails( s.id, open );
			} );
			from.appendChild( open );
			if ( s.name && s.email ) {
				from.appendChild( document.createElement( 'br' ) );
				from.appendChild( el( 'small', 'inqw-table__cell--muted', s.email ) );
			}
			tr.appendChild( from );
			tr.appendChild( cell( 'inqw-table__cell--optional inqw-table__cell--muted', s.preview || t.none ) );
			tr.appendChild( cell( '', s.form_name ) );
			tr.appendChild( cell( 'inqw-table__cell--optional', s.builder_label ) );
			tr.appendChild( cell( '', date( s.submitted_at ) ) );
			var flags = cell();
			if ( 'unread' === s.status ) {
				flags.appendChild( badge( t.unread, 'info' ) );
			}
			if ( s.is_starred ) {
				flags.appendChild( badge( t.starred, 'warning' ) );
			}
			if ( s.is_archived ) {
				flags.appendChild( badge( t.archived ) );
			}
			if ( s.is_synthetic ) {
				flags.appendChild( badge( t.test ) );
			}
			if ( 'suspected' === s.duplicate_class ) {
				flags.appendChild( badge( t.dupSuspected, 'warning' ) );
			} else if ( 'confirmed' === s.duplicate_class ) {
				flags.appendChild( badge( t.dupConfirmed, 'danger' ) );
			}
			tr.appendChild( flags );
			els.rows.appendChild( tr );
		} );
	}
	function paginate( total, pages ) {
		if ( total < 1 ) {
			els.pagination.hidden = true;
			return;
		}
		els.summary.textContent = fmt( t.showing, ( state.page - 1 ) * PER_PAGE + 1, Math.min( total, state.page * PER_PAGE ), total );
		els.pageinfo.textContent = fmt( t.pageOf, state.page, pages );
		els.prev.disabled = state.page <= 1;
		els.next.disabled = state.page >= pages;
		els.pagination.hidden = false;
	}
	function reflect() {
		els.tabs.querySelectorAll( '[data-tab]' ).forEach( function ( b ) {
			var on = b.getAttribute( 'data-tab' ) === state.tab;
			b.classList.toggle( 'inqw-segmented__button--active', on );
			b.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
		} );
		els.table.querySelectorAll( '[data-sort-th]' ).forEach( function ( th ) {
			var k = th.getAttribute( 'data-sort-th' );
			th.setAttribute( 'aria-sort', k === state.orderby ? ( 'asc' === state.order ? 'ascending' : 'descending' ) : 'none' );
		} );
	}

	/* ----- data ----- */
	function params() {
		var p = new URLSearchParams();
		p.set( 'page', String( state.page ) );
		p.set( 'per_page', String( PER_PAGE ) );
		p.set( 'tab', state.tab );
		p.set( 'orderby', state.orderby );
		p.set( 'order', state.order );
		KEYS.forEach( function ( k ) {
			if ( state[ k ] ) {
				p.set( k, state[ k ] );
			}
		} );
		return p;
	}
	function syncUrl() {
		var p = new URLSearchParams( window.location.search );
		KEYS.concat( [ 'tab', 'orderby', 'order', 'paged' ] ).forEach( function ( k ) {
			p.delete( k );
		} );
		KEYS.forEach( function ( k ) {
			if ( state[ k ] ) {
				p.set( k, state[ k ] );
			}
		} );
		if ( 'inbox' !== state.tab ) {
			p.set( 'tab', state.tab );
		}
		if ( 'submitted_at' !== state.orderby ) {
			p.set( 'orderby', state.orderby );
		}
		if ( 'desc' !== state.order ) {
			p.set( 'order', state.order );
		}
		if ( state.page > 1 ) {
			p.set( 'paged', String( state.page ) );
		}
		window.history.replaceState( null, '', window.location.pathname + '?' + p.toString() );
	}
	function load() {
		var id = ++requestId;
		skeleton();
		reflect();
		syncUrl();
		els.table.setAttribute( 'aria-busy', 'true' );
		window.wp.apiFetch( { path: '/inquiry-warden/v1/submissions?' + params().toString(), parse: false } )
			.then( function ( res ) {
				var total = parseInt( res.headers.get( 'X-WP-Total' ) || '0', 10 );
				var pages = parseInt( res.headers.get( 'X-WP-TotalPages' ) || '1', 10 );
				var limited = 'limited' === res.headers.get( 'X-Inqw-Search-Scope' );
				return res.json().then( function ( items ) {
					if ( id !== requestId ) {
						return;
					}
					showNotice( 'info', limited ? t.limitedSearch : '' );
					if ( state.page > pages && total > 0 ) {
						state.page = pages;
						return load();
					}
					if ( ! items.length ) {
						var filtered = KEYS.some( function ( k ) {
							return !! state[ k ];
						} ) || 'inbox' !== state.tab;
						showState( filtered ? t.noMatchTitle : t.noneTitle, filtered ? t.noMatchText : t.noneText, false );
						announce( filtered ? t.noMatchTitle : t.noneTitle );
					} else {
						render( items );
						paginate( total, pages );
						announce( t.loaded );
					}
				} );
			} )
			.catch( function () {
				if ( id === requestId ) {
					showState( t.loadError, '', true );
					announce( t.loadError );
				}
			} )
			.finally( function () {
				if ( id === requestId ) {
					els.table.removeAttribute( 'aria-busy' );
				}
			} );
	}

	/* ----- flags and notes ----- */
	var current = null;
	var dirty = false;
	var toolbarEl = null;
	var statusEl = null;

	function flagCall( id, action ) {
		return window.wp.apiFetch( { path: '/inquiry-warden/v1/submissions/' + id + '/flag', method: 'POST', data: { action: action } } );
	}
	function button( label, cls, onClick ) {
		var b = el( 'button', 'inqw-button' + ( cls ? ' ' + cls : '' ), label );
		b.type = 'button';
		b.addEventListener( 'click', onClick );
		return b;
	}
	function renderToolbar() {
		if ( ! toolbarEl ) {
			return;
		}
		toolbarEl.textContent = '';
		var s = current;
		if ( statusEl ) {
			statusEl.textContent = 'unread' === s.status ? t.unread : t.read;
		}
		var defs = [
			[ 'unread' === s.status ? t.markRead : t.markUnread, 'unread' === s.status ? 'read' : 'unread' ],
			[ s.is_starred ? t.unstar : t.star, s.is_starred ? 'unstar' : 'star' ],
			[ s.is_archived ? t.restore : t.archive, s.is_archived ? 'restore' : 'archive' ]
		];
		defs.forEach( function ( d ) {
			var b = button( d[ 0 ], '', function () {
				b.disabled = true;
				flagCall( s.id, d[ 1 ] ).then( function ( r ) {
					s.status = r.status;
					s.is_starred = r.is_starred;
					s.is_archived = r.is_archived;
					dirty = true;
					showNotice( 'info', '' );
					renderToolbar();
				} ).catch( function () {
					showNotice( 'error', t.flagError );
					b.disabled = false;
				} );
			} );
			toolbarEl.appendChild( b );
		} );
	}

	function noteNode( n, list ) {
		var box = el( 'div', 'inqw-note' );
		var meta = n.author + ' · ' + date( n.created_at ) + ( n.edited_at ? ' · ' + t.edited + ' ' + date( n.edited_at ) : '' );
		box.appendChild( el( 'p', 'inqw-note__meta', meta ) );
		var body = el( 'p', 'inqw-note__content', n.content );
		box.appendChild( body );
		if ( n.can_edit ) {
			var actions = el( 'div', 'inqw-note__actions' );
			var edit = button( t.edit, 'inqw-button--link', function () {
				var area = el( 'textarea', 'inqw-field__control inqw-field__control--textarea' );
				area.value = n.content;
				area.maxLength = 5000;
				area.setAttribute( 'aria-label', t.edit );
				var save = button( t.save, 'inqw-button--primary', function () {
					save.disabled = true;
					window.wp.apiFetch( { path: '/inquiry-warden/v1/notes/' + n.id, method: 'PUT', data: { content: area.value } } ).then( function ( u ) {
						box.replaceWith( noteNode( u, list ) );
					} ).catch( function () {
						showNotice( 'error', t.noteError );
						save.disabled = false;
					} );
				} );
				var cancel = button( t.cancel, '', function () {
					box.replaceWith( noteNode( n, list ) );
				} );
				var form2 = el( 'div', 'inqw-note__form' );
				form2.appendChild( area );
				var row = el( 'div', 'inqw-note__actions' );
				row.appendChild( save );
				row.appendChild( cancel );
				form2.appendChild( row );
				box.textContent = '';
				box.appendChild( form2 );
				area.focus();
			} );
			var del = button( t.delete, 'inqw-button--link', function () {
				if ( ! del.dataset.confirm ) {
					del.dataset.confirm = '1';
					del.textContent = t.confirmDelete;
					return;
				}
				del.disabled = true;
				window.wp.apiFetch( { path: '/inquiry-warden/v1/notes/' + n.id, method: 'DELETE' } ).then( function () {
					box.remove();
					if ( ! list.querySelector( '.inqw-note' ) ) {
						list.appendChild( el( 'p', 'inqw-note__empty', t.noNotes ) );
					}
				} ).catch( function () {
					showNotice( 'error', t.noteError );
					del.disabled = false;
				} );
			} );
			actions.appendChild( edit );
			actions.appendChild( del );
			box.appendChild( actions );
		}
		return box;
	}
	function renderNotes( s ) {
		var sec = section( t.notes );
		var list = el( 'div' );
		if ( s.notes.length ) {
			s.notes.forEach( function ( n ) {
				list.appendChild( noteNode( n, list ) );
			} );
		} else {
			list.appendChild( el( 'p', 'inqw-note__empty', t.noNotes ) );
		}
		sec.appendChild( list );
		if ( s.can_note ) {
			var wrap = el( 'div', 'inqw-note__form' );
			var label = el( 'label', 'inqw-field__label', t.noteLabel );
			var area = el( 'textarea', 'inqw-field__control inqw-field__control--textarea' );
			area.maxLength = 5000;
			area.id = 'inqw-new-note';
			label.htmlFor = 'inqw-new-note';
			var add = button( t.addNote, 'inqw-button--primary', function () {
				if ( ! area.value.trim() ) {
					return;
				}
				add.disabled = true;
				window.wp.apiFetch( { path: '/inquiry-warden/v1/submissions/' + s.id + '/notes', method: 'POST', data: { content: area.value } } ).then( function ( n ) {
					var empty = list.querySelector( '.inqw-note__empty' );
					if ( empty ) {
						empty.remove();
					}
					list.appendChild( noteNode( n, list ) );
					area.value = '';
				} ).catch( function () {
					showNotice( 'error', t.noteError );
				} ).finally( function () {
					add.disabled = false;
				} );
			} );
			wrap.appendChild( label );
			wrap.appendChild( area );
			wrap.appendChild( add );
			sec.appendChild( wrap );
		}
	}

	/* ----- details ----- */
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
	function section( title ) {
		var s = el( 'div', 'inqw-detail__section' );
		s.appendChild( el( 'h3', 'inqw-detail__heading', title ) );
		els.dialogBody.appendChild( s );
		return s;
	}
	function valueText( v ) {
		return Array.isArray( v ) ? v.join( ', ' ) : String( v );
	}
	function size( n ) {
		return n >= 1048576 ? ( n / 1048576 ).toFixed( 1 ) + ' MB' : n >= 1024 ? ( n / 1024 ).toFixed( 1 ) + ' KB' : n + ' B';
	}
	function openDetails( id, trigger ) {
		lastFocus = trigger;
		els.dialogTitle.textContent = t.details;
		els.dialogBody.textContent = '';
		els.dialogBody.appendChild( el( 'span', 'inqw-skeleton' ) );
		if ( ! els.dialog.open ) {
			els.dialog.showModal();
		}
		window.wp.apiFetch( { path: '/inquiry-warden/v1/submissions/' + id } ).then( function ( s ) {
			els.dialogTitle.textContent = s.form.name || t.details;
			els.dialogBody.textContent = '';
			current = s;
			toolbarEl = null;
			statusEl = null;
			if ( s.can_manage ) {
				toolbarEl = el( 'div', 'inqw-modal__toolbar' );
				els.dialogBody.appendChild( toolbarEl );
				renderToolbar();
				if ( 'unread' === s.status ) {
					flagCall( s.id, 'read' ).then( function ( r ) {
						s.status = r.status;
						dirty = true;
						renderToolbar();
					} ).catch( function () {} );
				}
			}
			if ( ! s.private_visible ) {
				var n = el( 'div', 'inqw-notice inqw-notice--info' );
				n.appendChild( el( 'p', 'inqw-notice__text', t.hiddenNote ) );
				els.dialogBody.appendChild( n );
			}
			if ( s.duplicate_of ) {
				var dsec = section( t.dupSuspected );
				var texts = { suspected: t.dupOf, confirmed: t.dupOfConfirmed, not_duplicate: t.dupOfNot };
				var dmsg = el( 'p', null, fmt( texts[ s.duplicate_class ] || t.dupOf, s.duplicate_of ) );
				dsec.appendChild( dmsg );
				if ( s.can_manage ) {
					var drow = el( 'div', 'inqw-note__actions' );
					[ [ t.dupConfirmBtn, 'confirmed' ], [ t.dupNotBtn, 'not_duplicate' ] ].forEach( function ( d ) {
						var db = button( d[ 0 ], '', function () {
							db.disabled = true;
							window.wp.apiFetch( { path: '/inquiry-warden/v1/submissions/' + s.id + '/duplicate', method: 'POST', data: { 'class': d[ 1 ] } } ).then( function ( r ) {
								s.duplicate_class = r.duplicate_class;
								dmsg.textContent = fmt( texts[ r.duplicate_class ], s.duplicate_of );
								dirty = true;
								drow.querySelectorAll( 'button' ).forEach( function ( b ) {
									b.disabled = b.textContent === d[ 0 ];
								} );
							} ).catch( function () {
								showNotice( 'error', t.dupError );
								db.disabled = false;
							} );
						} );
						db.disabled = s.duplicate_class === d[ 1 ];
						drow.appendChild( db );
					} );
					dsec.appendChild( drow );
				}
			}
			statusEl = el( 'span', null, 'unread' === s.status ? t.unread : t.read );
			var info = section( t.details );
			var src = s.source_url ? el( 'a', null, s.source_url ) : document.createTextNode( t.none );
			if ( s.source_url ) {
				src.href = s.source_url;
				src.rel = 'noopener';
				src.target = '_blank';
			}
			info.appendChild( dl( [
				[ t.dForm, s.form.name ], [ t.dBuilder, s.builder_label ], [ t.dSubmitted, date( s.submitted_at ) ],
				[ t.dCaptured, date( s.captured_at ) ], [ t.dStatus, statusEl ],
				[ t.dSource, src ], [ t.dProcessing, s.processing_status ], [ t.dSync, 'local_only' === s.sync_status ? t.localOnly : s.sync_status ]
			] ) );
			if ( s.meta.ip || s.meta.user_agent ) {
				var v = section( t.dVisitor );
				var pairs = [];
				if ( s.meta.ip ) {
					pairs.push( [ t.dIp, s.meta.ip ] );
				}
				if ( s.meta.user_agent ) {
					pairs.push( [ t.dUa, s.meta.user_agent ] );
				}
				v.appendChild( dl( pairs ) );
			}
			var vals = section( t.dValues );
			if ( s.fields.length ) {
				var tb = el( 'table', 'inqw-table' );
				var hr = el( 'tr' );
				[ t.fieldCol, t.valueCol ].forEach( function ( h ) {
					var th = el( 'th', 'inqw-table__heading', h );
					th.scope = 'col';
					hr.appendChild( th );
				} );
				var head = el( 'thead', 'inqw-table__head' );
				head.appendChild( hr );
				tb.appendChild( head );
				var body = el( 'tbody' );
				s.fields.forEach( function ( f ) {
					var tr = el( 'tr', 'inqw-table__row' );
					tr.appendChild( el( 'td', 'inqw-table__cell inqw-table__cell--muted', f.label ) );
					tr.appendChild( el( 'td', 'inqw-table__cell', f.not_stored ? t.notStored : valueText( f.value ) ) );
					body.appendChild( tr );
				} );
				tb.appendChild( body );
				vals.appendChild( tb );
			} else {
				vals.appendChild( el( 'p', null, t.noValues ) );
			}
			if ( s.attachments.length ) {
				var at = section( t.dAttachments );
				var ul = el( 'ul', 'inqw-detail__links' );
				s.attachments.forEach( function ( a ) {
					var li = el( 'li' );
					li.appendChild( document.createTextNode( a.name + ' (' + size( a.size_bytes ) + ( a.mime_type ? ', ' + a.mime_type : '' ) + ') ' ) );
					if ( a.download_url ) {
						var dl = el( 'a', null, t.download );
						dl.href = a.download_url;
						li.appendChild( dl );
					} else if ( 'stored' !== a.status ) {
						li.appendChild( badge( t[ 'att_' + a.status ] || a.status, 'blocked' === a.status || 'failed' === a.status ? 'danger' : '' ) );
					}
					ul.appendChild( li );
				} );
				at.appendChild( ul );
			}
			var tl = section( t.dTimeline );
			tl.setAttribute( 'data-inqw', 'timeline' );
			window.wp.apiFetch( { path: '/inquiry-warden/v1/submissions/' + s.id + '/delivery-timeline' } ).then( function ( d ) {
				var ult = el( 'ul', 'inqw-detail__links' );
				d.steps.forEach( function ( st ) {
					var li = el( 'li' );
					li.appendChild( el( 'span', 'inqw-badge' + ( { done: ' inqw-badge--success', failed: ' inqw-badge--danger', warn: ' inqw-badge--warning' }[ st.status ] || '' ), t.tlState[ st.status ] || st.status ) );
					li.appendChild( document.createTextNode( ' ' + st.title + ( st.at ? ' · ' + date( st.at ) : '' ) + ( st.detail ? ' - ' + st.detail : '' ) ) );
					ult.appendChild( li );
				} );
				tl.appendChild( ult );
			} ).catch( function () {
				tl.appendChild( el( 'p', null, t.loadError ) );
			} );
			if ( s.status_history.length ) {
				var hs = section( t.dHistory );
				var ul2 = el( 'ul', 'inqw-detail__links' );
				s.status_history.forEach( function ( h ) {
					ul2.appendChild( el( 'li', null, date( h.at ) + ': ' + ( h.from || '' ) + ' → ' + h.to ) );
				} );
				hs.appendChild( ul2 );
			}
			if ( s.logs.length ) {
				var lg = section( t.dLogs );
				var ul3 = el( 'ul', 'inqw-detail__links' );
				s.logs.forEach( function ( l ) {
					ul3.appendChild( el( 'li', null, date( l.at ) + ' [' + l.level + '] ' + l.message ) );
				} );
				lg.appendChild( ul3 );
			}
			renderNotes( s );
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
		if ( dirty ) {
			dirty = false;
			load();
		}
		if ( lastFocus && document.body.contains( lastFocus ) ) {
			lastFocus.focus();
		}
	} );

	/* ----- events ----- */
	var timer;
	function apply() {
		KEYS.forEach( function ( k ) {
			state[ k ] = form[ k ] ? form[ k ].value.trim() : '';
		} );
		state.page = 1;
		load();
	}
	els.filters.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
	} );
	[ 'search', 'field_key', 'field_value' ].forEach( function ( k ) {
		form[ k ].addEventListener( 'input', function () {
			window.clearTimeout( timer );
			timer = window.setTimeout( apply, 250 );
		} );
	} );
	[ 'form_id', 'builder', 'status', 'duplicate', 'date_from', 'date_to' ].forEach( function ( k ) {
		form[ k ].addEventListener( 'change', apply );
	} );
	els.clear.addEventListener( 'click', function () {
		KEYS.forEach( function ( k ) {
			form[ k ].value = '';
		} );
		apply();
	} );
	els.tabs.querySelectorAll( '[data-tab]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			state.tab = b.getAttribute( 'data-tab' );
			state.page = 1;
			load();
		} );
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
	els.table.querySelectorAll( '[data-sort]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			var k = b.getAttribute( 'data-sort' );
			if ( state.orderby === k ) {
				state.order = 'asc' === state.order ? 'desc' : 'asc';
			} else {
				state.orderby = k;
				state.order = 'submitted_at' === k ? 'desc' : 'asc';
			}
			state.page = 1;
			load();
		} );
	} );

	/* ----- export ----- */
	var exportBox = $( 'export' );
	if ( cfg.canExport && cfg.exportUrl ) {
		exportBox.hidden = false;
		exportBox.querySelectorAll( '[data-export]' ).forEach( function ( b ) {
			b.addEventListener( 'click', function () {
				var p = params();
				[ 'page', 'per_page', 'orderby', 'order' ].forEach( function ( k ) {
					p.delete( k );
				} );
				p.set( 'format', b.getAttribute( 'data-export' ) );
				var a = document.createElement( 'a' );
				a.href = cfg.exportUrl + '&' + p.toString();
				a.download = '';
				document.body.appendChild( a );
				a.click();
				a.remove();
			} );
		} );
	}

	/* ----- import ----- */
	var importDialog = $( 'import-dialog' );
	var importBody = $( 'import-body' );
	var importOpen = $( 'import-open' );
	function renderImport() {
		importBody.textContent = '';
		importBody.appendChild( el( 'p', null, t.importHelp ) );
		var wrap = el( 'div', 'inqw-field' );
		var label = el( 'label', 'inqw-field__label', t.importFile );
		var input = el( 'input', 'inqw-field__control' );
		input.type = 'file';
		input.accept = '.json,.csv';
		input.id = 'inqw-import-file';
		label.htmlFor = 'inqw-import-file';
		wrap.appendChild( label );
		wrap.appendChild( input );
		importBody.appendChild( wrap );
		var out = el( 'div', 'inqw-import__result' );
		var go = button( t.importPreview, 'inqw-button--primary', function () {
			if ( ! input.files.length ) {
				return;
			}
			go.disabled = true;
			go.textContent = t.importWorking;
			out.textContent = '';
			var fd = new FormData();
			fd.append( 'file', input.files[ 0 ] );
			window.wp.apiFetch( { path: '/inquiry-warden/v1/import/preview', method: 'POST', body: fd } ).then( function ( r ) {
				var box = el( 'div', 'inqw-notice inqw-notice--info' );
				box.appendChild( el( 'p', 'inqw-notice__text', fmt( t.importSummary, r.valid, r.duplicates, r.invalid ) ) );
				out.appendChild( box );
				if ( r.problems.length ) {
					out.appendChild( el( 'h3', 'inqw-detail__heading', t.importProblems ) );
					var ul = el( 'ul', 'inqw-detail__links' );
					r.problems.forEach( function ( p ) {
						ul.appendChild( el( 'li', null, fmt( t.importRow, p.row, p.reason ) ) );
					} );
					out.appendChild( ul );
				}
				if ( r.valid > 0 ) {
					var confirmBtn = button( fmt( t.importConfirm, r.valid ), 'inqw-button--primary', function () {
						confirmBtn.disabled = true;
						confirmBtn.textContent = t.importWorking;
						window.wp.apiFetch( { path: '/inquiry-warden/v1/import/commit', method: 'POST', data: { token: r.token } } ).then( function ( d ) {
							out.textContent = '';
							var done = el( 'div', 'inqw-notice inqw-notice--success' );
							done.appendChild( el( 'p', 'inqw-notice__text', fmt( t.importDone, d.inserted, d.duplicates, d.failed ) ) );
							out.appendChild( done );
							dirty = true;
						} ).catch( function () {
							out.textContent = '';
							var e = el( 'div', 'inqw-notice inqw-notice--error' );
							e.appendChild( el( 'p', 'inqw-notice__text', t.importError ) );
							out.appendChild( e );
						} );
					} );
					out.appendChild( confirmBtn );
				} else {
					out.appendChild( el( 'p', null, t.importNothing ) );
				}
			} ).catch( function ( err ) {
				var e = el( 'div', 'inqw-notice inqw-notice--error' );
				e.appendChild( el( 'p', 'inqw-notice__text', ( err && err.message ) ? err.message : t.importError ) );
				out.appendChild( e );
			} ).finally( function () {
				go.disabled = false;
				go.textContent = t.importPreview;
			} );
		} );
		importBody.appendChild( go );
		importBody.appendChild( out );
	}
	if ( cfg.canImport ) {
		importOpen.hidden = false;
		exportBox.hidden = false;
		if ( ! cfg.canExport ) {
			exportBox.querySelectorAll( '[data-export]' ).forEach( function ( b ) {
				b.hidden = true;
			} );
		}
		importOpen.addEventListener( 'click', function () {
			renderImport();
			importDialog.showModal();
		} );
		$( 'import-close' ).addEventListener( 'click', function () {
			importDialog.close();
		} );
		importDialog.addEventListener( 'close', function () {
			if ( dirty ) {
				dirty = false;
				load();
			}
		} );
	}

	/* ----- init ----- */
	cfg.forms.forEach( function ( f ) {
		var o = el( 'option', null, f.name );
		o.value = String( f.id );
		form.form_id.appendChild( o );
	} );
	Object.keys( cfg.builders ).forEach( function ( slug ) {
		var o = el( 'option', null, cfg.builders[ slug ] );
		o.value = slug;
		form.builder.appendChild( o );
	} );
	$( 'custom-field' ).hidden = ! cfg.canPrivate;
	$( 'custom-field-value' ).hidden = ! cfg.canPrivate;
	var q = new URLSearchParams( window.location.search );
	KEYS.forEach( function ( k ) {
		state[ k ] = ( q.get( k ) || '' ).slice( 0, 200 );
		if ( form[ k ] ) {
			form[ k ].value = state[ k ];
		}
	} );
	state.tab = [ 'inbox', 'starred', 'archived', 'all' ].indexOf( q.get( 'tab' ) ) > -1 ? q.get( 'tab' ) : 'inbox';
	state.orderby = [ 'submitted_at', 'form', 'builder' ].indexOf( q.get( 'orderby' ) ) > -1 ? q.get( 'orderby' ) : 'submitted_at';
	state.order = 'asc' === q.get( 'order' ) ? 'asc' : 'desc';
	state.page = Math.max( 1, parseInt( q.get( 'paged' ) || '1', 10 ) || 1 );
	load();
}() );
