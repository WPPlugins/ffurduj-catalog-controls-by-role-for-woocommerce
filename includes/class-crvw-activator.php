<?php
/**
 * Handles plugin activation, indexed lookup table installation, and upgrades.
 *
 * @package CleanRoleVisibility
 */

defined( 'ABSPATH' ) || exit;

class CRVW_Activator {

	/**
	 * Default global settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function default_settings() {
		return array(
			'exempt_managers'       => 1,
			'direct_access_action'  => '404', // 404 | login | shop | custom
			'custom_redirect_url'   => '',
			'block_direct_cart'     => 1,
			'filter_rest_api'       => 1,
			'show_admin_column'     => 1,
			'delete_on_uninstall'   => 0,
			// Pro settings (used only when Pro license/trial is active).
			'include_child_terms'   => 1,
			'hide_menu_items'       => 1,
			'hide_term_widgets'     => 1,
			'hidden_price_text'     => 'Log in to view price',
			'hidden_price_link'     => 1,
			'hide_add_to_cart_text' => 'Available to approved accounts',
		);
	}

	/**
	 * Run on plugin activation.
	 *
	 * @return void
	 */
	public static function activate() {
		self::create_tables();

		$existing = get_option( 'crvw_settings', null );
		if ( null === $existing ) {
			add_option( 'crvw_settings', self::default_settings(), '', true );
		} else {
			update_option( 'crvw_settings', wp_parse_args( (array) $existing, self::default_settings() ) );
		}

		update_option( 'crvw_db_version', CRVW_DB_VERSION, true );

		if ( ! get_option( 'crvw_cache_version', false ) ) {
			add_option( 'crvw_cache_version', (string) time(), '', true );
		}
	}

	/**
	 * Create or update database schema if plugin DB version changed.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		$installed = (string) get_option( 'crvw_db_version', '' );
		if ( CRVW_DB_VERSION !== $installed ) {
			self::activate();
		}
	}

	/**
	 * Create indexed crvw_rules table for fast role lookups without slow postmeta queries.
	 *
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;

		$table_name      = $wpdb->prefix . 'crvw_rules';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			object_type varchar(20) NOT NULL,
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			object_slug varchar(100) NOT NULL DEFAULT '',
			action_type varchar(24) NOT NULL DEFAULT 'hide_catalog',
			mode varchar(16) NOT NULL,
			role_key varchar(64) NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_rule (object_type, object_id, object_slug, action_type, role_key),
			KEY idx_obj_act_mode_role (object_type, action_type, object_id, mode, role_key),
			KEY idx_slug_act_mode_role (object_type, action_type, object_slug, mode, role_key),
			KEY idx_type_act_role (object_type, action_type, role_key, mode, object_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}
}
