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
<?php endif; ?>

<?php if ( $s['connected'] ) : ?>
	<h2 class="title"><?php esc_html_e( 'All connected websites', 'ivoz-ai' ); ?></h2>
	<?php if ( $s['all_agents_error'] ) : ?>
		<p class="description" style="color:#b32d2e;">
			<?php 
				printf(
					/* translators: %s: error message from the iVoz API */
					esc_html__( 'Could not load the account\'s websites: %s', 'ivoz-ai' ),
					esc_html( $s['all_agents_error'] )
				);
				?>
		</p>
	<?php else : ?>
		<?php
		// Grouped by unique origin — matches how the plan limit is actually
		// counted (check_website_limit() in billing_util.py dedupes by
		// domain), so the row count here equals websites_used below. A
		// website used on several agents is one row, listing every agent.
		$ivoz_by_origin = array();
		foreach ( $s['all_agents_origins'] as $ivoz_agent ) {
			foreach ( (array) ( $ivoz_agent['allowed_origins'] ?? array() ) as $ivoz_origin ) {
				$ivoz_origin = (string) $ivoz_origin;
				if ( ! isset( $ivoz_by_origin[ $ivoz_origin ] ) ) {
					$ivoz_by_origin[ $ivoz_origin ] = array();
				}
				$ivoz_by_origin[ $ivoz_origin ][] = array(
					'name'   => (string) ( $ivoz_agent['agent_name'] ?: $ivoz_agent['agent_id'] ),
					'active' => ! empty( $ivoz_agent['is_active'] ),
				);
			}
		}
		?>
		<?php if ( ! $ivoz_by_origin ) : ?>
			<p class="description"><?php esc_html_e( 'No websites registered on any agent in this account yet.', 'ivoz-ai' ); ?></p>
		<?php else : ?>
			<p class="description"><?php esc_html_e( 'Removing a website detaches it from every agent listed for it, freeing that slot against your plan\'s website limit.', 'ivoz-ai' ); ?></p>
			<table class="widefat striped" style="max-width:820px;">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Website', 'ivoz-ai' ); ?></th>
						<th><?php esc_html_e( 'Agents using it', 'ivoz-ai' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $ivoz_by_origin as $ivoz_origin => $ivoz_origin_agents ) : ?>
						<tr>
							<td>
								<code><?php echo esc_html( $ivoz_origin ); ?></code>
								<?php if ( $ivoz_origin === Ivoz_Settings::site_origin() ) : ?>
									<span class="description">(<?php esc_html_e( 'this site', 'ivoz-ai' ); ?>)</span>
								<?php endif; ?>
							</td>
							<td>
								<?php
								echo esc_html( implode( ', ', array_map( function ( $ag ) {
									return $ag['name'] . ( $ag['active'] ? '' : ' (' . __( 'inactive', 'ivoz-ai' ) . ')' );
								}, $ivoz_origin_agents ) ) );
								?>
							</td>
							<td>
								<button type="button" class="button ivoz-remove-website" data-origin="<?php echo esc_attr( $ivoz_origin ); ?>">
									<?php esc_html_e( 'Remove', 'ivoz-ai' ); ?>
								</button>
								<span class="ivoz-status"></span>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<?php if ( null !== $s['websites_limit'] ) : ?>
			<p class="description"<?php echo $s['over_website_limit'] ? ' style="color:#b32d2e;"' : ''; ?>>
				<?php
				printf(
					/* translators: 1: unique websites currently used, 2: plan's website limit */
					esc_html__( '%1$d of %2$d websites used on your current plan.', 'ivoz-ai' ),
					(int) $s['websites_used'],
					(int) $s['websites_limit']
				);
				?>
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=' . Ivoz_Admin::PAGE . '&tab=billing' ) ); ?>"><?php esc_html_e( 'Upgrade for more →', 'ivoz-ai' ); ?></a>
			</p>
		<?php endif; ?>
	<?php endif; ?>
<?php endif; ?>

