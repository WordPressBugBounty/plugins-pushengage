<div class="notice notice-error is-dismissible pe-api-key-invalid-notice">
	<p style="font-weight:700">
		<?php esc_html_e( 'PushEngage can’t connect to your account.', 'pushengage' ); ?>
	</p>
	<p>
		<?php
		esc_html_e(
			'This site’s PushEngage API key isn’t working (it may have been revoked), so push notifications can’t be sent. Reconnect your account to continue.',
			'pushengage'
		);
		?>
	</p>
	<p>
		<a href="<?php echo esc_url( $data['reconnect_url'] ); ?>" class="button-primary">
			<?php esc_html_e( 'Reconnect PushEngage', 'pushengage' ); ?>
		</a>
	</p>
</div>
<script>
	( function () {
		var notice = document.querySelector( '.pe-api-key-invalid-notice' );
		if ( ! notice ) {
			return;
		}
		// WordPress adds the dismiss button after load, so listen on the notice.
		notice.addEventListener( 'click', function ( event ) {
			if ( ! event.target.closest( '.notice-dismiss' ) ) {
				return;
			}
			var body = new FormData();
			body.append( 'action', 'pe_dismiss_api_key_invalid_notice' );
			body.append( '_wpnonce', <?php echo wp_json_encode( $data['nonce'] ); ?> );
			fetch( <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, {
				method: 'POST',
				credentials: 'same-origin',
				body: body,
			} );
		} );
	} )();
</script>
