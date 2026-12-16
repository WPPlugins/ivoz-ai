<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/** @var array $s */
?>
<form method="post" action="">
	<?php wp_nonce_field( Ivoz_Admin::NONCE ); ?>
	<input type="hidden" name="ivoz_tab" value="connect" />

	<p class="description">
		<?php esc_html_e( 'Connect this site to your iVoz account. Credentials are stored in the site database so the server can refresh its access token — the browser never sees them.', 'ivoz-ai' ); ?>
	</p>

	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="ivoz_api_base_url"><?php esc_html_e( 'iVoz API URL', 'ivoz-ai' ); ?></label></th>
			<td><input name="api_base_url" id="ivoz_api_base_url" type="url" class="regular-text code"
					value="<?php echo esc_attr( $s['api_base_url'] ); ?>" placeholder="https://api.ivoz.ai" /></td>
		</tr>
		<tr>
			<th scope="row"><label for="ivoz_realtime_base_url"><?php esc_html_e( 'Realtime URL (optional)', 'ivoz-ai' ); ?></label></th>
			<td>
				<input name="realtime_base_url" id="ivoz_realtime_base_url" type="url" class="regular-text code"
					value="<?php echo esc_attr( $s['realtime_base_url'] ); ?>" placeholder="<?php esc_attr_e( 'same as API URL', 'ivoz-ai' ); ?>" />
				<p class="description"><?php esc_html_e( 'Only if the browser reaches the voice gateway at a different address than the API URL (e.g. WordPress in Docker, backend on the host).', 'ivoz-ai' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="ivoz_account_email"><?php esc_html_e( 'Account email', 'ivoz-ai' ); ?></label></th>
			<td><input name="account_email" id="ivoz_account_email" type="email" class="regular-text"
					value="<?php echo esc_attr( $s['account_email'] ); ?>" /></td>
		</tr>
		<tr>
			<th scope="row"><label for="ivoz_account_password"><?php esc_html_e( 'Account password', 'ivoz-ai' ); ?></label></th>
			<td><input name="account_password" id="ivoz_account_password" type="password" class="regular-text"
					autocomplete="new-password"
					placeholder="<?php echo $s['has_password'] ? esc_attr__( '•••••••• (unchanged)', 'ivoz-ai' ) : ''; ?>" /></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Status', 'ivoz-ai' ); ?></th>
			<td>
				<button type="button" class="button" id="ivoz-connect-btn"><?php esc_html_e( 'Connect / Refresh', 'ivoz-ai' ); ?></button>
				<span id="ivoz-connect-status" class="ivoz-status <?php echo $s['connected'] ? 'ok' : ''; ?>">
					<?php echo $s['connected'] ? esc_html__( 'Connected.', 'ivoz-ai' ) : esc_html__( 'Not connected.', 'ivoz-ai' ); ?>
				</span>
			</td>
		</tr>
	</table>

	<p class="submit">
		<button type="submit" name="ivoz_va_save" value="1" class="button button-primary"><?php esc_html_e( 'Save', 'ivoz-ai' ); ?></button>
	</p>
</form>

<details class="ivoz-register card" style="max-width:520px;padding:4px 20px 16px;" <?php echo $s['connected'] ? '' : 'open'; ?>>
	<summary style="font-size:14px;font-weight:600;cursor:pointer;padding:8px 0;">
		<?php esc_html_e( "Don't have an iVoz account? Create one", 'ivoz-ai' ); ?>
	</summary>
	<p class="description">
		<?php esc_html_e( 'Creates a new iVoz account using the iVoz API URL above and connects this site automatically. Skip this if you already entered your email and password.', 'ivoz-ai' ); ?>
	</p>

	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="ivoz_reg_first"><?php esc_html_e( 'First name', 'ivoz-ai' ); ?></label></th>
			<td><input id="ivoz_reg_first" type="text" class="regular-text" autocomplete="off" /></td>
		</tr>
		<tr>
			<th scope="row"><label for="ivoz_reg_last"><?php esc_html_e( 'Last name', 'ivoz-ai' ); ?></label></th>
			<td><input id="ivoz_reg_last" type="text" class="regular-text" autocomplete="off" /></td>
		</tr>
		<tr>
			<th scope="row"><label for="ivoz_reg_email"><?php esc_html_e( 'Email', 'ivoz-ai' ); ?></label></th>
			<td><input id="ivoz_reg_email" type="email" class="regular-text" autocomplete="off" /></td>
		</tr>
		<tr>
			<th scope="row"><label for="ivoz_reg_phone"><?php esc_html_e( 'Phone number', 'ivoz-ai' ); ?></label></th>
			<td><input id="ivoz_reg_phone" type="text" class="regular-text" autocomplete="off" /></td>
		</tr>
		<tr>
			<th scope="row"><label for="ivoz_reg_password"><?php esc_html_e( 'Password', 'ivoz-ai' ); ?></label></th>
			<td><input id="ivoz_reg_password" type="password" class="regular-text" autocomplete="new-password" /></td>
		</tr>
		<tr>
			<th scope="row"><label for="ivoz_reg_company"><?php esc_html_e( 'Company name', 'ivoz-ai' ); ?></label></th>
			<td><input id="ivoz_reg_company" type="text" class="regular-text" autocomplete="off" /></td>
		</tr>
	</table>

	<p>
		<button type="button" class="button button-secondary" id="ivoz-register-btn"><?php esc_html_e( 'Create account &amp; connect', 'ivoz-ai' ); ?></button>
		<span id="ivoz-register-status" class="ivoz-status"></span>
	</p>
</details>
