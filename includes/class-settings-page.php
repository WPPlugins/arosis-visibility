<?php
/**
 * Admin Settings → AROSIS Visibility page. Card-based SaaS-style dashboard:
 * connection status, API key configuration, active-feature status, sync
 * controls, and support links.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AROSVI_Settings_Page {

	const DASHBOARD_URL = 'https://arosis.ai/dashboard/website';
	const SUPPORT_EMAIL = 'success@arosis.ai';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'inactive_notice' ) );
		add_action( 'update_option_' . AROSVI_Api_Client::OPTION_API_KEY, array( $this, 'on_api_key_saved' ), 10, 0 );
		add_action( 'add_option_' . AROSVI_Api_Client::OPTION_API_KEY, array( $this, 'on_api_key_saved' ) );
	}

	public function register_page() {
		add_options_page(
			__( 'arosis Visibility', 'arosis-visibility' ),
			__( 'arosis Visibility', 'arosis-visibility' ),
			'manage_options',
			'arosis-visibility',
			array( $this, 'render_page' )
		);
	}

	public function register_settings() {
		register_setting(
			'arosis_visibility',
			AROSVI_Api_Client::OPTION_API_KEY,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			)
		);

		register_setting(
			'arosis_visibility',
			AROSVI_Schema_Injector::OPTION_ENABLED,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
				'default'           => '1',
			)
		);
	}

	/** Normalizes a checkbox to the '1'/'0' strings the plugin stores. */
	public function sanitize_checkbox( $value ) {
		return ( '1' === (string) $value || 'on' === $value ) ? '1' : '0';
	}

	/**
	 * Saving a non-empty key is an explicit admin action (Connect, Start
	 * syncing, or the developer key field), so it records consent, schedules
	 * the daily sync and syncs once now. Activation never reaches this.
	 */
	public function on_api_key_saved() {
		if ( '' === AROSVI_Api_Client::get_api_key() ) {
			return;
		}
		AROSVI_Consent::grant();
		arosis_visibility_run_sync();
	}

	public function enqueue_assets( $hook ) {
		if ( 'settings_page_arosis-visibility' !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'arosvi-admin',
			AROSIS_VISIBILITY_URL . 'assets/admin.css',
			array(),
			AROSIS_VISIBILITY_VERSION
		);

		wp_enqueue_script(
			'arosvi-admin',
			AROSIS_VISIBILITY_URL . 'assets/admin.js',
			array( 'jquery' ),
			AROSIS_VISIBILITY_VERSION,
			true
		);

		wp_localize_script(
			'arosvi-admin',
			'arosviAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'arosvi_admin_action' ),
			)
		);
	}

	/** Renders an on/pending/off status badge. */
	private function badge( $state, $label ) {
		$class = 'arosvi-badge--off';
		if ( 'on' === $state ) {
			$class = 'arosvi-badge--on';
		} elseif ( 'pending' === $state ) {
			$class = 'arosvi-badge--pending';
		}
		return sprintf(
			'<span class="arosvi-badge %s">%s</span>',
			esc_attr( $class ),
			esc_html( $label )
		);
	}

	private function feature_row( $label, $desc, $badge_html ) {
		printf(
			'<div class="arosvi-feature"><div><div class="arosvi-feature__label">%s</div><div class="arosvi-feature__desc">%s</div></div>%s</div>',
			esc_html( $label ),
			esc_html( $desc ),
			$badge_html // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built via $this->badge() with esc_html inside.
		);
	}

	/**
	 * Site-wide admin notice while the arosis account has no active plan, so
	 * the owner learns why the business details left their site.
	 */
	public function inactive_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$inactive = AROSVI_Api_Client::get_inactive();
		if ( ! $inactive ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s <a href="%3$s" target="_blank" rel="noopener noreferrer">%4$s</a></p></div>',
			esc_html__( 'arosis Visibility:', 'arosis-visibility' ),
			esc_html( $inactive['message'] ),
			esc_url( $inactive['reactivate_url'] ),
			esc_html__( 'Start or reactivate a plan', 'arosis-visibility' )
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$api_key       = AROSVI_Api_Client::get_api_key();
		$last_sync     = AROSVI_Api_Client::get_last_sync();
		$kb            = AROSVI_Api_Client::get_cached_kb();
		$drafts        = AROSVI_Api_Client::get_cached_content_drafts();
		$last_content  = AROSVI_Api_Client::get_last_content_sync();
		$verify_cache  = get_option( AROSVI_Site_Verification::OPTION_TOKEN_CACHE, null );

		$has_key       = '' !== $api_key;
		$inactive      = AROSVI_Api_Client::get_inactive();
		$unpublished   = ! $inactive && AROSVI_Api_Client::is_kb_unpublished();
		$connected     = $has_key && ( $unpublished || ( $last_sync && ( 'verified' === $last_sync['status'] || 'inactive' === $last_sync['status'] || 'paused' === $last_sync['status'] ) ) );
		$business_name = ( is_array( $kb ) && ! empty( $kb['name'] ) ) ? $kb['name'] : '';
		$draft_count   = is_array( $drafts ) ? count( $drafts ) : 0;
		$next_sync     = wp_next_scheduled( AROSIS_VISIBILITY_CRON_HOOK );

		// Feature status derivation from cached data.
		$schema_status = AROSVI_Schema_Injector::get_status();
		$schema_on     = $schema_status['active'] && is_array( $kb ) && ! empty( $kb['name'] );
		$faq_on        = is_array( $kb ) && ! empty( $kb['faq'] );
		$llms_on   = $schema_on; // llms.txt renders real content only once KB is cached.
		$robots_on = true;       // The robots_txt filter is always active while the plugin is enabled.

		if ( is_array( $verify_cache ) && ! empty( $verify_cache['token'] ) ) {
			$verify_state = 'on';
			$verify_label = __( 'Verified', 'arosis-visibility' );
		} elseif ( $connected ) {
			$verify_state = 'pending';
			$verify_label = __( 'Pending', 'arosis-visibility' );
		} else {
			$verify_state = 'off';
			$verify_label = __( 'Not started', 'arosis-visibility' );
		}
		?>
		<div class="wrap arosvi-wrap">
			<div class="arosvi-header">
				<span class="arosvi-header__logo">a</span>
				<div>
					<h1 class="arosvi-header__title"><?php esc_html_e( 'arosis Visibility', 'arosis-visibility' ); ?></h1>
					<p class="arosvi-header__sub"><?php esc_html_e( 'Keep your site’s AI-visibility layer in sync with your arosis Knowledge Base.', 'arosis-visibility' ); ?></p>
				</div>
			</div>

			<!-- Connection Status -->
			<div class="arosvi-card">
				<div class="arosvi-status">
					<span class="arosvi-dot <?php echo ( $connected && ! $inactive && ! $unpublished ) ? 'arosvi-dot--on' : 'arosvi-dot--off'; ?>"></span>
					<?php
					if ( $inactive ) {
						esc_html_e( 'Connected — no active plan, nothing is published', 'arosis-visibility' );
					} elseif ( $has_key && $unpublished ) {
						esc_html_e( 'Connected — publish your Knowledge Base in arosis to go live', 'arosis-visibility' );
					} elseif ( $connected ) {
						esc_html_e( 'Connected to arosis', 'arosis-visibility' );
					} else {
						esc_html_e( 'Not connected', 'arosis-visibility' );
					}
					?>
				</div>
				<dl class="arosvi-meta">
					<?php if ( $business_name ) : ?>
						<dt><?php esc_html_e( 'Business', 'arosis-visibility' ); ?></dt>
						<dd><?php echo esc_html( $business_name ); ?></dd>
					<?php endif; ?>
					<dt><?php esc_html_e( 'Last sync', 'arosis-visibility' ); ?></dt>
					<dd>
						<?php
						echo $last_sync && ! empty( $last_sync['time'] )
							? esc_html( gmdate( 'M j, Y H:i', $last_sync['time'] ) . ' UTC' )
							: esc_html__( 'Never', 'arosis-visibility' );
						?>
					</dd>
				</dl>
				<div class="arosvi-btn-row">
					<button type="button" class="arosvi-btn arosvi-btn--secondary" id="arosvi-test-connection">
						<?php esc_html_e( 'Test Connection', 'arosis-visibility' ); ?>
					</button>
					<span class="arosvi-ajax-result" id="arosvi-ajax-result-connection"></span>
				</div>
			</div>

			<?php
			$arosvi_notice = AROSVI_Connect::result_message();
			if ( $arosvi_notice ) {
				printf(
					'<div class="notice notice-%s"><p>%s</p></div>',
					esc_attr( $arosvi_notice[0] ),
					esc_html( $arosvi_notice[1] )
				);
			}
			?>

			<!-- Connection -->
			<div class="arosvi-card">
				<h2 class="arosvi-card__title"><?php esc_html_e( 'Connection', 'arosis-visibility' ); ?></h2>
				<?php if ( $has_key ) : ?>
					<p class="arosvi-card__hint"><?php esc_html_e( 'This site is linked to your arosis account.', 'arosis-visibility' ); ?></p>
					<div class="arosvi-btn-row">
						<a class="arosvi-btn arosvi-btn--secondary" href="<?php echo esc_url( AROSVI_Connect::disconnect_action_url() ); ?>">
							<?php esc_html_e( 'Disconnect', 'arosis-visibility' ); ?>
						</a>
					</div>
				<?php elseif ( AROSVI_Consent::awaiting_start() ) : ?>
					<p class="arosvi-card__hint"><?php esc_html_e( 'This copy of the plugin already knows your arosis account. Nothing is sent to arosis until you click Start syncing; after that it syncs once a day.', 'arosis-visibility' ); ?></p>
					<div class="arosvi-btn-row">
						<a class="arosvi-btn arosvi-btn--primary" href="<?php echo esc_url( AROSVI_Consent::start_sync_action_url() ); ?>">
							<?php esc_html_e( 'Start syncing with arosis', 'arosis-visibility' ); ?>
						</a>
					</div>
				<?php else : ?>
					<p class="arosvi-card__hint"><?php esc_html_e( 'Sign in to arosis and confirm — no key to copy. Nothing is sent to arosis until you click this.', 'arosis-visibility' ); ?></p>
					<div class="arosvi-btn-row">
						<a class="arosvi-btn arosvi-btn--primary" href="<?php echo esc_url( AROSVI_Connect::connect_action_url() ); ?>">
							<?php esc_html_e( 'Connect to arosis', 'arosis-visibility' ); ?>
						</a>
					</div>
				<?php endif; ?>
			</div>

			<!-- Settings -->
			<div class="arosvi-card">
				<h2 class="arosvi-card__title"><?php esc_html_e( 'Settings', 'arosis-visibility' ); ?></h2>
				<form method="post" action="options.php">
					<?php settings_fields( 'arosis_visibility' ); ?>
					<details class="arosvi-field">
						<summary><?php esc_html_e( 'Have an older arosis API key? (legacy)', 'arosis-visibility' ); ?></summary>
					<div class="arosvi-field">
						<input
							type="password"
							id="arosvi-api-key"
							name="<?php echo esc_attr( AROSVI_Api_Client::OPTION_API_KEY ); ?>"
							value="<?php echo esc_attr( $api_key ); ?>"
							class="arosvi-input"
							autocomplete="off"
							spellcheck="false"
							placeholder="<?php esc_attr_e( 'Paste your API key', 'arosis-visibility' ); ?>"
						/>
						<button type="button" class="arosvi-reveal" id="arosvi-toggle-key" aria-label="<?php esc_attr_e( 'Show or hide API key', 'arosis-visibility' ); ?>">
							<?php esc_html_e( 'Show', 'arosis-visibility' ); ?>
						</button>
					</div>
					<p class="arosvi-helper">
						<?php esc_html_e( 'Only for sites set up with an older arosis key. New sites use Connect to arosis above.', 'arosis-visibility' ); ?>
					</p>
					</details>

					<div class="arosvi-field">
						<label class="arosvi-checkbox">
							<input
								type="checkbox"
								name="<?php echo esc_attr( AROSVI_Schema_Injector::OPTION_ENABLED ); ?>"
								value="1"
								<?php checked( AROSVI_Schema_Injector::is_manually_enabled() ); ?>
							/>
							<?php esc_html_e( 'Add machine-readable business details for AI search tools (schema injection)', 'arosis-visibility' ); ?>
						</label>
						<p class="arosvi-helper">
							<?php esc_html_e( 'Turn this off if another SEO plugin already manages your business schema.', 'arosis-visibility' ); ?>
						</p>
					</div>

					<div class="arosvi-btn-row">
						<button type="submit" class="arosvi-btn arosvi-btn--primary">
							<?php esc_html_e( 'Save', 'arosis-visibility' ); ?>
						</button>
					</div>
				</form>
			</div>

			<!-- Active Features -->
			<div class="arosvi-card">
				<h2 class="arosvi-card__title"><?php esc_html_e( 'Active Features', 'arosis-visibility' ); ?></h2>
				<p class="arosvi-card__hint"><?php esc_html_e( 'What arosis is doing on this site right now.', 'arosis-visibility' ); ?></p>
				<div class="arosvi-features">
					<?php
					if ( 'merged' === $schema_status['reason'] ) {
						$schema_desc  = sprintf(
							/* translators: %s: name of the detected SEO plugin */
							__( 'Added to %s\'s structured data: your business details, services and FAQ go into its schema, so the page has one set of business details.', 'arosis-visibility' ),
							$schema_status['plugin']
						);
						$schema_badge = $this->badge( 'on', __( 'Active — merged', 'arosis-visibility' ) );
					} elseif ( 'paused' === $schema_status['reason'] ) {
						$schema_desc  = sprintf(
							/* translators: %s: name of the detected SEO plugin */
							__( 'Paused: %s is active, and merging into it is not supported yet, so arosis adds no schema to avoid conflicting business details.', 'arosis-visibility' ),
							$schema_status['plugin']
						);
						$schema_badge = $this->badge( 'pending', __( 'Paused', 'arosis-visibility' ) );
					} elseif ( 'disabled' === $schema_status['reason'] ) {
						$schema_desc  = __( 'Turned off in settings below.', 'arosis-visibility' );
						$schema_badge = $this->badge( 'off', __( 'Disabled', 'arosis-visibility' ) );
					} else {
						$schema_desc  = __( 'Adds machine-readable business details so AI engines can cite you.', 'arosis-visibility' );
						$schema_badge = $this->badge( $schema_on ? 'on' : 'off', $schema_on ? __( 'Active', 'arosis-visibility' ) : __( 'Inactive', 'arosis-visibility' ) );
					}
					$this->feature_row(
						__( 'Schema Injection', 'arosis-visibility' ),
						$schema_desc,
						$schema_badge
					);
					$this->feature_row(
						__( 'FAQ Block', 'arosis-visibility' ),
						__( 'Renders your FAQs with FAQPage schema via the [arosis_faq] shortcode.', 'arosis-visibility' ),
						$this->badge( $faq_on ? 'on' : 'off', $faq_on ? __( 'Active', 'arosis-visibility' ) : __( 'Inactive', 'arosis-visibility' ) )
					);
					$this->feature_row(
						__( 'Robots.txt AI Access', 'arosis-visibility' ),
						__( 'Allow-lists AI answer-engine crawlers so they can read your site.', 'arosis-visibility' ),
						$this->badge( $robots_on ? 'on' : 'off', $robots_on ? __( 'Active', 'arosis-visibility' ) : __( 'Inactive', 'arosis-visibility' ) )
					);
					$this->feature_row(
						__( 'llms.txt', 'arosis-visibility' ),
						__( 'Serves an AI-readable summary of your business at /llms.txt.', 'arosis-visibility' ),
						$this->badge( $llms_on ? 'on' : 'off', $llms_on ? __( 'Active', 'arosis-visibility' ) : __( 'Inactive', 'arosis-visibility' ) )
					);
					$this->feature_row(
						__( 'Site Verification', 'arosis-visibility' ),
						__( 'Auto-verifies your site as a Google Search Console property.', 'arosis-visibility' ),
						$this->badge( $verify_state, $verify_label )
					);
					$this->feature_row(
						__( 'Content Sync', 'arosis-visibility' ),
						$draft_count > 0
							/* translators: %d: number of synced drafts */
							? sprintf( _n( '%d draft synced from arosis.', '%d drafts synced from arosis.', $draft_count, 'arosis-visibility' ), $draft_count )
							: __( 'Publishes approved arosis content drafts as pages.', 'arosis-visibility' ),
						$this->badge(
							$draft_count > 0 ? 'on' : 'off',
							$draft_count > 0
								/* translators: %d: number of synced drafts */
								? sprintf( __( 'Active (%d)', 'arosis-visibility' ), $draft_count )
								: __( 'No content yet', 'arosis-visibility' )
						)
					);
					?>
				</div>
			</div>

			<!-- Sync Controls -->
			<div class="arosvi-card">
				<h2 class="arosvi-card__title"><?php esc_html_e( 'Sync', 'arosis-visibility' ); ?></h2>
				<dl class="arosvi-meta">
					<dt><?php esc_html_e( 'Last sync', 'arosis-visibility' ); ?></dt>
					<dd>
						<?php
						if ( $last_sync && ! empty( $last_sync['time'] ) ) {
							if ( 'verified' === $last_sync['status'] ) {
								$status_txt = __( 'success', 'arosis-visibility' );
							} elseif ( 'paused' === $last_sync['status'] ) {
								$status_txt = __( 'paused', 'arosis-visibility' );
							} else {
								$status_txt = __( 'failed', 'arosis-visibility' );
							}
							echo esc_html( gmdate( 'M j, Y H:i', $last_sync['time'] ) . ' UTC — ' . $status_txt );
							if ( ! empty( $last_sync['message'] ) ) {
								echo '<br><em>' . esc_html( $last_sync['message'] ) . '</em>';
							}
						} else {
							esc_html_e( 'Never', 'arosis-visibility' );
						}
						?>
					</dd>
					<dt><?php esc_html_e( 'Next sync', 'arosis-visibility' ); ?></dt>
					<dd>
						<?php
						echo $next_sync
							? esc_html( gmdate( 'M j, Y H:i', $next_sync ) . ' UTC' )
							: esc_html__( 'Not scheduled', 'arosis-visibility' );
						?>
					</dd>
				</dl>
				<div class="arosvi-btn-row">
					<button type="button" class="arosvi-btn arosvi-btn--primary" id="arosvi-sync-now" <?php disabled( ! AROSVI_Consent::has_consent() ); ?>>
						<?php esc_html_e( 'Sync Now', 'arosis-visibility' ); ?>
					</button>
					<span class="arosvi-ajax-result" id="arosvi-ajax-result-sync"></span>
				</div>
			</div>

			<!-- Support -->
			<div class="arosvi-card">
				<div class="arosvi-support">
					<a href="<?php echo esc_url( self::DASHBOARD_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Open arosis dashboard', 'arosis-visibility' ); ?>
					</a>
					<a href="mailto:<?php echo esc_attr( self::SUPPORT_EMAIL ); ?>"><?php echo esc_html( self::SUPPORT_EMAIL ); ?></a>
					<span class="arosvi-support__ver">
						<?php
						/* translators: %s: plugin version number */
						printf( esc_html__( 'Version %s', 'arosis-visibility' ), esc_html( AROSIS_VISIBILITY_VERSION ) );
						?>
					</span>
				</div>
			</div>
		</div>
		<?php
	}
}
