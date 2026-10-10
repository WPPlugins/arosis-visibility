( function ( $ ) {
	'use strict';

	function setResult( selector, message, isError ) {
		$( selector )
			.text( message )
			.css( 'color', isError ? '#dc2626' : '#047857' );
	}

	function callAction( action, extraData, button, resultSelector ) {
		var $button = $( button );
		$button.prop( 'disabled', true );
		setResult( resultSelector, '…', false );

		$.post(
			arosviAdmin.ajaxUrl,
			$.extend(
				{
					action: action,
					nonce: arosviAdmin.nonce,
				},
				extraData
			)
		)
			.done( function ( response ) {
				if ( response && response.success ) {
					setResult( resultSelector, response.data.message, false );
				} else {
					setResult(
						resultSelector,
						( response && response.data && response.data.message ) || 'Failed.',
						true
					);
				}
			} )
			.fail( function () {
				setResult( resultSelector, 'Request failed.', true );
			} )
			.always( function () {
				$button.prop( 'disabled', false );
			} );
	}

	$( function () {
		$( '#arosvi-test-connection' ).on( 'click', function () {
			var apiKey = $( '#arosvi-api-key' ).val();
			callAction(
				'arosvi_test_connection',
				{ api_key: apiKey },
				this,
				'#arosvi-ajax-result-connection'
			);
		} );

		$( '#arosvi-sync-now' ).on( 'click', function () {
			callAction( 'arosvi_sync_now', {}, this, '#arosvi-ajax-result-sync' );
		} );

		// Show/hide toggle for the masked API key input.
		$( '#arosvi-toggle-key' ).on( 'click', function () {
			var $input = $( '#arosvi-api-key' );
			var isMasked = 'password' === $input.attr( 'type' );
			$input.attr( 'type', isMasked ? 'text' : 'password' );
			$( this ).text( isMasked ? 'Hide' : 'Show' );
		} );
	} );
} )( jQuery );
