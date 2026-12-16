<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/** @var array $s */
?>
<?php if ( ! $s['connected'] ) : ?>
	<div class="notice notice-info inline"><p>
		<?php
		printf(
			/* translators: %s: link to the Connect tab */
			esc_html__( 'Connect your iVoz account first on the %s tab.', 'ivoz-ai' ),
			'<a href="' . esc_url( admin_url( 'options-general.php?page=' . Ivoz_Admin::PAGE . '&tab=connect' ) ) . '">' . esc_html__( 'Connect', 'ivoz-ai' ) . '</a>'
		);
		?>
	</p></div>
<?php else : ?>

	<div class="ivoz-onb">
		<h2><?php esc_html_e( 'Choose agent', 'ivoz-ai' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Pick which agent this site\'s public widget uses.', 'ivoz-ai' ); ?></p>
		<div id="ivoz-onb-chooser"><p><?php esc_html_e( 'Loading…', 'ivoz-ai' ); ?></p></div>

		<hr />

		<h2><?php esc_html_e( 'Your agents', 'ivoz-ai' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Talk to any agent to test it, or set which one the public widget uses.', 'ivoz-ai' ); ?></p>
		<div id="ivoz-onb-agents"><p><?php esc_html_e( 'Loading…', 'ivoz-ai' ); ?></p></div>

		<hr />

		<h2><?php esc_html_e( 'Create a new agent', 'ivoz-ai' ); ?></h2>
		<div id="ivoz-onb-app"><p><?php esc_html_e( 'Loading…', 'ivoz-ai' ); ?></p></div>
	</div>

	<div id="ivoz-onb-preview">
		<div id="ivoz-voice-widget-root" aria-live="polite"></div>
	</div>

<?php endif; ?>
