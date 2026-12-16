/* global jQuery, IvozAdmin */
( function ( $ ) {
	'use strict';

	var $status = $( '#ivoz-connect-status' );

	function post( action, extra ) {
		return $.post( IvozAdmin.ajaxUrl, $.extend( {
			action: action,
			nonce: IvozAdmin.nonce
		}, extra || {} ) );
	}

	function currentCredentials() {
		return {
			api_base_url: $( '#ivoz_api_base_url' ).val() || '',
			realtime_base_url: $( '#ivoz_realtime_base_url' ).val() || '',
			account_email: $( '#ivoz_account_email' ).val() || '',
			account_password: $( '#ivoz_account_password' ).val() || ''
		};
	}

	$( '#ivoz-connect-btn' ).on( 'click', function () {
		var $btn = $( this ).prop( 'disabled', true );
		$status.removeClass( 'ok error' ).text( IvozAdmin.i18n.connecting );
		post( 'ivoz_connect', currentCredentials() )
			.done( function ( res ) {
				if ( res && res.success ) {
					$status.addClass( 'ok' ).text( IvozAdmin.i18n.connected );
				} else {
					$status.addClass( 'error' ).text( ( res && res.data && res.data.message ) || IvozAdmin.i18n.loadFailed );
				}
			} )
			.fail( function ( xhr ) {
				var m = ( xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) || IvozAdmin.i18n.loadFailed;
				$status.addClass( 'error' ).text( m );
			} )
			.always( function () {
				$btn.prop( 'disabled', false );
			} );
	} );

	$( '#ivoz-register-btn' ).on( 'click', function () {
		var $btn = $( this ).prop( 'disabled', true );
		var $rs = $( '#ivoz-register-status' ).removeClass( 'ok error' ).text( IvozAdmin.i18n.connecting );
		post( 'ivoz_register', {
			api_base_url: $( '#ivoz_api_base_url' ).val() || '',
			first_name: $( '#ivoz_reg_first' ).val() || '',
			last_name: $( '#ivoz_reg_last' ).val() || '',
			email: $( '#ivoz_reg_email' ).val() || '',
			phone_number: $( '#ivoz_reg_phone' ).val() || '',
			password: $( '#ivoz_reg_password' ).val() || '',
			company_name: $( '#ivoz_reg_company' ).val() || ''
		} )
			.done( function ( res ) {
				if ( res && res.success ) {
					$rs.addClass( 'ok' ).text( ( res.data && res.data.message ) || IvozAdmin.i18n.connected );
					$status.removeClass( 'error' ).addClass( 'ok' ).text( IvozAdmin.i18n.connected );
					// Mirror the entered email into the connect form for the follow-up Save.
					if ( ! $( '#ivoz_account_email' ).val() ) {
						$( '#ivoz_account_email' ).val( $( '#ivoz_reg_email' ).val() || '' );
					}
				} else {
					$rs.addClass( 'error' ).text( ( res && res.data && res.data.message ) || IvozAdmin.i18n.loadFailed );
				}
			} )
			.fail( function ( xhr ) {
				var m = ( xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) || IvozAdmin.i18n.loadFailed;
				$rs.addClass( 'error' ).text( m );
			} )
			.always( function () {
				$btn.prop( 'disabled', false );
			} );
	} );

	// "All connected websites" table — Remove detaches this origin from
	// every agent using it (see class-ivoz-admin.php::ajax_remove_website).
	// A full page reload afterwards is simplest and matches how the rest of
	// this settings page works — it re-renders the table, the usage count,
	// and the plan_limit-vs-saved notice from fresh server state, rather
	// than trying to keep several interdependent bits of the page in sync
	// client-side.
	$( '.ivoz-remove-website' ).on( 'click', function () {
		var $btn = $( this );
		var origin = $btn.data( 'origin' );
		var $status = $btn.siblings( '.ivoz-status' );
		if ( ! window.confirm( 'Remove ' + origin + ' from every agent using it?' ) ) {
			return;
		}
		$btn.prop( 'disabled', true );
		$status.removeClass( 'error' ).text( 'Removing…' );
		post( 'ivoz_remove_website', { origin: origin } )
			.done( function ( res ) {
				if ( res && res.success ) {
					window.location.reload();
				} else {
					$status.addClass( 'error' ).text( ( res && res.data && res.data.message ) || 'Could not remove.' );
					$btn.prop( 'disabled', false );
				}
			} )
			.fail( function ( xhr ) {
				var m = ( xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) || 'Could not remove.';
				$status.addClass( 'error' ).text( m );
				$btn.prop( 'disabled', false );
			} );
	} );
} )( jQuery );
