<?php
/**
 * WooCommerce Product Data "Role Visibility" tab and optional Products list column.
 *
 * @package CleanRoleVisibility
 */

defined( 'ABSPATH' ) || exit;

class CRVW_Admin_Product {

	/** @var CRVW_Repository */
	private $repository;

	/**
	 * @param CRVW_Repository $repository Rule storage.
	 */
	public function __construct( $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Register product-editor hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_product_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_product_panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product_rules' ), 20 );

		$settings = crvw_get_settings();
		if ( ! empty( $settings['show_admin_column'] ) ) {
			add_filter( 'manage_edit-product_columns', array( $this, 'add_list_column' ), 20 );
			add_action( 'manage_product_posts_custom_column', array( $this, 'render_list_column' ), 10, 2 );
		}
	}

	/**
	 * Add "Role Visibility" tab inside WooCommerce Product Data metabox.
	 *
	 * @param array<string, array<string, mixed>> $tabs Existing tabs.
	 * @return array<string, array<string, mixed>>
	 */
	public function add_product_tab( $tabs ) {
		$tabs['crvw_visibility'] = array(
			'label'    => __( 'Role Visibility', 'ffurduj-catalog-controls-by-role-for-woocommerce' ),
			'target'   => 'crvw_product_visibility_panel',
			'class'    => array(),
			'priority' => 85,
		);
		return $tabs;
	}

