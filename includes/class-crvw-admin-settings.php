<?php
/**
 * Admin settings page under WooCommerce -> Role Visibility.
 * Zero global nag banners: all notices render strictly inline on this screen.
 *
 * @package CleanRoleVisibility
 */

defined( 'ABSPATH' ) || exit;

class CRVW_Admin_Settings {

	/** @var CRVW_Repository */
	private $repository;

	/** @var CRVW_Evaluator */
	private $evaluator;

	/**
	 * @param CRVW_Repository $repository Rule storage.
	 * @param CRVW_Evaluator  $evaluator  Decision engine.
	 */
	public function __construct( $repository, $evaluator ) {
		$this->repository = $repository;
		$this->evaluator  = $evaluator;
	}

	/**
	 * Register submenu page, asset enqueue, and settings form actions.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_crvw_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_crvw_delete_rule', array( $this, 'handle_delete_rule' ) );
	}

	/**
	 * Add submenu item beneath WooCommerce.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Ffurduj Catalog Controls', 'ffurduj-catalog-controls-by-role-for-woocommerce' ),
			__( 'Role Visibility', 'ffurduj-catalog-controls-by-role-for-woocommerce' ),
			'manage_woocommerce',
			'crvw-settings',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Load minimal admin stylesheet and script strictly on relevant plugin/WooCommerce screens.
	 *
	 * @param string $hook Current admin screen hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post_type = $screen ? $screen->post_type : '';
		$taxonomy  = $screen ? $screen->taxonomy : '';

		$is_target = ( 'woocommerce_page_crvw-settings' === $hook )
			|| ( in_array( $hook, array( 'post.php', 'post-new.php', 'edit.php' ), true ) && 'product' === $post_type )
			|| ( in_array( $hook, array( 'edit-tags.php', 'term.php' ), true ) && in_array( $taxonomy, array( 'product_cat', 'product_tag' ), true ) );

		if ( ! $is_target ) {
			return;
		}

		wp_enqueue_style( 'crvw-admin', CRVW_PLUGIN_URL . 'assets/css/admin.css', array(), CRVW_VERSION );
		wp_enqueue_script( 'crvw-admin', CRVW_PLUGIN_URL . 'assets/js/admin.js', array(), CRVW_VERSION, true );
	}

	/**
	 * Persist global settings securely.
	 *
	 * @return void
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'crvw_save_settings', 'crvw_settings_nonce' );

		$current = crvw_get_settings();
		$action  = isset( $_POST['direct_access_action'] ) ? sanitize_key( wp_unslash( $_POST['direct_access_action'] ) ) : '404';
		if ( ! in_array( $action, array( '404', 'login', 'shop', 'custom' ), true ) ) {
			$action = '404';
		}

		$custom_raw = isset( $_POST['custom_redirect_url'] ) ? esc_url_raw( wp_unslash( $_POST['custom_redirect_url'] ) ) : '';
		$custom_url = '' !== $custom_raw ? wp_validate_redirect( $custom_raw, '' ) : '';

		$updated = array_merge(
			$current,
			array(
				'exempt_managers'       => ! empty( $_POST['exempt_managers'] ) ? 1 : 0,
				'direct_access_action'  => $action,
				'custom_redirect_url'   => $custom_url,
				'block_direct_cart'     => ! empty( $_POST['block_direct_cart'] ) ? 1 : 0,
				'filter_rest_api'       => ! empty( $_POST['filter_rest_api'] ) ? 1 : 0,
				'show_admin_column'     => ! empty( $_POST['show_admin_column'] ) ? 1 : 0,
				'delete_on_uninstall'   => ! empty( $_POST['delete_on_uninstall'] ) ? 1 : 0,
			)
		);

		// Extension point: the Pro build saves its own options here.
		$updated = apply_filters( 'crvw_settings_before_save', $updated, wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified above; the filter sanitizes.
		update_option( 'crvw_settings', $updated );
		$this->repository->bump_cache_version();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'crvw-settings',
					'tab'          => 'general',
					'crvw_updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Delete a single grouped rule from the Rules Overview tab.
	 *
	 * @return void
	 */
	public function handle_delete_rule() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'crvw_delete_rule', 'crvw_del_nonce' );

		$object_type = isset( $_POST['object_type'] ) ? sanitize_key( wp_unslash( $_POST['object_type'] ) ) : '';
		$action_type = isset( $_POST['action_type'] ) ? sanitize_key( wp_unslash( $_POST['action_type'] ) ) : 'hide_catalog';

		if ( in_array( $object_type, array( 'product', 'product_cat', 'product_tag' ), true ) ) {
			$object_id = isset( $_POST['object_id'] ) ? absint( wp_unslash( $_POST['object_id'] ) ) : 0;
			$this->repository->save_object_rule( $object_type, $object_id, 'inherit', array(), $action_type );
		} elseif ( in_array( $object_type, array( 'payment_gateway', 'shipping_method' ), true ) ) {
			$slug = isset( $_POST['object_slug'] ) ? sanitize_text_field( wp_unslash( $_POST['object_slug'] ) ) : '';
			$this->repository->save_slug_rule( $object_type, $slug, 'inherit', array() );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'crvw-settings',
					'tab'          => 'rules',
					'crvw_deleted' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Render tabbed admin screen.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general';
		$rule_count = $this->repository->count_rules_summary();

		$tabs = array(
			'general' => __( 'General', 'ffurduj-catalog-controls-by-role-for-woocommerce' ),
			'rules'   => sprintf(
				/* translators: %d: active rule count */
				__( 'Active Rules (%d)', 'ffurduj-catalog-controls-by-role-for-woocommerce' ),
				$rule_count
			),
			'tester'  => __( 'Rule Tester', 'ffurduj-catalog-controls-by-role-for-woocommerce' ),
		);

		// Extension point: the separately licensed Pro build adds its own tabs here.
		$tabs    = apply_filters( 'crvw_settings_tabs', $tabs );
		$has_pro = isset( $tabs['checkout'] );
		if ( ! $has_pro ) {
			$tabs['pro'] = __( 'Pro Features', 'ffurduj-catalog-controls-by-role-for-woocommerce' );
		}

		if ( ! isset( $tabs[ $active_tab ] ) ) {
			$active_tab = 'general';
		}
		?>
		<div class="wrap crvw-wrap">
			<div class="crvw-header">
				<div>
					<h1><?php esc_html_e( 'Ffurduj Catalog Controls by Role for WooCommerce', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></h1>
					<p class="crvw-subtitle"><?php esc_html_e( 'Indexed lookup-table visibility rules. HPOS and Block/Store API compatible.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></p>
				</div>
				<span class="crvw-version">v<?php echo esc_html( CRVW_VERSION ); ?><?php echo $has_pro ? ' &middot; Pro' : ' &middot; Free'; ?></span>
			</div>

			<?php $this->render_inline_status(); ?>

			<nav class="nav-tab-wrapper crvw-tabs" aria-label="<?php esc_attr_e( 'Settings sections', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?>">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=crvw-settings&tab=' . $slug ) ); ?>" class="nav-tab <?php echo $active_tab === $slug ? 'nav-tab-active' : ''; ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="crvw-card">
				<?php
				switch ( $active_tab ) {
					case 'rules':
						$this->render_rules_tab();
						break;
					case 'tester':
						$this->render_tester_tab();
						break;
					case 'pro':
						$this->render_pro_tab();
						break;
					case 'general':
						$this->render_general_tab();
						break;
					default:
						do_action( 'crvw_render_settings_tab', $active_tab );
						break;
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Display inline feedback messages triggered by our own form redirects.
	 *
	 * @return void
	 */
	private function render_inline_status() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['crvw_updated'] ) ) {
			echo '<div class="crvw-inline-msg crvw-inline-ok">' . esc_html__( 'Settings saved and rule cache refreshed.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ) . '</div>';
		} elseif ( ! empty( $_GET['crvw_deleted'] ) ) {
			echo '<div class="crvw-inline-msg crvw-inline-ok">' . esc_html__( 'Rule cleared.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ) . '</div>';
		} elseif ( isset( $_GET['crvw_count'] ) ) {
			$c = absint( wp_unslash( $_GET['crvw_count'] ) );
			echo '<div class="crvw-inline-msg crvw-inline-ok">' . esc_html( sprintf( /* translators: %d: number of updated items */ __( 'Updated rules for %d item(s).', 'ffurduj-catalog-controls-by-role-for-woocommerce' ), $c ) ) . '</div>';
		} elseif ( isset( $_GET['crvw_imported'] ) ) {
			$c = absint( wp_unslash( $_GET['crvw_imported'] ) );
			echo '<div class="crvw-inline-msg crvw-inline-ok">' . esc_html( sprintf( /* translators: %d: number of imported rules */ __( 'Imported %d rule(s).', 'ffurduj-catalog-controls-by-role-for-woocommerce' ), $c ) ) . '</div>';
		} elseif ( isset( $_GET['crvw_error'] ) && 'invalid_json' === sanitize_key( wp_unslash( $_GET['crvw_error'] ) ) ) {
			echo '<div class="crvw-inline-msg crvw-inline-err">' . esc_html__( 'Invalid JSON export payload. No rules were changed.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ) . '</div>';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Render General settings tab.
	 *
	 * @return void
	 */
	private function render_general_tab() {
		$s = crvw_get_settings();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="crvw_save_settings" />
			<?php wp_nonce_field( 'crvw_save_settings', 'crvw_settings_nonce' ); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Store manager exemption', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="exempt_managers" value="1" <?php checked( ! empty( $s['exempt_managers'] ) ); ?> />
							<?php esc_html_e( 'Always allow Administrators and Shop Managers to see all products (recommended).', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="direct_access_action"><?php esc_html_e( 'Direct URL access', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></label></th>
					<td>
						<select name="direct_access_action" id="direct_access_action" class="crvw-redirect-select" data-target="#crvw-custom-url-row">
							<option value="404" <?php selected( $s['direct_access_action'], '404' ); ?>><?php esc_html_e( 'Show 404 Not Found', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></option>
							<option value="login" <?php selected( $s['direct_access_action'], 'login' ); ?>><?php esc_html_e( 'Redirect to My Account / Login (returns after login)', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></option>
							<option value="shop" <?php selected( $s['direct_access_action'], 'shop' ); ?>><?php esc_html_e( 'Redirect to Shop page', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></option>
							<option value="custom" <?php selected( $s['direct_access_action'], 'custom' ); ?>><?php esc_html_e( 'Redirect to custom internal URL', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Action taken when a restricted user opens a hidden product link directly.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr id="crvw-custom-url-row" style="<?php echo 'custom' === $s['direct_access_action'] ? '' : 'display:none;'; ?>">
					<th scope="row"><label for="custom_redirect_url"><?php esc_html_e( 'Custom redirect URL', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></label></th>
					<td>
						<input type="url" name="custom_redirect_url" id="custom_redirect_url" class="regular-text" value="<?php echo esc_attr( (string) $s['custom_redirect_url'] ); ?>" placeholder="<?php echo esc_attr( home_url( '/wholesale-access/' ) ); ?>" />
						<p class="description"><?php esc_html_e( 'For security, only URLs belonging to this website are allowed.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Cart protection', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="block_direct_cart" value="1" <?php checked( ! empty( $s['block_direct_cart'] ) ); ?> />
							<?php esc_html_e( 'Block direct ?add-to-cart= requests and mark hidden products non-purchasable.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'REST & Store API filtering', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="filter_rest_api" value="1" <?php checked( ! empty( $s['filter_rest_api'] ) ); ?> />
							<?php esc_html_e( 'Hide restricted products from WooCommerce REST API and Store API (Product Collection blocks).', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Products list badge', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="show_admin_column" value="1" <?php checked( ! empty( $s['show_admin_column'] ) ); ?> />
							<?php esc_html_e( 'Show a Role Visibility column in Products -> All Products.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?>
						</label>
					</td>
				</tr>

				<?php do_action( 'crvw_general_settings_extra_rows', $s ); ?>

				<tr>
					<th scope="row"><?php esc_html_e( 'Uninstall cleanup', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="delete_on_uninstall" value="1" <?php checked( ! empty( $s['delete_on_uninstall'] ) ); ?> />
							<?php esc_html_e( 'Delete the crvw_rules database table and plugin settings when deleting this plugin.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?>
						</label>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save Settings', 'ffurduj-catalog-controls-by-role-for-woocommerce' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Render summary table of active rules with quick removal.
	 *
	 * @return void
	 */
	private function render_rules_tab() {
		$rules      = $this->repository->get_rules_summary( 100, 0 );
		$role_names = $this->repository->get_available_roles();

		if ( empty( $rules ) ) {
			echo '<p>' . esc_html__( 'No visibility rules configured yet. Edit any WooCommerce product and open the "Role Visibility" tab under Product Data to add your first rule.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped crvw-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Type', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Target', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Rule', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Mode & Roles', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Action', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rules as $row ) : ?>
					<?php
					$target_label = $this->format_target_label( $row );
					$labels       = array();
					foreach ( $row['roles'] as $rk ) {
						$labels[] = isset( $role_names[ $rk ] ) ? $role_names[ $rk ] : $rk;
					}
					?>
					<tr>
						<td><code><?php echo esc_html( $row['object_type'] ); ?></code></td>
						<td><?php echo esc_html( $target_label ); ?></td>
						<td><code><?php echo esc_html( $row['action_type'] ); ?></code></td>
						<td>
							<span class="crvw-badge crvw-badge-<?php echo esc_attr( $row['mode'] ); ?>"><?php echo esc_html( ucfirst( $row['mode'] ) ); ?></span>
							<?php if ( ! empty( $labels ) ) : ?>
								<span><?php echo esc_html( implode( ', ', $labels ) ); ?></span>
							<?php endif; ?>
						</td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0;">
								<input type="hidden" name="action" value="crvw_delete_rule" />
								<input type="hidden" name="object_type" value="<?php echo esc_attr( $row['object_type'] ); ?>" />
								<input type="hidden" name="object_id" value="<?php echo esc_attr( (string) $row['object_id'] ); ?>" />
								<input type="hidden" name="object_slug" value="<?php echo esc_attr( (string) $row['object_slug'] ); ?>" />
								<input type="hidden" name="action_type" value="<?php echo esc_attr( $row['action_type'] ); ?>" />
								<?php wp_nonce_field( 'crvw_delete_rule', 'crvw_del_nonce' ); ?>
								<button type="submit" class="button button-small button-link-delete"><?php esc_html_e( 'Remove', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render built-in diagnostic Rule Tester so store owners can verify any product + role in one click.
	 *
	 * @return void
	 */
	private function render_tester_tab() {
		$roles   = $this->repository->get_available_roles();
		$test_id = 0;
		$role    = CRVW_Repository::ROLE_GUEST;
		$result  = null;

		if ( isset( $_POST['crvw_test_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['crvw_test_nonce'] ) ), 'crvw_run_test' ) ) {
			$test_id     = isset( $_POST['crvw_test_product_id'] ) ? absint( wp_unslash( $_POST['crvw_test_product_id'] ) ) : 0;
			$role        = isset( $_POST['crvw_test_role'] ) ? sanitize_text_field( wp_unslash( $_POST['crvw_test_role'] ) ) : CRVW_Repository::ROLE_GUEST;

			if ( $test_id > 0 ) {
				$result = array(
					'title'   => get_the_title( $test_id ) ? get_the_title( $test_id ) : '#' . $test_id,
					'catalog' => $this->evaluator->evaluate_product( $test_id, 'hide_catalog', false, $role ),
					'price'   => null,
					'cart'    => null,
				);
				// Extension point: the Pro build can add its own diagnostics to the result.
				$result = apply_filters( 'crvw_tester_result', $result, $test_id, $role );
			}
		}
		?>
		<p><?php esc_html_e( 'Simulate how a specific user role sees any product without logging out of WordPress.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></p>
		<form method="post" action="">
			<?php wp_nonce_field( 'crvw_run_test', 'crvw_test_nonce' ); ?>
			<div class="crvw-tester-row">
				<label>
					<strong><?php esc_html_e( 'Product ID', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></strong><br />
					<input type="number" min="1" name="crvw_test_product_id" value="<?php echo $test_id ? esc_attr( (string) $test_id ) : ''; ?>" required />
				</label>
				<label>
					<strong><?php esc_html_e( 'Simulate Role', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></strong><br />
					<select name="crvw_test_role">
						<?php foreach ( $roles as $rk => $label ) : ?>
							<option value="<?php echo esc_attr( $rk ); ?>" <?php selected( $role, $rk ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<div style="align-self:end;">
					<?php submit_button( __( 'Check Visibility', 'ffurduj-catalog-controls-by-role-for-woocommerce' ), 'primary', 'submit', false ); ?>
				</div>
			</div>
		</form>

		<?php if ( is_array( $result ) ) : ?>
			<div class="crvw-test-output">
				<h3><?php echo esc_html( $result['title'] ); ?></h3>
				<p>
					<strong><?php esc_html_e( 'Catalog & Direct URL:', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></strong>
					<span class="crvw-badge <?php echo $result['catalog']['restricted'] ? 'crvw-badge-hide' : 'crvw-badge-allow'; ?>">
						<?php echo $result['catalog']['restricted'] ? esc_html__( 'HIDDEN', 'ffurduj-catalog-controls-by-role-for-woocommerce' ) : esc_html__( 'VISIBLE', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?>
					</span>
					<span class="crvw-muted"><?php echo esc_html( $result['catalog']['reason'] ); ?></span>
				</p>
				<?php if ( is_array( $result['price'] ) ) : ?>
					<p>
						<strong><?php esc_html_e( 'Price:', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></strong>
						<span class="crvw-badge <?php echo $result['price']['restricted'] ? 'crvw-badge-hide' : 'crvw-badge-allow'; ?>">
							<?php echo $result['price']['restricted'] ? esc_html__( 'HIDDEN', 'ffurduj-catalog-controls-by-role-for-woocommerce' ) : esc_html__( 'VISIBLE', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?>
						</span>
						<span class="crvw-muted"><?php echo esc_html( $result['price']['reason'] ); ?></span>
					</p>
				<?php endif; ?>
				<?php if ( is_array( $result['cart'] ) ) : ?>
					<p>
						<strong><?php esc_html_e( 'Add to Cart:', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></strong>
						<span class="crvw-badge <?php echo $result['cart']['restricted'] ? 'crvw-badge-hide' : 'crvw-badge-allow'; ?>">
							<?php echo $result['cart']['restricted'] ? esc_html__( 'DISABLED', 'ffurduj-catalog-controls-by-role-for-woocommerce' ) : esc_html__( 'ENABLED', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?>
						</span>
						<span class="crvw-muted"><?php echo esc_html( $result['cart']['reason'] ); ?></span>
					</p>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render calm, informational Pro tab (never shown as an admin-wide banner).
	 *
	 * @return void
	 */
	private function render_pro_tab() {
		$trial_url   = crvw_fs()->get_trial_url();
		$upgrade_url = crvw_fs()->get_upgrade_url();
		?>
		<div class="crvw-pro-box">
			<h2><?php esc_html_e( 'Upgrade to Ffurduj Catalog Controls Pro', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></h2>
			<p><?php esc_html_e( 'All core per-product role visibility, direct URL redirects, cart protection, REST/Store API filtering, HPOS support, and the Rule Tester are free forever with zero ads.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></p>
			<ul class="crvw-pro-list">
				<li><?php esc_html_e( 'Hide or restrict entire Product Categories and Tags (with automatic child subcategory inheritance).', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'Automatically remove restricted categories, tags, and products from navigation menus and widgets.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'Hide Prices and Add-to-Cart buttons by role (including variable product JSON and Store API redaction) with a custom login prompt.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'Restrict Payment Gateways and Shipping Methods by user role on Classic and Block Checkout.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'Bulk apply rules across products or categories plus JSON export/import for staging and agencies.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></li>
			</ul>
			<p class="crvw-pro-actions">
				<a href="<?php echo esc_url( $trial_url ); ?>" class="button button-primary button-hero"><?php esc_html_e( 'Start 14-Day Free Trial (No Card)', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></a>
				<a href="<?php echo esc_url( $upgrade_url ); ?>" class="button button-secondary button-hero"><?php esc_html_e( 'View Plans', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Resolve readable label for a rule summary row.
	 *
	 * @param array<string, mixed> $row Grouped rule row.
	 * @return string
	 */
	private function format_target_label( $row ) {
		$type = (string) $row['object_type'];
		$id   = absint( $row['object_id'] );

		if ( 'product' === $type ) {
			$title = get_the_title( $id );
			return $title ? sprintf( '%s (#%d)', $title, $id ) : '#' . $id;
		}
		if ( in_array( $type, array( 'product_cat', 'product_tag' ), true ) ) {
			$term = get_term( $id, $type );
			return ( $term && ! is_wp_error( $term ) ) ? sprintf( '%s (#%d)', $term->name, $id ) : '#' . $id;
		}
		return (string) $row['object_slug'];
	}
}
