/* global jQuery, IvozAdmin, Razorpay */
/* Billing tab: plan status and card autopay (router/autopay.py). */
( function ( $ ) {
	'use strict';

	var $app = $( '#ivoz-billing-app' );
	if ( ! $app.length ) {
		return;
	}

	var interval = 'monthly'; // toggled by the pricing table's Monthly/Annual switch
	var currentPlanCode = '';
	var allPlans = []; // full catalog from /billing_plans, fetched once
	var currentMonthlyPrice = 0;
	var autopay = null; // GET /api/billing/autopay for this site

	function post( action, data ) {
		return $.post( IvozAdmin.ajaxUrl, $.extend( { action: action, nonce: IvozAdmin.nonce }, data || {} ) );
	}

	function errMsg( res, fallback ) {
		return ( res && res.data && res.data.message ) || fallback || 'Something went wrong.';
	}

	function fmtDate( iso ) {
		if ( ! iso ) {
			return '';
		}
		var d = new Date( iso );
		return isNaN( d.getTime() ) ? iso : d.toLocaleDateString();
	}

	function fmtMoney( amount, currency ) {
		var symbol = ( 'USD' === currency ) ? '$' : ( currency + ' ' );
		var n = Number( amount ) || 0;
		return symbol + ( n % 1 === 0 ? n.toFixed( 0 ) : n.toFixed( 2 ) );
	}

	/* ------------------------------------------------------------------ */
	/* Current-plan status box                                             */
	/* ------------------------------------------------------------------ */

	function renderStatus( plan ) {
		var $box = $( '<div>', { 'class': 'ivoz-plan-box' } );

		var badge = $( '<span>', {
			'class': 'ivoz-plan-badge ' + plan.code,
			text: plan.name
		} );
		$box.append( $( '<h2>' ).append( 'Current plan: ', badge ) );

		if ( plan.period_end ) {
			$box.append( $( '<p>', { 'class': 'description' } ).text(
				'Current period ends ' + fmtDate( plan.period_end ) + '.'
			) );
		}

		if ( plan.browser_voice_enabled ) {
			var usedSecs = plan.voice_seconds_used || 0;
			var used = Math.round( usedSecs / 60 );
			var allowance = plan.voice_minutes_allowance || 0;
			// "Exhausted" is decided from the real underlying seconds, never
			// from the rounded display percentage — 199/200 rounds to a
			// display of 100%, but Math.round-ing that same ratio for the
			// exhausted check too would falsely flag it as used up with a
			// unit still remaining. The bar's fill width is still fine to
			// round (a cosmetic 99.5%-full bar reads the same as 100%).
			var exhausted = allowance > 0 && usedSecs >= allowance * 60;
			var pct = allowance ? Math.min( 100, Math.round( ( used / allowance ) * 100 ) ) : 0;
			$box.append(
				$( '<p>' ).text( 'Browser Voice AI: ' + used + ' / ' + allowance + ' min used this period' )
			);
			$box.append(
				$( '<div>', { 'class': 'ivoz-usage-bar' } ).append(
					$( '<div>', { 'class': 'ivoz-usage-bar-fill' + ( exhausted ? ' full' : '' ), style: 'width:' + pct + '%;' } )
				)
			);
			// Hard-blocked server-side already (check_browser_voice_access in
			// billing_util.py — no silent fallback to Free, calls are just
			// rejected until renewal). Make that renewal path visible and
			// actionable here rather than just showing a full bar.
			if ( exhausted ) {
				$box.append(
					$( '<p>', { 'class': 'ivoz-plan-warning' } ).text(
						'This period’s Browser Voice AI minutes are used up. Visitors on your site(s) can’t use voice again until you renew or upgrade — see the options below.'
					)
				);
			}
		} else {
			$box.append( $( '<p>' ).text( 'Browser Voice AI is not included on this plan — visitors get text chat only.' ) );
		}

		// text_chat_allowance is conversations/month, not messages — one
		// visitor's whole back-and-forth counts once (see
		// billing_util.CHAT_CONVERSATION_IDLE_SECONDS on the backend). null
		// means unmetered/pooled-custom (e.g. an Agency-tier plan) — never
		// hard-blocked, so there's no bar to show, just a plain note. undefined
		// (the field missing entirely — a stale cache, an older backend
		// response) is NOT the same thing and must not be advertised as
		// unlimited: skip the line rather than guess.
		if ( null === plan.text_chat_allowance ) {
			$box.append( $( '<p>' ).text( 'Text chat: unlimited conversations.' ) );
		} else if ( 'number' === typeof plan.text_chat_allowance ) {
			var chatUsed = plan.conversations_used || 0;
			var chatAllowance = plan.text_chat_allowance;
			// See the identical exhausted-vs-pct reasoning on the voice bar
			// above — 199/200 must not round up to "used up".
			var chatExhausted = chatAllowance > 0 && chatUsed >= chatAllowance;
			var chatPct = chatAllowance ? Math.min( 100, Math.round( ( chatUsed / chatAllowance ) * 100 ) ) : 0;
			$box.append(
				$( '<p>' ).text( 'Text chat: ' + chatUsed + ' / ' + chatAllowance + ' conversations used this month' )
			);
			$box.append(
				$( '<div>', { 'class': 'ivoz-usage-bar' } ).append(
					$( '<div>', { 'class': 'ivoz-usage-bar-fill' + ( chatExhausted ? ' full' : '' ), style: 'width:' + chatPct + '%;' } )
				)
			);
			// Hard-blocked server-side already (check_chat_conversation_allowance
			// in billing_util.py) — same reasoning as the voice-minutes warning
			// above.
			if ( chatExhausted ) {
				$box.append(
					$( '<p>', { 'class': 'ivoz-plan-warning' } ).text(
						'This month’s text-chat conversations are used up. New chat conversations on your site(s) are blocked until next month, or upgrade for more.'
					)
				);
			}
		}

		$box.append( renderAutopay() );

		$box.append(
			$( '<p>', { 'class': 'description' } ).text(
				'Agents: ' + plan.agents_limit + ' · Websites: ' + plan.websites_limit +
				' · Analytics: ' + ( 'full' === plan.analytics_tier ? 'Full' : 'Basic' ) +
				' · Support: ' + plan.support_tier
			)
		);

		return $box;
	}

	/* ------------------------------------------------------------------ */
	/* Pricing table                                                       */
	/* ------------------------------------------------------------------ */

	function fmtMinor( minor, currency ) {
		return fmtMoney( ( Number( minor ) || 0 ) / 100, currency );
	}

	function autopayOn() {
		return !! ( autopay && autopay.autopay );
	}

	/* Autopay line in the status box: next charge, a pending downgrade, a
	   cancel that's waiting for period end, or a halted mandate. */
	function renderAutopay() {
		var $wrap = $( '<div>', { 'class': 'ivoz-autopay' } );
		if ( ! autopay ) {
			return $wrap;
		}
		var $status = $( '<span>', { 'class': 'ivoz-status' } );
		if ( 'halted' === autopay.status ) {
			$wrap.append( $( '<p>', { 'class': 'ivoz-plan-warning' } ).text(
				'Autopay stopped: ' + ( autopay.last_error || 'the card could not be charged.' ) +
				' Your plan ends on ' + fmtDate( autopay.period_end ) + '. Choose a plan below to set up autopay again.'
			) );
			return $wrap;
		}
		if ( ! autopayOn() ) {
			if ( autopay.plan_code && 'free' !== autopay.plan_code ) {
				// A plan bought before autopay existed: a one-time period.
				$wrap.append( $( '<p>' ).append(
					$( '<span>', { 'class': 'ivoz-autopay-badge off', text: 'Autopay off' } ),
					' This plan was a one-time payment and won’t renew. It ends on ' + fmtDate( autopay.period_end ) +
					'. Choose a plan below to turn on autopay.'
				) );
			}
			return $wrap;
		}
		if ( autopay.cancel_at_period_end ) {
			$wrap.append( $( '<p>' ).append(
				$( '<span>', { 'class': 'ivoz-autopay-badge off', text: 'Autopay cancelled' } ),
				' Your plan stays active until ' + fmtDate( autopay.period_end ) + ', then moves to Free. Nothing more will be charged.'
			) );
			var $resume = $( '<button>', { type: 'button', 'class': 'button', text: 'Keep autopay on' } );
			$resume.on( 'click', function () {
				$resume.prop( 'disabled', true );
				post( 'ivoz_autopay_resume' ).done( function ( res ) {
					if ( res && res.success ) { load(); } else { $status.addClass( 'error' ).text( errMsg( res ) ); $resume.prop( 'disabled', false ); }
				} );
			} );
			$wrap.append( $resume, $status );
			return $wrap;
		}
		var nc = autopay.next_charge;
		var every = 'annual' === autopay.billing_interval ? 'year' : 'month';
		$wrap.append( $( '<p>' ).append(
			$( '<span>', { 'class': 'ivoz-autopay-badge on', text: 'Autopay subscription' } ),
			' Renews automatically every ' + every + ' on your saved card.'
		) );
		if ( nc ) {
			$wrap.append( $( '<p>' ).text(
				'Next charge: ' + fmtMinor( nc.amount_minor, nc.currency ) +
				' for ' + nc.plan_code + ' (' + nc.billing_interval + ') on ' + fmtDate( nc.on ) + '.'
			) );
		}
		if ( autopay.pending_plan_code ) {
			$wrap.append( $( '<p>', { 'class': 'description' } ).text(
				'Switching to ' + autopay.pending_plan_code + ' (' + autopay.pending_billing_interval + ') when this period ends.'
			) );
		}
		var $cancel = $( '<button>', { type: 'button', 'class': 'button-link', text: 'Cancel autopay' } );
		$cancel.on( 'click', function () {
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( 'Cancel autopay? Your plan stays active until ' + fmtDate( autopay.period_end ) + ', then moves to Free. Nothing is refunded.' ) ) {
				return;
			}
			$cancel.prop( 'disabled', true );
			post( 'ivoz_autopay_cancel' ).done( function ( res ) {
				if ( res && res.success ) { load(); } else { $status.addClass( 'error' ).text( errMsg( res ) ); $cancel.prop( 'disabled', false ); }
			} );
		} );
		$wrap.append( $cancel, $status );
		return $wrap;
	}

	/* Open Razorpay Checkout for an order from autopay start/change, then
	   confirm it with /verify. `recurring` (start only) asks the customer to
	   save the card for autopay. */
	function openCheckout( order, recurring, $btn, $status ) {
		if ( 'undefined' === typeof Razorpay ) {
			$status.addClass( 'error' ).text( 'Payment widget failed to load — refresh and try again.' );
			$btn.prop( 'disabled', false );
			return;
		}
		var opts = {
			key: order.key_id,
			amount: order.amount,
			currency: order.currency,
			order_id: order.order_id,
			customer_id: order.customer_id,
			name: 'iVoz AI',
			description: order.plan_code + ' plan — ' + order.billing_interval + ( recurring ? ' autopay subscription' : ' (upgrade)' ),
			handler: function ( response ) {
				$status.removeClass( 'error' ).text( 'Confirming payment…' );
				post( 'ivoz_billing_verify', {
					razorpay_order_id: response.razorpay_order_id,
					razorpay_payment_id: response.razorpay_payment_id,
					razorpay_signature: response.razorpay_signature
				} )
					.done( function ( vres ) {
						if ( vres && vres.success ) {
							$status.text( 'Payment confirmed.' );
							load();
						} else {
							$status.addClass( 'error' ).text( errMsg( vres, 'Payment succeeded but activation failed — contact support.' ) );
							$btn.prop( 'disabled', false );
						}
					} )
					.fail( function ( xhr ) {
						$status.addClass( 'error' ).text( errMsg( xhr.responseJSON, 'Payment succeeded but activation failed — contact support.' ) );
						$btn.prop( 'disabled', false );
					} );
			},
			modal: {
				ondismiss: function () {
					$status.text( '' );
					$btn.prop( 'disabled', false );
				}
			}
		};
		if ( recurring ) {
			opts.recurring = '1';
			opts.method = 'card';
		}
		new Razorpay( opts ).open();
	}

	/* Quote first, so the confirm dialog says exactly what happens and what
	   is paid today; then start (no autopay yet) or change (autopay on). */
	function choosePlan( planCode, $btn, $status ) {
		$btn.prop( 'disabled', true );
		$status.removeClass( 'error' ).text( 'Checking price…' );
		var choice = { plan_code: planCode, billing_interval: interval };

		post( 'ivoz_autopay_quote', choice ).done( function ( qres ) {
			if ( ! qres || ! qres.success ) {
				$status.addClass( 'error' ).text( errMsg( qres, 'Could not check the price.' ) );
				$btn.prop( 'disabled', false );
				return;
			}
			var q = qres.data;
			var msg;
			if ( 'at_period_end' === q.action ) {
				msg = 'Switch to ' + planCode + ' (' + interval + ') when your current period ends on ' + fmtDate( q.effective_at ) +
					'? You keep your current plan until then, and nothing is charged today.';
			} else if ( 'pay_now' === q.action ) {
				msg = 'Pay ' + fmtMinor( q.amount_minor, q.currency ) + ' today';
				if ( q.credit_minor > 0 ) {
					msg += ' (' + fmtMinor( q.price_minor, q.currency ) + ' minus ' + fmtMinor( q.credit_minor, q.currency ) + ' credit for the unused time on your current plan)';
				}
				msg += '. Your ' + planCode + ' plan starts now and renews automatically on ' + fmtDate( q.new_period_end ) +
					' at ' + fmtMinor( q.price_minor, q.currency ) + ' until you cancel.';
			} else {
				msg = 'Stay on your current plan and drop the pending change?';
			}
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( msg ) ) {
				$status.text( '' );
				$btn.prop( 'disabled', false );
				return;
			}
			var starting = ! autopayOn();
			$status.text( starting ? 'Preparing checkout…' : 'Updating your plan…' );
			post( starting ? 'ivoz_autopay_start' : 'ivoz_autopay_change', choice ).done( function ( res ) {
				if ( ! res || ! res.success ) {
					$status.addClass( 'error' ).text( errMsg( res, 'Could not change the plan.' ) );
					$btn.prop( 'disabled', false );
					return;
				}
				if ( res.data.order_id ) {
					openCheckout( res.data, starting, $btn, $status );
				} else {
					load(); // downgrade scheduled, or pending change cleared
				}
			} ).fail( function ( xhr ) {
				$status.addClass( 'error' ).text( errMsg( xhr.responseJSON, 'Could not change the plan.' ) );
				$btn.prop( 'disabled', false );
			} );
		} ).fail( function ( xhr ) {
			$status.addClass( 'error' ).text( errMsg( xhr.responseJSON, 'Could not check the price.' ) );
			$btn.prop( 'disabled', false );
		} );
	}

	function planCard( plan ) {
		// Every card reaching here is purchasable — either a strictly-better
		// upgrade, or (only once the current period's voice minutes are used
		// up, see renderAll's filtering) the account's own current plan,
		// offered as an early renewal since buying any period — same plan or
		// not — starts a fresh PlanSubscription with usage reset to 0
		// (activate_plan_subscription in billing_util.py), effective
		// immediately rather than waiting for period_end.
		var isRenew = plan.code === currentPlanCode;
		var isDowngrade = ! isRenew && plan.monthly_price < currentMonthlyPrice;
		var price = 'annual' === interval ? plan.annual_price_per_month : plan.monthly_price;

		var $card = $( '<div>', { 'class': 'ivoz-price-card' + ( isRenew ? ' current' : '' ) } );
		$card.append( $( '<h3>' ).text( plan.name + ( isRenew ? ' — Renew' : '' ) ) );

		var $price = $( '<div>', { 'class': 'ivoz-price' } );
		$price.append( $( '<span>', { 'class': 'amount' } ).text( fmtMoney( price, plan.currency ) ) );
		$price.append( $( '<span>', { 'class': 'period' } ).text( '/mo' ) );
		$card.append( $price );
		$card.append( $( '<p>', { 'class': 'ivoz-autopay-note' } ).text( 'annual' === interval
			? 'Autopay: ' + fmtMoney( plan.annual_price, plan.currency ) + ' charged to your card every year'
			: 'Autopay: ' + fmtMoney( plan.monthly_price, plan.currency ) + ' charged to your card every month' ) );
		if ( isDowngrade ) {
			$card.append( $( '<p>', { 'class': 'description' } ).text( 'You keep your current plan until this period ends.' ) );
		} else if ( ! isRenew && autopayOn() ) {
			$card.append( $( '<p>', { 'class': 'description' } ).text( 'Starts right away. You get a credit for the unused time on your current plan.' ) );
		}

		var $features = $( '<ul>', { 'class': 'ivoz-price-features' } );
		// null = genuinely unmetered/pooled-custom; undefined = the field is
		// just missing (stale cache, older backend response) — that's NOT the
		// same thing and must not be advertised as "unlimited", so the line
		// is left out entirely rather than guessed.
		var chatLine = null;
		if ( null === plan.text_chat_allowance ) {
			chatLine = 'Unlimited chat conversations';
		} else if ( 'number' === typeof plan.text_chat_allowance ) {
			chatLine = plan.text_chat_allowance + ' chat conversations / month';
		}
		var lines = [
			plan.browser_voice_enabled
				? ( plan.voice_minutes_allowance + ' min / month' )
				: 'No Browser Voice AI (text chat only)',
			plan.agents_limit + ' agent' + ( plan.agents_limit === 1 ? '' : 's' ),
			plan.websites_limit + ' website' + ( plan.websites_limit === 1 ? '' : 's' ),
			// No "branding" line here on purpose — whether the "Powered by
			// iVoz" badge shows is a per-site opt-in on the Widget tab now
			// (off by default, every plan), not a plan feature, so it has no
			// place differentiating plans on this pricing card. See
			// Ivoz_Widget::show_branding()'s docblock.
			( 'full' === plan.analytics_tier ? 'Full analytics' : 'Basic analytics' ),
			( { community: 'Community support', email: 'Email support', priority: 'Priority support' }[ plan.support_tier ] || plan.support_tier )
		];
		if ( chatLine ) {
			lines.splice( 1, 0, chatLine );
		}
		lines.forEach( function ( line ) {
			$features.append( $( '<li>' ).text( line ) );
		} );
		$card.append( $features );

		var $status = $( '<span>', { 'class': 'ivoz-status' } );
		var label;
		if ( isRenew ) {
			label = autopayOn() ? ( 'Switch to ' + plan.name + ' ' + interval ) : ( 'Renew ' + plan.name + ' with autopay' );
		} else if ( isDowngrade ) {
			label = 'Switch to ' + plan.name + ' at period end';
		} else {
			label = autopayOn() ? ( 'Upgrade to ' + plan.name ) : ( 'Subscribe to ' + plan.name + ' (autopay)' );
		}
		var $btn = $( '<button>', {
			type: 'button',
			'class': 'button' + ( isDowngrade ? '' : ' button-primary' ),
			text: label
		} );
		$btn.on( 'click', function () {
			choosePlan( plan.code, $btn, $status );
		} );
		$card.append( $btn );
		$card.append( $status );

		return $card;
	}

	function renderPricing( plans ) {
		var $wrap = $( '<div>', { 'class': 'ivoz-pricing' } );

		if ( ! plans.length ) {
			$wrap.append( $( '<p>', { 'class': 'description' } ).text(
				'No other plans to switch to.'
			) );
			return $wrap;
		}

		var $toggle = $( '<div>', { 'class': 'ivoz-interval-toggle' } );
		[ [ 'monthly', 'Monthly' ], [ 'annual', 'Annual (save ~20%)' ] ].forEach( function ( pair ) {
			var $b = $( '<button>', { type: 'button', 'class': 'button' + ( interval === pair[ 0 ] ? ' button-primary' : '' ), text: pair[ 1 ] } );
			$b.on( 'click', function () {
				interval = pair[ 0 ];
				renderAll();
			} );
			$toggle.append( $b );
		} );
		$wrap.append( $toggle );
		$wrap.append( $( '<p>', { 'class': 'description' } ).text(
			'Plans are autopay subscriptions: your card is charged automatically each month or year until you cancel. ' +
			'Upgrades start right away with a credit for unused time; downgrades and cancellations apply at the end of the period.'
		) );

		var $grid = $( '<div>', { 'class': 'ivoz-price-grid' } );
		plans.forEach( function ( plan ) {
			$grid.append( planCard( plan ) );
		} );
		$wrap.append( $grid );

		return $wrap;
	}

	function renderAll() {
		$app.empty();
		$.when( post( 'ivoz_billing_plan' ), post( 'ivoz_autopay_status' ) ).done( function ( a, b ) {
			var res = a[ 0 ];
			var ares = b[ 0 ];
			autopay = ( ares && ares.success ) ? ares.data : null;
			var options = allPlans;
			if ( res && res.success ) {
				currentPlanCode = res.data.code;
				currentMonthlyPrice = res.data.monthly_price || 0;
				var currentInterval = res.data.billing_interval;
				$app.append( renderStatus( res.data ) );
				var allowanceSecs = ( res.data.voice_minutes_allowance || 0 ) * 60;
				var exhausted = res.data.browser_voice_enabled && allowanceSecs > 0
					&& ( res.data.voice_seconds_used || 0 ) >= allowanceSecs;
				// Paid plans only. Higher plans are upgrades (paid now, with a
				// credit). Lower plans are offered only with autopay on, since
				// a downgrade is applied at the next renewal. The current plan
				// shows as an early renewal once its minutes are used up
				// (without autopay), or on the other billing interval.
				options = allPlans.filter( function ( p ) {
					if ( ! ( p.monthly_price > 0 ) ) {
						return false;
					}
					if ( p.code === currentPlanCode ) {
						return autopayOn() ? interval !== currentInterval : exhausted;
					}
					return p.monthly_price > currentMonthlyPrice || autopayOn();
				} );
			}
			$app.append( renderPricing( options ) );
		} ).fail( function () {
			// Couldn't tell what the current plan is — fall back to showing
			// the full catalog rather than guessing which ones to hide.
			$app.append( renderPricing( allPlans ) );
		} );
	}

	/* Server-supplied error text (an API `message`, ultimately forwarded from
	   the Python backend's error detail) is never trusted as HTML — always
	   set via .text() into a plain element, never concatenated into .html(). */
	function showError( msg ) {
		$app.empty().append( $( '<p>' ).text( msg ) );
	}

	function load() {
		$app.html( '<p>Loading your plan…</p>' );
		post( 'ivoz_billing_plans' )
			.done( function ( res ) {
				if ( res && res.success && res.data && res.data.length ) {
					allPlans = res.data;
					renderAll();
				} else {
					showError( errMsg( res, 'Could not load plans.' ) );
				}
			} )
			.fail( function ( xhr ) {
				showError( errMsg( xhr.responseJSON, 'Could not load plans.' ) );
			} );
	}

	load();
} )( jQuery );
