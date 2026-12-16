/* global IvozOnboard */
( function () {
	'use strict';
	if ( typeof IvozOnboard === 'undefined' ) {
		return;
	}
	var CFG = IvozOnboard;
	var app = document.getElementById( 'ivoz-onb-app' );

	var state = {
		template: '',
		business_name: CFG.defaults.business_name || '',
		phone: '',
		email: CFG.defaults.email || '',
		website: CFG.defaults.website || '',
		industry: '',
		description: '',
		post_ids: [],
		faq: [ { q: '', a: '' } ],
		// `instructions` is the single string actually submitted to the backend
		// (unchanged wire format) — composed from the structured fields below
		// by composeInstructions() so the owner never has to write one
		// undifferentiated blob. See stepKnowledge().
		instructions: '',
		intro: '',
		role_persona: '',
		greeting: '',
		pronunciation: '',
		other_instructions: '',
		closing: '',
		kb_pdf: null,
		objectives: [ 'qualify', 'name', 'phone' ],
		required: [ 'name', 'phone' ],
		language: 'en',
		accent: 'us',
		voice: '',
		tone: 'friendly',
		transfer_number: ''
	};

	/* Accent choices are the same for every language — server-side (onboarding.py
	   generate_supported_languages) only resolves a real lang_code for the
	   combinations below; any other pairing shows "no voices" gracefully. */
	var ACCENT_OPTS = [ [ 'us', 'US' ], [ 'gb', 'UK' ], [ 'au', 'AU' ], [ 'in', 'Indian' ] ];
	var ACCENTS = { en: ACCENT_OPTS };

	/* Voices available for each language + accent pair — real Google Cloud
	   TTS Chirp3 HD voice ids, one per BCP-47 lang_code. These are the exact
	   ids saved to Bots.supported_language and used by both onb_voice_preview
	   (this step's "Play" button) and the live web agent at call time.

	   `label` is a friendly human name shown in the UI instead of the raw
	   Chirp3 codename ("Kore", "Puck", ...), which reads as gibberish to a
	   site owner picking a receptionist voice. The same underlying voice keeps
	   the same friendly name across accents (Emma in US / UK / AU English), so
	   the choice is about the accent, not a new persona; `desc` carries the
	   perceived gender + character. Only `id` is ever sent to the backend. */
	var VOICES = {
		'en:us': [
			{ id: 'en-US-Chirp3-HD-Achernar', label: 'Sophia', desc: 'Female · warm', lang_code: 'en-US' },
			{ id: 'en-US-Chirp3-HD-Kore', label: 'Emma', desc: 'Female · bright', lang_code: 'en-US' }
		],
		'en:gb': [
			{ id: 'en-GB-Chirp3-HD-Puck', label: 'James', desc: 'Male · confident', lang_code: 'en-GB' },
			{ id: 'en-GB-Chirp3-HD-Kore', label: 'Emma', desc: 'Female · bright', lang_code: 'en-GB' }
		],
		'en:au': [
			{ id: 'en-AU-Chirp3-HD-Aoede', label: 'Olivia', desc: 'Female · friendly', lang_code: 'en-AU' },
			{ id: 'en-AU-Chirp3-HD-Charon', label: 'David', desc: 'Male · calm', lang_code: 'en-AU' }
		],
		'en:in': [
			{ id: 'en-IN-Chirp3-HD-Kore', label: 'Anaya', desc: 'Female · bright', lang_code: 'en-IN' },
			{ id: 'en-IN-Chirp3-HD-Puck', label: 'Arjun', desc: 'Male · confident', lang_code: 'en-IN' }
		]
	};
	/* Rate (0.25-4.0) sent to Google TTS so the preview reflects the chosen
	   tone — matches onboarding.py's _TONE_STYLE speaking_rate. Chirp3 HD
	   voices only support speaking_rate, not pitch. */
	var TONE_SPEECH = {
		friendly:     { rate: 1.05 },
		calm:         { rate: 0.85 },
		professional: { rate: 0.95 }
	};

	var pages = null; // lazy-loaded
	var step = 0;
	var STEPS = [ 'Template', 'Business', 'Knowledge', 'Objectives', 'Voice', 'Actions', 'Review' ];
	// True while a runCreate()->poll() cycle is in flight — guards against a
	// second concurrent build (double-click on "Create", or "Retry" clicked
	// while an earlier attempt is still polling). Without it, two overlapping
	// cycles each got their own build_id from ivoz_onboard_run, but the poll
	// loop used to read a single shared `buildId` variable at call time
	// rather than the one it started with — so both loops ended up polling
	// whichever build_id was written last, silently reporting progress for
	// the wrong build.
	var building = false;

	function h( tag, attrs, kids ) {
		var n = document.createElement( tag );
		attrs = attrs || {};
		Object.keys( attrs ).forEach( function ( k ) {
			if ( k === 'text' ) { n.textContent = attrs[ k ]; }
			else if ( k === 'html' ) { n.innerHTML = attrs[ k ]; }
			else if ( k === 'class' ) { n.className = attrs[ k ]; }
			else if ( k in n ) { n[ k ] = attrs[ k ]; }
			else { n.setAttribute( k, attrs[ k ] ); }
		} );
		( kids || [] ).forEach( function ( c ) { if ( c ) { n.appendChild( c ); } } );
		return n;
	}
	/* `note` renders beside the label in muted text — for a plain-English
	   restatement of a field name the owner may not recognise. */
	function field( label, control, hint, note ) {
		return h( 'div', { class: 'ivoz-f' }, [
			h( 'label', {}, [
				document.createTextNode( label ),
				note ? h( 'span', { class: 'ivoz-label-note', text: note } ) : null
			] ),
			control,
			hint ? h( 'p', { class: 'ivoz-hint', text: hint } ) : null
		] );
	}
	function input( key, type ) {
		var el = h( 'input', { type: type || 'text', value: state[ key ] || '' } );
		el.addEventListener( 'input', function () { state[ key ] = el.value; } );
		return el;
	}
	function textarea( key, rows, placeholder ) {
		var el = h( 'textarea', { rows: rows || 4, placeholder: placeholder || '' } );
		el.value = state[ key ] || '';
		el.addEventListener( 'input', function () { state[ key ] = el.value; } );
		return el;
	}
	function select( key, opts ) {
		var el = h( 'select' );
		opts.forEach( function ( o ) {
			el.appendChild( h( 'option', { value: o[ 0 ], text: o[ 1 ], selected: state[ key ] === o[ 0 ] } ) );
		} );
		el.addEventListener( 'change', function () { state[ key ] = el.value; } );
		return el;
	}
	function toggleArr( arr, val, on ) {
		var i = arr.indexOf( val );
		if ( on && i < 0 ) { arr.push( val ); }
		if ( ! on && i > -1 ) { arr.splice( i, 1 ); }
	}
	function checkbox( group, val, label ) {
		var el = h( 'input', { type: 'checkbox', value: val, checked: state[ group ].indexOf( val ) > -1 } );
		el.addEventListener( 'change', function () {
			toggleArr( state[ group ], val, el.checked );
		} );
		return h( 'label', { class: 'ivoz-cb' }, [ el, document.createTextNode( ' ' + label ) ] );
	}
	/* A "collect this detail" checkbox with a "required" checkbox beside it.
	   The "required" box is only active while the detail itself is selected. */
	function contactField( val, label ) {
		var onList = state.objectives.indexOf( val ) > -1;
		var collect = h( 'input', { type: 'checkbox', value: val, checked: onList } );
		var req = h( 'input', { type: 'checkbox', checked: state.required.indexOf( val ) > -1, disabled: ! onList } );
		collect.addEventListener( 'change', function () {
			toggleArr( state.objectives, val, collect.checked );
			req.disabled = ! collect.checked;
			if ( ! collect.checked ) { req.checked = false; toggleArr( state.required, val, false ); }
		} );
		req.addEventListener( 'change', function () { toggleArr( state.required, val, req.checked ); } );
		return h( 'div', { class: 'ivoz-contact-row' }, [
			h( 'label', { class: 'ivoz-cb' }, [ collect, document.createTextNode( ' ' + label ) ] ),
			h( 'label', { class: 'ivoz-cb ivoz-req' }, [ req, document.createTextNode( ' required' ) ] )
		] );
	}

	/* ---- step renderers ------------------------------------------------ */

	function stepTemplate() {
		var grid = h( 'div', { class: 'ivoz-cards' } );
		CFG.templates.forEach( function ( t ) {
			var card = h( 'button', { type: 'button', class: 'ivoz-card' + ( state.template === t.slug ? ' sel' : '' ), text: t.label } );
			card.addEventListener( 'click', function () { state.template = t.slug; render(); } );
			grid.appendChild( card );
		} );
		return h( 'div', {}, [ h( 'p', { text: 'Choose the closest match — you can refine the behaviour with instructions and knowledge.' } ), grid ] );
	}

	function stepBusiness() {
		return h( 'div', {}, [
			field( 'Business name *', input( 'business_name' ) ),
			field( 'Phone number *', input( 'phone' ) ),
			field( 'Contact email *', input( 'email', 'email' ) ),
			field( 'Website', input( 'website', 'url' ) ),
			field( 'Industry *', input( 'industry' ) ),
			field( 'Short description *', textarea( 'description', 3 ), 'One or two sentences about what you do.' )
		] );
	}

	function stepKnowledge() {
		var wrap = h( 'div', {} );

		var pagesBox = h( 'div', { class: 'ivoz-pages' } );
		if ( pages === null ) {
			pagesBox.textContent = 'Loading pages…';
			api( 'ivoz_onboard_pages' ).then( function ( d ) {
				pages = ( d && d.items ) || [];
				renderPages( pagesBox );
			} ).catch( function () { pagesBox.textContent = 'Could not load pages.'; } );
		} else {
			renderPages( pagesBox );
		}
		wrap.appendChild( field( 'Include content from these pages', pagesBox,
			'Every published page on your site is listed. Tick “All pages” to use all of them.' ) );

		// FAQ repeater
		var faqBox = h( 'div', { class: 'ivoz-faq' } );
		renderFaq( faqBox );
		wrap.appendChild( field( 'FAQ', faqBox ) );

		wrap.appendChild( h( 'p', { class: 'ivoz-hint', text:
			'How the agent behaves — split into short, specific pieces instead of one big block, so nothing gets lost or garbled. Each box shows an example in grey — replace it with your own, in the same [bracket] format.' } ) );

		wrap.appendChild( composedField( 'intro', 'Starting intro', 3,
			'A short opening line of context: who the agent is and what the business does.',
			FIELD_PLACEHOLDERS.intro ) );

		wrap.appendChild( composedField( 'role_persona', 'Role and persona', 4,
			'How the agent should describe itself, its tone, and how it should generally behave.',
			FIELD_PLACEHOLDERS.role_persona ) );

		wrap.appendChild( composedField( 'greeting', 'Greeting', 2,
			'The exact opening line the agent says at the start of every conversation.',
			FIELD_PLACEHOLDERS.greeting ) );

		wrap.appendChild( composedField( 'closing', 'Closing', 2,
			'The exact line the agent says to end the conversation.',
			FIELD_PLACEHOLDERS.closing ) );

		wrap.appendChild( composedField( 'pronunciation', 'Custom words (pronunciation)', 3,
			'Brand names, product names or unusual words the agent should say correctly. Write them phonetically, one per line.',
			FIELD_PLACEHOLDERS.pronunciation ) );

		var other = textarea( 'other_instructions', 8 );
		other.addEventListener( 'input', composeInstructions );
		wrap.appendChild( field(
			'Other instructions (optional)',
			h( 'div', {}, [ instructionTemplate( other, 'other_instructions' ), other ] ),
			'The business conversation flow: what to do, qualifying questions, objection handling, escalation, what it must never do.',
			' — everything besides role/persona, greeting and closing, which have their own boxes'
		) );

		var file = h( 'input', { type: 'file', accept: 'application/pdf' } );
		file.addEventListener( 'change', function () { state.kb_pdf = file.files[ 0 ] || null; } );
		wrap.appendChild( field( 'Upload a PDF (Knowledge Base)', file ) );

		return wrap;
	}

	/* Builds the single `instructions` string actually submitted to the
	   backend (unchanged wire format — see runCreate()) from the structured
	   fields above, so the plugin still only has to send one text field. */
	function composeInstructions() {
		var parts = [];
		if ( state.intro )          { parts.push( 'INTRO:\n' + state.intro ); }
		if ( state.role_persona )   { parts.push( 'ROLE AND PERSONA:\n' + state.role_persona ); }
		if ( state.greeting )       { parts.push( 'GREETING:\n"' + state.greeting + '"' ); }
		if ( state.pronunciation )  { parts.push( 'CUSTOM WORDS — PRONOUNCE EXACTLY AS WRITTEN:\n' + state.pronunciation ); }
		if ( state.other_instructions ) { parts.push( 'ADDITIONAL INSTRUCTIONS:\n' + state.other_instructions ); }
		if ( state.closing )        { parts.push( 'CLOSING:\n"' + state.closing + '"' ); }
		state.instructions = parts.join( '\n\n' );
	}

	/* Ghost-text examples for the structured fields that have one — one
	   section of instruction-template.txt per box (role/persona = its
	   section 1, greeting = its section 2, closing = its section 8).
	   "Other instructions" (the business conversation flow: what to do,
	   qualifying questions, objection handling, what not to do, escalation)
	   deliberately has NO placeholder — it's meant to stay empty unless the
	   owner has something specific to add, since role/persona, greeting and
	   closing already cover the core script. Placeholders are ghost text
	   only — never written to state, so nothing is submitted unless the
	   owner actually types something. */
	var FIELD_PLACEHOLDERS = {
		intro: 'A quick line of context for the agent (not shown to visitors) — e.g. "Website assistant for [Business name], a [what you do] based in [city]."',

		role_persona: 'You are [Agent name], the [receptionist / sales assistant / booking assistant] for [Business name], a [what you do] based in [city]. Speak in a [friendly / calm / professional] tone. Keep answers short — one or two sentences — and always end by asking a question.',

		greeting: 'Hi, thanks for contacting [Business name]. This is [Agent name]. How can I help you today?',

		closing: 'Thanks for reaching out to [Business name]. Someone will follow up with you on [phone / email] within [timeframe]. Have a great day!',

		pronunciation: '[Brand or product name] -> [how it sounds]\ne.g. iVoz -> eye-voz'
	};

	/* A textarea bound to one of the structured state fields above, wired to
	   recompute the composed `instructions` string on every keystroke. */
	function composedField( key, label, rows, hint, placeholder ) {
		var el = textarea( key, rows, placeholder );
		el.addEventListener( 'input', composeInstructions );
		return field( label, el, hint );
	}

	/* "See an example" panel: shows the shipped instruction-template.txt so
	   the owner can see what a good calling script looks like, copy it into
	   `stateKey`, or download it to edit. Used on the "Other instructions"
	   field — the structured fields above cover intro/role/greeting/
	   pronunciation, so the example (which bundles all of those together)
	   only makes sense as freeform overflow text. */
	var templateText = null; // cached across renders

	function instructionTemplate( target, stateKey ) {
		var pre  = h( 'pre', { class: 'ivoz-tpl-body', text: 'Loading example…' } );
		var use  = h( 'button', { type: 'button', class: 'button', text: 'Copy this template' } );
		var dl   = h( 'a', { class: 'button', href: CFG.templateUrl, download: 'ivoz-instruction-template.txt', target: '_blank', rel: 'noopener', text: 'Download .txt' } );
		var body = h( 'div', { class: 'ivoz-tpl-body-wrap' }, [ pre, h( 'p', { class: 'ivoz-tpl-actions' }, [ use, document.createTextNode( ' ' ), dl ] ) ] );

		var det = h( 'details', { class: 'ivoz-tpl' }, [
			h( 'summary', { text: 'See an example instruction template' } ),
			body
		] );

		use.addEventListener( 'click', function () {
			if ( templateText === null ) { return; }
			if ( state[ stateKey ].trim() && ! window.confirm( 'Replace what you have written with the example template?' ) ) { return; }
			state[ stateKey ] = templateText;
			target.value = templateText;
			target.focus();
			composeInstructions();
		} );

		det.addEventListener( 'toggle', function () {
			if ( ! det.open || templateText !== null ) {
				if ( templateText !== null ) { pre.textContent = templateText; }
				return;
			}
			fetch( CFG.templateUrl, { credentials: 'same-origin' } )
				.then( function ( r ) { return r.ok ? r.text() : Promise.reject( new Error( r.status ) ); } )
				.then( function ( t ) { templateText = t; pre.textContent = t; } )
				.catch( function () { pre.textContent = 'Could not load the example — use the Download button instead.'; } );
		} );

		return det;
	}

	function renderPages( box ) {
		box.textContent = '';
		if ( ! pages.length ) { box.textContent = 'No live pages found on your site.'; return; }

		var all = h( 'input', { type: 'checkbox' } );
		var boxes = [];
		function syncAll() {
			var n = state.post_ids.length;
			all.checked = n === pages.length;
			all.indeterminate = n > 0 && n < pages.length;
		}
		all.addEventListener( 'change', function () {
			state.post_ids = all.checked ? pages.map( function ( p ) { return p.id; } ) : [];
			boxes.forEach( function ( cb ) { cb.checked = all.checked; } );
			all.indeterminate = false;
		} );
		box.appendChild( h( 'label', { class: 'ivoz-cb ivoz-cb-all' }, [ all, document.createTextNode( ' All pages' ) ] ) );

		pages.forEach( function ( p ) {
			var cb = h( 'input', { type: 'checkbox', value: p.id, checked: state.post_ids.indexOf( p.id ) > -1 } );
			boxes.push( cb );
			cb.addEventListener( 'change', function () {
				var i = state.post_ids.indexOf( p.id );
				if ( cb.checked && i < 0 ) { state.post_ids.push( p.id ); }
				if ( ! cb.checked && i > -1 ) { state.post_ids.splice( i, 1 ); }
				syncAll();
			} );
			box.appendChild( h( 'label', { class: 'ivoz-cb' }, [ cb, document.createTextNode( ' ' + p.title ) ] ) );
		} );
		syncAll();
	}
	function renderFaq( box ) {
		box.textContent = '';
		state.faq.forEach( function ( row, idx ) {
			var q = h( 'input', { type: 'text', placeholder: 'Question', value: row.q } );
			var a = h( 'input', { type: 'text', placeholder: 'Answer', value: row.a } );
			q.addEventListener( 'input', function () { row.q = q.value; } );
			a.addEventListener( 'input', function () { row.a = a.value; } );
			var del = h( 'button', { type: 'button', class: 'button-link', text: '✕' } );
			del.addEventListener( 'click', function () { state.faq.splice( idx, 1 ); if ( ! state.faq.length ) { state.faq.push( { q: '', a: '' } ); } renderFaq( box ); } );
			box.appendChild( h( 'div', { class: 'ivoz-faq-row' }, [ q, a, del ] ) );
		} );
		var add = h( 'button', { type: 'button', class: 'button', text: '+ Add FAQ' } );
		add.addEventListener( 'click', function () { state.faq.push( { q: '', a: '' } ); renderFaq( box ); } );
		box.appendChild( add );
	}

	function stepObjectives() {
		return h( 'div', {}, [
			h( 'p', { text: 'The agent always answers questions from your knowledge base. Choose what else it should do:' } ),
			checkbox( 'objectives', 'qualify', 'Qualify the visitor (hot / warm / cold)' ),
			h( 'div', { class: 'ivoz-sub' }, [
				h( 'p', { text: 'Capture contact details:' } ),
				contactField( 'name', 'Name' ),
				contactField( 'phone', 'Phone' ),
				contactField( 'email', 'Email' ),
				contactField( 'address', 'Address' )
			] ),
			checkbox( 'objectives', 'appointment', 'Book an appointment' ),
			checkbox( 'objectives', 'transfer_to_agent', 'Transfer to a live agent' )
		] );
	}

	/* Prefer an accent that actually has voices for this language over
	   blindly picking the first option. */
	function firstWorkingAccent( lang ) {
		var opts = ACCENTS[ lang ] || ACCENTS.en;
		var working = opts.filter( function ( o ) { return ( VOICES[ lang + ':' + o[ 0 ] ] || [] ).length; } );
		return ( working[ 0 ] || opts[ 0 ] )[ 0 ];
	}

	function stepVoice() {
		var wrap = h( 'div', {} );

		var langSelect = select( 'language', CFG.languages );
		langSelect.addEventListener( 'change', function () {
			state.accent = firstWorkingAccent( state.language );
			state.voice = '';
			renderExtras();
		} );
		wrap.appendChild( field( 'Language', langSelect ) );

		var extras = h( 'div', {} );
		wrap.appendChild( extras );

		function renderExtras() {
			extras.textContent = '';

			var accentOpts = ACCENTS[ state.language ] || ACCENTS.en;
			if ( ! accentOpts.some( function ( o ) { return o[ 0 ] === state.accent; } ) ) {
				state.accent = firstWorkingAccent( state.language );
			}
			var accentSelect = select( 'accent', accentOpts );
			accentSelect.addEventListener( 'change', function () { state.voice = ''; renderVoices(); } );
			extras.appendChild( field( 'Accent', accentSelect ) );

			extras.appendChild( field( 'Tone', select( 'tone', CFG.tones.map( function ( t ) { return [ t, t.charAt( 0 ).toUpperCase() + t.slice( 1 ) ]; } ) ) ) );

			var voiceBox = h( 'div', { class: 'ivoz-voices' } );
			extras.appendChild( field( 'Voice', voiceBox,
				'Play synthesizes a real sample with the same voice engine the live agent uses.' ) );
			renderVoices();

			function renderVoices() {
				voiceBox.textContent = '';
				var list = VOICES[ state.language + ':' + state.accent ] || [];
				if ( ! list.length ) { voiceBox.textContent = 'No voices available for this language yet.'; return; }
				if ( ! list.some( function ( v ) { return v.id === state.voice; } ) ) {
					state.voice = list[ 0 ].id;
				}
				list.forEach( function ( v ) {
					var radio = h( 'input', { type: 'radio', name: 'ivoz-voice', value: v.id, checked: state.voice === v.id } );
					radio.addEventListener( 'change', function () { if ( radio.checked ) { state.voice = v.id; } } );
					var play = h( 'button', { type: 'button', class: 'button', text: '▶ Play' } );
					play.addEventListener( 'click', function ( e ) { e.preventDefault(); previewVoice( v, play ); } );
					voiceBox.appendChild( h( 'label', { class: 'ivoz-voice-row' }, [
						radio,
						h( 'span', { class: 'ivoz-voice-name' }, [
							document.createTextNode( v.label ),
							v.desc ? h( 'span', { class: 'ivoz-voice-desc', text: v.desc } ) : null
						] ),
						play
					] ) );
				} );
			}
		}
		renderExtras();

		return wrap;
	}

	var previewAudio = null;

	function previewVoice( v, btn ) {
		var text = 'Hi, thanks for calling us. How can I help you today?';
		var t = TONE_SPEECH[ state.tone ] || TONE_SPEECH.friendly;

		if ( previewAudio ) { previewAudio.pause(); previewAudio = null; }

		var fd = new FormData();
		fd.append( 'text', text );
		fd.append( 'voice', v.id );
		fd.append( 'language_code', v.lang_code );
		fd.append( 'speaking_rate', t.rate );

		var label = btn.textContent;
		btn.textContent = 'Loading…';
		btn.disabled = true;

		api( 'ivoz_onboard_voice_preview', fd )
			.then( function ( d ) {
				var mime = d.mime_type || 'audio/mpeg';
				previewAudio = new Audio( 'data:' + mime + ';base64,' + d.audio_base64 );
				previewAudio.play();
			} )
			.catch( function ( e ) { alert( 'Voice preview failed: ' + e.message ); } )
			.then( function () { btn.textContent = label; btn.disabled = false; } );
	}

	function stepActions() {
		return h( 'div', {}, [
			field( 'Transfer number', input( 'transfer_number' ), 'Phone number a "Transfer to a live agent" hand-off connects to. Optional.' )
		] );
	}

	function stepReview() {
		var tpl = ( CFG.templates.filter( function ( t ) { return t.slug === state.template; } )[ 0 ] || {} ).label || '—';
		var accentLabel = ( ( ACCENTS[ state.language ] || ACCENTS.en ).filter( function ( a ) { return a[ 0 ] === state.accent; } )[ 0 ] || [] )[ 1 ] || state.accent;
		var voiceLabel = ( ( VOICES[ state.language + ':' + state.accent ] || [] ).filter( function ( v ) { return v.id === state.voice; } )[ 0 ] || {} ).label || state.voice;
		var rows = [
			[ 'Template', tpl ],
			[ 'Business', state.business_name + ( state.phone ? ' · ' + state.phone : '' ) + ' · ' + state.email ],
			[ 'Knowledge', state.post_ids.length + ' page(s), ' + state.faq.filter( function ( f ) { return f.q; } ).length + ' FAQ' + ( state.kb_pdf ? ', PDF' : '' ) ],
			[ 'Objectives', ( state.objectives.join( ', ' ) || '—' ) + ( state.required.length ? '  ·  required: ' + state.required.join( ', ' ) : '' ) ],
			[ 'Voice', state.language + ' · ' + accentLabel + ' · ' + state.tone + ' · ' + voiceLabel ]
		];
		var dl = h( 'table', { class: 'widefat striped' } );
		rows.forEach( function ( r ) {
			dl.appendChild( h( 'tr', {}, [ h( 'th', { text: r[ 0 ] } ), h( 'td', { text: r[ 1 ] } ) ] ) );
		} );
		var create = h( 'button', { type: 'button', class: 'button button-primary button-hero', text: 'Create Agent' } );
		create.addEventListener( 'click', function () { runCreate(); } );
		return h( 'div', {}, [ dl, planNote(), h( 'p', {}, [ create ] ), h( 'div', { id: 'ivoz-onb-progress' } ) ] );
	}

	/* Whether this agent gets Browser Voice AI — set by the account's plan
	   (Billing tab), not by anything in this wizard. */
	function planNote() {
		var plan = CFG.plan || { code: 'free', name: 'Free', browser_voice_enabled: false };
		var text = plan.browser_voice_enabled
			? 'Your account is on the ' + plan.name + ' plan — this agent will include Browser Voice AI.'
			: 'Your account is on the ' + plan.name + ' plan — this agent gets text chat only (no Browser Voice AI).';
		// Only when cached_plan() actually returned it (a real API fetch, not
		// the disconnected/no-token default) — 'number' = a real allowance,
		// null = unmetered/pooled-custom (e.g. Agency). Silently omitted
		// rather than guessed when we just don't know yet.
		if ( 'number' === typeof plan.text_chat_allowance ) {
			text += ' Text chat: ' + ( plan.conversations_used || 0 ) + ' / ' + plan.text_chat_allowance + ' conversations used this month.';
		} else if ( null === plan.text_chat_allowance ) {
			text += ' Text chat: unlimited conversations.';
		}
		var p = h( 'p', { class: 'ivoz-plan-note' }, [ document.createTextNode( text + ' ' ) ] );
		if ( ! plan.browser_voice_enabled && CFG.billingUrl ) {
			p.appendChild( h( 'a', { href: CFG.billingUrl, text: 'Upgrade →' } ) );
		}
		return p;
	}

	var RENDERERS = [ stepTemplate, stepBusiness, stepKnowledge, stepObjectives, stepVoice, stepActions, stepReview ];

	function validStep() {
		if ( step === 0 ) { return !! state.template; }
		if ( step === 1 ) { return state.business_name && state.phone && state.email && state.industry && state.description; }
		return true;
	}

	function render() {
		app.textContent = '';
		var nav = h( 'div', { class: 'ivoz-steps' } );
		STEPS.forEach( function ( s, i ) {
			nav.appendChild( h( 'span', { class: 'ivoz-step' + ( i === step ? ' cur' : ( i < step ? ' done' : '' ) ), text: ( i + 1 ) + '. ' + s } ) );
		} );
		app.appendChild( nav );
		app.appendChild( h( 'div', { class: 'ivoz-panel' }, [ RENDERERS[ step ]() ] ) );

		var back = h( 'button', { type: 'button', class: 'button', text: '← Back', disabled: step === 0 } );
		back.addEventListener( 'click', function () { if ( step > 0 ) { step--; render(); } } );
		var next = h( 'button', { type: 'button', class: 'button button-primary', text: 'Next →', disabled: step >= STEPS.length - 1 } );
		next.addEventListener( 'click', function () {
			if ( ! validStep() ) { alert( 'Please complete the required fields.' ); return; }
			if ( step < STEPS.length - 1 ) { step++; render(); }
		} );
		app.appendChild( h( 'div', { class: 'ivoz-nav' }, [ back, next ] ) );
	}

	/* ---- create + poll ---------------------------------------------- */

	function api( action, formData ) {
		var body = formData || new FormData();
		body.append( 'action', action );
		body.append( 'nonce', CFG.nonce );
		return fetch( CFG.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				if ( ! j || ! j.success ) {
					var d = j && j.data ? ( j.data.detail || j.data.message || JSON.stringify( j.data ) ) : 'request failed';
					var err = new Error( d + ( j && j.data && j.data.step ? ' (step: ' + j.data.step + ')' : '' ) );
					// 402 = a plan limit (see billing_util.py) — callers use this to
					// offer "Upgrade" instead of a Retry that would just fail again.
					err.status = j && j.data ? ( j.data.status || 0 ) : 0;
					// Set once the remote agent already existed when this call
					// failed (ivoz_onboard_run only — see ajax_run()) so the
					// caller can retry by resuming that build instead of
					// starting a brand-new one.
					err.buildId = j && j.data ? ( j.data.build_id || '' ) : '';
					throw err;
				}
				return j.data;
			} );
	}

	function progress( msg, cls ) {
		var box = document.getElementById( 'ivoz-onb-progress' );
		if ( box ) { box.appendChild( h( 'div', { class: 'ivoz-plog ' + ( cls || '' ), text: msg } ) ); }
	}

	/** A "Note: …" line that ends in an Upgrade-plan link instead of plain text. */
	function progressUpgradeNote( prefix ) {
		var box = document.getElementById( 'ivoz-onb-progress' );
		if ( ! box || ! CFG.billingUrl ) { return; }
		box.appendChild( h( 'div', { class: 'ivoz-plog err' }, [
			document.createTextNode( prefix + ' ' ),
			h( 'a', { href: CFG.billingUrl, text: 'Upgrade plan →' } )
		] ) );
	}

	/**
	 * @param {string} [resumeBuildId] A build_id from a previous ivoz_onboard_run
	 *   call whose remote agent already exists (that attempt failed at
	 *   configure/generate, after creation) — the server reuses that agent
	 *   instead of creating a second, duplicate one.
	 */
	function runCreate( resumeBuildId ) {
		if ( building ) { return; }
		building = true;

		var box = document.getElementById( 'ivoz-onb-progress' );
		if ( box ) { box.textContent = ''; }
		progress( resumeBuildId ? 'Resuming agent setup…' : 'Building knowledge base and creating the agent…' );

		var fd = new FormData();
		if ( resumeBuildId ) { fd.append( 'build_id', resumeBuildId ); }
		fd.append( 'template', state.template );
		[ 'business_name', 'phone', 'email', 'website', 'industry', 'description', 'instructions', 'greeting', 'language', 'accent', 'voice', 'tone', 'transfer_number' ]
			.forEach( function ( k ) { fd.append( k, state[ k ] || '' ); } );
		state.post_ids.forEach( function ( id ) { fd.append( 'post_ids[]', id ); } );
		state.objectives.forEach( function ( o ) { fd.append( 'objectives[]', o ); } );
		state.required.forEach( function ( r ) { fd.append( 'required[]', r ); } );
		fd.append( 'faq', JSON.stringify( state.faq.filter( function ( f ) { return f.q; } ) ) );
		if ( state.kb_pdf ) { fd.append( 'kb_pdf', state.kb_pdf ); }

		api( 'ivoz_onboard_run', fd )
			.then( function ( d ) {
				// ivoz_onboard_run succeeded — the agent is created AND fully
				// configured/generated at this point (start_build() doesn't
				// return until both succeed). A poll() failure from here on
				// (activation error, timeout, a network blip) must only
				// RESUME POLLING the same build, never redo configure/generate.
				var createdBuildId = ( d && d.build_id ) || resumeBuildId || '';
				if ( d && d.kb_upload_error ) {
					progress( 'Note: your PDF was not added to the knowledge base — ' + d.kb_upload_error, 'err' );
				}
				if ( d && d.skipped_pages > 0 ) {
					progress( 'Note: only the first 50 pages were imported — ' + d.skipped_pages + ' page(s) were left out of the knowledge base.', 'err' );
				}
				progress( 'Agent created. Generating the conversation flow…' );
				return poll( 0, createdBuildId ).catch( function ( e ) {
					buildFailed( e, function () { resumeBuild( createdBuildId ); } );
				} );
			} )
			.catch( function ( e ) {
				// ivoz_onboard_run itself failed (before/at configure or
				// generate). The server tags the error with build_id when the
				// remote agent already existed at that point (see ajax_run())
				// — resume that same build so Retry doesn't create a second,
				// duplicate agent; otherwise nothing was created, start over.
				buildFailed( e, e.buildId ? function () { runCreate( e.buildId ); } : runCreate );
			} );
	}

	/* Shared failure UI for runCreate()/resumeBuild(): plan-limit note, or a
	   Retry that either resumes the existing build or starts over. */
	function buildFailed( e, retryFn ) {
		progress( 'Failed: ' + e.message, 'err' );
		building = false;
		if ( 402 === e.status && CFG.billingUrl ) {
			// A plan limit (e.g. active-agent count) — retrying without
			// upgrading first would just fail the same way again.
			progressUpgradeNote( 'This plan limit needs an upgrade before you can continue.' );
			return;
		}
		var retry = h( 'button', { type: 'button', class: 'button', text: 'Retry' } );
		retry.addEventListener( 'click', function () { retry.remove(); retryFn(); } );
		document.getElementById( 'ivoz-onb-progress' ).appendChild( retry );
	}

	/* Continue publishing an agent that already exists (same build_id). */
	function resumeBuild( buildId ) {
		if ( building ) { return; }
		building = true;
		progress( 'Retrying…' );
		poll( 0, buildId ).catch( function ( e ) {
			buildFailed( e, function () { resumeBuild( buildId ); } );
		} );
	}

	// buildId is threaded through explicitly (not read from a shared outer
	// variable) so each runCreate() cycle's poll loop only ever sees the
	// build_id it actually started with, even if `building` above somehow
	// let two cycles overlap.
	function poll( n, buildId ) {
		if ( n > 30 ) { throw new Error( 'timed out waiting for the agent to be ready' ); }
		var fd = new FormData();
		fd.append( 'build_id', buildId );
		return api( 'ivoz_onboard_poll', fd ).then( function ( d ) {
			if ( ! d.done ) {
				return new Promise( function ( res ) { setTimeout( res, 2000 ); } ).then( function () { return poll( n + 1, buildId ); } );
			}
			// The server only actually publishes (switches this site's active
			// agent) once origin registration succeeds — see finish_build() —
			// so a failed origin_ok here means the agent was created but NOT
			// published; say so instead of claiming it's live.
			progress( ( d.origin_ok ? 'Published: ' : 'Created (not yet published): ' ) + d.bot_name + ' (' + d.agent_id + ')', 'ok' );
			if ( ! d.origin_ok ) {
				progress( 'Note: could not register this site as an allowed origin — ' + d.origin_detail, 'err' );
				if ( 402 === d.origin_status ) {
					// check_website_limit() (billing_util.py) — the agent was still
					// created and activated, just not usable on this domain yet.
					progressUpgradeNote( 'The widget will not work on this site until you free up a website slot or upgrade.' );
				}
				// The build state is kept server-side on origin failure, so this
				// re-runs publish + registration for the SAME agent.
				var again = h( 'button', { type: 'button', class: 'button', text: 'Retry website registration' } );
				again.addEventListener( 'click', function () { again.remove(); resumeBuild( buildId ); } );
				document.getElementById( 'ivoz-onb-progress' ).appendChild( again );
			}
			building = false;
			finish( d );
		} );
	}

	function finish( d ) {
		if ( window.IvozVoiceWidget ) {
			window.IvozVoiceWidget.setAgent( d.agent_id );
		}
		var box = document.getElementById( 'ivoz-onb-progress' );
		var talk = h( 'button', { type: 'button', class: 'button button-primary', text: 'Talk to it now' } );
		talk.addEventListener( 'click', function () {
			if ( window.IvozVoiceWidget ) { window.IvozVoiceWidget.setAgent( d.agent_id ); window.IvozVoiceWidget.open(); }
		} );
		var go = h( 'a', { class: 'button', href: CFG.settingsUrl, text: 'Configure the public widget →' } );
		box.appendChild( h( 'p', {}, [ talk, document.createTextNode( ' ' ), go ] ) );
		loadAgentsList();
	}

	/* ---- "Choose agent" (top of tab) --------------------------------- */

	function renderChooser() {
		var box = document.getElementById( 'ivoz-onb-chooser' );
		if ( ! box ) { return; }
		api( 'ivoz_onboard_agents' ).then( function ( d ) {
			var agents = ( d && d.agents ) || [];
			box.textContent = '';
			if ( ! agents.length ) {
				box.appendChild( h( 'p', { text: 'No agents yet — create one below.' } ) );
				return;
			}
			var saved = agents.filter( function ( a ) { return a.selected; } )[ 0 ];
			box.appendChild( h( 'p', { text: saved ? 'Saved agent: ' + saved.name : 'No agent saved — pick one from the list and click Save.' } ) );
			var sel = h( 'select', { id: 'ivoz-onb-chooser-select' } );
			if ( ! saved ) {
				sel.appendChild( h( 'option', { value: '', text: '— Choose an agent —', selected: true } ) );
			}
			agents.forEach( function ( a ) {
				var label = a.name + ( a.is_active ? '' : ' (inactive)' );
				sel.appendChild( h( 'option', { value: a.id, text: label, selected: !! a.selected } ) );
			} );
			var save = h( 'button', { type: 'button', class: 'button button-primary', text: 'Save' } );
			var status = h( 'span', { class: 'ivoz-status' } );
			var remove = h( 'button', { type: 'button', class: 'button', text: 'Remove saved agent', disabled: ! saved } );
			remove.addEventListener( 'click', function () {
				unselectAgent( remove, function ( msg ) {
					status.className = 'ivoz-status error';
					status.textContent = msg;
				} );
			} );
			save.addEventListener( 'click', function () {
				if ( ! sel.value ) {
					status.className = 'ivoz-status error';
					status.textContent = 'Choose an agent first.';
					return;
				}
				var fd = new FormData(); fd.append( 'agent_id', sel.value );
				save.disabled = true;
				status.className = 'ivoz-status';
				status.textContent = '';
				api( 'ivoz_onboard_select', fd ).then( function ( d ) {
					// The server only switches the published agent once this
					// origin is confirmed allowed to use it (see ajax_select())
					// — a failed origin_ok means it did NOT switch.
					if ( d && ! d.origin_ok ) {
						status.className = 'ivoz-status error';
						status.textContent = 'Could not register this site for that agent, so it was not switched — ' + ( d.origin_detail || 'unknown error' );
						save.disabled = false;
						return;
					}
					refreshAgents();
				} ).catch( function ( e ) {
					status.className = 'ivoz-status error';
					status.textContent = e.message;
					save.disabled = false;
				} );
			} );
			box.appendChild( h( 'div', {}, [ sel ] ) );
			box.appendChild( h( 'p', {}, [ save, document.createTextNode( ' ' ), remove, status ] ) );
		} ).catch( function ( e ) {
			box.textContent = '';
			box.appendChild( h( 'p', { text: 'Could not load agents: ' + e.message } ) );
		} );
	}

	/* ---- "Your agents" list ---------------------------------------- */

	function loadAgentsList() {
		var box = document.getElementById( 'ivoz-onb-agents' );
		if ( ! box ) { return; }
		api( 'ivoz_onboard_agents' ).then( function ( d ) {
			var agents = ( d && d.agents ) || [];
			box.textContent = '';
			if ( ! agents.length ) {
				box.appendChild( h( 'p', { text: 'No agents yet — create one below.' } ) );
				return;
			}
			var table = h( 'table', { class: 'widefat striped' } );
			agents.forEach( function ( a ) {
				var badges = a.name;
				if ( a.selected ) { badges += '  ✓ widget'; }
				if ( ! a.is_active ) { badges += '  (inactive)'; }
				var talk = h( 'button', { type: 'button', class: 'button', text: 'Talk' } );
				talk.addEventListener( 'click', function () {
					if ( window.IvozVoiceWidget ) { window.IvozVoiceWidget.setAgent( a.id ); window.IvozVoiceWidget.open(); }
				} );
				var actions = [ talk, document.createTextNode( ' ' ) ];
				if ( a.selected ) {
					var rm = h( 'button', { type: 'button', class: 'button', text: 'Remove from widget' } );
					rm.addEventListener( 'click', function () {
						unselectAgent( rm, function ( msg ) { alert( msg ); } );
					} );
					actions.push( rm );
				} else {
					var use = h( 'button', { type: 'button', class: 'button button-primary', text: 'Use for widget' } );
					use.addEventListener( 'click', function () {
						var fd = new FormData(); fd.append( 'agent_id', a.id );
						use.disabled = true;
						api( 'ivoz_onboard_select', fd ).then( function ( d ) {
							// The server only switches the published agent once this
							// origin is confirmed allowed to use it (see ajax_select()).
							if ( d && ! d.origin_ok ) {
								alert( 'Could not register this site for that agent, so it was not switched — ' + ( d.origin_detail || 'unknown error' ) );
								use.disabled = false;
								return;
							}
							refreshAgents();
						} ).catch( function ( e ) { alert( e.message ); use.disabled = false; } );
					} );
					actions.push( use );
				}
				table.appendChild( h( 'tr', {}, [
					h( 'td', { text: badges } ),
					h( 'td', {}, actions )
				] ) );
			} );
			box.textContent = '';
			box.appendChild( table );
		} ).catch( function ( e ) {
			box.textContent = '';
			box.appendChild( h( 'p', { text: 'Could not load agents: ' + e.message } ) );
		} );
	}

	/* Clear the site's saved widget agent (the agent itself is kept). */
	function unselectAgent( btn, onError ) {
		if ( ! window.confirm( 'Remove this agent from the site widget? The agent is kept and you can choose it again from the list.' ) ) { return; }
		btn.disabled = true;
		api( 'ivoz_onboard_unselect' ).then( function () {
			refreshAgents();
		} ).catch( function ( e ) { onError( e.message ); btn.disabled = false; } );
	}

	function refreshAgents() {
		renderChooser();
		loadAgentsList();
	}

	refreshAgents();
	render();
} )();