	/**
	 * Render tab panel contents.
	 *
	 * @return void
	 */
	public function render_product_panel() {
		global $post;
		$product_id = $post ? absint( $post->ID ) : 0;
		$roles      = $this->repository->get_available_roles();
		$cat_rule   = $product_id ? $this->repository->get_object_rule( 'product', $product_id, 'hide_catalog' ) : array( 'mode' => 'inherit', 'roles' => array() );

		wp_nonce_field( 'crvw_save_product_rule', 'crvw_product_nonce' );
		?>
		<div id="crvw_product_visibility_panel" class="panel woocommerce_options_panel crvw-panel">
			<div class="options_group">
				<h4><?php esc_html_e( 'Catalog & Direct Access Visibility', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></h4>
				<?php $this->render_rule_control( 'crvw_catalog', $cat_rule, $roles, true ); ?>
				<p class="description crvw-help">
					<?php esc_html_e( 'Direct product rules always take precedence over category or tag rules.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?>
				</p>
			</div>

			<?php do_action( 'crvw_product_panel_extra', $this, $product_id, $roles ); ?>
		</div>
		<?php
	}

	/**
	 * Output mode selector and role checkboxes.
	 *
	 * @param string                                         $prefix      Input field prefix.
	 * @param array{mode: string, roles: array<int, string>} $rule        Saved rule.
	 * @param array<string, string>                          $roles       Available roles.
	 * @param bool                                           $allow_clear Whether to include the 'allow' override label.
	 * @return void
	 */
	public function render_rule_control( $prefix, $rule, $roles, $allow_clear ) {
		$mode    = $rule['mode'];
		$checked = $rule['roles'];
		$wrap_id = $prefix . '_roles_wrap';
		?>
		<p class="form-field">
			<label for="<?php echo esc_attr( $prefix . '_mode' ); ?>"><?php esc_html_e( 'Rule mode', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></label>
			<select name="<?php echo esc_attr( $prefix . '_mode' ); ?>" id="<?php echo esc_attr( $prefix . '_mode' ); ?>" class="short crvw-mode-select" data-target="#<?php echo esc_attr( $wrap_id ); ?>">
				<option value="inherit" <?php selected( $mode, 'inherit' ); ?>><?php esc_html_e( 'Default (inherit / visible)', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></option>
				<option value="hide" <?php selected( $mode, 'hide' ); ?>><?php esc_html_e( 'Hide from selected roles', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></option>
				<option value="show" <?php selected( $mode, 'show' ); ?>><?php esc_html_e( 'Show ONLY to selected roles', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></option>
				<?php if ( $allow_clear ) : ?>
					<option value="allow" <?php selected( $mode, 'allow' ); ?>><?php esc_html_e( 'Always visible (override category/tag)', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></option>
				<?php else : ?>
					<option value="allow" <?php selected( $mode, 'allow' ); ?>><?php esc_html_e( 'Always allow (override category/tag)', 'ffurduj-catalog-controls-by-role-for-woocommerce' ); ?></option>
				<?php endif; ?>
			</select>
		</p>
		<div id="<?php echo esc_attr( $wrap_id ); ?>" class="crvw-product-roles" style="<?php echo in_array( $mode, array( 'hide', 'show' ), true ) ? '' : 'display:none;'; ?>">
			<?php foreach ( $roles as $role_key => $label ) : ?>
				<label class="crvw-role-chip">
					<input type="checkbox" name="<?php echo esc_attr( $prefix . '_roles[]' ); ?>" value="<?php echo esc_attr( $role_key ); ?>" <?php checked( in_array( $role_key, $checked, true ) ); ?> />
					<span><?php echo esc_html( $label ); ?></span>
				</label>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Save submitted visibility rules when saving a WooCommerce product.
	 *
	 * @param WC_Product $product Product object being persisted.
	 * @return void
	 */
	public function save_product_rules( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return;
		}
		$product_id = absint( $product->get_id() );
		if ( 0 === $product_id || ! current_user_can( 'edit_post', $product_id ) ) {
			return;
		}
		if ( ! isset( $_POST['crvw_product_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['crvw_product_nonce'] ) ), 'crvw_save_product_rule' ) ) {
			return;
		}

		$map = array(
			'crvw_catalog' => 'hide_catalog',
		);

		foreach ( $map as $prefix => $action_type ) {
			if ( ! isset( $_POST[ $prefix . '_mode' ] ) ) {
				continue;
			}
			$mode  = sanitize_key( wp_unslash( $_POST[ $prefix . '_mode' ] ) );
			$roles = isset( $_POST[ $prefix . '_roles' ] ) && is_array( $_POST[ $prefix . '_roles' ] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST[ $prefix . '_roles' ] ) )
				: array();
			$this->repository->save_object_rule( 'product', $product_id, $mode, $roles, $action_type );
		}

		// Extension point: the Pro build saves its own product rules here (nonce and capability verified above).
		do_action( 'crvw_product_save_extra', $product_id, wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by the receiving callbacks.
	}

	/**
	 * Add compact "Visibility" column to the WooCommerce Products list table.
	 *
	 * @param array<string, string> $columns Existing table columns.
	 * @return array<string, string>
	 */
	public function add_list_column( $columns ) {
		$updated = array();
		foreach ( $columns as $key => $label ) {
			$updated[ $key ] = $label;
			if ( 'product_cat' === $key ) {
				$updated['crvw_role_vis'] = __( 'Role Visibility', 'ffurduj-catalog-controls-by-role-for-woocommerce' );
			}
		}
		if ( ! isset( $updated['crvw_role_vis'] ) ) {
			$updated['crvw_role_vis'] = __( 'Role Visibility', 'ffurduj-catalog-controls-by-role-for-woocommerce' );
		}
		return $updated;
	}

	/**
	 * Render status badge inside the Products list column.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Product ID.
	 * @return void
	 */
	public function render_list_column( $column, $post_id ) {
		if ( 'crvw_role_vis' !== $column ) {
			return;
		}

		$rule = $this->repository->get_object_rule( 'product', $post_id, 'hide_catalog' );
		if ( 'hide' === $rule['mode'] && ! empty( $rule['roles'] ) ) {
			printf(
				'<span class="crvw-badge crvw-badge-hide">%s</span>',
				esc_html(
					sprintf(
						/* translators: %d: number of hidden roles */
						_n( 'Hidden: %d role', 'Hidden: %d roles', count( $rule['roles'] ), 'ffurduj-catalog-controls-by-role-for-woocommerce' ),
						count( $rule['roles'] )
					)
				)
			);
		} elseif ( 'show' === $rule['mode'] && ! empty( $rule['roles'] ) ) {
			printf(
				'<span class="crvw-badge crvw-badge-show">%s</span>',
				esc_html(
					sprintf(
						/* translators: %d: number of allowed roles */
						_n( 'Only: %d role', 'Only: %d roles', count( $rule['roles'] ), 'ffurduj-catalog-controls-by-role-for-woocommerce' ),
						count( $rule['roles'] )
					)
				)
			);
		} elseif ( 'allow' === $rule['mode'] ) {
			printf( '<span class="crvw-badge crvw-badge-allow">%s</span>', esc_html__( 'Always visible', 'ffurduj-catalog-controls-by-role-for-woocommerce' ) );
		} else {
			echo '<span class="crvw-muted">&mdash;</span>';
		}
	}
}
