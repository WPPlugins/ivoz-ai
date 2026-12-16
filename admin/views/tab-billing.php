<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/** @var array $s */
?>
<p class="description">
	<?php esc_html_e( 'Free lets visitors chat with your agent by text. Starter and up add Browser Voice AI — pick a plan below. Paid plans are card autopay subscriptions that renew automatically until you cancel.', 'ivoz-ai' ); ?>
</p>

<?php if ( ! $s['connected'] ) : ?>
	<div class="notice notice-warning inline"><p>
		<?php
		printf(
			/* translators: %s: link to the Connect tab */
			esc_html__( 'Connect your iVoz account first on the %s tab.', 'ivoz-ai' ),
			'<a href="' . esc_url( admin_url( 'options-general.php?page=' . Ivoz_Admin::PAGE . '&tab=connect' ) ) . '">' . esc_html__( 'Connect', 'ivoz-ai' ) . '</a>'
		);
		?>
	</p></div>
<?php else : ?>

	<div id="ivoz-billing-app" class="ivoz-billing">
		<p><?php esc_html_e( 'Loading your plan…', 'ivoz-ai' ); ?></p>
	</div>

<?php endif; ?>
