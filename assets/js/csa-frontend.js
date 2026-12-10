/**
 * Confirm Shipping Address — Frontend JS
 */
/* global csaData, jQuery */
( function ( $ ) {
	'use strict';

	var $overlay, $modal, $message, $panelDisplay, $panelEdit, $form, $confirmedMsg;

	// -------------------------------------------------------------------------
	// Modal open / close.
	// -------------------------------------------------------------------------

	function openModal() {
		$overlay.addClass( 'csa-modal-open' ).attr( 'aria-hidden', 'false' );
		$( 'body' ).addClass( 'csa-modal-active' );
		$overlay.find( '.csa-btn:first, button:first' ).trigger( 'focus' );
	}

	function closeModal() {
		$overlay.removeClass( 'csa-modal-open' ).attr( 'aria-hidden', 'true' );
		$( 'body' ).removeClass( 'csa-modal-active' );
	}

	// -------------------------------------------------------------------------
	// Panel switching.
	// -------------------------------------------------------------------------

	function showDisplayPanel() {
		$panelEdit.hide();
		$panelDisplay.show();
		hideMessage();
	}

	function showEditPanel() {
		$panelDisplay.hide();
		$panelEdit.show();
		hideMessage();
	}

	// -------------------------------------------------------------------------
	// Messaging.
	// -------------------------------------------------------------------------

	function showMessage( text, type ) {
		$message
			.removeClass( 'csa-form-message--error csa-form-message--success' )
			.addClass( 'csa-form-message--' + ( type || 'error' ) )
			.text( text )
			.show();
	}

	function hideMessage() {
		$message.hide().text( '' );
	}

	// -------------------------------------------------------------------------
	// Form helpers.
	// -------------------------------------------------------------------------

	function validateForm() {
		var valid = true;
		$form.find( '.csa-input[required]' ).each( function () {
			var $input = $( this );
			if ( ! $.trim( $input.val() ) ) {
				$input.addClass( 'csa-input-error' );
				valid = false;
			} else {
				$input.removeClass( 'csa-input-error' );
			}
		} );
		if ( ! valid ) {
			showMessage( csaData.i18n.errorRequired || 'Please fill in all required fields.', 'error' );
		}
		return valid;
	}

	// -------------------------------------------------------------------------
	// AJAX helpers.
	// -------------------------------------------------------------------------

	/**
	 * Parse an error message out of a failed jQuery XHR response.
	 * wp_send_json_error() with a 4xx status code goes to .fail(), not .done(),
	 * so we need to read responseText to get the real message.
	 */
	function parseFailMsg( xhr ) {
		try {
			var json = JSON.parse( xhr.responseText );
			if ( json && json.data && json.data.message ) {
				return json.data.message;
			}
		} catch ( e ) {}
		return csaData.i18n.errorGeneric || 'An error occurred. Please try again.';
	}

	function onSuccess( response ) {
		$panelDisplay.hide();
		$panelEdit.hide();
		// Standalone page has no modal panels: hide the header and form instead.
		if ( ! $overlay.length ) {
			hideMessage();
			$( '.csa-confirmation-wrap .csa-header' ).hide();
			$form.hide();
		}
		$confirmedMsg.show();
		setTimeout( function () {
			closeModal();
			if ( response.data && response.data.redirect ) {
				window.location.href = response.data.redirect;
			} else if ( $overlay.length ) {
				// Order page (modal): reload so the order details show the
				// confirmed or updated address and the notice goes away.
				window.location.reload();
			}
		}, 2000 );
	}

	// -------------------------------------------------------------------------
	// Action handlers.
	// -------------------------------------------------------------------------

	function handleConfirm() {
		var $btn = $( this );
		var originalText = $btn.text();
		$btn.text( csaData.i18n.confirming || 'Confirming…' ).prop( 'disabled', true );
		hideMessage();

		var orderId = $btn.data( 'order-id' ) || $form.find( '[name="order_id"]' ).val();
		var token   = $btn.data( 'token' )    || $form.find( '[name="csa_token"]' ).val();

		$.post( csaData.ajaxUrl, {
			action:    'csa_confirm_address',
			security:  csaData.nonce,
			order_id:  orderId,
			csa_token: token,
		} )
		.done( function ( response ) {
			if ( response && response.success ) {
				onSuccess( response );
			} else {
				showMessage( ( response && response.data && response.data.message ) || ( csaData.i18n.errorGeneric || 'An error occurred.' ), 'error' );
				$btn.text( originalText ).prop( 'disabled', false );
			}
		} )
		.fail( function ( xhr ) {
			showMessage( parseFailMsg( xhr ), 'error' );
			$btn.text( originalText ).prop( 'disabled', false );
		} );
	}

	function handleSave() {
		if ( ! validateForm() ) { return; }

		var $btn = $( '#csa-btn-save' );
		var originalText = $btn.text();
		$btn.text( csaData.i18n.saving || 'Saving…' ).prop( 'disabled', true );
		hideMessage();

		// Use $form.serialize() so jQuery correctly encodes shipping[field] bracket
		// notation into nested arrays that PHP can parse as $_POST['shipping'][...].
		// Append action and override security with csaData.nonce (single source of truth).
		$.post( csaData.ajaxUrl, $form.serialize() + '&action=csa_save_address&security=' + encodeURIComponent( csaData.nonce ) )
		.done( function ( response ) {
			if ( response && response.success ) {
				onSuccess( response );
			} else {
				showMessage( ( response && response.data && response.data.message ) || ( csaData.i18n.errorGeneric || 'An error occurred.' ), 'error' );
				$btn.text( originalText ).prop( 'disabled', false );
			}
		} )
		.fail( function ( xhr ) {
			showMessage( parseFailMsg( xhr ), 'error' );
			$btn.text( originalText ).prop( 'disabled', false );
		} );
	}

	function handleFlag( e ) {
		e.preventDefault();
		var $link = $( this );
		var href  = $link.attr( 'href' );

		$link.css( 'pointer-events', 'none' ).text( csaData.i18n.flagging || 'Submitting…' );

		$.post( csaData.ajaxUrl, {
			action:    'csa_flag_incorrect',
			security:  csaData.nonce,
			order_id:  $link.data( 'order-id' ),
			csa_token: $link.data( 'token' ),
		} )
			.done( function ( response ) {
				var redirect = ( response && response.success && response.data && response.data.redirect )
					? response.data.redirect : href;
				if ( redirect ) {
					window.location.href = redirect;
				} else {
					closeModal();
				}
			} )
			.fail( function () {
				if ( href ) { window.location.href = href; }
			} );
	}

	// -------------------------------------------------------------------------
	// DOM ready.
	// -------------------------------------------------------------------------

	$( function () {
		$overlay      = $( '#csa-modal-overlay' );
		$message      = $( '#csa-form-message' );
		$panelDisplay = $( '#csa-panel-display' );
		$panelEdit    = $( '#csa-panel-edit' );
		$form         = $( '#csa-address-form' );
		$confirmedMsg = $( '#csa-confirmed-message' );

		if ( ! $overlay.length && ! $form.length ) {
			return;
		}

		// Auto-open if flagged by PHP.
		if ( $overlay.data( 'auto-open' ) ) {
			openModal();
		}

		// Trigger button on standalone confirmation page (no auto-open).
		$( '#csa-modal-trigger' ).on( 'click', openModal );

		// Panel switching.
		$( document ).on( 'click', '#csa-btn-show-edit', showEditPanel );
		$( document ).on( 'click', '#csa-btn-back',      showDisplayPanel );

		// Actions.
		$( document ).on( 'click', '#csa-btn-confirm', handleConfirm );
		$( document ).on( 'click', '#csa-btn-save',    handleSave );
		$( document ).on( 'click', '#csa-btn-flag',    handleFlag );

		// Clear field errors on input.
		$( document ).on( 'input change', '.csa-input', function () {
			$( this ).removeClass( 'csa-input-error' );
		} );
	} );

} )( jQuery );
