<?php
/**
 * Storage repository for indexed visibility rules with versioned caching.
 *
 * @package CleanRoleVisibility
 */

defined( 'ABSPATH' ) || exit;

class CRVW_Repository {

	const ROLE_GUEST     = '__guest__';
	const ROLE_LOGGED_IN = '__logged_in__';
	const ROLE_ALL       = '__all__';

	const CACHE_GROUP = 'crvw_rules';

	/**
	 * In-memory per-request cache.
	 *
	 * @var array<string, mixed>
	 */
	private $runtime_cache = array();

	/**
	 * Return full prefixed rules table name.
	 *
	 * @return string
	 */
	public function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'crvw_rules';
	}

	/**
	 * Return selectable role options (Guests, Logged-in users, and all WordPress roles).
	 *
	 * @return array<string, string>
	 */
	public function get_available_roles() {
		$roles = array(
			self::ROLE_GUEST     => __( 'Guests (logged-out visitors)', 'ffurduj-catalog-controls-by-role-for-woocommerce' ),
			self::ROLE_LOGGED_IN => __( 'All logged-in users', 'ffurduj-catalog-controls-by-role-for-woocommerce' ),
		);

		$wp_roles = function_exists( 'wp_roles' ) ? wp_roles() : null;
		if ( $wp_roles && ! empty( $wp_roles->roles ) && is_array( $wp_roles->roles ) ) {
			foreach ( $wp_roles->roles as $slug => $details ) {
				$name = isset( $details['name'] ) ? translate_user_role( $details['name'] ) : $slug;
				$roles[ sanitize_key( $slug ) ] = $name;
			}
		}

		return $roles;
	}

	/**
	 * Allowed rule modes.
	 *
	 * @return array<int, string>
	 */
	public function allowed_modes() {
		return array( 'inherit', 'hide', 'show', 'allow' );
	}

	/**
	 * Allowed object types.
	 *
	 * @return array<int, string>
	 */
	public function allowed_object_types() {
		return array( 'product', 'product_cat', 'product_tag', 'payment_gateway', 'shipping_method' );
	}

	/**
	 * Allowed action types.
	 *
	 * @return array<int, string>
	 */
	public function allowed_action_types() {
		return array( 'hide_catalog', 'hide_price', 'hide_cart', 'hide_method' );
	}

	/**
	 * Current cache version string for cheap invalidation.
	 *
	 * @return string
	 */
	public function get_cache_version() {
		if ( ! isset( $this->runtime_cache['cache_version'] ) ) {
			$ver = (string) get_option( 'crvw_cache_version', '1' );
			$this->runtime_cache['cache_version'] = '' !== $ver ? $ver : '1';
		}
		return $this->runtime_cache['cache_version'];
	}

	/**
	 * Bump version key and reset per-request cache after mutations.
	 *
	 * @return void
	 */
	public function bump_cache_version() {
		$ver = (string) microtime( true );
		update_option( 'crvw_cache_version', $ver, true );
		$this->runtime_cache = array( 'cache_version' => $ver );
	}

	/**
	 * Save a rule for a numeric object (product, product_cat, product_tag).
	 *
	 * Passing mode = 'inherit' or an empty role array for hide/show clears the rule.
	 *
	 * @param string             $object_type One of product|product_cat|product_tag.
	 * @param int                $object_id   WP post ID or term ID.
	 * @param string             $mode        inherit|hide|show|allow.
	 * @param array<int, string> $roles       Role keys.
	 * @param string             $action_type hide_catalog|hide_price|hide_cart.
	 * @return bool
	 */
	public function save_object_rule( $object_type, $object_id, $mode, $roles = array(), $action_type = 'hide_catalog' ) {
		global $wpdb;

		$object_type = sanitize_key( $object_type );
		$object_id   = absint( $object_id );
		$mode        = sanitize_key( $mode );
		$action_type = sanitize_key( $action_type );

		if ( ! in_array( $object_type, array( 'product', 'product_cat', 'product_tag' ), true ) || 0 === $object_id ) {
			return false;
		}
		if ( ! in_array( $mode, $this->allowed_modes(), true ) || ! in_array( $action_type, $this->allowed_action_types(), true ) ) {
			return false;
		}

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$table,
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
				'object_slug' => '',
				'action_type' => $action_type,
			),
			array( '%s', '%d', '%s', '%s' )
		);

		$now = current_time( 'mysql', true );

		if ( 'allow' === $mode ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert(
				$table,
				array(
					'object_type' => $object_type,
					'object_id'   => $object_id,
					'object_slug' => '',
					'action_type' => $action_type,
					'mode'        => 'allow',
					'role_key'    => self::ROLE_ALL,
					'updated_at'  => $now,
				),
				array( '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
			);
		} elseif ( in_array( $mode, array( 'hide', 'show' ), true ) ) {
			$clean_roles = $this->sanitize_role_list( $roles );
			foreach ( $clean_roles as $role_key ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->insert(
					$table,
					array(
						'object_type' => $object_type,
						'object_id'   => $object_id,
						'object_slug' => '',
						'action_type' => $action_type,
						'mode'        => $mode,
						'role_key'    => $role_key,
						'updated_at'  => $now,
					),
					array( '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
				);
			}
		}

		$this->bump_cache_version();
		return true;
	}

	/**
	 * Save a rule for a slug-keyed object (payment_gateway or shipping_method).
	 *
	 * @param string             $object_type payment_gateway|shipping_method.
	 * @param string             $object_slug Gateway or shipping method ID (e.g., 'bacs', 'flat_rate:1').
	 * @param string             $mode        inherit|hide|show.
	 * @param array<int, string> $roles       Role keys.
	 * @return bool
	 */
	public function save_slug_rule( $object_type, $object_slug, $mode, $roles = array() ) {
		global $wpdb;

		$object_type = sanitize_key( $object_type );
		$object_slug = substr( preg_replace( '/[^a-zA-Z0-9_\-:]/', '', (string) $object_slug ), 0, 100 );
		$mode        = sanitize_key( $mode );

		if ( ! in_array( $object_type, array( 'payment_gateway', 'shipping_method' ), true ) || '' === $object_slug ) {
			return false;
		}
		if ( ! in_array( $mode, array( 'inherit', 'hide', 'show' ), true ) ) {
			return false;
		}

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$table,
			array(
				'object_type' => $object_type,
				'object_id'   => 0,
				'object_slug' => $object_slug,
				'action_type' => 'hide_method',
			),
			array( '%s', '%d', '%s', '%s' )
		);

		if ( in_array( $mode, array( 'hide', 'show' ), true ) ) {
			$now         = current_time( 'mysql', true );
			$clean_roles = $this->sanitize_role_list( $roles );
			foreach ( $clean_roles as $role_key ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->insert(
					$table,
					array(
						'object_type' => $object_type,
						'object_id'   => 0,
						'object_slug' => $object_slug,
						'action_type' => 'hide_method',
						'mode'        => $mode,
						'role_key'    => $role_key,
						'updated_at'  => $now,
					),
					array( '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
				);
			}
		}

		$this->bump_cache_version();
		return true;
	}

	/**
	 * Fetch normalized rule array ['mode' => string, 'roles' => string[]] for a numeric object.
	 *
	 * @param string $object_type product|product_cat|product_tag.
	 * @param int    $object_id   Object ID.
	 * @param string $action_type hide_catalog|hide_price|hide_cart.
	 * @return array{mode: string, roles: array<int, string>}
	 */
	public function get_object_rule( $object_type, $object_id, $action_type = 'hide_catalog' ) {
		global $wpdb;

		$object_type = sanitize_key( $object_type );
		$object_id   = absint( $object_id );
		$action_type = sanitize_key( $action_type );

		$cache_key = sprintf( 'obj_%s_%s_%d_%s', $this->get_cache_version(), $object_type, $object_id, $action_type );
		if ( isset( $this->runtime_cache[ $cache_key ] ) ) {
			return $this->runtime_cache[ $cache_key ];
		}

		$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			$this->runtime_cache[ $cache_key ] = $cached;
			return $cached;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT mode, role_key FROM %i WHERE object_type = %s AND object_id = %d AND action_type = %s',
				$this->table_name(),
				$object_type,
				$object_id,
				$action_type
			),
			ARRAY_A
		);

		$result = $this->normalize_rows_to_rule( $rows );
		wp_cache_set( $cache_key, $result, self::CACHE_GROUP, HOUR_IN_SECONDS );
		$this->runtime_cache[ $cache_key ] = $result;

		return $result;
	}

	/**
	 * Fetch all rules grouped by object_id for a given numeric object_type and action_type.
	 * Ideal for taxonomy tables (usually dozens to hundreds of terms, cached globally).
	 *
	 * @param string $object_type product_cat|product_tag|product.
	 * @param string $action_type hide_catalog|hide_price|hide_cart.
	 * @return array<int, array{mode: string, roles: array<int, string>}>
	 */
	public function get_all_rules_by_id( $object_type, $action_type = 'hide_catalog' ) {
		global $wpdb;

		$object_type = sanitize_key( $object_type );
		$action_type = sanitize_key( $action_type );

		$cache_key = sprintf( 'allid_%s_%s_%s', $this->get_cache_version(), $object_type, $action_type );
		if ( isset( $this->runtime_cache[ $cache_key ] ) ) {
			return $this->runtime_cache[ $cache_key ];
		}

		$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			$this->runtime_cache[ $cache_key ] = $cached;
			return $cached;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT object_id, mode, role_key FROM %i WHERE object_type = %s AND action_type = %s ORDER BY object_id ASC',
				$this->table_name(),
				$object_type,
				$action_type
			),
			ARRAY_A
		);

		$grouped = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$id = absint( $row['object_id'] );
				if ( ! isset( $grouped[ $id ] ) ) {
					$grouped[ $id ] = array(
						'mode'  => $row['mode'],
						'roles' => array(),
					);
				}
				if ( self::ROLE_ALL !== $row['role_key'] ) {
					$grouped[ $id ]['roles'][] = $row['role_key'];
				}
			}
		}

		wp_cache_set( $cache_key, $grouped, self::CACHE_GROUP, HOUR_IN_SECONDS );
		$this->runtime_cache[ $cache_key ] = $grouped;

		return $grouped;
	}

	/**
	 * Fetch all rules grouped by object_slug for payment_gateway or shipping_method.
	 *
	 * @param string $object_type payment_gateway|shipping_method.
	 * @return array<string, array{mode: string, roles: array<int, string>}>
	 */
	public function get_all_rules_by_slug( $object_type ) {
		global $wpdb;

		$object_type = sanitize_key( $object_type );
		$cache_key   = sprintf( 'allslug_%s_%s', $this->get_cache_version(), $object_type );

		if ( isset( $this->runtime_cache[ $cache_key ] ) ) {
			return $this->runtime_cache[ $cache_key ];
		}

		$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			$this->runtime_cache[ $cache_key ] = $cached;
			return $cached;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT object_slug, mode, role_key FROM %i WHERE object_type = %s AND action_type = %s ORDER BY object_slug ASC',
				$this->table_name(),
				$object_type,
				'hide_method'
			),
			ARRAY_A
		);

		$grouped = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$slug = (string) $row['object_slug'];
				if ( ! isset( $grouped[ $slug ] ) ) {
					$grouped[ $slug ] = array(
						'mode'  => $row['mode'],
						'roles' => array(),
					);
				}
				$grouped[ $slug ]['roles'][] = $row['role_key'];
			}
		}

		wp_cache_set( $cache_key, $grouped, self::CACHE_GROUP, HOUR_IN_SECONDS );
		$this->runtime_cache[ $cache_key ] = $grouped;

		return $grouped;
	}

	/**
	 * Check cheaply whether any rule exists for a given object_type and action_type.
	 *
	 * @param string $object_type Object type.
	 * @param string $action_type Action type.
	 * @return bool
	 */
	public function has_any_rules( $object_type, $action_type = 'hide_catalog' ) {
		global $wpdb;

		$object_type = sanitize_key( $object_type );
		$action_type = sanitize_key( $action_type );
		$cache_key   = sprintf( 'has_%s_%s_%s', $this->get_cache_version(), $object_type, $action_type );

		if ( isset( $this->runtime_cache[ $cache_key ] ) ) {
			return (bool) $this->runtime_cache[ $cache_key ];
		}

		$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			$this->runtime_cache[ $cache_key ] = (bool) $cached;
			return (bool) $cached;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE object_type = %s AND action_type = %s LIMIT 1',
				$this->table_name(),
				$object_type,
				$action_type
			)
		);

		$exists = null !== $found;
		wp_cache_set( $cache_key, $exists ? 1 : 0, self::CACHE_GROUP, HOUR_IN_SECONDS );
		$this->runtime_cache[ $cache_key ] = $exists;

		return $exists;
	}

	/**
	 * Return paginated summary of grouped rules for the admin Overview screen.
	 *
	 * @param int    $limit       Max grouped rules to return.
	 * @param int    $offset      Pagination offset.
	 * @param string $object_type Optional filter.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_rules_summary( $limit = 50, $offset = 0, $object_type = '' ) {
		global $wpdb;

		$limit       = max( 1, min( 200, absint( $limit ) ) );
		$offset      = absint( $offset );
		$object_type = sanitize_key( $object_type );

		if ( '' !== $object_type && in_array( $object_type, $this->allowed_object_types(), true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT object_type, object_id, object_slug, action_type, mode, GROUP_CONCAT(role_key ORDER BY role_key SEPARATOR ",") AS roles_csv, MAX(updated_at) AS updated_at
					 FROM %i
					 WHERE object_type = %s
					 GROUP BY object_type, object_id, object_slug, action_type, mode
					 ORDER BY updated_at DESC
					 LIMIT %d OFFSET %d',
					$this->table_name(),
					$object_type,
					$limit,
					$offset
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT object_type, object_id, object_slug, action_type, mode, GROUP_CONCAT(role_key ORDER BY role_key SEPARATOR ",") AS roles_csv, MAX(updated_at) AS updated_at
					 FROM %i
					 GROUP BY object_type, object_id, object_slug, action_type, mode
					 ORDER BY updated_at DESC
					 LIMIT %d OFFSET %d',
					$this->table_name(),
					$limit,
					$offset
				),
				ARRAY_A
			);
		}

		if ( ! is_array( $rows ) ) {
			return array();
		}

		foreach ( $rows as &$row ) {
			$raw_roles    = array_filter( explode( ',', (string) $row['roles_csv'] ) );
			$row['roles'] = array_values(
				array_filter(
					$raw_roles,
					function ( $rk ) {
						return self::ROLE_ALL !== $rk;
					}
				)
			);
		}
		unset( $row );

		return $rows;
	}

	/**
	 * Count grouped rules for admin counters.
	 *
	 * @param string $object_type Optional filter.
	 * @return int
	 */
	public function count_rules_summary( $object_type = '' ) {
		global $wpdb;

		// Custom plugin table; result is a cheap admin-only count.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$object_type = sanitize_key( $object_type );
		if ( '' !== $object_type && in_array( $object_type, $this->allowed_object_types(), true ) ) {
			return absint(
				$wpdb->get_var(
					$wpdb->prepare(
						'SELECT COUNT(*) FROM (SELECT 1 FROM %i WHERE object_type = %s GROUP BY object_type, object_id, object_slug, action_type, mode) t',
						$this->table_name(),
						$object_type
					)
				)
			);
		}

		return absint(
			$wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM (SELECT 1 FROM %i GROUP BY object_type, object_id, object_slug, action_type, mode) t',
					$this->table_name()
				)
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Export grouped rules up to 5,000 entries (used by Pro JSON export).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function export_all_rules() {
		$all    = array();
		$offset = 0;
		$batch  = 200;

		while ( $offset < 5000 ) {
			$chunk = $this->get_rules_summary( $batch, $offset );
			if ( empty( $chunk ) ) {
				break;
			}
			$all     = array_merge( $all, $chunk );
			$offset += $batch;
			if ( count( $chunk ) < $batch ) {
				break;
			}
		}

		return $all;
	}

	/**
	 * Return assigned term IDs (and optionally ancestors) for a product.
	 *
	 * @param int    $product_id        Product post ID.
	 * @param string $taxonomy          product_cat|product_tag.
	 * @param bool   $include_ancestors Whether parent term IDs should be included.
	 * @return array<int, int>
	 */
	public function get_product_term_ids( $product_id, $taxonomy, $include_ancestors = true ) {
		$terms = wp_get_post_terms( absint( $product_id ), $taxonomy, array( 'fields' => 'ids' ) );
		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return array();
		}

		$ids = array_map( 'absint', $terms );
		if ( $include_ancestors && is_taxonomy_hierarchical( $taxonomy ) ) {
			foreach ( $ids as $term_id ) {
				$ancestors = get_ancestors( $term_id, $taxonomy, 'taxonomy' );
				if ( is_array( $ancestors ) ) {
					foreach ( $ancestors as $ancestor_id ) {
						$ids[] = absint( $ancestor_id );
					}
				}
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Expand restricted term IDs with child terms for hierarchical taxonomies.
	 *
	 * @param array<int, int> $term_ids         Parent restricted term IDs.
	 * @param string          $taxonomy         Taxonomy name.
	 * @param bool            $include_children Whether to expand child terms.
	 * @return array<int, int>
	 */
	public function expand_term_ids( $term_ids, $taxonomy, $include_children = true ) {
		$expanded = array_map( 'absint', $term_ids );
		if ( $include_children && is_taxonomy_hierarchical( $taxonomy ) ) {
			foreach ( $term_ids as $tid ) {
				$children = get_term_children( absint( $tid ), $taxonomy );
				if ( ! is_wp_error( $children ) && is_array( $children ) ) {
					foreach ( $children as $cid ) {
						$expanded[] = absint( $cid );
					}
				}
			}
		}
		return array_values( array_unique( array_filter( $expanded ) ) );
	}

	/**
	 * Map term IDs to term_taxonomy_ids for indexed wp_term_relationships subqueries.
	 *
	 * @param array<int, int> $term_ids Term IDs.
	 * @param string          $taxonomy Taxonomy slug.
	 * @return array<int, int>
	 */
	public function get_term_taxonomy_ids( $term_ids, $taxonomy ) {
		global $wpdb;

		$term_ids = array_values( array_unique( array_filter( array_map( 'absint', $term_ids ) ) ) );
		if ( empty( $term_ids ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $term_ids ), '%d' ) );
		$args         = array_merge( array( $wpdb->term_taxonomy, $taxonomy ), $term_ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tt_ids = $wpdb->get_col( $wpdb->prepare( "SELECT term_taxonomy_id FROM %i WHERE taxonomy = %s AND term_id IN ({$placeholders})", $args ) );

		return is_array( $tt_ids ) ? array_values( array_map( 'absint', $tt_ids ) ) : array();
	}

	/**
	 * Delete all stored rules for a product when permanently deleted from WordPress.
	 *
	 * @param int $post_id Deleted post ID.
	 * @return void
	 */
	public function delete_rules_for_product( $post_id ) {
		global $wpdb;

		$post_id = absint( $post_id );
		if ( 0 === $post_id ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$this->table_name(),
			array(
				'object_type' => 'product',
				'object_id'   => $post_id,
			),
			array( '%s', '%d' )
		);

		$this->bump_cache_version();
	}

	/**
	 * Delete all stored rules for a deleted term.
	 *
	 * @param int    $term_id  Deleted term ID.
	 * @param string $taxonomy Taxonomy name.
	 * @return void
	 */
	public function delete_rules_for_term( $term_id, $taxonomy ) {
		global $wpdb;

		if ( ! in_array( $taxonomy, array( 'product_cat', 'product_tag' ), true ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$this->table_name(),
			array(
				'object_type' => $taxonomy,
				'object_id'   => absint( $term_id ),
			),
			array( '%s', '%d' )
		);

		$this->bump_cache_version();
	}

	/**
	 * Sanitize list of role keys preserving internal sentinel tokens.
	 *
	 * @param array<int, string> $roles Raw role strings.
	 * @return array<int, string>
	 */
	public function sanitize_role_list( $roles ) {
		if ( ! is_array( $roles ) ) {
			return array();
		}

		$clean = array();
		foreach ( $roles as $role ) {
			$role = (string) $role;
			if ( in_array( $role, array( self::ROLE_GUEST, self::ROLE_LOGGED_IN ), true ) ) {
				$clean[] = $role;
			} else {
				$key = sanitize_key( $role );
				if ( '' !== $key ) {
					$clean[] = $key;
				}
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Normalize DB rows into a single rule shape.
	 *
	 * @param array<int, array<string, string>>|null $rows Raw rows.
	 * @return array{mode: string, roles: array<int, string>}
	 */
	private function normalize_rows_to_rule( $rows ) {
		if ( empty( $rows ) || ! is_array( $rows ) ) {
			return array(
				'mode'  => 'inherit',
				'roles' => array(),
			);
		}

		$mode  = (string) $rows[0]['mode'];
		$roles = array();
		foreach ( $rows as $row ) {
			if ( self::ROLE_ALL !== $row['role_key'] ) {
				$roles[] = (string) $row['role_key'];
			}
		}

		return array(
			'mode'  => $mode,
			'roles' => array_values( array_unique( $roles ) ),
		);
	}
}