<form method="post" action="">
	<?php wp_nonce_field( Ivoz_Admin::NONCE ); ?>
	<input type="hidden" name="ivoz_tab" value="widget" />

	<h2 class="title"><?php esc_html_e( 'Agent', 'ivoz-ai' ); ?></h2>
	<p class="description">
		<?php
		printf(
			/* translators: %s: link to the Create Agent tab */
			esc_html__( 'Which agent this site\'s widget uses is chosen on the %s tab.', 'ivoz-ai' ),
			'<a href="' . esc_url( admin_url( 'options-general.php?page=' . Ivoz_Admin::PAGE . '&tab=create' ) ) . '">' . esc_html__( 'Create Agent', 'ivoz-ai' ) . '</a>'
		);
		?>
	</p>
	<table class="form-table" role="presentation">
		<?php if ( $s['agent_id'] ) : ?>
		<tr>
			<th scope="row"><label for="ivoz_other_origins"><?php esc_html_e( 'Other websites', 'ivoz-ai' ); ?></label></th>
			<td>
				<input type="hidden" name="other_origins_snapshot" value="<?php echo esc_attr( $s['other_origins_text'] ); ?>" />
					<textarea name="other_origins" id="ivoz_other_origins" rows="3" class="large-text code"
					placeholder="https://another-site.com"><?php echo esc_textarea( $s['other_origins_text'] ); ?></textarea>
				<p class="description">
					<?php
					printf(
						/* translators: %s: this site's own origin, shown for reference */
						esc_html__( 'One URL per line — other sites (WordPress or not) allowed to use this same agent. This site (%s) is always included automatically and doesn\'t need to be listed.', 'ivoz-ai' ),
						'<code>' . esc_html( Ivoz_Settings::site_origin() ) . '</code>'
					);
					?>
				</p>
				<?php if ( $s['origins_error'] ) : ?>
					<p class="description" style="color:#b32d2e;">
						<?php 
						printf(
							/* translators: %s: error message from the iVoz API */
							esc_html__( 'Could not load the current list: %s', 'ivoz-ai' ),
							esc_html( $s['origins_error'] )
						);
						?>
					</p>
				<?php elseif ( null !== $s['websites_limit'] ) : ?>
					<p class="description"<?php echo $s['over_website_limit'] ? ' style="color:#b32d2e;"' : ''; ?>>
						<?php
						printf(
							/* translators: 1: unique websites currently used, 2: plan's website limit */
							esc_html__( '%1$d of %2$d websites used on your current plan.', 'ivoz-ai' ),
							(int) $s['websites_used'],
							(int) $s['websites_limit']
						);
						?>
						<?php if ( $s['over_website_limit'] ) : ?>
							<?php esc_html_e( 'Saving here may fail until you free up a slot.', 'ivoz-ai' ); ?>
						<?php endif; ?>
						<a href="<?php echo esc_url( admin_url( 'options-general.php?page=' . Ivoz_Admin::PAGE . '&tab=billing' ) ); ?>"><?php esc_html_e( 'Upgrade for more →', 'ivoz-ai' ); ?></a>
					</p>
				<?php endif; ?>
			</td>
		</tr>
		<?php endif; ?>
		<tr>
			<th scope="row"><label for="ivoz_language"><?php esc_html_e( 'Language', 'ivoz-ai' ); ?></label></th>
			<td><input name="language" id="ivoz_language" type="text" class="regular-text"
					value="<?php echo esc_attr( $s['language'] ); ?>" placeholder="English" /></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Interaction mode', 'ivoz-ai' ); ?></th>
			<td>
				<?php $mode = $s['interaction_mode'] ?? 'voice'; ?>
				<label><input type="radio" name="interaction_mode" value="voice" <?php checked( $mode, 'voice' ); ?> /> <?php esc_html_e( 'Voice — the visitor speaks and the agent talks back', 'ivoz-ai' ); ?></label><br />
				<label><input type="radio" name="interaction_mode" value="chat" <?php checked( $mode, 'chat' ); ?> /> <?php esc_html_e( 'Chat — the visitor types and the agent replies in text (no microphone, no voice)', 'ivoz-ai' ); ?></label><br />
				<label><input type="radio" name="interaction_mode" value="both" <?php checked( $mode, 'both' ); ?> /> <?php esc_html_e( 'Let the visitor choose', 'ivoz-ai' ); ?></label>
				<p class="description"><?php esc_html_e( 'Chat uses the agent’s text gateway; voice uses the realtime audio gateway. Both draw on the same agent and knowledge base.', 'ivoz-ai' ); ?></p>
			</td>
		</tr>
	</table>

	<h2 class="title"><?php esc_html_e( 'Widget', 'ivoz-ai' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="ivoz_cta_text"><?php esc_html_e( 'Button text', 'ivoz-ai' ); ?></label></th>
			<td><input name="cta_text" id="ivoz_cta_text" type="text" class="regular-text" value="<?php echo esc_attr( $s['cta_text'] ); ?>" /></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Position', 'ivoz-ai' ); ?></th>
			<td>
				<label><input type="radio" name="position" value="bottom-right" <?php checked( $s['position'], 'bottom-right' ); ?> /> <?php esc_html_e( 'Bottom right', 'ivoz-ai' ); ?></label><br />
				<label><input type="radio" name="position" value="bottom-left" <?php checked( $s['position'], 'bottom-left' ); ?> /> <?php esc_html_e( 'Bottom left', 'ivoz-ai' ); ?></label>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="ivoz_accent_color"><?php esc_html_e( 'Accent color', 'ivoz-ai' ); ?></label></th>
			<td><input name="accent_color" id="ivoz_accent_color" type="text" class="regular-text" value="<?php echo esc_attr( $s['accent_color'] ); ?>" placeholder="#4f46e5" /></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Show on', 'ivoz-ai' ); ?></th>
			<td>
				<label><input type="radio" name="display" value="all" <?php checked( $s['display'], 'all' ); ?> /> <?php esc_html_e( 'All pages', 'ivoz-ai' ); ?></label><br />
				<label><input type="radio" name="display" value="front" <?php checked( $s['display'], 'front' ); ?> /> <?php esc_html_e( 'Front page only', 'ivoz-ai' ); ?></label><br />
				<label><input type="radio" name="display" value="ids" <?php checked( $s['display'], 'ids' ); ?> /> <?php esc_html_e( 'Specific page IDs:', 'ivoz-ai' ); ?></label>
				<input name="page_ids" type="text" class="regular-text" value="<?php echo esc_attr( $s['page_ids'] ); ?>" placeholder="12, 34, 56" />
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="ivoz_consent_text"><?php esc_html_e( 'Consent / disclosure', 'ivoz-ai' ); ?></label></th>
			<td>
				<textarea name="consent_text" id="ivoz_consent_text" rows="3" class="large-text"><?php echo esc_textarea( $s['consent_text'] ); ?></textarea>
				<p class="description">
					<?php esc_html_e( 'Shown to every visitor before the conversation starts, in both voice and chat mode. This is a legal/compliance requirement in many jurisdictions (e.g. two-party consent wiretapping laws, GDPR) to disclose that a call or chat is being recorded before it begins — not just cosmetic copy. Check what applies where your visitors are.', 'ivoz-ai' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Fallback CTA', 'ivoz-ai' ); ?></th>
			<td>
				<input name="fallback_cta_label" type="text" class="regular-text" value="<?php echo esc_attr( $s['fallback_cta_label'] ); ?>" placeholder="<?php esc_attr_e( 'Contact us', 'ivoz-ai' ); ?>" />
				<input name="fallback_cta_url" type="url" class="regular-text code" value="<?php echo esc_attr( $s['fallback_cta_url'] ); ?>" placeholder="https://example.com/contact" />
				<p class="description"><?php esc_html_e( 'Shown if the microphone is blocked or the voice service is unreachable.', 'ivoz-ai' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Branding', 'ivoz-ai' ); ?></th>
			<td>
				<label><input type="checkbox" name="show_branding" value="1" <?php checked( ! empty( $s['show_branding'] ) ); ?> /> <?php esc_html_e( 'Show a small "Powered by iVoz" link under the widget panel', 'ivoz-ai' ); ?></label>
				<p class="description"><?php esc_html_e( 'Off by default. Entirely your choice — turning it on or off never affects which iVoz features are available to you.', 'ivoz-ai' ); ?></p>
			</td>
		</tr>
	</table>

	<p class="submit">
		<button type="submit" name="ivoz_va_save" value="1" class="button button-primary"><?php esc_html_e( 'Save', 'ivoz-ai' ); ?></button>
		<?php $preview = Ivoz_Admin::preview_url(); ?>
		<?php if ( $preview ) : ?>
			<a class="button" href="<?php echo esc_url( $preview ); ?>" target="_blank" rel="noopener">
				<?php esc_html_e( 'Preview on your site →', 'ivoz-ai' ); ?>
			</a>
			<span class="description"><?php echo esc_html( $preview ); ?></span>
		<?php endif; ?>
	</p>
</form>
