<?php
/**
 * Settings tab.
 *
 * One form, saved over AJAX (revertix_save_settings). Settings belonging to
 * the separate Revertix PRO add-on (staging colour/access, snapshot
 * retention) only render when the add-on is active - it is what applies
 * them; without it a one-line pointer says they exist. Staging-auth +
 * bar-colour settings are read on the staging site itself, so they can also
 * be changed from a staging copy's own Settings tab.
 *
 * @package Revertix
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- variables here are local to this template/scope (included within a method), not true globals.

$s          = Revertix_Settings::all();
$is_premium = revertix_is_premium();

$safety_choices = array( 1, 2, 3, 5, 10 );

$all_roles = function_exists( 'wp_roles' ) ? wp_roles()->get_names() : array();
$sel_roles = is_array( $s['staging_access_roles'] ) ? $s['staging_access_roles'] : array();
?>
<div class="revertix-settings" id="revertix-settings">

	<form id="revertix-settings-form" class="revertix-settings-form">

		<!-- Backups -->
		<section class="revertix-card">
			<div class="revertix-card__head">
				<h2 class="revertix-card__title"><?php esc_html_e( 'Backups', 'revertix' ); ?></h2>
			</div>
			<p class="revertix-card__desc">
				<?php esc_html_e( 'Safety backups are taken automatically before a restore or a push to live. Choose how many of the most recent ones to keep - older safety backups are pruned automatically. Your manual backups are never touched.', 'revertix' ); ?>
			</p>

			<label class="revertix-field">
				<span class="revertix-field__label"><?php esc_html_e( 'Keep the last', 'revertix' ); ?></span>
				<select id="revertix-set-safety-keep" name="safety_keep">
					<?php foreach ( $safety_choices as $n ) : ?>
						<option value="<?php echo esc_attr( $n ); ?>" <?php selected( (int) $s['safety_keep'], $n ); ?>>
							<?php
							/* translators: %d: number of safety backups. */
							echo esc_html( sprintf( _n( '%d safety backup', '%d safety backups', $n, 'revertix' ), $n ) );
							?>
						</option>
					<?php endforeach; ?>
				</select>
			</label>
		</section>

		<!-- Staging -->
		<section class="revertix-card">
			<div class="revertix-card__head">
				<h2 class="revertix-card__title"><?php esc_html_e( 'Staging', 'revertix' ); ?></h2>
			</div>

			<?php if ( $is_premium ) : ?>
			<div class="revertix-set-row">
				<div class="revertix-set-row__label">
					<span class="revertix-field__label"><?php esc_html_e( 'Staging admin bar colour', 'revertix' ); ?></span>
					<p class="revertix-set-row__help"><?php esc_html_e( 'The colour of the admin bar on staging sites, so a staging copy is unmistakable.', 'revertix' ); ?></p>
				</div>
				<input
					type="color"
					id="revertix-set-bar-color"
					name="staging_bar_color"
					value="<?php echo esc_attr( $s['staging_bar_color'] ); ?>"
				/>
			</div>
			<?php else : ?>
			<?php
			/*
			 * Not premium: the same settings-row layout for visual clarity, but
			 * the right side is a decorative mock (aria-hidden, no form control)
			 * that advertises what the separate Revertix PRO add-on provides.
			 */
			?>
			<div class="revertix-set-row revertix-set-row--locked" role="button" tabindex="0" data-revertix-locked="staging_color">
				<div class="revertix-set-row__label">
					<span class="revertix-field__label">
						<?php esc_html_e( 'Staging admin bar colour', 'revertix' ); ?>
						<span class="revertix-badge revertix-badge--pro"><?php esc_html_e( 'PRO', 'revertix' ); ?></span>
					</span>
					<p class="revertix-set-row__help"><?php esc_html_e( 'The colour of the admin bar on staging sites, so a staging copy is unmistakable.', 'revertix' ); ?></p>
				</div>
				<span class="revertix-set-lockval" aria-hidden="true">
					<span class="revertix-set-mock__swatch"></span>
					<span class="dashicons dashicons-lock"></span>
				</span>
			</div>
			<?php endif; ?>

			<div class="revertix-set-row">
				<div class="revertix-set-row__label">
					<span class="revertix-field__label"><?php esc_html_e( 'Disable admin authorization', 'revertix' ); ?></span>
					<p class="revertix-set-row__help"><?php esc_html_e( 'Disable the additional login form on the staging site. Search engine indexing is always blocked via the “noindex” tag, regardless of this setting.', 'revertix' ); ?></p>
				</div>
				<label class="revertix-toggle">
					<input type="checkbox" id="revertix-set-disable-auth" name="staging_disable_auth" <?php checked( ! empty( $s['staging_disable_auth'] ) ); ?> />
					<span class="screen-reader-text"><?php esc_html_e( 'Disable admin authorization', 'revertix' ); ?></span>
				</label>
			</div>

			<?php if ( $is_premium ) : ?>
			<div class="revertix-set-row">
				<div class="revertix-set-row__label">
					<span class="revertix-field__label"><?php esc_html_e( 'Users with staging access', 'revertix' ); ?></span>
					<p class="revertix-set-row__help"><?php esc_html_e( 'Specify users who will have access to the staging site regardless of their role. Enter multiple usernames separated by a comma. Change this option on the staging site if you want to change the authentication behaviour there.', 'revertix' ); ?></p>
				</div>
				<input
					type="text"
					id="revertix-set-access-users"
					name="staging_access_users"
					class="revertix-input"
					placeholder="<?php esc_attr_e( 'e.g. jane, john', 'revertix' ); ?>"
					value="<?php echo esc_attr( $s['staging_access_users'] ); ?>"
				/>
			</div>

			<div class="revertix-set-row">
				<div class="revertix-set-row__label">
					<span class="revertix-field__label"><?php esc_html_e( 'Access permissions', 'revertix' ); ?></span>
					<p class="revertix-set-row__help"><?php esc_html_e( 'Select the user roles you want to give access to the staging site. You can pick more than one. Change this option on the staging site if you want to change the authentication behaviour there.', 'revertix' ); ?></p>
				</div>
				<?php
				$sel_labels = array();
				foreach ( $all_roles as $slug => $label ) {
					if ( in_array( $slug, $sel_roles, true ) ) {
						$sel_labels[] = $label;
					}
				}
				$placeholder = __( 'Select roles…', 'revertix' );
				?>
				<div class="revertix-msel" id="revertix-set-access-roles" data-placeholder="<?php echo esc_attr( $placeholder ); ?>">
					<button type="button" class="revertix-msel__toggle" aria-haspopup="true" aria-expanded="false">
						<span class="revertix-msel__label<?php echo empty( $sel_labels ) ? ' is-placeholder' : ''; ?>">
							<?php echo esc_html( empty( $sel_labels ) ? $placeholder : implode( ', ', $sel_labels ) ); ?>
						</span>
						<span class="dashicons dashicons-arrow-down-alt2"></span>
					</button>
					<div class="revertix-msel__panel" hidden>
						<?php foreach ( $all_roles as $slug => $label ) : ?>
							<label class="revertix-msel__opt">
								<input
									type="checkbox"
									class="revertix-role-cb"
									value="<?php echo esc_attr( $slug ); ?>"
									<?php checked( in_array( $slug, $sel_roles, true ) ); ?>
								/>
								<span><?php echo esc_html( $label ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
				</div>
			</div>
			<?php else : ?>
			<div class="revertix-set-row revertix-set-row--locked" role="button" tabindex="0" data-revertix-locked="staging_access">
				<div class="revertix-set-row__label">
					<span class="revertix-field__label">
						<?php esc_html_e( 'Users with staging access', 'revertix' ); ?>
						<span class="revertix-badge revertix-badge--pro"><?php esc_html_e( 'PRO', 'revertix' ); ?></span>
					</span>
					<p class="revertix-set-row__help"><?php esc_html_e( 'Grant staging access to specific users regardless of their role. Provided by the separate Revertix PRO add-on.', 'revertix' ); ?></p>
				</div>
				<span class="revertix-set-lockval" aria-hidden="true">
					<span class="revertix-set-mock__pill">jane, john</span>
					<span class="dashicons dashicons-lock"></span>
				</span>
			</div>

			<div class="revertix-set-row revertix-set-row--locked" role="button" tabindex="0" data-revertix-locked="staging_access">
				<div class="revertix-set-row__label">
					<span class="revertix-field__label">
						<?php esc_html_e( 'Access permissions', 'revertix' ); ?>
						<span class="revertix-badge revertix-badge--pro"><?php esc_html_e( 'PRO', 'revertix' ); ?></span>
					</span>
					<p class="revertix-set-row__help"><?php esc_html_e( 'Give one or more user roles access to the staging site. Provided by the separate Revertix PRO add-on.', 'revertix' ); ?></p>
				</div>
				<span class="revertix-set-lockval" aria-hidden="true">
					<span class="revertix-set-mock__pill"><?php esc_html_e( 'Administrator', 'revertix' ); ?></span>
					<span class="revertix-set-mock__pill"><?php esc_html_e( 'Editor', 'revertix' ); ?></span>
					<span class="dashicons dashicons-lock"></span>
				</span>
			</div>

			<p class="revertix-set-locked-cta">
				<button type="button" class="revertix-btn revertix-btn--sm revertix-btn--upgrade revertix-open-pricing">
					<span class="dashicons dashicons-lock"></span>
					<?php esc_html_e( 'Available in Revertix PRO', 'revertix' ); ?>
				</button>
			</p>
			<?php endif; ?>
		</section>

		<!-- Rollback (snapshots are provided by the Revertix PRO add-on) -->
		<section class="revertix-card">
			<div class="revertix-card__head">
				<h2 class="revertix-card__title"><?php esc_html_e( 'Rollback', 'revertix' ); ?></h2>
				<?php if ( ! $is_premium ) : ?>
					<span class="revertix-badge revertix-badge--pro"><?php esc_html_e( 'PRO', 'revertix' ); ?></span>
				<?php endif; ?>
			</div>
			<p class="revertix-card__desc">
				<?php esc_html_e( 'Premium plugins & themes (not on WordPress.org) are snapshotted automatically once a day when their version changes, plus whenever you snapshot one manually. Choose how many snapshots to keep for each item - older ones are pruned automatically.', 'revertix' ); ?>
			</p>

			<?php if ( $is_premium ) : ?>
			<div class="revertix-set-row">
				<div class="revertix-set-row__label">
					<span class="revertix-field__label"><?php esc_html_e( 'Snapshots to keep per item', 'revertix' ); ?></span>
					<p class="revertix-set-row__help"><?php esc_html_e( 'How many version snapshots to keep for each premium plugin/theme. The oldest are deleted once the limit is exceeded.', 'revertix' ); ?></p>
				</div>
				<?php $rb_keep = (int) $s['rollback_keep']; ?>
				<select id="revertix-set-rb-keep" name="rollback_keep">
					<option value="0" <?php selected( 0, $rb_keep ); ?>><?php esc_html_e( 'Keep all', 'revertix' ); ?></option>
					<?php foreach ( array( 1, 2, 3, 5, 10, 20 ) as $n ) : ?>
						<option value="<?php echo esc_attr( $n ); ?>" <?php selected( $n, $rb_keep ); ?>>
							<?php
							/* translators: %d: number of snapshots. */
							echo esc_html( sprintf( _n( 'Last %d snapshot', 'Last %d snapshots', $n, 'revertix' ), $n ) );
							?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>
			<?php else : ?>
			<div class="revertix-set-row revertix-set-row--locked" role="button" tabindex="0" data-revertix-locked="snapshot_retention">
				<div class="revertix-set-row__label">
					<span class="revertix-field__label"><?php esc_html_e( 'Snapshots to keep per item', 'revertix' ); ?></span>
					<p class="revertix-set-row__help"><?php esc_html_e( 'Snapshot premium/custom plugins & themes and choose how many to keep for each. Provided by the separate Revertix PRO add-on.', 'revertix' ); ?></p>
				</div>
				<span class="revertix-set-lockval" aria-hidden="true">
					<span class="revertix-set-mock__pill"><?php esc_html_e( 'Last 5 snapshots', 'revertix' ); ?></span>
					<span class="dashicons dashicons-lock"></span>
				</span>
			</div>

			<p class="revertix-set-locked-cta">
				<button type="button" class="revertix-btn revertix-btn--sm revertix-btn--upgrade revertix-open-pricing">
					<span class="dashicons dashicons-lock"></span>
					<?php esc_html_e( 'Available in Revertix PRO', 'revertix' ); ?>
				</button>
			</p>
			<?php endif; ?>
		</section>

		<!-- Notifications -->
		<section class="revertix-card">
			<div class="revertix-card__head">
				<h2 class="revertix-card__title"><?php esc_html_e( 'Notifications', 'revertix' ); ?></h2>
			</div>
			<p class="revertix-card__desc">
				<?php esc_html_e( 'Configure email alerts for backup and remote sync events.', 'revertix' ); ?>
			</p>

			<fieldset class="revertix-set-fieldset">
				<legend class="revertix-field__label"><?php esc_html_e( 'Email notifications', 'revertix' ); ?></legend>

				<label class="revertix-toggle">
					<input type="checkbox" id="revertix-set-notify-errors" name="notify_email_errors" <?php checked( ! empty( $s['notify_email_errors'] ) ); ?> />
					<span><?php esc_html_e( 'Errors', 'revertix' ); ?></span>
				</label>
				<label class="revertix-toggle">
					<input type="checkbox" id="revertix-set-notify-warnings" name="notify_email_warnings" <?php checked( ! empty( $s['notify_email_warnings'] ) ); ?> />
					<span><?php esc_html_e( 'Warnings', 'revertix' ); ?></span>
				</label>
				<label class="revertix-toggle">
					<input type="checkbox" id="revertix-set-notify-status" name="notify_email_status" <?php checked( ! empty( $s['notify_email_status'] ) ); ?> />
					<span><?php esc_html_e( 'General backup status', 'revertix' ); ?></span>
				</label>

				<label class="revertix-field">
					<span class="revertix-field__label"><?php esc_html_e( 'Email address', 'revertix' ); ?></span>
					<input
						type="email"
						id="revertix-set-notify-email"
						name="notify_email_address"
						class="revertix-input"
						placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>"
						value="<?php echo esc_attr( $s['notify_email_address'] ); ?>"
					/>
				</label>

				<label class="revertix-toggle">
					<input type="checkbox" id="revertix-set-notify-html" name="notify_email_html" <?php checked( ! empty( $s['notify_email_html'] ) ); ?> />
					<span><?php esc_html_e( 'Send emails as HTML', 'revertix' ); ?></span>
				</label>
			</fieldset>
		</section>

		<!-- AI assistants -->
		<?php
		$ai_api        = Revertix_Abilities::api_available();
		$ai_on_staging = class_exists( 'Revertix_Admin_Bar' ) && Revertix_Admin_Bar::is_staging();
		$ai_mcp        = defined( 'WP_MCP_VERSION' );
		$ai_endpoint   = rest_url( 'mcp/mcp-adapter-default-server' );
		$ai_user       = wp_get_current_user();
		$ai_login      = ( $ai_user && $ai_user->exists() ) ? $ai_user->user_login : 'admin';
		$ai_app_pw     = function_exists( 'wp_is_application_passwords_available' ) && wp_is_application_passwords_available();
		$ai_server     = 'revertix-' . sanitize_key( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		$ai_password = 'xxxx xxxx xxxx xxxx xxxx xxxx';
		$ai_package  = '@automattic/mcp-wordpress-remote@latest';
		$ai_env      = array(
			'WP_API_URL'      => $ai_endpoint,
			'WP_API_USERNAME' => $ai_login,
			'WP_API_PASSWORD' => $ai_password,
		);
		$ai_stdio    = array(
			'command' => 'npx',
			'args'    => array( '-y', $ai_package ),
			'env'     => $ai_env,
		);
		$ai_json     = static function ( $data ) {
			return (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		};
		// The same block works in every app that uses the "mcpServers" format.
		$ai_mcp_servers = $ai_json( array( 'mcpServers' => array( $ai_server => $ai_stdio ) ) );

		// How to add the site to each AI app. 'where' says where the code goes.
		$ai_apps = array(
			'claude-code'    => array(
				'label' => __( 'Claude Code', 'revertix' ),
				'where' => __( 'Run in a terminal:', 'revertix' ),
				'code'  => 'claude mcp add ' . $ai_server
					. ' -e "WP_API_URL=' . $ai_endpoint . '"'
					. ' -e "WP_API_USERNAME=' . $ai_login . '"'
					. ' -e "WP_API_PASSWORD=' . $ai_password . '"'
					. ' -- npx -y ' . $ai_package,
			),
			'claude-desktop' => array(
				'label' => __( 'Claude Desktop', 'revertix' ),
				'where' => __( 'Open Settings › Developer › Edit Config and add this to the file (merge it with any "mcpServers" already there), then restart Claude Desktop:', 'revertix' ),
				'code'  => $ai_mcp_servers,
			),
			'codex'          => array(
				'label' => __( 'OpenAI Codex', 'revertix' ),
				'where' => __( 'Run in a terminal (Codex CLI; the Codex IDE extension uses the same settings):', 'revertix' ),
				'code'  => 'codex mcp add ' . $ai_server
					. ' --env "WP_API_URL=' . $ai_endpoint . '"'
					. ' --env "WP_API_USERNAME=' . $ai_login . '"'
					. ' --env "WP_API_PASSWORD=' . $ai_password . '"'
					. ' -- npx -y ' . $ai_package,
			),
			'cursor'         => array(
				'label' => __( 'Cursor', 'revertix' ),
				'where' => __( 'Open Cursor Settings › MCP › Add new global MCP server (the file ~/.cursor/mcp.json) and add:', 'revertix' ),
				'code'  => $ai_mcp_servers,
			),
			'vscode'         => array(
				'label' => __( 'VS Code (GitHub Copilot)', 'revertix' ),
				'where' => __( 'Open the Command Palette, run "MCP: Open User Configuration" and add this to the file, then use Copilot Chat in Agent mode:', 'revertix' ),
				'code'  => $ai_json(
					array(
						'servers' => array(
							$ai_server => array_merge( array( 'type' => 'stdio' ), $ai_stdio ),
						),
					)
				),
			),
			'windsurf'       => array(
				'label' => __( 'Windsurf', 'revertix' ),
				'where' => __( 'Open Windsurf Settings › Cascade › MCP servers › View raw config (the file ~/.codeium/windsurf/mcp_config.json) and add:', 'revertix' ),
				'code'  => $ai_mcp_servers,
			),
			'gemini-cli'     => array(
				'label' => __( 'Gemini CLI', 'revertix' ),
				'where' => __( 'Add this to ~/.gemini/settings.json (merge it with what is already there), then check it with /mcp:', 'revertix' ),
				'code'  => $ai_mcp_servers,
			),
			'other'          => array(
				'label' => __( 'Other MCP apps', 'revertix' ),
				'where' => __( 'Any app that can start a local (stdio) MCP server works the same way: run the command below with these three environment variables. Most apps accept the "mcpServers" block shown for Claude Desktop.', 'revertix' ),
				'code'  => 'npx -y ' . $ai_package . "\n\n"
					. 'WP_API_URL=' . $ai_endpoint . "\n"
					. 'WP_API_USERNAME=' . $ai_login . "\n"
					. 'WP_API_PASSWORD=' . $ai_password,
			),
		);
		?>
		<section class="revertix-card" id="revertix-ai">
			<div class="revertix-card__head">
				<h2 class="revertix-card__title"><?php esc_html_e( 'AI assistants', 'revertix' ); ?></h2>
			</div>
			<p class="revertix-card__desc">
				<?php esc_html_e( 'Let AI assistants such as Claude, OpenAI Codex or GitHub Copilot work with Revertix through the WordPress Abilities API: ask for your backups or the status of the site, or have a backup made and be told when it is done.', 'revertix' ); ?>
			</p>

			<?php if ( ! $ai_api ) : ?>
				<p class="revertix-hint revertix-hint--warn">
					<?php
					printf(
						/* translators: %s: current WordPress version. */
						esc_html__( 'Needs WordPress 6.9 or newer (this site runs %s). Everything else in Revertix works as usual.', 'revertix' ),
						esc_html( (string) get_bloginfo( 'version' ) )
					);
					?>
				</p>
			<?php endif; ?>

			<fieldset class="revertix-set-fieldset">
				<legend class="revertix-field__label"><?php esc_html_e( 'What AI assistants may do', 'revertix' ); ?></legend>

				<label class="revertix-toggle">
					<input type="checkbox" id="revertix-set-ai-read" name="ai_read" <?php checked( ! empty( $s['ai_read'] ) ); ?> <?php disabled( ! $ai_api ); ?> />
					<span><?php esc_html_e( 'Read Revertix information: backups, migration packages, staging sites, system status and the log', 'revertix' ); ?></span>
				</label>
				<label class="revertix-toggle">
					<input type="checkbox" id="revertix-set-ai-actions" name="ai_actions" <?php checked( ! empty( $s['ai_actions'] ) && ! empty( $s['ai_read'] ) ); ?> <?php disabled( ! $ai_api || empty( $s['ai_read'] ) ); ?> />
					<span><?php esc_html_e( 'Also start new backups, migration packages and staging sites', 'revertix' ); ?></span>
				</label>

				<p class="revertix-hint">
					<?php esc_html_e( 'AI assistants can never restore, import, delete, roll back, push to live, change settings or create download links. They run one operation at a time, at most 10 a day, and only when there is enough free disk space. Switching these options off also stops what an assistant already started. Only administrators can use these abilities, and every use is written to the Revertix log.', 'revertix' ); ?>
				</p>
				<?php if ( $ai_on_staging ) : ?>
					<p class="revertix-hint revertix-hint--info">
						<?php esc_html_e( 'This is a staging site: AI assistants can only read information here.', 'revertix' ); ?>
					</p>
				<?php endif; ?>
			</fieldset>

			<?php if ( $ai_api ) : ?>
				<details class="revertix-ai-connect" <?php echo ( ! empty( $s['ai_read'] ) && ! $ai_mcp ) ? 'open' : ''; ?>>
					<summary class="revertix-field__label"><?php esc_html_e( 'How to connect an AI app (Claude, OpenAI Codex, Cursor, VS Code, Gemini CLI and more)', 'revertix' ); ?></summary>

					<ol class="revertix-ai-steps">
						<li>
							<?php if ( $ai_mcp ) : ?>
								<span class="revertix-badge"><?php esc_html_e( 'Done', 'revertix' ); ?></span>
								<?php esc_html_e( 'The official MCP Adapter plugin is active.', 'revertix' ); ?>
							<?php else : ?>
								<?php esc_html_e( 'Install and activate the official MCP Adapter plugin (by WordPress.org). It connects AI assistants to WordPress.', 'revertix' ); ?>
								<?php if ( current_user_can( 'install_plugins' ) ) : ?>
									<a href="<?php echo esc_url( admin_url( 'plugin-install.php?s=mcp-adapter&tab=search&type=term' ) ); ?>"><?php esc_html_e( 'Find it in Plugins › Add New', 'revertix' ); ?></a>
								<?php endif; ?>
							<?php endif; ?>
						</li>
						<li>
							<?php esc_html_e( 'Switch on "Read Revertix information" above (and, if you want, starting backups) and save.', 'revertix' ); ?>
						</li>
						<li>
							<?php esc_html_e( 'Create an Application Password for your user: it is what the AI app signs in with. Your normal password is never used.', 'revertix' ); ?>
							<?php if ( $ai_app_pw ) : ?>
								<a href="<?php echo esc_url( admin_url( 'profile.php#application-passwords-section' ) ); ?>"><?php esc_html_e( 'Users › Profile › Application Passwords', 'revertix' ); ?></a>
							<?php else : ?>
								<span class="revertix-hint--error"><?php esc_html_e( 'Application Passwords are not available on this site (WordPress offers them only over HTTPS).', 'revertix' ); ?></span>
							<?php endif; ?>
						</li>
						<li>
							<?php esc_html_e( 'Add the site to your AI app, with the Application Password in place of the x-es. Every app below needs Node.js 18 or newer on your computer.', 'revertix' ); ?>
							<div class="revertix-ai-apps">
								<div class="revertix-ai-tabs" role="tablist" aria-label="<?php esc_attr_e( 'AI app', 'revertix' ); ?>" hidden>
									<?php foreach ( $ai_apps as $ai_key => $ai_app ) : ?>
										<button type="button" class="revertix-ai-tab" role="tab" id="revertix-ai-tab-<?php echo esc_attr( $ai_key ); ?>" aria-controls="revertix-ai-panel-<?php echo esc_attr( $ai_key ); ?>" aria-selected="false" data-revertix-ai-app="<?php echo esc_attr( $ai_key ); ?>"><?php echo esc_html( $ai_app['label'] ); ?></button>
									<?php endforeach; ?>
								</div>
								<?php foreach ( $ai_apps as $ai_key => $ai_app ) : ?>
									<div class="revertix-ai-panel" role="tabpanel" id="revertix-ai-panel-<?php echo esc_attr( $ai_key ); ?>" aria-labelledby="revertix-ai-tab-<?php echo esc_attr( $ai_key ); ?>" data-revertix-ai-panel="<?php echo esc_attr( $ai_key ); ?>">
										<p class="revertix-ai-label"><strong><?php echo esc_html( $ai_app['label'] ); ?></strong> - <?php echo esc_html( $ai_app['where'] ); ?></p>
										<div class="revertix-ai-code">
											<pre><code><?php echo esc_html( $ai_app['code'] ); ?></code></pre>
											<button type="button" class="revertix-btn revertix-btn--ghost revertix-btn--sm" data-revertix-copy="<?php echo esc_attr( $ai_app['code'] ); ?>"><?php esc_html_e( 'Copy', 'revertix' ); ?></button>
										</div>
									</div>
								<?php endforeach; ?>
							</div>
						</li>
						<li>
							<?php esc_html_e( 'Ask your assistant, for example: "List my Revertix backups", "Is Revertix ready to make a backup on this site?" or "Make a full backup and tell me when it is done."', 'revertix' ); ?>
						</li>
					</ol>

					<p class="revertix-hint">
						<?php esc_html_e( 'The assistant acts with the rights of the user whose Application Password it uses. You can revoke that password at any time, or switch the options above off.', 'revertix' ); ?>
					</p>
					<p class="revertix-hint">
						<?php esc_html_e( 'Not possible yet: the claude.ai and chatgpt.com websites, the ChatGPT and Gemini apps, and Microsoft Copilot. They cannot start an MCP server on your computer and only connect to online servers that sign in with OAuth, while the MCP Adapter signs in with Application Passwords. Use one of the apps above instead.', 'revertix' ); ?>
					</p>
				</details>
			<?php endif; ?>
		</section>

		<!-- Uninstall -->
		<section class="revertix-card">
			<div class="revertix-card__head">
				<h2 class="revertix-card__title"><?php esc_html_e( 'Remove data on uninstall?', 'revertix' ); ?></h2>
			</div>
			<p class="revertix-card__desc">
				<strong><?php esc_html_e( 'Caution.', 'revertix' ); ?></strong>
				<?php esc_html_e( 'Remove all Revertix settings and data on uninstall. Staging site data, backups, and related database tables will not be deleted unless empty.', 'revertix' ); ?>
			</p>

			<label class="revertix-toggle">
				<input type="checkbox" id="revertix-set-remove-data" name="remove_data_on_uninstall" <?php checked( ! empty( $s['remove_data_on_uninstall'] ) ); ?> />
				<span><?php esc_html_e( 'Remove all data when the plugin is deleted', 'revertix' ); ?></span>
			</label>
		</section>

		<div class="revertix-settings-actions">
			<button type="submit" class="revertix-btn revertix-btn--primary" id="revertix-settings-save">
				<?php esc_html_e( 'Save settings', 'revertix' ); ?>
			</button>
		</div>

	</form>
</div>
