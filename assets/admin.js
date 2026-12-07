/* Viks — AI Manager admin: key tools, unsaved marker, live character preview, visual scenarios editor, copy button. */
( function () {
	'use strict';
	var A = window.ViksAIAdmin || {};
	var T = A.i18n || {};
	var form = document.querySelector( '.viks-ui-form' );
	if ( ! form ) {
		return;
	}
	var $ = function ( sel, root ) {
		return ( root || form ).querySelector( sel );
	};
	var $$ = function ( sel, root ) {
		return Array.prototype.slice.call( ( root || form ).querySelectorAll( sel ) );
	};
	function el( tag, cls, text ) {
		var e = document.createElement( tag );
		if ( cls ) {
			e.className = cls;
		}
		if ( null !== text && undefined !== text ) {
			e.textContent = text;
		}
		return e;
	}

	/* ---------- unsaved marker ---------- */
	var dirtyEl = $( '.viks-ui-dirty' );
	function markDirty() {
		if ( dirtyEl ) {
			dirtyEl.hidden = false;
		}
	}
	form.addEventListener( 'input', markDirty );
	form.addEventListener( 'change', markDirty );

	/* ---------- API key: show / test ---------- */
	$$( '.viks-ui-show' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			var i = document.getElementById( b.getAttribute( 'data-target' ) );
			i.type = 'password' === i.type ? 'text' : 'password';
		} );
	} );
	/* ---------- AI provider: show its key and models ---------- */
	var provBox = $( '[data-viks-provider]' );
	if ( provBox ) {
		var provSync = function () {
			var on = provBox.querySelector( 'input:checked' );
			var val = on ? on.value : 'openai';
			$$( '[data-viks-prov]', document ).forEach( function ( x ) {
				x.hidden = x.getAttribute( 'data-viks-prov' ) !== val;
			} );
		};
		provBox.addEventListener( 'change', provSync );
		provSync();
	}

	/* ---------- model dropdown: prices + cost estimate (one per provider) ---------- */
	function money( v ) {
		return '$' + v.toFixed( v < 1 && Math.round( v * 1000 ) % 10 ? 3 : 2 );
	}
	function showPrice( modelSel ) {
		var modelBox = modelSel.closest( '.viks-ui-model' );
		var o = modelSel.options[ modelSel.selectedIndex ];
		var custom = '__custom' === o.value;
		var put = function ( key, text ) {
			var n = modelBox.querySelector( '[data-p="' + key + '"]' );
			if ( n ) {
				n.textContent = text;
			}
		};
		modelBox.querySelector( '.viks-ui-model-custom' ).hidden = ! custom;
		modelBox.querySelector( '.viks-ui-price__row' ).hidden = custom;
		if ( custom ) {
			put( 'note', T.customHint );
			put( 'month', '' );
			return;
		}
		var k = parseFloat( o.getAttribute( 'data-k' ) );
		var daily = parseInt( modelBox.getAttribute( 'data-daily' ), 10 ) || 0;
		put( 'in', o.getAttribute( 'data-in' ) );
		put( 'cached', o.getAttribute( 'data-cached' ) );
		put( 'out', o.getAttribute( 'data-out' ) );
		put( 'k', '≈ ' + money( k ) );
		put( 'note', ( o.getAttribute( 'data-unavailable' ) ? '⚠ ' + T.unavail + '. ' : '' ) + ( o.getAttribute( 'data-note' ) || '' ) );
		put( 'month', daily ? T.month.replace( '%1$s', daily ).replace( '%2$s', money( k / 1000 * daily * 30 ) ) : '' );
	}
	$$( 'select[data-viks-model]' ).forEach( function ( sel ) {
		sel.addEventListener( 'change', function () {
			showPrice( sel );
		} );
		showPrice( sel );
	} );
	function markAvailable( modelSel, ids ) {
		if ( ! modelSel || ! Array.isArray( ids ) ) {
			return;
		}
		Array.prototype.forEach.call( modelSel.options, function ( o ) {
			if ( '__custom' === o.value ) {
				return;
			}
			var off = ids.indexOf( o.value ) === -1;
			var base = o.textContent.replace( /\s+\(.*\)\s*$/, '' ).trim();
			o.textContent = base + ( off ? '  (' + T.unavail + ')' : '' );
			if ( off ) {
				o.setAttribute( 'data-unavailable', '1' );
			} else {
				o.removeAttribute( 'data-unavailable' );
			}
		} );
		showPrice( modelSel );
	}

	/* ---------- test the key of the provider shown ---------- */
	function post( data ) {
		var body = new FormData();
		Object.keys( data ).forEach( function ( k ) {
			body.append( k, data[ k ] );
		} );
		body.append( 'nonce', A.nonce );
		return fetch( A.ajax, { method: 'POST', body: body, credentials: 'same-origin' } ).then( function ( r ) {
			return r.json();
		} );
	}
	$$( '.viks-ui-test' ).forEach( function ( test ) {
		var box = test.closest( '.viks-ui-field' );
		var out = box && box.querySelector( '.viks-ui-test-result' );
		if ( ! out ) {
			return;
		}
		test.addEventListener( 'click', function () {
			out.className = 'viks-ui-test-result';
			out.textContent = T.testing;
			post( { action: 'viks_am_test', provider: test.getAttribute( 'data-provider' ) || '' } )
				.then( function ( j ) {
					var ok = j && j.success;
					out.className = 'viks-ui-test-result ' + ( ok ? 'is-ok' : 'is-fail' );
					out.textContent = ok ? T.ok : T.fail + ' ' + ( j && j.data && j.data.message ? j.data.message : '?' );
					if ( ok && j.data && j.data.models ) {
						var prov = test.closest( '[data-viks-prov]' );
						markAvailable( prov ? prov.querySelector( 'select[data-viks-model]' ) : null, j.data.models );
					}
				} )
				.catch( function () {
					out.className = 'viks-ui-test-result is-fail';
					out.textContent = T.fail;
				} );
		} );
	} );

	/* ---------- reuse the key of another Vicsor plugin ---------- */
	$$( '[data-viks-reuse]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			b.disabled = true;
			post( { action: 'viks_am_reuse_key', provider: b.getAttribute( 'data-viks-reuse' ) || '' } )
				.then( function ( j ) {
					if ( j && j.success ) {
						window.location.reload();
						return;
					}
					b.disabled = false;
					window.alert( T.fail + ' ' + ( j && j.data && j.data.message ? j.data.message : '?' ) );
				} )
				.catch( function () {
					b.disabled = false;
				} );
		} );
	} );

	/* ---------- knowledge base rebuild ---------- */
	var kbBtns = document.querySelectorAll( '[data-kb-run]' );
	var kbOut = $( '[data-kb-status]' );
	var kbLock = function ( on ) {
		Array.prototype.forEach.call( kbBtns, function ( b ) {
			b.disabled = on;
		} );
	};
	Array.prototype.forEach.call( kbBtns, function ( kbBtn ) {
		kbBtn.addEventListener( 'click', function () {
			kbLock( true );
			var first = true;
			var force = 'full' === kbBtn.getAttribute( 'data-kb-run' );
			var next = function () {
				var body = new FormData();
				body.append( 'action', 'viks_am_kb' );
				body.append( 'nonce', A.nonce );
				if ( first ) {
					body.append( 'start', '1' );
					if ( force ) {
						body.append( 'force', '1' );
					}
					first = false;
				}
				fetch( A.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
					.then( function ( r ) {
						return r.json();
					} )
					.then( function ( j ) {
						if ( ! j || ! j.success ) {
							throw new Error( 'ajax' );
						}
						var d = j.data;
						if ( d.done < d.total ) {
							kbOut.className = 'viks-ui-test-result';
							kbOut.textContent = T.kbProgress.replace( '%1$s', d.done ).replace( '%2$s', d.total );
							next();
						} else {
							kbOut.className = 'viks-ui-test-result is-ok';
							kbOut.textContent = T.kbDone.replace( '%s', d.count );
							setTimeout( function () {
								window.location.reload();
							}, 1500 );
						}
					} )
					.catch( function ( e ) {
						kbOut.className = 'viks-ui-test-result is-fail';
						kbOut.textContent = T.kbFail + ' ' + ( e && e.message ? e.message : '' );
						kbLock( false );
					} );
			};
			next();
		} );
	} );

	/* ---------- live character preview ---------- */
	var fox = document.querySelector( '.viks-ui-pfox' );
	$$( '[data-preview]' ).forEach( function ( input ) {
		var what = input.getAttribute( 'data-preview' );
		var apply = function () {
			var v = input.value;
			if ( 'size' === what ) {
				if ( fox ) {
					fox.style.setProperty( '--s', v + 'px' );
				}
				var o = $( '.viks-ui-out' );
				if ( o ) {
					o.textContent = v + ' px';
				}
				return;
			}
			var target = document.querySelector( '[data-out="' + what + '"]' );
			if ( ! target ) {
				return;
			}
			if ( 'quick' === what ) {
				target.textContent = '';
				v.split( /\n/ ).map( function ( s ) {
					return s.trim();
				} ).filter( Boolean ).slice( 0, 4 ).forEach( function ( s ) {
					target.appendChild( el( 'span', '', s ) );
				} );
			} else {
				target.textContent = v;
			}
		};
		input.addEventListener( 'input', apply );
	} );

	/* ---------- copy privacy text ---------- */
	var copyBtn = $( '[data-copy]' );
	if ( copyBtn ) {
		copyBtn.addEventListener( 'click', function () {
			var src = $( '[data-copy-src]' );
			var done = function () {
				copyBtn.textContent = T.copied;
			};
			if ( navigator.clipboard ) {
				navigator.clipboard.writeText( src.value ).then( done );
			} else {
				src.select();
				document.execCommand( 'copy' );
				done();
			}
		} );
	}

	/* ---------- scenarios editor ---------- */
	var dataEl = $( '.viks-ui-rules-data' );
	var listEl = $( '[data-rules]' );
	if ( ! dataEl || ! listEl ) {
		return;
	}
	var jsonEl = $( '[data-rules-json]' );
	var jsonErr = $( '[data-rules-json-error]' );
	var rules = [];
	try {
		rules = JSON.parse( dataEl.value || '[]' );
	} catch ( e ) {
		rules = [];
	}
	if ( ! Array.isArray( rules ) ) {
		rules = [];
	}
	var openIdx = -1;

	function clean( r ) {
		var o = { id: r.id || 'rule', trigger: r.trigger || 'load', say: r.say || '' };
		[ 'path', 'selector', 'point' ].forEach( function ( k ) {
			if ( r[ k ] ) {
				o[ k ] = r[ k ];
			}
		} );
		if ( 'scroll' === o.trigger ) {
			o.percent = parseInt( r.percent, 10 ) || 60;
		} else if ( r.seconds !== undefined && r.seconds !== '' ) {
			o.seconds = parseInt( r.seconds, 10 ) || 0;
		}
		if ( r.quick && r.quick.length ) {
			o.quick = r.quick;
		}
		if ( r.ai ) {
			o.ai = true;
		}
		return o;
	}
	function sync() {
		var data = rules.map( clean );
		dataEl.value = JSON.stringify( data );
		if ( jsonEl && document.activeElement !== jsonEl ) {
			jsonEl.value = JSON.stringify( data, null, 2 );
		}
	}
	function uid() {
		return 'rule-' + Date.now().toString( 36 ).slice( -5 );
	}
	function tags( r ) {
		var t = [];
		t.push( [ r.path ? r.path : T.everyPage, '' ] );
		if ( 'scroll' === r.trigger ) {
			t.push( [ ( r.percent || 60 ) + '%', '' ] );
		} else if ( r.seconds ) {
			t.push( [ r.seconds + ' ' + T.sec, '' ] );
		}
		if ( r.point ) {
			t.push( [ '👉 ' + ( 'auto:cta' === r.point ? T.mainBtn : r.point ), 'viks-ui-tag--point' ] );
		}
		if ( r.ai ) {
			t.push( [ 'AI', 'viks-ui-tag--ai' ] );
		}
		return t;
	}
	function fillSummary( sum, r, i ) {
		sum.textContent = '';
		var title = el( 'span', 'viks-ui-rule__title', ( T.trigger[ r.trigger ] || r.trigger ) );
		tags( r ).forEach( function ( t ) {
			title.appendChild( el( 'span', 'viks-ui-tag ' + t[ 1 ], t[ 0 ] ) );
		} );
		sum.appendChild( title );
		sum.appendChild( el( 'span', 'viks-ui-rule__say', r.say || '—' ) );
	}
	function field( label, input, help ) {
		var f = el( 'div', 'viks-ui-field' );
		var l = el( 'label', '', label );
		var id = 'viks-r-' + Math.random().toString( 36 ).slice( 2, 8 );
		input.id = id;
		l.htmlFor = id;
		f.appendChild( l );
		f.appendChild( input );
		if ( help ) {
			f.appendChild( el( 'p', 'viks-ui-help', help ) );
		}
		return f;
	}
	function input( type, value, ph ) {
		var i = el( 'textarea' === type ? 'textarea' : 'input' );
		if ( 'textarea' !== type ) {
			i.type = type;
		}
		i.value = undefined === value || null === value ? '' : value;
		if ( ph ) {
			i.placeholder = ph;
		}
		return i;
	}
	function toolBtn( label, glyph, fn, extra ) {
		var b = el( 'button', 'viks-ui-btn viks-ui-btn--ghost viks-ui-btn--icon ' + ( extra || '' ), glyph );
		b.type = 'button';
		b.title = label;
		b.setAttribute( 'aria-label', label );
		b.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			e.stopPropagation();
			fn();
		} );
		return b;
	}
	function card( r, i ) {
		var d = el( 'details', 'viks-ui-rule' );
		d.open = i === openIdx;
		d.addEventListener( 'toggle', function () {
			if ( d.open ) {
				openIdx = i;
			}
		} );
		var s = el( 'summary' );
		s.appendChild( el( 'span', 'viks-ui-rule__num', String( i + 1 ) ) );
		var sum = el( 'span', 'viks-ui-rule__sum' );
		fillSummary( sum, r, i );
		s.appendChild( sum );
		var tools = el( 'span', 'viks-ui-rule__tools' );
		tools.appendChild( toolBtn( T.up, '↑', function () {
			if ( i > 0 ) {
				rules.splice( i - 1, 0, rules.splice( i, 1 )[ 0 ] );
				openIdx = i - 1;
				changed( true );
			}
		} ) );
		tools.appendChild( toolBtn( T.down, '↓', function () {
			if ( i < rules.length - 1 ) {
				rules.splice( i + 1, 0, rules.splice( i, 1 )[ 0 ] );
				openIdx = i + 1;
				changed( true );
			}
		} ) );
		tools.appendChild( toolBtn( T.dup, '⧉', function () {
			var c = JSON.parse( JSON.stringify( r ) );
			c.id = uid();
			rules.splice( i + 1, 0, c );
			openIdx = i + 1;
			changed( true );
		} ) );
		tools.appendChild( toolBtn( T.del, '✕', function () {
			if ( window.confirm( T.delAsk ) ) {
				rules.splice( i, 1 );
				openIdx = -1;
				changed( true );
			}
		}, 'viks-ui-btn--danger' ) );
		s.appendChild( tools );
		d.appendChild( s );

		var b = el( 'div', 'viks-ui-rule__body' );
		var cols = el( 'div', 'viks-ui-cols' );

		var trig = el( 'select' );
		Object.keys( T.trigger ).forEach( function ( k ) {
			var o = el( 'option', '', T.trigger[ k ] );
			o.value = k;
			o.selected = k === r.trigger;
			trig.appendChild( o );
		} );
		var num = input( 'number', 'scroll' === r.trigger ? r.percent || 60 : r.seconds );
		num.min = 0;
		var numField = field( 'scroll' === r.trigger ? T.percent : T.seconds, num );
		cols.appendChild( field( T.when, trig ) );
		cols.appendChild( numField );
		b.appendChild( cols );

		var sel = input( 'text', r.selector, T.selPh );
		var selField = field( T.selector, sel );
		b.appendChild( selField );
		var path = input( 'text', r.path, T.pathPh );
		b.appendChild( field( T.path, path ) );

		var pcols = el( 'div', 'viks-ui-cols' );
		var pmode = el( 'select' );
		[ [ '', T.pointNone ], [ 'auto', T.pointAuto ], [ 'sel', T.pointSel ] ].forEach( function ( p ) {
			var o = el( 'option', '', p[ 1 ] );
			o.value = p[ 0 ];
			pmode.appendChild( o );
		} );
		pmode.value = ! r.point ? '' : ( 'auto:cta' === r.point ? 'auto' : 'sel' );
		var psel = input( 'text', r.point && 'auto:cta' !== r.point ? r.point : '', 'a.buy, #order' );
		var pselField = field( 'CSS', psel );
		pcols.appendChild( field( T.point, pmode ) );
		pcols.appendChild( pselField );
		b.appendChild( pcols );

		var say = input( 'textarea', r.say );
		say.rows = 2;
		b.appendChild( field( T.say, say, T.sayHelp ) );
		var quick = input( 'textarea', ( r.quick || [] ).join( '\n' ) );
		quick.rows = 2;
		b.appendChild( field( T.quick, quick ) );

		var tg = el( 'label', 'viks-ui-toggle' );
		var aiBox = el( 'input' );
		aiBox.type = 'checkbox';
		aiBox.checked = !! r.ai;
		tg.appendChild( aiBox );
		tg.appendChild( el( 'span', 'viks-ui-toggle__track' ) );
		var tt = el( 'span', 'viks-ui-toggle__text' );
		tt.appendChild( el( 'span', 'viks-ui-toggle__label', T.ai ) );
		tg.appendChild( tt );
		var tgWrap = el( 'div', 'viks-ui-field' );
		tgWrap.appendChild( tg );
		// AI-written tips are served by an add-on; without it a rule keeps its flag but shows its own text.
		tgWrap.hidden = ! A.aiHints && ! r.ai;
		b.appendChild( tgWrap );

		var idIn = input( 'text', r.id );
		idIn.style.maxWidth = '240px';
		b.appendChild( field( T.id, idIn ) );
		d.appendChild( b );

		function vis() {
			selField.hidden = 'dwell' !== r.trigger;
			pselField.hidden = 'sel' !== pmode.value;
			numField.querySelector( 'label' ).textContent = 'scroll' === r.trigger ? T.percent : T.seconds;
		}
		function upd() {
			r.trigger = trig.value;
			if ( 'scroll' === r.trigger ) {
				r.percent = parseInt( num.value, 10 ) || 60;
				delete r.seconds;
			} else {
				r.seconds = num.value === '' ? undefined : parseInt( num.value, 10 ) || 0;
				delete r.percent;
			}
			r.selector = sel.value.trim();
			r.path = path.value.trim();
			r.point = '' === pmode.value ? '' : ( 'auto' === pmode.value ? 'auto:cta' : psel.value.trim() );
			r.say = say.value;
			r.quick = quick.value.split( /\n/ ).map( function ( q ) {
				return q.trim();
			} ).filter( Boolean ).slice( 0, 4 );
			r.ai = aiBox.checked;
			r.id = idIn.value.trim().toLowerCase().replace( /[^a-z0-9_-]+/g, '-' ) || uid();
			vis();
			fillSummary( sum, r, i );
			changed( false );
		}
		[ trig, num, sel, path, pmode, psel, say, quick, aiBox, idIn ].forEach( function ( x ) {
			x.addEventListener( 'input', upd );
			x.addEventListener( 'change', upd );
		} );
		vis();
		return d;
	}
	function render() {
		listEl.textContent = '';
		if ( ! rules.length ) {
			listEl.appendChild( el( 'div', 'viks-ui-rules__empty', T.empty ) );
		}
		rules.forEach( function ( r, i ) {
			listEl.appendChild( card( r, i ) );
		} );
		sync();
	}
	function changed( rerender ) {
		markDirty();
		if ( rerender ) {
			render();
		} else {
			sync();
		}
	}
	$( '[data-rule-add]' ).addEventListener( 'click', function () {
		rules.push( { id: uid(), trigger: 'load', seconds: 20, say: '' } );
		openIdx = rules.length - 1;
		changed( true );
	} );
	if ( jsonEl ) {
		$( '[data-rules-apply]' ).addEventListener( 'click', function () {
			try {
				var v = JSON.parse( jsonEl.value );
				if ( ! Array.isArray( v ) ) {
					throw new Error( 'not array' );
				}
				rules = v;
				jsonErr.textContent = '';
				openIdx = -1;
				changed( true );
			} catch ( e ) {
				jsonErr.textContent = T.badJson;
			}
		} );
	}
	render();
} )();
