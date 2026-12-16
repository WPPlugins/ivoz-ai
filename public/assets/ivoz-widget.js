/* global IvozWidget */
( function () {
	'use strict';

	if ( typeof IvozWidget === 'undefined' ) {
		return;
	}
	var CFG = IvozWidget;
	var I18N = CFG.i18n || {};

	/* ----------------------------------------------------------------- */
	/* DOM helpers                                                        */
	/* ----------------------------------------------------------------- */
	function el( tag, attrs, kids ) {
		var n = document.createElement( tag );
		attrs = attrs || {};
		Object.keys( attrs ).forEach( function ( k ) {
			if ( k === 'class' ) {
				n.className = attrs[ k ];
			} else if ( k === 'text' ) {
				n.textContent = attrs[ k ];
			} else {
				n.setAttribute( k, attrs[ k ] );
			}
		} );
		( kids || [] ).forEach( function ( c ) {
			n.appendChild( c );
		} );
		return n;
	}

	/* ----------------------------------------------------------------- */
	/* Chat conversation continuity (sessionStorage)                     */
	/* ----------------------------------------------------------------- */
	// The backend counts one "conversation" (its plan's monthly chat
	// allowance) as a visitor's whole back-and-forth until 30 minutes pass
	// with no activity — not one per WebSocket connection. So a page
	// reload, or closing and reopening the widget, mid-chat must resend the
	// SAME conversation id rather than let the server mint a new one (see
	// CHAT_CONVERSATION_IDLE_SECONDS in billing_util.py). sessionStorage
	// (not localStorage) is deliberate: it already clears on tab close,
	// which is a reasonable enough proxy for "visitor left" on its own,
	// on top of the 30-minute check done against the stored timestamp.
	// Every access is try/caught — sessionStorage can throw (private
	// browsing, disabled storage, a sandboxed iframe), and losing this is
	// only ever a missed optimization (one extra conversation billed),
	// never something the chat UI itself should break over.
	var CHAT_CONV_IDLE_MS = 30 * 60 * 1000;

	function chatConvKey( agentId ) {
		return 'ivoz_chat_conv_' + ( agentId || 'default' );
	}

	function readChatConversationId( agentId ) {
		try {
			var raw = window.sessionStorage.getItem( chatConvKey( agentId ) );
			if ( ! raw ) { return null; }
			var rec = JSON.parse( raw );
			if ( ! rec || ! rec.id || ! rec.t || ( Date.now() - rec.t ) >= CHAT_CONV_IDLE_MS ) {
				window.sessionStorage.removeItem( chatConvKey( agentId ) );
				return null;
			}
			return rec.id;
		} catch ( e ) {
			return null;
		}
	}

	function writeChatConversationId( agentId, sessionId ) {
		if ( ! sessionId ) { return; }
		try {
			window.sessionStorage.setItem( chatConvKey( agentId ), JSON.stringify( { id: sessionId, t: Date.now() } ) );
		} catch ( e ) {}
	}

	/* ----------------------------------------------------------------- */
	/* Widget                                                            */
	/* ----------------------------------------------------------------- */
	function Widget( root ) {
		this.root = root;
		this.state = 'idle';
		this.mode = '';          // 'voice' | 'chat' — resolved when a session starts
		this.ws = null;
		this.ctx = null;
		this.stream = null;
		this.node = null;
		this.src = null;
		this.muted = false;
		this.playHead = 0;
		this._sources = [];
		// Bumped by teardown() (and captured at the start of each start()) so
		// a pending getUserMedia()/session-open chain can tell it's been
		// superseded — otherwise closing the panel while the mic-permission
		// prompt is still up (or reopening/restarting) let that old chain
		// keep running invisibly: permission granted afterwards would still
		// open a real session and start capturing audio with the panel
		// already hidden.
		this._sessionSeq = 0;
		this._build();
	}

	Widget.prototype._build = function () {
		this.root.style.setProperty( '--ivoz-accent', CFG.accent || '#4f46e5' );
		this.root.classList.add( 'ivoz-pos-' + ( CFG.position === 'bottom-left' ? 'left' : 'right' ) );

		this.launcher = el( 'button', {
			class: 'ivoz-launcher',
			type: 'button',
			'aria-haspopup': 'dialog',
			text: CFG.ctaText || 'Talk to AI'
		} );
		this.launcher.addEventListener( 'click', this.openPanel.bind( this ) );

		this.panel = el( 'div', { class: 'ivoz-panel', role: 'dialog', 'aria-modal': 'false', hidden: 'hidden' } );

		this.root.appendChild( this.launcher );
		this.root.appendChild( this.panel );
	};

	Widget.prototype.openPanel = function () {
		this.panel.hidden = false;
		this.launcher.hidden = true;
		if ( this.state !== 'idle' && this.state !== 'completed' && this.state !== 'error' ) {
			return;
		}
		if ( CFG.selfServe ) {
			this._ensureBoot( this.renderAgentPicker.bind( this ) );
		} else {
			this.renderIntro();
		}
	};

	/**
	 * Pull a fresh nonce + config from /ivoz/v1/boot once per page. The nonce
	 * baked into the localized script can be stale behind a full-page cache;
	 * this endpoint is never cached. Falls through to the localized CFG on error.
	 *
	 * Exception: the nonce is NOT refreshed for a logged-in visitor
	 * (CFG.isLoggedIn, set only by the original page-render localize — see
	 * class-ivoz-widget.php::localize_data()). WordPress's REST API only
	 * trusts a cookie-authenticated identity on a request that ALREADY
	 * carries a valid nonce, so a nonce minted by hitting /boot (itself a
	 * REST call, with none yet) comes back anonymous even when the browser
	 * is logged in — that anonymous nonce then fails verification on the
	 * next request (POST /session), once the cookie identity resolves
	 * properly there. A logged-in visitor's page is essentially never
	 * cache-stale anyway (caching plugins skip logged-in users by default),
	 * so their original page-render nonce is both already fresh and the
	 * only one that's actually trustworthy — keep it.
	 */
	Widget.prototype._ensureBoot = function ( done ) {
		var self = this;
		if ( this._booted || ! CFG.restBase ) {
			done();
			return;
		}
		this.panel.textContent = '';
		this.panel.appendChild( this._header() );
		this.panel.appendChild( el( 'div', { class: 'ivoz-body' }, [
			el( 'p', { class: 'ivoz-hint', text: I18N.loading || 'Loading…' } )
		] ) );

		fetch( CFG.restBase + 'boot', { credentials: 'same-origin' } )
			.then( function ( r ) { return r.ok ? r.json() : null; } )
			.then( function ( d ) {
				if ( d && typeof d === 'object' ) {
					[ 'nonce', 'selfServe', 'mode', 'language', 'i18n', 'consentText', 'ctaText', 'showBranding' ].forEach( function ( k ) {
						if ( 'nonce' === k && CFG.isLoggedIn ) { return; }
						if ( d[ k ] !== undefined ) { CFG[ k ] = d[ k ]; }
					} );
					I18N = CFG.i18n || I18N;
				}
			} )
			.catch( function () {} )
			.then( function () { self._booted = true; done(); } );
	};

	Widget.prototype.closePanel = function () {
		this.teardown();
		this.panel.hidden = true;
		this.launcher.hidden = false;
		this.state = 'idle';
		this.mode = '';
		this.agentOverride = '';
		this.form = null;
		this._botLine = null;
	};

	/** voice | chat | both — from config, overridable per session. */
	Widget.prototype._cfgMode = function () {
		return ( CFG.mode === 'chat' || CFG.mode === 'both' ) ? CFG.mode : 'voice';
	};

	/* ---- screens -------------------------------------------------------- */

	/**
	 * Header row + (opt-in only) a "Powered by iVoz" strip underneath —
	 * CFG.showBranding is a plain per-site setting the owner controls on
	 * the Widget tab (Ivoz_Widget::show_branding()), off by default per
	 * WordPress.org's guidelines on credit/promotional links. Checked
	 * against === true rather than !== false so this stays default-off even
	 * if CFG.showBranding were ever missing, not just when PHP explicitly
	 * sends false. Returned as a DocumentFragment so both land as direct
	 * children of .ivoz-panel with no extra wrapper — every render*()
	 * function already does `this.panel.appendChild( this._header() )`
	 * right after clearing the panel, so this covers every screen without
	 * touching each one.
	 */
	Widget.prototype._header = function () {
		var close = el( 'button', { class: 'ivoz-x', type: 'button', 'aria-label': I18N.close || 'Close', text: '×' } );
		close.addEventListener( 'click', this.closePanel.bind( this ) );

		var frag = document.createDocumentFragment();
		frag.appendChild( el( 'div', { class: 'ivoz-head' }, [
			el( 'span', { class: 'ivoz-title', text: CFG.ctaText || 'Talk to AI' } ),
			close
		] ) );
		if ( CFG.showBranding === true ) {
			frag.appendChild( el( 'a', {
				class: 'ivoz-branding',
				href: 'https://ivoz.ai/',
				target: '_blank',
				rel: 'noopener',
				text: 'Powered by iVoz'
			} ) );
		}
		return frag;
	};

	/* ---- Agent picker (self-serve entry screen) ---------------------- */

	Widget.prototype.renderAgentPicker = function () {
		this.panel.textContent = '';
		var self = this;
		var list = el( 'div', { class: 'ivoz-agent-list' }, [
			el( 'p', { class: 'ivoz-hint', text: I18N.loading || 'Loading…' } )
		] );

		this.panel.appendChild( this._header() );
		this.panel.appendChild( el( 'div', { class: 'ivoz-body' }, [
			el( 'p', { class: 'ivoz-status', text: I18N.chooseAgent || 'Choose an agent to talk to' } ),
			list
		] ) );

		// No X-WP-Nonce here on purpose — the endpoint is public (see
		// class-ivoz-selfserve.php) and sending a nonce actively breaks this
		// for a visitor who is also logged into wp-admin in the same browser.
		fetch( CFG.restBase + 'agents', {
			credentials: 'same-origin'
		} )
			.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, d: d }; } ); } )
			.then( function ( res ) {
				list.textContent = '';
				var agents = ( res.ok && res.d && res.d.agents ) || [];
				if ( ! agents.length ) {
					list.appendChild( el( 'p', { class: 'ivoz-hint', text: I18N.noAgents || 'No agents available yet.' } ) );
					var retry = el( 'button', { class: 'ivoz-btn ivoz-link', type: 'button', text: I18N.retry || 'Refresh' } );
					retry.addEventListener( 'click', self.renderAgentPicker.bind( self ) );
					list.appendChild( retry );
					return;
				}
				agents.forEach( function ( a ) {
					var b = el( 'button', { class: 'ivoz-btn', type: 'button', text: a.name || a.id } );
					b.addEventListener( 'click', function () {
						self.agentOverride = a.id;
						self._afterAgentChosen();
					} );
					list.appendChild( b );
				} );
			} )
			.catch( function () {
				list.textContent = '';
				list.appendChild( el( 'p', { class: 'ivoz-err', text: I18N.error || 'Unavailable.' } ) );
			} );
	};

	/* selfServe: after an agent is picked, show the consent notice + either
	   a mode choice (mode === 'both') or a Start button (fixed mode) —
	   renderIntro() already covers both cases and always shows the consent
	   text first. Never call start() directly from here: doing so used to
	   skip the recording-consent notice entirely for the common case of a
	   fixed voice/chat mode (only the 'both' mode-choice screen showed it).
	   This is a legal/compliance requirement, not just a UX nicety — many
	   jurisdictions (e.g. two-party consent wiretapping laws, GDPR) require
	   disclosure that a call/chat is recorded *before* it starts, so this
	   notice must be shown on every path that leads to start(), with no
	   exceptions for a "simpler" fixed-mode flow. */
	Widget.prototype._afterAgentChosen = function () {
		this.mode = this._cfgMode() === 'both' ? '' : this._cfgMode();
		this.renderIntro();
	};

	Widget.prototype.renderIntro = function () {
		this.panel.textContent = '';
		var self = this;
		var body = [ el( 'p', { class: 'ivoz-consent', text: CFG.consentText || '' } ) ];

		if ( this._cfgMode() === 'both' && ! this.mode ) {
			body.push( el( 'p', { class: 'ivoz-status', text: I18N.pickMode || 'How would you like to talk?' } ) );
			var v = el( 'button', { class: 'ivoz-btn ivoz-primary ivoz-choice', type: 'button', text: I18N.pickVoice || 'Voice' } );
			v.addEventListener( 'click', function () { self.mode = 'voice'; self.start(); } );
			var c = el( 'button', { class: 'ivoz-btn ivoz-primary ivoz-choice', type: 'button', text: I18N.pickChat || 'Chat' } );
			c.addEventListener( 'click', function () { self.mode = 'chat'; self.start(); } );
			body.push( el( 'div', { class: 'ivoz-mode-choices' }, [ v, c ] ) );
		} else {
			var mode = this.mode || this._cfgMode();
			if ( mode !== 'chat' ) {
				body.push( el( 'p', { class: 'ivoz-hint', text: I18N.micHint || '' } ) );
			}
			var start = el( 'button', { class: 'ivoz-btn ivoz-primary', type: 'button',
				text: mode === 'chat' ? ( I18N.startChat || 'Start chat' ) : ( I18N.start || 'Start conversation' ) } );
			start.addEventListener( 'click', function () { self.mode = mode; self.start(); } );
			body.push( start );
		}

		this.panel.appendChild( this._header() );
		this.panel.appendChild( el( 'div', { class: 'ivoz-body' }, body ) );
	};

	Widget.prototype.renderLive = function () {
		this.panel.textContent = '';

		this.statusLine = el( 'div', { class: 'ivoz-status', text: I18N.connecting || 'Connecting…' } );
		this.transcript = el( 'div', { class: 'ivoz-transcript' } );

		this.muteBtn = el( 'button', { class: 'ivoz-btn', type: 'button', text: I18N.mute || 'Mute' } );
		this.muteBtn.addEventListener( 'click', this.toggleMute.bind( this ) );

		var endBtn = el( 'button', { class: 'ivoz-btn ivoz-danger', type: 'button', text: I18N.end || 'End' } );
		endBtn.addEventListener( 'click', this.closePanel.bind( this ) );

		this.panel.appendChild( this._header() );
		this.panel.appendChild( el( 'div', { class: 'ivoz-body' }, [
			this.statusLine,
			this.transcript,
			el( 'div', { class: 'ivoz-actions' }, [ this.muteBtn, endBtn ] )
		] ) );
	};

	/* ---- chat mode (visitor types, agent replies in text — /demo/chat/ws/) ---- */

	Widget.prototype._startChat = function () {
		var self = this;

		// teardown() closes any still-open socket from a PREVIOUS _startChat()
		// (e.g. IvozVoiceWidget.setAgent(otherId) + open() called again while
		// this agent's session was still connecting/live — no closePanel() in
		// between) and bumps _sessionSeq, so that call's in-flight chain is
		// superseded below instead of racing this one. Without this, both
		// chains could finish _openSession() and each reassign
		// self._chatAgentId / self.ws — whichever resolves last "wins" the
		// pairing, and worse, the loser's own conversation id/agent pairing
		// (from _onChatMessage's session.started/done handlers, which key off
		// the shared self._chatAgentId / self._chatConvId) could get written
		// to sessionStorage under whichever agent id happened to be current
		// at that moment — i.e. one agent's conversation id saved under a
		// DIFFERENT agent's cache key.
		this.teardown();
		this._chatAgentId = '';
		this._chatConvId = '';

		this.state = 'connecting';
		this.renderChatLive();
		this.setStatus( I18N.connecting || 'Connecting…' );

		// Same _sessionSeq guard as the voice start() chain (see the
		// constructor's comment) — without it, closing the panel while
		// _openSession()'s fetch was still in flight let the chat WebSocket
		// open anyway once it resolved, with the panel already hidden/torn
		// down: a "pending chat can connect after closing" leak.
		var seq = this._sessionSeq;
		var superseded = function () { return seq !== self._sessionSeq; };

		this._openSession()
			.then( function ( info ) {
				if ( superseded() ) {
					return Promise.reject( new Error( 'superseded' ) );
				}
				self._chatAgentId = info.agent_id || self.agentOverride || '';
				return self._connectChat( info.chat_url );
			} )
			.catch( function ( err ) {
				// See the identical comment in start()'s catch — checking
				// superseded() directly (not just the sentinel) catches a
				// delayed rejection from a chain that was superseded after
				// its last explicit check, not just before it.
				if ( superseded() || ( err && err.message === 'superseded' ) ) {
					return;
				}
				self.renderError( ( err && err.ivozDetail ) || I18N.error );
			} );
	};

	Widget.prototype.renderChatLive = function () {
		var self = this;
		this.panel.textContent = '';

		this.statusLine = el( 'div', { class: 'ivoz-status', text: I18N.connecting || 'Connecting…' } );
		this.transcript = el( 'div', { class: 'ivoz-transcript' } );

		this.chatInput = el( 'input', { type: 'text', class: 'ivoz-chat-input', placeholder: I18N.typeMessage || 'Type a message…' } );
		this.chatInput.disabled = true;

		var sendBtn = el( 'button', { class: 'ivoz-btn ivoz-primary', type: 'button', text: I18N.send || 'Send' } );
		var submit = function () {
			var t = ( self.chatInput.value || '' ).trim();
			if ( ! t ) { return; }
			self._sendText( t );
			self.chatInput.value = '';
		};
		sendBtn.addEventListener( 'click', submit );
		this.chatInput.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Enter' ) { e.preventDefault(); submit(); }
		} );

		var endBtn = el( 'button', { class: 'ivoz-btn ivoz-danger', type: 'button', text: I18N.end || 'End' } );
		endBtn.addEventListener( 'click', this.closePanel.bind( this ) );

		this.panel.appendChild( this._header() );
		this.panel.appendChild( el( 'div', { class: 'ivoz-body ivoz-chatmode' }, [
			this.statusLine,
			this.transcript,
			el( 'div', { class: 'ivoz-chat-compose' }, [ this.chatInput, sendBtn ] ),
			el( 'div', { class: 'ivoz-actions' }, [ endBtn ] )
		] ) );
	};

	Widget.prototype._connectChat = function ( url ) {
		var self = this;
		if ( ! url ) { this.renderError( I18N.error ); return Promise.resolve(); }

		// Resume the same conversation (see the sessionStorage helpers above)
		// if we still have one cached for this agent within the idle window —
		// the server only recognizes it (and skips billing a new
		// conversation) if its own Redis record hasn't also expired.
		var cachedConvId = readChatConversationId( self._chatAgentId );
		if ( cachedConvId ) {
			url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'conversation_id=' + encodeURIComponent( cachedConvId );
		}

		// `ws` (this closure's own reference) rather than `self.ws` is the
		// guard in every handler below — teardown()/a newer start() chain
		// nulls or replaces self.ws, but a socket's close/error event can
		// still fire asynchronously afterwards (the browser doesn't cancel
		// it). Checking self.state alone let that stale event terminate a
		// session that had already moved on: self.state by then reflects the
		// NEW session (e.g. 'chatting'), not 'completed'/'error'/'idle', so
		// the stale handler called renderError() and killed it.
		var ws = new WebSocket( url );
		this.ws = ws;
		ws.onopen = function () {
			if ( self.ws !== ws ) { return; }
			self.state = 'chatting';
			self.setStatus( I18N.chatReady || '' );
			try {
				ws.send( JSON.stringify( { type: 'initial_config', language: CFG.language || 'English' } ) );
			} catch ( e ) {}
			if ( self.chatInput ) {
				self.chatInput.disabled = false;
				self.chatInput.focus();
			}
		};
		ws.onmessage = function ( evt ) {
			if ( self.ws !== ws ) { return; }
			self._onChatMessage( evt );
		};
		ws.onerror = function () {
			if ( self.ws !== ws ) { return; }
			if ( self.state !== 'completed' ) { self.renderError( I18N.error ); }
		};
		ws.onclose = function () {
			if ( self.ws !== ws ) { return; }
			if ( self.state !== 'completed' && self.state !== 'error' && self.state !== 'idle' ) {
				self.renderError( I18N.error );
			}
		};
		return Promise.resolve();
	};

	Widget.prototype._sendText = function ( text ) {
		if ( ! this.ws || this.ws.readyState !== 1 ) {
			return;
		}
		this._finishBotTurn();
		this.addLine( 'user', text );
		this.ws.send( JSON.stringify( { query: text, language: CFG.language || 'English' } ) );
		this.setStatus( I18N.thinking || '' );
		// Refresh the cached conversation's timestamp on our own send too —
		// not just on session.started/done below — so a long silent-typing
		// gap between messages doesn't let the cached id go stale between
		// this send and the reply.
		if ( this._chatConvId ) { writeChatConversationId( this._chatAgentId, this._chatConvId ); }
	};

	/* /demo/chat/ws/ protocol: { type:'session.started', session_id, resumed }
	   at connect, then { content:<delta> } … { done:true }; also audio_data
	   (ignored in chat), user_audio_query (unused), error, card_show. */
	Widget.prototype._onChatMessage = function ( evt ) {
		if ( typeof evt.data !== 'string' ) {
			return;
		}
		var d;
		try { d = JSON.parse( evt.data ); } catch ( e ) { return; }

		if ( 'session.started' === d.type && d.session_id ) {
			// Cache it (whether resumed or newly minted) so the NEXT connect —
			// a reload, or closing and reopening the widget — can resend this
			// same id and continue this conversation instead of starting
			// (and billing) a new one, as long as it's within the idle window.
			this._chatConvId = d.session_id;
			writeChatConversationId( this._chatAgentId, d.session_id );
			return;
		}
		if ( d.error ) {
			this.setStatus( typeof d.error === 'string' ? d.error : ( I18N.error || '' ) );
			return;
		}
		if ( typeof d.content === 'string' && d.content ) {
			this._appendBotDelta( d.content );
			return;
		}
		if ( d.done ) {
			this._finishBotTurn();
			this.setStatus( '' );
			if ( this._chatConvId ) { writeChatConversationId( this._chatAgentId, this._chatConvId ); }
			return;
		}
		if ( d.card_show && typeof d.card_show === 'object' ) {
			var bits = Object.keys( d.card_show ).map( function ( k ) { return k + ': ' + d.card_show[ k ]; } );
			if ( bits.length ) { this.addLine( 'bot', bits.join( '\n' ) ); }
		}
	};

	Widget.prototype._appendBotDelta = function ( text ) {
		if ( ! this.transcript ) { return; }
		if ( ! this._botLine ) {
			this._botLine = el( 'div', { class: 'ivoz-line ivoz-bot', text: '' } );
			this.transcript.appendChild( this._botLine );
		}
		this._botLine.textContent += text;
		this.transcript.scrollTop = this.transcript.scrollHeight;
	};

	Widget.prototype._finishBotTurn = function () {
		this._botLine = null;
	};

	Widget.prototype.renderError = function ( msg ) {
		this.teardown();
		this.state = 'error';
		this.panel.textContent = '';
		var self = this;
		var kids = [ el( 'p', { class: 'ivoz-err', text: msg || I18N.error || 'Unavailable.' } ) ];
		if ( CFG.fallback && CFG.fallback.url && CFG.fallback.label ) {
			kids.push( el( 'a', { class: 'ivoz-btn ivoz-primary', href: CFG.fallback.url, text: CFG.fallback.label } ) );
		}
		// Retry keeps any selected/created agent (agentOverride) in play.
		var retry = el( 'button', { class: 'ivoz-btn', type: 'button', text: I18N.start || 'Try again' } );
		retry.addEventListener( 'click', this.renderIntro.bind( this ) );
		kids.push( retry );
		if ( CFG.selfServe ) {
			var menu = el( 'button', { class: 'ivoz-btn ivoz-link', type: 'button', text: I18N.chooseAgent || 'Choose another agent' } );
			menu.addEventListener( 'click', function () { self.agentOverride = ''; self.renderAgentPicker(); } );
			kids.push( menu );
		}
		this.panel.appendChild( this._header() );
		this.panel.appendChild( el( 'div', { class: 'ivoz-body' }, kids ) );
	};

	Widget.prototype.setStatus = function ( txt ) {
		if ( this.statusLine ) {
			this.statusLine.textContent = txt;
		}
	};

	Widget.prototype.addLine = function ( role, text ) {
		if ( ! this.transcript || ! text ) {
			return;
		}
		var line = el( 'div', { class: 'ivoz-line ivoz-' + ( role === 'user' ? 'user' : 'bot' ), text: text } );
		this.transcript.appendChild( line );
		this.transcript.scrollTop = this.transcript.scrollHeight;
	};

	/* ---- lifecycle ---------------------------------------------------- */

	Widget.prototype.start = function () {
		var self = this;
		this.mode = this.mode || this._cfgMode();

		// Chat: visitor types, agent replies in text (/demo/ws/) — no microphone.
		if ( this.mode === 'chat' ) {
			return this._startChat();
		}

		this.state = 'requesting-mic';
		this.renderLive();
		this.setStatus( I18N.requesting || 'Requesting microphone…' );

		// Captured now, checked after every await below — if it no longer
		// matches this._sessionSeq, the panel was closed (or a new start()
		// began) while we were waiting, and this chain must stop instead of
		// silently opening a real session / capturing audio behind a closed
		// panel. See the constructor's comment on _sessionSeq.
		var seq = this._sessionSeq;
		var superseded = function () { return seq !== self._sessionSeq; };

		var getMic = navigator.mediaDevices && navigator.mediaDevices.getUserMedia
			? navigator.mediaDevices.getUserMedia( { audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true, autoGainControl: true, voiceIsolation: true } } )
			: Promise.reject( new Error( 'no-getusermedia' ) );

		getMic
			.then( function ( stream ) {
				if ( superseded() ) {
					stream.getTracks().forEach( function ( t ) { t.stop(); } );
					return Promise.reject( new Error( 'superseded' ) );
				}
				self.stream = stream;
				return self._openSession();
			} )
			.then( function ( info ) {
				if ( superseded() ) {
					return Promise.reject( new Error( 'superseded' ) );
				}
				return self._connect( info.realtime_url, superseded );
			} )
			.catch( function ( err ) {
				// Checking superseded() here (not just the 'superseded'
				// sentinel) matters because _connect() itself does async work
				// (ctx.resume(), audioWorklet.addModule()) against
				// self.ctx/self.stream — if teardown() runs while that's
				// still in flight (panel closed, a new start() begun), it
				// closes self.ctx out from under the still-running _connect()
				// call. That makes _connect()'s promise reject for an
				// unrelated reason (not the 'superseded' sentinel, since the
				// supersede happened *after* the last explicit check), and
				// without this, that delayed rejection from the OLD
				// conversation would call renderError() and blow away
				// whatever the newer session is currently showing.
				if ( superseded() || ( err && err.message === 'superseded' ) ) {
					return;
				}
				if ( err && ( err.name === 'NotAllowedError' || err.name === 'SecurityError' || err.message === 'no-getusermedia' ) ) {
					self.renderError( I18N.micDenied || 'Microphone access is needed.' );
				} else {
					self.renderError( ( err && err.ivozDetail ) || I18N.error );
				}
			} );
	};

	Widget.prototype._openSession = function () {
		var body = {
			source_url: location.href,
			page_title: document.title,
			referrer: document.referrer
		};
		// Set by "Select Agent" / "Create Agent" (and the admin preview). The
		// server honours it only for the account's own active agents, and never
		// persists it — this session talks to that agent, the site default is
		// untouched.
		if ( this.agentOverride ) {
			body.agent_id = this.agentOverride;
		}
		return fetch( CFG.endpoint, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': CFG.nonce },
			credentials: 'same-origin',
			body: JSON.stringify( body )
		} ).then( function ( r ) {
			return r.json().then( function ( data ) {
				if ( ! r.ok || ! data || ! data.realtime_url ) {
					var e = new Error( 'session-failed' );
					e.ivozDetail = ( data && ( data.detail || data.error ) ) || null;
					throw e;
				}
				return data;
			} );
		} );
	};

	Widget.prototype._connect = function ( wsUrl, superseded ) {
		var self = this;
		superseded = superseded || function () { return false; };
		this.state = 'connecting';
		this.setStatus( I18N.connecting || 'Connecting…' );

		// This conversation's own context/stream, pinned locally: after the
		// awaits below, self.ctx / self.stream may already belong to a newer
		// conversation (panel closed and reopened while addModule() was still
		// loading), and a late-resolving old chain must neither wire into them
		// nor replace the newer conversation's self.ws with a second socket.
		var AC = window.AudioContext || window.webkitAudioContext;
		var ctx = new AC();
		var stream = this.stream;
		this.ctx = ctx;
		var ready = ctx.resume ? ctx.resume() : Promise.resolve();

		return ready
			.then( function () {
				if ( superseded() ) {
					return Promise.reject( new Error( 'superseded' ) );
				}
				return ctx.audioWorklet.addModule( CFG.workletUrl );
			} )
			.then( function () {
				// Last await before the socket opens — the check that actually
				// prevents a stale chain from opening a second WebSocket.
				if ( superseded() ) {
					if ( ctx.state !== 'closed' ) {
						try { ctx.close(); } catch ( e ) {}
					}
					return Promise.reject( new Error( 'superseded' ) );
				}
				self.src = ctx.createMediaStreamSource( stream );
				self.node = new AudioWorkletNode( ctx, 'ivoz-capture' );
				self.node.port.onmessage = function ( e ) {
					if ( self.ws && self.ws.readyState === 1 && ! self.muted ) {
						self.ws.send( e.data.buffer || e.data );
					}
				};
				self.src.connect( self.node );
				// keep the node pulling without producing audible output
				var sink = ctx.createGain();
				sink.gain.value = 0;
				self.node.connect( sink ).connect( ctx.destination );

				// See the identical comment in _connectChat() — `ws` (not
				// self.ws) guards every handler so a stale socket's delayed
				// close/error can't terminate a session that has since moved on.
				var ws = new WebSocket( wsUrl );
				ws.binaryType = 'arraybuffer';
				self.ws = ws;
				ws.onopen = function () {
					if ( self.ws !== ws ) { return; }
					self.state = 'listening';
					self.setStatus( I18N.listening || 'Listening…' );
				};
				ws.onmessage = function ( evt ) {
					if ( self.ws !== ws ) { return; }
					self._onWsMessage( evt );
				};
				ws.onerror = function () {
					if ( self.ws !== ws ) { return; }
					if ( self.state !== 'completed' ) {
						self.renderError( I18N.error );
					}
				};
				ws.onclose = function () {
					if ( self.ws !== ws ) { return; }
					if ( self.state !== 'completed' && self.state !== 'error' && self.state !== 'idle' ) {
						self.renderError( I18N.error );
					}
				};
			} );
	};

	Widget.prototype._onWsMessage = function ( evt ) {
		if ( typeof evt.data !== 'string' ) {
			return;
		}
		var msg;
		try {
			msg = JSON.parse( evt.data );
		} catch ( e ) {
			return;
		}

		switch ( msg.event ) {
			case 'status':
				if ( this.state === 'listening' || this.state === 'connecting' ) {
					this.setStatus( msg.text || '' );
				}
				break;
			case 'transcript':
				this.addLine( msg.role, msg.text );
				break;
			case 'audio':
				this._play( msg.payload );
				this.state = 'speaking';
				this.setStatus( I18N.speaking || 'Assistant is speaking…' );
				break;
			case 'clearAudio':
				this._stopAudio();
				break;
			case 'botStoppedSpeaking':
				this._stopAudio( true );
				this.state = 'listening';
				this.setStatus( I18N.listening || 'Listening…' );
				break;
			case 'ended':
				this.state = 'completed';
				this.setStatus( I18N.completed || 'Conversation ended.' );
				this._teardownSocketOnly();
				break;
			case 'error':
				// e.g. { event:'error', reason:'plan_limit', message:'…' } sent
				// right before the server closes the socket (code 4402) when
				// the account's plan blocks this call — see
				// check_browser_voice_access() in billing_util.py. Show the
				// real reason instead of falling through to onclose's generic
				// "unavailable" message.
				this.renderError( msg.message || I18N.error );
				break;
		}
	};

	/* ---- audio playback (LINEAR16 @ 22050) --------------------------- */

	Widget.prototype._play = function ( b64 ) {
		if ( ! b64 || ! this.ctx ) {
			return;
		}
		var bin = atob( b64 );
		var bytes = new Uint8Array( bin.length );
		for ( var i = 0; i < bin.length; i++ ) {
			bytes[ i ] = bin.charCodeAt( i );
		}
		if ( bytes.length < 2 ) {
			return;
		}
		var pcm = new Int16Array( bytes.buffer, 0, bytes.length >> 1 );
		var f32 = new Float32Array( pcm.length );
		for ( var j = 0; j < pcm.length; j++ ) {
			f32[ j ] = pcm[ j ] / 32768;
		}
		var buf = this.ctx.createBuffer( 1, f32.length, 22050 );
		buf.copyToChannel( f32, 0 );
		var node = this.ctx.createBufferSource();
		node.buffer = buf;
		node.connect( this.ctx.destination );

		var now = this.ctx.currentTime;
		if ( this.playHead < now ) {
			this.playHead = now + 0.03;
		}
		node.start( this.playHead );
		this.playHead += buf.duration;

		var self = this;
		this._sources.push( node );
		node.onended = function () {
			var k = self._sources.indexOf( node );
			if ( k > -1 ) {
				self._sources.splice( k, 1 );
			}
		};
	};

	Widget.prototype._stopAudio = function ( soft ) {
		this._sources.forEach( function ( s ) {
			try {
				s.stop();
			} catch ( e ) {}
		} );
		this._sources = [];
		if ( ! soft ) {
			this.playHead = 0;
		}
	};

	/* ---- controls / teardown --------------------------------------- */

	Widget.prototype.toggleMute = function () {
		this.muted = ! this.muted;
		if ( this.node ) {
			this.node.port.postMessage( { type: 'mute', value: this.muted } );
		}
		this.muteBtn.textContent = this.muted ? ( I18N.unmute || 'Unmute' ) : ( I18N.mute || 'Mute' );
	};

	/* Called on the server-sent 'ended' event — the conversation is over, so
	   microphone capture must stop immediately (it used to keep running,
	   browser mic-in-use indicator and all, until the visitor manually
	   closed the panel). Playback resources (AudioContext/nodes) are left
	   alone in case a final response segment is still finishing playback;
	   closePanel() -> teardown() still does the full cleanup afterwards. */
	Widget.prototype._teardownSocketOnly = function () {
		if ( this.ws ) {
			try {
				this.ws.close();
			} catch ( e ) {}
			this.ws = null;
		}
		if ( this.stream ) {
			this.stream.getTracks().forEach( function ( t ) {
				t.stop();
			} );
			this.stream = null;
		}
	};

	Widget.prototype.teardown = function () {
		// Invalidates any start() chain still in flight (see the comment on
		// _sessionSeq in the constructor) — must happen before anything else.
		this._sessionSeq++;
		if ( this.ws ) {
			try {
				if ( this.ws.readyState === 1 ) {
					this.ws.send( '{"event":"stop"}' );
				}
				this.ws.close();
			} catch ( e ) {}
			this.ws = null;
		}
		this._stopAudio();
		try {
			if ( this.node ) {
				this.node.disconnect();
			}
			if ( this.src ) {
				this.src.disconnect();
			}
		} catch ( e ) {}
		if ( this.stream ) {
			this.stream.getTracks().forEach( function ( t ) {
				t.stop();
			} );
			this.stream = null;
		}
		if ( this.ctx ) {
			try {
				this.ctx.close();
			} catch ( e ) {}
			this.ctx = null;
		}
		this.node = null;
		this.src = null;
		this.muted = false;
		this.playHead = 0;
	};

	/* ----------------------------------------------------------------- */
	function init() {
		var root = document.getElementById( 'ivoz-voice-widget-root' );
		if ( ! root || root.dataset.ivozReady ) {
			return;
		}
		root.dataset.ivozReady = '1';
		try {
			var w = new Widget( root );
			// Small control surface for the admin preview (pick an agent, open).
			window.IvozVoiceWidget = {
				setAgent: function ( id ) { w.agentOverride = id || ''; },
				open: function () { w.openPanel(); },
				close: function () { w.closePanel(); }
			};
		} catch ( e ) {
			if ( window.console ) {
				window.console.warn( '[iVoz] widget failed to start', e );
			}
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
