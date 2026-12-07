/*!
 * Viks — AI Manager (front end).
 * A mascot that lives on top of the page: walks, points with its paw, reads what the visitor reads
 * and chats through the site's REST endpoint. Everything is inside a shadow root, so themes cannot break it.
 *
 * Add-ons extend it with window.ViksAI.hooks (register before the page "load" event, e.g. from a deferred
 * script that depends on "viks-ai-manager"):
 *   filters  payload(payload, mode, extra)   the request body sent to the server
 *            present(ctx)                    ctx = { res, hint, links, contacts, offer } before a reply is shown
 *            tick(handled, now)              once a second while proactive tips may run; return true when you showed one
 *            skipRule(skip, rule)            skip a scenario rule
 *            busy(busy)                      the visitor is busy (no proactive message now)
 *   actions  offer(offer, el, api)           render the main step button(s) of a reply into el
 *            start(api)                      the guide is on the page
 *            second()                        every second while the page is visible
 *            restart()                       the visitor pressed "Start over"
 *            open() / close()                the chat bubble opened / closed
 * The internal helpers are in window.ViksAI.api (see the end of this file). DOM events on document:
 *   viks:open, viks:contact (detail: { type }) — no personal data, no cookies.
 */
( function () {
	'use strict';

	var C = window.ViksAIConfig;
	if ( ! C || window.__viksGuide ) {
		return;
	}
	window.__viksGuide = true;

	var W = window;
	var D = document;
	var mq = function ( q ) {
		return !! ( W.matchMedia && W.matchMedia( q ).matches );
	};
	var isMobile = function () {
		return mq( '(max-width: 640px)' );
	};
	if ( ! C.mobile && isMobile() ) {
		return;
	}
	var reduce = mq( '(prefers-reduced-motion: reduce)' );
	var T = C.i18n || {};

	/* ---------- extension hooks for add-ons ---------- */
	var hooks = { f: {}, a: {} };
	function addHook( kind, name, fn ) {
		if ( 'function' === typeof fn ) {
			( hooks[ kind ][ name ] = hooks[ kind ][ name ] || [] ).push( fn );
		}
	}
	function filter( name, value ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		( hooks.f[ name ] || [] ).forEach( function ( fn ) {
			try {
				args[ 0 ] = fn.apply( null, args );
			} catch ( e ) {}
		} );
		return args[ 0 ];
	}
	function act( name ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		( hooks.a[ name ] || [] ).forEach( function ( fn ) {
			try {
				fn.apply( null, args );
			} catch ( e ) {}
		} );
	}
	function emit( name, detail ) {
		try {
			D.dispatchEvent( new W.CustomEvent( 'viks:' + name, { detail: detail || {} } ) );
		} catch ( e ) {}
	}

	/* ---------- storage (session = this visit; local = "hide Viks" for a day) ---------- */
	function sget( k, d ) {
		try {
			var v = W.sessionStorage.getItem( 'viksam:' + k );
			return null === v ? d : JSON.parse( v );
		} catch ( e ) {
			return d;
		}
	}
	function sset( k, v ) {
		try {
			W.sessionStorage.setItem( 'viksam:' + k, JSON.stringify( v ) );
		} catch ( e ) {}
	}
	function lget( k ) {
		try {
			return W.localStorage.getItem( 'viksam:' + k );
		} catch ( e ) {
			return null;
		}
	}
	function lset( k, v ) {
		try {
			if ( null === v ) {
				W.localStorage.removeItem( 'viksam:' + k );
			} else {
				W.localStorage.setItem( 'viksam:' + k, v );
			}
		} catch ( e ) {}
	}

	var S = {
		history: sget( 'history', [] ),
		log: sget( 'log', [] ),
		journey: sget( 'journey', [] ),
		shown: sget( 'shown', {} ),
		hints: sget( 'hints', 0 ),
		greeted: sget( 'greeted', false ),
		blockHints: sget( 'blockHints', 0 ),
		// "Just looking" / "Not now": no proactive messages until the end of the visit.
		paused: sget( 'paused', false ),
	};
	function save() {
		S.history = S.history.slice( -8 );
		S.log = S.log.slice( -50 );
		S.journey = S.journey.slice( -10 );
		sset( 'history', S.history );
		sset( 'log', S.log );
		sset( 'journey', S.journey );
		sset( 'shown', S.shown );
		sset( 'hints', S.hints );
		sset( 'greeted', S.greeted );
		sset( 'blockHints', S.blockHints );
		sset( 'paused', S.paused );
	}
	/* Chat ID: random, kept in this browser (localStorage); the server keeps the conversation and the
	   message limit per ID. It is created only when the visitor writes the first message (or earlier by an
	   add-on's collector after analytics consent), so a visitor who only sees tips stores no ID. */
	var sid = lget( 'sid' ) || sget( 'sid', '' );
	if ( ! /^[a-f0-9]{32}$/.test( sid ) ) {
		sid = '';
	}
	function chatSid( create ) {
		if ( ! sid ) {
			var known = lget( 'sid' ) || sget( 'sid', '' );
			if ( /^[a-f0-9]{32}$/.test( known ) ) {
				sid = known;
			} else if ( create ) {
				var bytes = new Uint8Array( 16 );
				( W.crypto || W.msCrypto ).getRandomValues( bytes );
				sid = Array.prototype.map.call( bytes, function ( b ) {
					return ( '0' + b.toString( 16 ) ).slice( -2 );
				} ).join( '' );
				lset( 'sid', sid );
				sset( 'sid', sid );
			}
		}
		return sid;
	}
	var last = S.journey[ S.journey.length - 1 ];
	if ( ! last || last.path !== location.pathname ) {
		S.journey.push( { title: D.title.slice( 0, 100 ), path: location.pathname } );
		save();
	}

	/* ---------- helpers ---------- */
	/* Path without the Polylang language prefix, so "^/products/" also matches "/en/products/". */
	function barePath() {
		var p = location.pathname;
		var pre = C.langPrefix || '';
		if ( pre && ( p === pre || 0 === p.indexOf( pre + '/' ) ) ) {
			p = p.slice( pre.length ) || '/';
		}
		return p;
	}
	function clamp( v, a, b ) {
		return Math.max( a, Math.min( b, v ) );
	}
	function clean( t, n ) {
		t = String( t || '' ).replace( /\s+/g, ' ' ).trim();
		return t.length > n ? t.slice( 0, n - 1 ) + '…' : t;
	}
	function el( tag, cls, text ) {
		var e = D.createElement( tag );
		if ( cls ) {
			e.className = cls;
		}
		if ( text ) {
			e.textContent = text;
		}
		return e;
	}
	function q( sel ) {
		try {
			var all = D.querySelectorAll( sel );
			for ( var i = 0; i < all.length; i++ ) {
				var r = all[ i ].getBoundingClientRect();
				if ( r.width > 2 && r.height > 2 ) {
					return all[ i ];
				}
			}
		} catch ( e ) {}
		return null;
	}
	function mainEl() {
		return D.querySelector( 'main, [role=main], #main, .site-main, #content' ) || D.body;
	}
	function labelOf( n ) {
		return clean( n.getAttribute( 'aria-label' ) || n.innerText || n.value || n.title || '', 80 );
	}
	function inView( r, pad ) {
		pad = pad || 0;
		return r.bottom > pad && r.top < W.innerHeight - pad && r.width > 0;
	}

	/* ---------- what the visitor sees ---------- */
	var refMap = {};
	var refSeq = 0;

	function collectRefs( boost ) {
		var main = mainEl();
		var nodes = D.body.querySelectorAll( 'h1,h2,h3,a[href],button,input[type=submit],[role=button]' );
		var cands = [];
		var seen = {};
		for ( var i = 0; i < nodes.length; i++ ) {
			var n = nodes[ i ];
			var cls = n.getAttribute( 'class' ) || '';
			if ( /consent|cookie|skip-link|screen-reader/i.test( cls ) ) {
				continue;
			}
			var r = n.getBoundingClientRect();
			if ( r.width < 4 || r.height < 4 ) {
				continue;
			}
			var label = labelOf( n );
			if ( ! label ) {
				continue;
			}
			var tag = n.tagName;
			var kind = /^H[1-3]$/.test( tag ) ? 'heading' : ( 'BUTTON' === tag || 'INPUT' === tag || 'button' === n.getAttribute( 'role' ) || /btn|button|cta/i.test( cls ) ? 'button' : 'link' );
			var href = 'A' === tag && n.href && 0 === n.href.indexOf( location.origin ) ? n.href : '';
			var key = kind + '|' + label + '|' + href;
			if ( seen[ key ] ) {
				continue;
			}
			seen[ key ] = 1;
			var visible = inView( r );
			var chrome = !! n.closest( 'header, footer, nav' );
			var score = ( 'button' === kind ? 3 : 'heading' === kind ? 2 : 1 ) + ( main.contains( n ) ? 2 : 0 ) - ( chrome ? 1 : 0 ) + ( visible ? 1.5 : 0 ) + ( boost && boost.contains( n ) ? 6 : 0 );
			cands.push( { n: n, kind: kind, label: label, href: href, visible: visible, score: score, order: i } );
		}
		cands.sort( function ( a, b ) {
			return b.score - a.score;
		} );
		cands = cands.slice( 0, 45 ).sort( function ( a, b ) {
			return a.order - b.order;
		} );
		return cands.map( function ( c ) {
			var id = c.n.getAttribute( 'data-viks-ref' );
			if ( ! id ) {
				id = 'r' + ++refSeq;
				c.n.setAttribute( 'data-viks-ref', id );
			}
			refMap[ id ] = c.n;
			return { id: id, kind: c.kind, label: c.label, href: c.href, visible: c.visible };
		} );
	}

	function readingBlock() {
		var x = W.innerWidth / 2;
		var y = W.innerHeight * 0.45;
		var list = D.elementsFromPoint ? D.elementsFromPoint( x, y ) : [ D.elementFromPoint( x, y ) ];
		var n = null;
		for ( var i = 0; i < list.length; i++ ) {
			if ( list[ i ] && list[ i ] !== host ) {
				n = list[ i ];
				break;
			}
		}
		while ( n && n !== D.body && ( n.innerText || '' ).length < 120 ) {
			n = n.parentElement;
		}
		return n && n !== D.body && n !== D.documentElement ? n : null;
	}
	function headingFor( n ) {
		var top = n.getBoundingClientRect().top + 10;
		var hs = mainEl().querySelectorAll( 'h1,h2,h3' );
		var best = null;
		for ( var i = 0; i < hs.length; i++ ) {
			if ( hs[ i ].getBoundingClientRect().top <= top ) {
				best = hs[ i ];
			}
		}
		return best;
	}
	function readingText() {
		var n = readingBlock();
		if ( ! n ) {
			return '';
		}
		var h = headingFor( n );
		var head = h && ! n.contains( h ) ? clean( h.innerText, 120 ) + ': ' : '';
		return clean( head + n.innerText, 600 );
	}
	function pageInfo() {
		var md = D.querySelector( 'meta[name="description"]' );
		var docH = Math.max( D.documentElement.scrollHeight, D.body.scrollHeight );
		var maxY = Math.max( 1, docH - W.innerHeight );
		return {
			path: location.pathname + location.search,
			scrollY: Math.round( W.scrollY ),
			scrollPct: Math.round( Math.min( 1, W.scrollY / maxY ) * 100 ),
			docH: docH,
			viewH: W.innerHeight,
			title: D.title,
			description: md ? md.getAttribute( 'content' ) : '',
			reading: readingText(),
			text: clean( mainEl().innerText, 2000 ),
		};
	}

	/* The main call-to-action of the page ("auto:cta"). */
	function autoCta() {
		var nodes = mainEl().querySelectorAll( 'a[href],button' );
		var best = null;
		var bs = -1e9;
		for ( var i = 0; i < nodes.length; i++ ) {
			var n = nodes[ i ];
			var cls = n.getAttribute( 'class' ) || '';
			if ( ! /btn|button|cta/i.test( cls ) || /consent|cookie|close|menu|burger|toggle|tab|switch|billing|period|filter/i.test( cls ) ) {
				continue;
			}
			if ( n.closest( 'header, footer, nav' ) ) {
				continue;
			}
			var r = n.getBoundingClientRect();
			var label = labelOf( n );
			if ( r.width < 20 || label.length < 2 || label.length > 40 ) {
				continue;
			}
			var s = ( inView( r, 60 ) ? 1000 : 0 ) - Math.abs( r.top - W.innerHeight / 2 ) / 10 + Math.min( r.width * r.height, 20000 ) / 1000;
			if ( s > bs ) {
				bs = s;
				best = n;
			}
		}
		return best;
	}

	/* ---------- DOM (shadow root) ---------- */
	var host;
	var wrap;
	var fox;
	var body;
	var bubble;
	var logEl;
	var chipsEl;
	var offerEl;
	var input;
	var moreBtn;
	var ring;
	var nameEl;

	function build() {
		host = el( 'div' );
		host.id = 'viks-ai-manager';
		host.setAttribute( 'data-nosnippet', '' );
		host.style.cssText = 'position:fixed;top:0;left:0;width:0;height:0;z-index:2147482000;';
		var root = host.attachShadow ? host.attachShadow( { mode: 'open' } ) : host;
		var link = el( 'link' );
		link.rel = 'stylesheet';
		link.href = C.css;
		root.appendChild( link );

		wrap = el( 'div', 'vk' );
		wrap.style.visibility = 'hidden';
		link.onload = link.onerror = function () {
			wrap.style.visibility = '';
			placeBubble();
			stick( true );
		};

		ring = el( 'div', 'vk-ring' );
		ring.hidden = true;

		fox = el( 'button', 'vk-fox' );
		fox.type = 'button';
		fox.setAttribute( 'aria-label', T.open || 'Open' );
		fox.setAttribute( 'aria-expanded', 'false' );
		fox.appendChild( el( 'span', 'vk-shadow' ) );
		body = el( 'span', 'vk-body' );
		if ( C.sheets ) {
			// Frame-by-frame animation: CSS steps through a sprite sheet, the state picks the sheet.
			wrap.classList.add( 'has-sheet' );
			wrap.style.setProperty( '--sheet-idle', 'url("' + C.sheets.idle + '")' );
			wrap.style.setProperty( '--sheet-point', 'url("' + ( C.sheets.point || C.sheets.idle ) + '")' );
			wrap.style.setProperty( '--frames', String( C.frames || 8 ) );
			body.appendChild( el( 'span', 'vk-sprite' ) );
			new Image().src = C.sheets.point || C.sheets.idle;
		} else {
			var img = el( 'img', 'vk-img' );
			img.alt = '';
			img.draggable = false;
			img.src = C.sprite;
			body.appendChild( img );
		}
		var spark = el( 'span', 'vk-spark' );
		spark.appendChild( el( 'i' ) );
		spark.appendChild( el( 'i' ) );
		spark.appendChild( el( 'i' ) );
		body.appendChild( spark );
		body.appendChild( el( 'span', 'vk-z', 'z' ) );
		fox.appendChild( body );

		bubble = el( 'div', 'vk-bubble' );
		bubble.hidden = true;
		bubble.setAttribute( 'role', 'dialog' );
		bubble.setAttribute( 'aria-label', C.name );
		var head = el( 'div', 'vk-head' );
		nameEl = el( 'span', 'vk-name', C.name );
		var dot = el( 'span', 'vk-dot' );
		dot.title = C.ai ? 'AI' : 'offline';
		if ( C.ai ) {
			dot.classList.add( 'is-ai' );
		}
		nameEl.insertBefore( dot, nameEl.firstChild );
		var x = el( 'button', 'vk-x', '×' );
		x.type = 'button';
		x.setAttribute( 'aria-label', T.close || 'Close' );
		var big = el( 'button', 'vk-x vk-big' );
		big.type = 'button';
		big.setAttribute( 'aria-label', T.expand || 'Expand' );
		big.title = T.expand || 'Expand';
		big.innerHTML = '<svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" d="M9.5 2.5h4v4M6.5 13.5h-4v-4M13.5 2.5 9 7M2.5 13.5 7 9"/></svg>';
		big.addEventListener( 'click', function () {
			var on = ! bubble.classList.contains( 'is-big' );
			bubble.classList.toggle( 'is-big', on );
			big.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
			sset( 'big', on );
			state( 'compact', false );
			placeBubble();
			stick( true );
		} );
		if ( sget( 'big', false ) ) {
			bubble.classList.add( 'is-big' );
		}
		var restart = el( 'button', 'vk-restart' );
		restart.type = 'button';
		restart.setAttribute( 'aria-label', T.restart || 'Start over' );
		restart.title = T.restart || 'Start over';
		restart.innerHTML = '<svg viewBox="0 0 16 16" width="15" height="15" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" d="M3 8a5 5 0 1 0 1.6-3.7M3 2.5v3h3"/></svg>';
		restart.addEventListener( 'click', startOver );
		var tools = el( 'span', 'vk-tools' );
		tools.appendChild( restart );
		tools.appendChild( big );
		tools.appendChild( x );
		head.appendChild( nameEl );
		head.appendChild( tools );
		logEl = el( 'div', 'vk-log' );
		logEl.setAttribute( 'aria-live', 'polite' );
		moreBtn = el( 'button', 'vk-more' );
		moreBtn.type = 'button';
		moreBtn.addEventListener( 'click', function () {
			state( 'compact', false );
			placeBubble();
			stick( true );
		} );
		logEl.appendChild( moreBtn );
		chipsEl = el( 'div', 'vk-chips' );
		offerEl = el( 'div', 'vk-offer' );
		var form = el( 'form', 'vk-form' );
		input = el( 'input', 'vk-input' );
		input.type = 'text';
		input.maxLength = 500;
		input.autocomplete = 'off';
		input.placeholder = T.placeholder || '';
		input.setAttribute( 'aria-label', T.placeholder || '' );
		var send = el( 'button', 'vk-send' );
		send.type = 'submit';
		send.setAttribute( 'aria-label', T.send || 'Send' );
		send.innerHTML = '<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="square" d="M2 8h10M8 3.5 12.5 8 8 12.5"/></svg>';
		form.appendChild( input );
		form.appendChild( send );
		var foot = el( 'button', 'vk-hide', T.sleep || 'Hide' );
		foot.type = 'button';
		if ( W.ResizeObserver ) {
			new ResizeObserver( function () {
				placeBubble();
			} ).observe( bubble );
		}
		bubble.addEventListener( 'focusin', function ( e ) {
			if ( e.target === input && wrap.classList.contains( 'is-compact' ) ) {
				state( 'compact', false );
				placeBubble();
				stick( true );
			}
		} );
		bubble.appendChild( head );
		bubble.appendChild( logEl );
		bubble.appendChild( offerEl );
		bubble.appendChild( chipsEl );
		bubble.appendChild( form );
		bubble.appendChild( foot );

		wrap.appendChild( ring );
		wrap.appendChild( fox );
		wrap.appendChild( bubble );
		root.appendChild( wrap );
		D.body.appendChild( host );

		wrap.style.setProperty( '--pawx', C.paw[ 0 ] );
		wrap.style.setProperty( '--pawy', C.paw[ 1 ] );
		applySize();

		fox.addEventListener( 'click', onFoxClick );
		x.addEventListener( 'click', function () {
			closeBubble();
		} );
		foot.addEventListener( 'click', goSleep );
		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			var v = input.value.trim();
			if ( v ) {
				input.value = '';
				userSays( v );
			}
		} );
		root.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key ) {
				closeBubble();
				fox.focus();
			}
		} );
	}

	/* ---------- body: position, direction, states ---------- */
	var pos = { x: 0, y: 0 };
	var dir = -1;
	var sz = 0;
	var walking = false;
	var walkRaf = 0;
	var atHome = true;

	function applySize() {
		sz = isMobile() ? Math.round( C.size * 0.66 ) : C.size;
		wrap.style.setProperty( '--size', sz + 'px' );
	}
	function setPos( x, y ) {
		pos.x = x;
		pos.y = y;
		fox.style.transform = 'translate3d(' + Math.round( x ) + 'px,' + Math.round( y ) + 'px,0)';
		placeBubble();
	}
	function setDir( d ) {
		dir = d;
		wrap.style.setProperty( '--dir', d );
	}
	function state( name, on ) {
		wrap.classList.toggle( 'is-' + name, false !== on );
	}
	/* A fixed/sticky element (cookie banner, sticky header, bottom bar) under a point, so Viks never covers it. */
	function fixedRectAt( x, y ) {
		var list = D.elementsFromPoint ? D.elementsFromPoint( x, y ) : [];
		for ( var i = 0; i < list.length; i++ ) {
			var e = list[ i ];
			if ( e === host ) {
				continue;
			}
			while ( e && e !== D.body && e !== D.documentElement ) {
				var p = W.getComputedStyle( e ).position;
				if ( 'fixed' === p || 'sticky' === p ) {
					var r = e.getBoundingClientRect();
					return r.height < W.innerHeight * 0.6 ? r : null;
				}
				e = e.parentElement;
			}
		}
		return null;
	}
	function homePos() {
		var x = W.innerWidth - sz - ( isMobile() ? 10 : 20 );
		var y;
		var r;
		if ( isMobile() ) {
			y = W.innerHeight - sz - 12;
			r = fixedRectAt( x + sz / 2, y + sz - 6 ) || fixedRectAt( x + sz * 0.8, y + sz * 0.5 );
			if ( r ) {
				y = r.top - sz - 6;
			}
		} else {
			y = clamp( W.innerHeight * 0.12, 72, 120 );
			r = fixedRectAt( x + sz / 2, y + 6 );
			if ( r && r.top < W.innerHeight / 2 ) {
				y = r.bottom + 10;
			}
			r = fixedRectAt( x + sz / 2, y + sz - 6 );
			if ( r && r.top > W.innerHeight / 2 ) {
				y = r.top - sz - 6;
			}
		}
		return { x: x, y: clamp( y, 4, W.innerHeight - sz - 4 ) };
	}
	function moveTo( tx, ty, done ) {
		cancelAnimationFrame( walkRaf );
		tx = clamp( tx, 4, W.innerWidth - sz - 4 );
		ty = clamp( ty, 4, W.innerHeight - sz - 4 );
		var sx = pos.x;
		var sy = pos.y;
		var dx = tx - sx;
		var dy = ty - sy;
		var dist = Math.sqrt( dx * dx + dy * dy );
		var finish = function () {
			walking = false;
			body.style.transform = '';
			state( 'walk', false );
			if ( done ) {
				done();
			}
		};
		if ( dist < 3 || reduce ) {
			setPos( tx, ty );
			finish();
			return;
		}
		if ( Math.abs( dx ) > 10 ) {
			setDir( dx > 0 ? 1 : -1 );
		}
		var dur = clamp( dist * 1.1, 380, 1500 );
		var hops = Math.max( 1, Math.round( dist / 95 ) );
		var t0 = performance.now();
		walking = true;
		state( 'walk' );
		function step( now ) {
			var t = Math.min( 1, ( now - t0 ) / dur );
			var e = t < 0.5 ? 2 * t * t : 1 - Math.pow( -2 * t + 2, 2 ) / 2;
			setPos( sx + dx * e, sy + dy * e );
			body.style.transform = 'translateY(' + ( -Math.abs( Math.sin( t * Math.PI * hops ) ) * 18 ).toFixed( 1 ) + 'px)';
			if ( t < 1 ) {
				walkRaf = requestAnimationFrame( step );
			} else {
				finish();
			}
		}
		walkRaf = requestAnimationFrame( step );
	}
	function goHome( done ) {
		release();
		state( 'compact', false );
		var h = homePos();
		moveTo( h.x, h.y, function () {
			setDir( -1 );
			atHome = true;
			if ( done ) {
				done();
			}
		} );
	}

	/* ---------- pointing ---------- */
	var anchor = null;
	var ringEl = null;
	var ringTimer = 0;

	function pointPos( n ) {
		var r = n.getBoundingClientRect();
		var px = C.paw[ 0 ] * sz;
		var py = C.paw[ 1 ] * sz;
		var ty = r.top + Math.min( r.height / 2, 28 );
		var x = r.left - px + 2;
		var d = 1;
		if ( x < 4 ) {
			x = r.right - ( sz - px ) - 2;
			d = -1;
		}
		return { x: clamp( x, 4, W.innerWidth - sz - 4 ), y: clamp( ty - py + 4, 4, W.innerHeight - sz - 4 ), dir: d };
	}
	function bringIntoView( n, done ) {
		var r = n.getBoundingClientRect();
		var topSafe = 90;
		var bottomSafe = isMobile() && ! bubble.hidden ? W.innerHeight * 0.5 : W.innerHeight - 40;
		if ( r.top >= topSafe && r.bottom <= bottomSafe ) {
			done();
			return;
		}
		var target = W.scrollY + r.top - ( isMobile() ? W.innerHeight * 0.22 : W.innerHeight * 0.35 );
		W.scrollTo( { top: Math.max( 0, target ), behavior: reduce ? 'auto' : 'smooth' } );
		var lastY = -1;
		var same = 0;
		var n2 = 0;
		( function wait() {
			var y = W.scrollY;
			same = y === lastY ? same + 1 : 0;
			lastY = y;
			n2++;
			if ( same >= 5 || n2 > 120 ) {
				done();
			} else {
				requestAnimationFrame( wait );
			}
		} )();
	}
	/* Is the element on screen now (so Viks can point at it without scrolling)? */
	function onScreen( n ) {
		var r = n.getBoundingClientRect();
		return r.height > 0 && r.top >= 60 && r.top <= W.innerHeight - 60;
	}
	/* Point at an element. Proactive tips pass noScroll: Viks never scrolls the page on his own,
	   he points only at what is already on screen (otherwise he just talks). Scrolling is only for
	   answers to the visitor's own questions. */
	function pointAt( n, done, noScroll ) {
		var nr = n.getBoundingClientRect();
		if ( ! n.isConnected || ( nr.width < 1 && nr.height < 1 ) || ( noScroll && ! onScreen( n ) ) ) {
			if ( done ) {
				done();
			}
			return;
		}
		release();
		atHome = false;
		( noScroll ? function ( cb ) {
			cb();
		} : function ( cb ) {
			bringIntoView( n, cb );
		} )( function () {
			var p = pointPos( n );
			moveTo( p.x, p.y, function () {
				setDir( p.dir );
				anchor = n;
				state( 'point' );
				state( 'compact' );
				showRing( n );
				if ( done ) {
					done();
				}
			} );
		} );
	}
	function release() {
		anchor = null;
		state( 'point', false );
	}
	function showRing( n ) {
		ringEl = n;
		ring.hidden = false;
		placeRing();
		clearTimeout( ringTimer );
		ringTimer = setTimeout( hideRing, 9000 );
	}
	function placeRing() {
		if ( ! ringEl ) {
			return;
		}
		var r = ringEl.getBoundingClientRect();
		ring.style.transform = 'translate(' + Math.round( r.left - 6 ) + 'px,' + Math.round( r.top - 6 ) + 'px)';
		ring.style.width = Math.round( r.width + 12 ) + 'px';
		ring.style.height = Math.round( r.height + 12 ) + 'px';
	}
	function hideRing() {
		ringEl = null;
		ring.hidden = true;
	}

	/* ---------- bubble / chat ---------- */
	var busy = false; // a visitor question is waiting for the answer
	var hintBusy = false; // a proactive hint is being prepared (cancelled by any visitor question)
	var hintToken = 0;
	var lastChat = 0;

	function fits( b ) {
		return b.x >= 8 && b.y >= 8 && b.x + b.w <= W.innerWidth - 8 && b.y + b.h <= W.innerHeight - 8;
	}
	function overlaps( b, r ) {
		return r && b.x < r.right && b.x + b.w > r.left && b.y < r.bottom && b.y + b.h > r.top;
	}
	function placeBubble() {
		if ( ! bubble || bubble.hidden ) {
			return;
		}
		if ( isMobile() ) {
			bubble.classList.add( 'is-sheet' );
			bubble.style.transform = '';
			bubble.style.bottom = ( anchor ? 8 : Math.max( 8, W.innerHeight - pos.y + 4 ) ) + 'px';
			return;
		}
		bubble.classList.remove( 'is-sheet' );
		bubble.style.bottom = '';
		var bw = bubble.offsetWidth || 312;
		var bh = bubble.offsetHeight || 200;
		var yTop = clamp( pos.y - 10, 8, W.innerHeight - bh - 8 );
		var leftSide = { x: pos.x - bw - 6, y: yTop, w: bw, h: bh, tail: 'right' };
		var rightSide = { x: pos.x + sz + 6, y: yTop, w: bw, h: bh, tail: 'left' };
		var below = { x: clamp( pos.x + sz / 2 - bw / 2, 8, W.innerWidth - bw - 8 ), y: pos.y + sz + 4, w: bw, h: bh, tail: '' };
		var above = { x: below.x, y: pos.y - bh - 4, w: bw, h: bh, tail: '' };
		var cands;
		var target = anchor ? anchor.getBoundingClientRect() : null;
		if ( anchor ) {
			// Never cover what Viks points at: try the side away from the target first.
			cands = 1 === dir ? [ leftSide, below, above, rightSide ] : [ rightSide, below, above, leftSide ];
		} else {
			cands = pos.x + sz / 2 > W.innerWidth / 2 ? [ leftSide, rightSide ] : [ rightSide, leftSide ];
		}
		var pick = null;
		for ( var i = 0; i < cands.length && ! pick; i++ ) {
			if ( fits( cands[ i ] ) && ! overlaps( cands[ i ], target ) ) {
				pick = cands[ i ];
			}
		}
		for ( var j = 0; j < cands.length && ! pick; j++ ) {
			if ( fits( cands[ j ] ) ) {
				pick = cands[ j ];
			}
		}
		pick = pick || cands[ 0 ];
		bubble.classList.toggle( 'tail-right', 'right' === pick.tail );
		bubble.style.transform = 'translate(' + Math.round( clamp( pick.x, 8, W.innerWidth - bw - 8 ) ) + 'px,' + Math.round( clamp( pick.y, 8, W.innerHeight - bh - 8 ) ) + 'px)';
	}
	function openBubble( focus ) {
		if ( bubble.hidden ) {
			bubble.hidden = false;
			fox.setAttribute( 'aria-expanded', 'true' );
			if ( ! logEl.querySelector( '.vk-msg' ) ) {
				S.log.slice( -50 ).forEach( function ( m ) {
					addMsg( m.who, m.text, true );
				} );
				stick( true );
				requestAnimationFrame( function () {
					stick( true );
				} );
			}
			act( 'open' );
			emit( 'open' );
		}
		placeBubble();
		if ( focus && ! isMobile() ) {
			input.focus( { preventScroll: true } );
		}
	}
	function closeBubble() {
		lastHint = Date.now();
		if ( ! bubble.hidden ) {
			act( 'close' );
		}
		bubble.hidden = true;
		fox.setAttribute( 'aria-expanded', 'false' );
		hideRing();
		if ( ! atHome && ! anchor ) {
			goHome();
		}
	}
	/* Scroll the log to the bottom only if the visitor is already near it (or when forced). */
	function nearBottom() {
		return logEl.scrollHeight - logEl.scrollTop - logEl.clientHeight < 60;
	}
	function stick( force ) {
		if ( force || nearBottom() ) {
			logEl.scrollTop = logEl.scrollHeight;
		}
	}
	function updateMore() {
		var n = logEl.querySelectorAll( '.vk-msg.vk-old' ).length;
		moreBtn.textContent = ( T.earlier || 'Earlier messages (%d)' ).replace( '%d', n );
		moreBtn.hidden = n < 1;
	}
	/* A bot message that grows while the reply streams in. */
	function liveMsg() {
		var prev = logEl.querySelectorAll( '.vk-msg:not(.vk-typing)' );
		var lastMsg = prev.length ? prev[ prev.length - 1 ] : null;
		var keep = lastMsg && lastMsg.classList.contains( 'vk-msg--user' ) ? lastMsg : null;
		Array.prototype.forEach.call( prev, function ( x ) {
			if ( x !== keep ) {
				x.classList.add( 'vk-old' );
			}
		} );
		var m = el( 'div', 'vk-msg vk-msg--bot' );
		logEl.appendChild( m );
		updateMore();
		state( 'talk' );
		return m;
	}
	function addMsg( who, text, instant, done ) {
		var follow = 'user' === who || nearBottom();
		// Everything before the latest exchange is "old" (hidden in the compact bubble):
		// a new question starts an exchange; an answer keeps the question right before it.
		var prev = logEl.querySelectorAll( '.vk-msg:not(.vk-typing)' );
		var lastMsg = prev.length ? prev[ prev.length - 1 ] : null;
		var keep = 'bot' === who && lastMsg && lastMsg.classList.contains( 'vk-msg--user' ) ? lastMsg : null;
		Array.prototype.forEach.call( prev, function ( x ) {
			if ( x !== keep ) {
				x.classList.add( 'vk-old' );
			}
		} );
		var m = el( 'div', 'vk-msg vk-msg--' + who );
		logEl.appendChild( m );
		updateMore();
		if ( instant || reduce || 'user' === who ) {
			m.textContent = text;
			stick( follow );
			placeBubble();
			if ( done ) {
				done();
			}
			return;
		}
		state( 'talk' );
		var i = 0;
		var stepChars = Math.max( 2, Math.ceil( text.length / 30 ) );
		var timer = setInterval( function () {
			var keep = nearBottom();
			i += stepChars;
			m.textContent = text.slice( 0, i );
			stick( follow && keep );
			if ( i >= text.length ) {
				clearInterval( timer );
				state( 'talk', false );
				placeBubble();
				if ( done ) {
					done();
				}
			}
		}, 20 );
		placeBubble();
	}
	/* Buttons of the current question stay until the visitor answers or closes the bubble: no proactive
	   message replaces them. A proactive question nobody touched closes once the visitor scrolls a screen away. */
	var guard = null;
	function setChips( quick, links, offer, engaged ) {
		chipsEl.textContent = '';
		offerEl.textContent = '';
		if ( offer ) {
			act( 'offer', offer, offerEl, api );
		}
		( links || [] ).forEach( function ( l ) {
			var contact = !! l.type && 'link' !== l.type;
			var a = el( 'a', 'vk-chip vk-chip--link' + ( contact ? ' vk-chip--contact' : '' ), contact ? l.label : '→ ' + clean( l.label, 34 ) );
			a.title = l.label;
			a.href = l.url;
			if ( contact && /^https?:/.test( l.url ) && 0 !== l.url.indexOf( location.origin ) ) {
				a.target = '_blank';
				a.rel = 'noopener';
			}
			a.addEventListener( 'click', function () {
				sset( 'reopen', true );
				if ( contact ) {
					emit( 'contact', { type: l.type } );
				}
			} );
			chipsEl.appendChild( a );
		} );
		( quick || [] ).forEach( function ( t ) {
			var b = el( 'button', 'vk-chip', t );
			b.type = 'button';
			b.addEventListener( 'click', function () {
				if ( T.notnow && t === T.notnow ) {
					pause();
					closeBubble();
					return;
				}
				userSays( t );
			} );
			chipsEl.appendChild( b );
		} );
		guard = chipsEl.childElementCount || offerEl.childElementCount ? { y: W.scrollY, engaged: !! engaged } : null;
		placeBubble();
	}
	function botSays( text, quick, links, remember, opts ) {
		if ( ! text ) {
			return;
		}
		opts = opts || {};
		openBubble( false );
		setChips( [], [] );
		if ( opts.el && opts.el.isConnected ) {
			// The reply was already shown while it streamed: put the final text and the buttons.
			opts.el.textContent = text;
			state( 'talk', false );
			stick( true );
			placeBubble();
			setChips( quick, links, opts.offer, opts.engaged );
		} else {
			addMsg( 'bot', text, false, function () {
				setChips( quick, links, opts.offer, opts.engaged );
			} );
		}
		if ( false !== remember ) {
			S.log.push( { who: 'bot', text: text } );
			S.history.push( { role: 'assistant', text: text } );
			save();
		}
	}
	function thinking( on ) {
		state( 'think', on );
		var t = logEl.querySelector( '.vk-typing' );
		if ( on && ! t ) {
			t = el( 'div', 'vk-msg vk-msg--bot vk-typing' );
			t.setAttribute( 'aria-label', T.thinking || '…' );
			t.innerHTML = '<i></i><i></i><i></i>';
			logEl.appendChild( t );
			stick( true );
		} else if ( ! on && t ) {
			t.parentNode.removeChild( t );
		}
		placeBubble();
	}
	function userSays( text ) {
		if ( busy ) {
			return;
		}
		hintToken++; // drop a hint that is still being prepared
		hintBusy = false;
		lastChat = Date.now();
		unanswered = false;
		openBubble( false ); // a tapped quick reply must not focus the input (that would expand the compact bubble)
		setChips( [], [] );
		addMsg( 'user', text, true );
		S.log.push( { who: 'user', text: text } );
		save();
		busy = true;
		thinking( true );
		var live = null;
		ask(
			'chat',
			text,
			function ( res ) {
				busy = false;
				thinking( false );
				S.history.push( { role: 'user', text: text } );
				if ( ! res ) {
					if ( live && live.parentNode ) {
						live.parentNode.removeChild( live );
					}
					state( 'talk', false );
					botSays( T.error, [], [], false );
					return;
				}
				present( res, false, live );
			},
			null,
			function ( piece ) {
				if ( null === piece ) {
					if ( live ) {
						live.textContent = '';
					}
					return;
				}
				if ( ! live ) {
					thinking( false );
					live = liveMsg();
				}
				var follow = nearBottom();
				live.textContent += piece;
				stick( follow );
				placeBubble();
			}
		);
	}
	/* Perform a server answer: say it, walk to / point at what it names, offer links and chips. */
	/* A proactive tip opens straight in the small bubble (only the tip, no history),
	   unless the visitor already has the full chat open. */
	function hintMode() {
		if ( bubble.hidden || wrap.classList.contains( 'is-compact' ) ) {
			state( 'compact' );
		}
	}
	function present( res, hint, live ) {
		if ( hint ) {
			hintMode();
		}
		var links = [];
		var target = null;
		var mode = 'point';
		( res.actions || [] ).forEach( function ( a ) {
			if ( ( 'point' === a.type || 'scroll' === a.type ) && ! target && refMap[ a.ref ] && D.body.contains( refMap[ a.ref ] ) ) {
				target = refMap[ a.ref ];
				mode = a.type;
			} else if ( 'link' === a.type && a.url ) {
				links.push( a );
			}
		} );
		// Add-ons add their part here: the main step button (ctx.offer), more links or contacts.
		var ctx = filter( 'present', { res: res, hint: !! hint, links: links, contacts: ( res.contacts || [] ).slice(), offer: null } );
		var speak = function () {
			botSays( res.reply, res.quick || [], ctx.links.concat( ctx.contacts ), true, { offer: ctx.offer, engaged: ! hint, el: live } );
			limitState( res );
		};
		// Talk right away; walking and pointing happen while the text appears.
		speak();
		if ( target && hint ) {
			// A tip nobody asked for: point only at what is on screen, never scroll the page.
			if ( onScreen( target ) ) {
				pointAt( target, null, true );
			}
		} else if ( target ) {
			if ( 'scroll' === mode ) {
				release();
				bringIntoView( target, function () {
					showRing( target );
				} );
			} else {
				pointAt( target );
			}
		}
	}
	function pause() {
		S.paused = true;
		save();
	}
	/* The visitor is choosing, typing or inside a form or a popup: a proactive message would get in the way. */
	function visitorBusy() {
		if ( bubble && ! bubble.hidden && ( chipsEl.childElementCount || offerEl.childElementCount || input.value.trim() ) ) {
			return true;
		}
		var a = D.activeElement;
		if ( a && a !== host && a !== D.body && ( /^(INPUT|TEXTAREA|SELECT)$/.test( a.tagName ) || a.isContentEditable ) ) {
			return true;
		}
		return popupOpen() || !! filter( 'busy', false );
	}
	/* A popup of the site (contact form, cookie settings…) is open. */
	function popupOpen() {
		var m = D.querySelectorAll( '[aria-modal="true"], dialog[open]' );
		for ( var i = 0; i < m.length; i++ ) {
			if ( m[ i ].getClientRects().length && ( ! m[ i ].checkVisibility || m[ i ].checkVisibility( { checkOpacity: true, checkVisibilityCSS: true } ) ) ) {
				return true;
			}
		}
		return false;
	}
	function startOver() {
		hintToken++;
		hintBusy = false;
		S.history = [];
		S.log = [];
		S.paused = false;
		S.greeted = true;
		save();
		sset( 'pending', null );
		Array.prototype.slice.call( logEl.querySelectorAll( '.vk-msg' ) ).forEach( function ( m ) {
			m.parentNode.removeChild( m );
		} );
		updateMore();
		setChips( [], [] );
		hideRing();
		state( 'compact', false );
		act( 'restart' );
		botSays( C.greeting, C.quick );
		input.focus( { preventScroll: true } );
	}

	/* "Messages left" hint and the end-of-limit state. */
	function limitState( res ) {
		if ( 'number' !== typeof res.left ) {
			return;
		}
		var note = bubble.querySelector( '.vk-left' );
		if ( ! note ) {
			note = el( 'div', 'vk-left' );
			bubble.insertBefore( note, bubble.querySelector( '.vk-form' ) );
		}
		var limited = res.left <= 0;
		note.hidden = res.left > 3;
		note.classList.toggle( 'is-out', limited );
		note.textContent = limited ? ( 'session_limit' === res.source ? '' : T.lastOne ) : ( T.left || '%d' ).replace( '%d', res.left );
		if ( limited && res.renew_days ) {
			note.textContent = ( note.textContent ? note.textContent + ' ' : '' ) + ( T.renews || '%d' ).replace( '%d', res.renew_days );
		}
		if ( ! note.textContent ) {
			note.hidden = true;
		}
		input.placeholder = limited ? T.limitPh : T.placeholder;
		sset( 'limited', limited );
		placeBubble();
	}

	/* Read a Server-Sent Events answer: "delta" pieces of the reply ("reset" = drop what was shown so far),
	   then "done" with the whole result. */
	function readStream( r, onDelta ) {
		var reader = r.body.getReader();
		var dec = new W.TextDecoder();
		var buf = '';
		var result = null;
		function pump() {
			return reader.read().then( function ( x ) {
				if ( x.done ) {
					return result || Promise.reject( 'stream' );
				}
				buf += dec.decode( x.value, { stream: true } );
				var i;
				while ( -1 !== ( i = buf.indexOf( '\n\n' ) ) ) {
					var ev = buf.slice( 0, i );
					buf = buf.slice( i + 2 );
					var name = 'message';
					var data = '';
					ev.split( '\n' ).forEach( function ( l ) {
						if ( 0 === l.indexOf( 'event:' ) ) {
							name = l.slice( 6 ).trim();
						} else if ( 0 === l.indexOf( 'data:' ) ) {
							data += l.slice( 5 ).trim();
						}
					} );
					if ( ! data ) {
						continue;
					}
					try {
						var j = JSON.parse( data );
						if ( 'delta' === name && j.t ) {
							onDelta( j.t );
						} else if ( 'reset' === name ) {
							// The text so far is dropped (e.g. another model took over the answer): start again.
							onDelta( null );
						} else if ( 'done' === name ) {
							result = j;
						}
					} catch ( e ) {}
				}
				return pump();
			} );
		}
		return pump();
	}
	function ask( mode, message, cb, extra, onDelta ) {
		extra = extra || {};
		var page = pageInfo();
		if ( extra.reading ) {
			page.reading = extra.reading;
		}
		var payload = filter(
			'payload',
			{
				mode: mode,
				message: message,
				history: S.history.slice( -8 ),
				page: page,
				refs: collectRefs( extra.block || null ),
				blockRefs: extra.blockRefs || [],
				dwell: extra.dwell || 0,
				journey: 'chat' === mode ? S.journey : [],
				lang: C.lang || '',
				// Tips (mode nudge) never create the chat ID and never send the list of visited pages.
				sid: chatSid( 'chat' === mode ),
			},
			mode,
			extra
		);
		var streaming = !! ( onDelta && C.stream && W.TextDecoder && W.ReadableStream );
		if ( streaming ) {
			payload.stream = true;
		}
		var ctrl = W.AbortController ? new AbortController() : null;
		var to = setTimeout( function () {
			if ( ctrl ) {
				ctrl.abort();
			}
		}, 45000 );
		var headers = { 'Content-Type': 'application/json' };
		if ( C.nonce ) {
			headers[ 'X-WP-Nonce' ] = C.nonce;
		}
		fetch( C.rest, {
			method: 'POST',
			headers: headers,
			credentials: C.nonce ? 'same-origin' : 'omit',
			body: JSON.stringify( payload ),
			signal: ctrl ? ctrl.signal : undefined,
		} )
			.then( function ( r ) {
				if ( ! r.ok ) {
					return Promise.reject( r.status );
				}
				var ct = r.headers.get( 'content-type' ) || '';
				return streaming && r.body && -1 !== ct.indexOf( 'text/event-stream' ) ? readStream( r, onDelta ) : r.json();
			} )
			.then(
				function ( j ) {
					clearTimeout( to );
					cb( j );
				},
				function () {
					clearTimeout( to );
					cb( null );
				}
			);
	}

	/* ---------- sleep ("hide Viks" for a day) ---------- */
	function sleeping() {
		var u = parseInt( lget( 'sleep' ) || '0', 10 );
		return u > Date.now();
	}
	function goSleep() {
		lset( 'sleep', String( Date.now() + 24 * 3600 * 1000 ) );
		bubble.hidden = true;
		fox.setAttribute( 'aria-expanded', 'false' );
		hideRing();
		goHome( function () {
			state( 'sleep' );
		} );
	}
	function wake() {
		lset( 'sleep', null );
		state( 'sleep', false );
	}
	function onFoxClick() {
		lastChat = Date.now();
		if ( sleeping() ) {
			wake();
		}
		if ( ! bubble.hidden ) {
			closeBubble();
			return;
		}
		openBubble( true );
		if ( ! logEl.querySelector( '.vk-msg' ) ) {
			S.greeted = true;
			botSays( C.greeting, C.quick );
		}
	}

	/* ---------- watching the visitor + proactive rules ---------- */
	var tSec = 0;
	var idleSec = 0;
	var dwell = 0;
	var lastBlock = null;
	var exitIntent = false;
	var lastHint = 0;
	var unanswered = false;
	var ruleDwell = {};

	function activity() {
		idleSec = 0;
	}
	function scrollPercent() {
		var h = D.documentElement.scrollHeight - W.innerHeight;
		return h > 0 ? ( W.scrollY / h ) * 100 : 100;
	}
	function fires( r ) {
		var s = r.seconds || 0;
		switch ( r.trigger ) {
			case 'load':
				return tSec >= s;
			case 'idle':
				return idleSec >= ( s || 45 );
			case 'scroll':
				return scrollPercent() >= ( r.percent || 60 );
			case 'exit':
				return exitIntent && tSec >= ( s || 25 ) && idleSec < 30;
			case 'dwell':
				if ( r.selector ) {
					var n = q( r.selector );
					var b = n ? n.getBoundingClientRect() : null;
					ruleDwell[ r.id ] = b && b.top < W.innerHeight * 0.75 && b.bottom > W.innerHeight * 0.25 ? ( ruleDwell[ r.id ] || 0 ) + 1 : 0;
					return ruleDwell[ r.id ] >= ( s || 8 );
				}
				return dwell >= ( s || 20 );
		}
		return false;
	}
	function fire( r ) {
		S.shown[ r.id ] = 1;
		save();
		var target = null;
		if ( r.point ) {
			target = 'auto:cta' === r.point ? autoCta() : q( r.point );
			if ( ! target ) {
				return;
			}
		}
		var aiTip = !! ( r.ai && C.nudges && C.ai );
		if ( r.ai && ! aiTip && ! r.say ) {
			return; // an AI-only tip without an AI to write it
		}
		S.hints++;
		lastHint = Date.now();
		unanswered = true;
		save();
		var text = ( r.say || '' ).replace( '{label}', target ? clean( labelOf( target ), 40 ) : '' );
		if ( aiTip ) {
			hintBusy = true;
			var tok = ++hintToken;
			ask( 'nudge', '', function ( res ) {
				if ( tok !== hintToken ) {
					return;
				}
				hintBusy = false;
				if ( visitorBusy() ) {
					return;
				}
				if ( res && res.reply ) {
					present( res, true );
				} else if ( text ) {
					hintMode();
					botSays( text, r.quick || [] );
				}
			} );
			return;
		}
		if ( target ) {
			var tok0 = hintToken;
			pointAt(
				target,
				function () {
					if ( stale( tok0, target ) ) {
						return;
					}
					hintMode();
					botSays( text, r.quick || [] );
				},
				true
			);
		} else {
			hintMode();
			botSays( text, r.quick || [] );
		}
	}
	/* A proactive tip arrives after a walk: if the visitor started a chat, a choice or a form meanwhile,
	   drop it (and stop pointing at its element). */
	function stale( tok, n ) {
		if ( tok === hintToken && ! visitorBusy() && now() - lastChat > 15000 ) {
			return false;
		}
		if ( anchor === n ) {
			release();
			hideRing();
			goHome();
		}
		return true;
	}
	function now() {
		return Date.now();
	}
	function tick() {
		if ( D.hidden ) {
			return;
		}
		tSec++;
		idleSec++;
		act( 'second' );
		var b = readingBlock();
		if ( b && b === lastBlock ) {
			dwell++;
		} else {
			lastBlock = b;
			dwell = 0;
		}
		// A form or popup closed under Viks's paw (no scroll event for that): leave it.
		followAnchor();
		// Step aside while the site's own popup is open (it must not be covered).
		wrap.classList.toggle( 'is-away', popupOpen() );
		if ( atHome && ! anchor && ! walking ) {
			var h = homePos();
			if ( Math.abs( h.y - pos.y ) > 4 || Math.abs( h.x - pos.x ) > 4 ) {
				moveTo( h.x, h.y, function () {
					setDir( -1 );
				} );
			}
		}
		if ( ! C.proact || S.paused || sleeping() || busy || hintBusy || walking || visitorBusy() ) {
			return;
		}
		if ( ! S.greeted ) {
			if ( tSec >= C.delay ) {
				S.greeted = true;
				lastHint = Date.now();
				unanswered = true;
				save();
				botSays( C.greeting, C.quick );
			}
			return;
		}
		var now = Date.now();
		if ( filter( 'tick', false, now ) ) {
			return;
		}
		// A hint the visitor did not answer (or closed) means "not now": wait much longer before the next one.
		var gap = unanswered ? 90000 : 25000;
		if ( S.hints >= C.maxHints || now - lastChat < 30000 || now - lastHint < gap || D.activeElement === host ) {
			return;
		}
		var rules = C.rules || [];
		for ( var i = 0; i < rules.length; i++ ) {
			var r = rules[ i ];
			if ( S.shown[ r.id ] || filter( 'skipRule', false, r ) ) {
				continue;
			}
			if ( r.path ) {
				try {
					if ( ! new RegExp( r.path ).test( barePath() ) ) {
						continue;
					}
				} catch ( e ) {
					continue;
				}
			}
			if ( fires( r ) ) {
				fire( r );
				break;
			}
		}
	}

	/* The element Viks points at is gone: removed, hidden (a closed form or popup) or scrolled away. */
	function anchorGone() {
		if ( ! anchor || ! anchor.isConnected ) {
			return true;
		}
		// Popups hidden with opacity / visibility keep their size.
		if ( anchor.checkVisibility && ! anchor.checkVisibility( { checkOpacity: true, checkVisibilityCSS: true, opacityProperty: true, visibilityProperty: true } ) ) {
			return true;
		}
		var r = anchor.getBoundingClientRect();
		return ( r.width < 1 && r.height < 1 ) || r.bottom < 0 || r.top > W.innerHeight;
	}
	/* Stop pointing: close the tip about it (unless the visitor is typing in the bubble) and go home. */
	function leaveAnchor() {
		hideRing();
		if ( ! bubble.hidden && D.activeElement !== host ) {
			bubble.hidden = true;
			fox.setAttribute( 'aria-expanded', 'false' );
			state( 'compact', false );
		}
		goHome();
	}
	/* Keep pointing at the anchor where it is now, or leave it if it is gone. */
	function followAnchor() {
		if ( ! anchor || walking ) {
			return;
		}
		if ( anchorGone() ) {
			leaveAnchor();
			return;
		}
		var p = pointPos( anchor );
		if ( Math.abs( p.x - pos.x ) > 2 || Math.abs( p.y - pos.y ) > 2 ) {
			setPos( p.x, p.y );
			setDir( p.dir );
		}
	}

	var scrollRaf = 0;
	function onScroll() {
		activity();
		if ( scrollRaf ) {
			return;
		}
		scrollRaf = requestAnimationFrame( function () {
			scrollRaf = 0;
			placeRing();
			// The tip was about something no longer on screen: close it and go home.
			followAnchor();
			// A greeting or tip with buttons nobody touched: the visitor moved on a screen away.
			if ( guard && ! guard.engaged && bubble && ! bubble.hidden && D.activeElement !== host && ! input.value.trim() && Math.abs( W.scrollY - guard.y ) > W.innerHeight ) {
				guard = null;
				if ( anchor ) {
					leaveAnchor(); // e.g. a button in a sticky header never leaves the screen
				} else {
					closeBubble();
				}
			}
		} );
	}
	function onResize() {
		applySize();
		if ( anchor ) {
			followAnchor();
		} else if ( atHome || ! walking ) {
			var h = homePos();
			setPos( h.x, h.y );
			atHome = true;
		}
		placeRing();
	}

	/* ---------- start ---------- */
	function start() {
		// Links from the admin "Conversations" screen: page#viks-y=1840 opens the page where the visitor was.
		var jump = /^#viks-y=(\d+)$/.exec( location.hash );
		if ( jump ) {
			W.scrollTo( 0, parseInt( jump[ 1 ], 10 ) );
		}
		build();
		var h = homePos();
		setDir( -1 );
		if ( sleeping() ) {
			setPos( h.x, h.y );
			state( 'sleep' );
		} else if ( ! S.greeted && ! reduce ) {
			setPos( W.innerWidth + 10, h.y );
			setTimeout( function () {
				moveTo( h.x, h.y, function () {
					setDir( -1 );
				} );
			}, 400 );
		} else {
			setPos( h.x, h.y );
			state( 'pop' );
			setTimeout( function () {
				state( 'pop', false );
			}, 600 );
		}
		if ( sget( 'limited', false ) ) {
			input.placeholder = T.limitPh;
		}
		if ( sget( 'reopen', false ) ) {
			sset( 'reopen', false );
			openBubble( false );
		}
		act( 'start', api );

		W.addEventListener( 'scroll', onScroll, { passive: true } );
		W.addEventListener( 'resize', onResize );
		[ 'mousemove', 'keydown', 'touchstart', 'click' ].forEach( function ( ev ) {
			D.addEventListener( ev, activity, { passive: true } );
		} );
		D.addEventListener( 'mouseout', function ( e ) {
			if ( ! e.relatedTarget && e.clientY <= 0 && ! isMobile() && D.hasFocus() ) {
				exitIntent = true;
				setTimeout( function () {
					exitIntent = false;
				}, 1500 );
			}
		} );
		setInterval( tick, 1000 );
	}

	function idle( fn ) {
		if ( W.requestIdleCallback ) {
			W.requestIdleCallback( fn, { timeout: 2500 } );
		} else {
			setTimeout( fn, 400 );
		}
	}
	if ( 'complete' === D.readyState ) {
		idle( start );
	} else {
		W.addEventListener( 'load', function () {
			idle( start );
		} );
	}

	/* Internal helpers for add-ons (see the header of this file). */
	var api = {
		C: C,
		S: S,
		save: save,
		sget: sget,
		sset: sset,
		el: el,
		q: q,
		clean: clean,
		labelOf: labelOf,
		headingFor: headingFor,
		collectRefs: collectRefs,
		ref: function ( id ) {
			return refMap[ id ] || null;
		},
		isMobile: isMobile,
		onScreen: onScreen,
		pointAt: pointAt,
		release: release,
		goHome: goHome,
		hideRing: hideRing,
		botSays: botSays,
		userSays: userSays,
		hintMode: hintMode,
		present: present,
		ask: ask,
		pause: pause,
		openBubble: openBubble,
		closeBubble: closeBubble,
		placeBubble: placeBubble,
		state: state,
		stale: stale,
		visitorBusy: visitorBusy,
		emit: emit,
		host: function () {
			return host || null;
		},
		ready: function () {
			return !! bubble;
		},
		focused: function () {
			return !! host && D.activeElement === host;
		},
		/* Milliseconds since the visitor's last chat message and since the last proactive message. */
		since: function () {
			var n = Date.now();
			return { chat: n - lastChat, hint: n - lastHint };
		},
		/* A proactive message is shown now (counts for the pauses between messages). */
		hinted: function () {
			lastHint = Date.now();
			unanswered = true;
		},
		/* Start preparing a proactive message; returns its token (a visitor question cancels it). */
		hintStart: function () {
			hintBusy = true;
			return ++hintToken;
		},
		/* The prepared message may still be shown (true) or was cancelled meanwhile (false). */
		hintEnd: function ( tok ) {
			if ( tok !== hintToken ) {
				return false;
			}
			hintBusy = false;
			return true;
		},
		token: function () {
			return hintToken;
		},
		/* The visitor acted in the chat (e.g. pressed a button): cancel pending tips. */
		chatNow: function () {
			hintToken++;
			hintBusy = false;
			lastChat = Date.now();
		},
	};

	/* Small public API for site owners: ViksAI.say('…'), ViksAI.point('.selector','…'). */
	W.ViksAI = {
		say: function ( text, quick ) {
			if ( wrap ) {
				botSays( String( text ), quick || [] );
			}
		},
		point: function ( sel, text ) {
			var n = 'string' === typeof sel ? q( sel ) : sel;
			if ( wrap && n ) {
				pointAt( n, function () {
					if ( text ) {
						botSays( String( text ), [] );
					}
				} );
			}
		},
		home: function () {
			if ( wrap ) {
				goHome();
			}
		},
		hooks: {
			addFilter: function ( name, fn ) {
				addHook( 'f', name, fn );
			},
			addAction: function ( name, fn ) {
				addHook( 'a', name, fn );
			},
		},
		api: api,
	};
} )();
