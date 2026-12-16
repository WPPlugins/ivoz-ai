<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/** @var array $s  @var string $tab  @var Ivoz_Admin $admin */

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which notice to display after a redirect (Post-Redirect-Get), not a state-changing action; sanitized below
$ivoz_notice = isset( $_GET['ivoz_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['ivoz_notice'] ) ) : '';
?>
<div class="wrap ivoz-va-wrap">
	<h1><?php esc_html_e( 'iVoz AI', 'ivoz-ai' ); ?></h1>

	<?php if ( 'saved' === $ivoz_notice ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Saved.', 'ivoz-ai' ); ?></p></div>
	<?php elseif ( 0 === strpos( $ivoz_notice, 'plan_limit_switch:' ) ) : ?>
		<div class="notice notice-error is-dismissible"><p>
			<strong><?php esc_html_e( 'Other settings were saved, but the agent was NOT switched — you\'re at your plan\'s website limit, so this site could not be registered with it. The previous agent is still published.', 'ivoz-ai' ); ?></strong><br>
			<?php echo esc_html( rawurldecode( substr( $ivoz_notice, strlen( 'plan_limit_switch:' ) ) ) ); ?>
		</p><p>
			<a class="button button-primary" href="<?php echo esc_url( $admin->tab_url( 'billing' ) ); ?>"><?php esc_html_e( 'Upgrade plan →', 'ivoz-ai' ); ?></a>
		</p></div>
	<?php elseif ( 0 === strpos( $ivoz_notice, 'plan_limit:' ) ) : ?>
		<div class="notice notice-error is-dismissible"><p>
			<strong><?php esc_html_e( 'Saved, but this site was not registered — you\'re at your plan\'s website limit.', 'ivoz-ai' ); ?></strong><br>
			<?php echo esc_html( rawurldecode( substr( $ivoz_notice, strlen( 'plan_limit:' ) ) ) ); ?>
			<?php esc_html_e( 'The widget will not work on this domain until you free up a slot or upgrade.', 'ivoz-ai' ); ?>
		</p><p>
			<a class="button button-primary" href="<?php echo esc_url( $admin->tab_url( 'billing' ) ); ?>"><?php esc_html_e( 'Upgrade plan →', 'ivoz-ai' ); ?></a>
		</p></div>
	<?php elseif ( 0 === strpos( $ivoz_notice, 'origin_failed_switch:' ) ) : ?>
		<div class="notice notice-warning is-dismissible"><p>
			<strong><?php esc_html_e( 'Other settings were saved, but the agent was NOT switched — this site could not be registered with it:', 'ivoz-ai' ); ?></strong>
			<code><?php echo esc_html( rawurldecode( substr( $ivoz_notice, strlen( 'origin_failed_switch:' ) ) ) ); ?></code>
			<?php esc_html_e( 'The previous agent is still published.', 'ivoz-ai' ); ?>
		</p></div>
	<?php elseif ( 0 === strpos( $ivoz_notice, 'origin_failed:' ) ) : ?>
		<div class="notice notice-warning is-dismissible"><p>
			<?php esc_html_e( 'Saved, but the site domain could not be registered with the agent:', 'ivoz-ai' ); ?>
			<code><?php echo esc_html( rawurldecode( substr( $ivoz_notice, strlen( 'origin_failed:' ) ) ) ); ?></code>
		</p></div>
	<?php endif; ?>

	<h2 class="nav-tab-wrapper">
		<?php foreach ( Ivoz_Admin::TABS as $ivoz_tab_slug => $ivoz_tab_label ) : ?>
			<a href="<?php echo esc_url( $admin->tab_url( $ivoz_tab_slug ) ); ?>"
				class="nav-tab <?php echo $tab === $ivoz_tab_slug ? 'nav-tab-active' : ''; ?>">
				<?php echo esc_html( $ivoz_tab_label ); ?>
			</a>
		<?php endforeach; ?>
	</h2>

	<?php
	$ivoz_tab_partial = IVOZ_VA_DIR . 'admin/views/tab-' . $tab . '.php';
	if ( is_readable( $ivoz_tab_partial ) ) {
		include $ivoz_tab_partial;
	}
	?>
</div>
