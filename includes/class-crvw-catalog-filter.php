<?php

/**
 * Enforces catalog visibility via indexed SQL NOT EXISTS subqueries,
 * direct URL handling, cart protection, and WooCommerce REST / Store API filtering.
 *
 * @package CleanRoleVisibility
 */
defined( 'ABSPATH' ) || exit;
class CRVW_Catalog_Filter {
    /**
     * @var CRVW_Repository
     */
    private $repository;

    /**
     * @var CRVW_Evaluator
     */
    private $evaluator;

    /**
     * @var array<string, mixed>
     */
    private $settings;

    /**
     * @param CRVW_Repository      $repository Rule storage.
     * @param CRVW_Evaluator       $evaluator  Decision engine.
     * @param array<string, mixed> $settings   Plugin settings.
     */
    public function __construct( $repository, $evaluator, $settings ) {
        $this->repository = $repository;
        $this->evaluator = $evaluator;
        $this->settings = $settings;
    }

    /**
     * Register WordPress & WooCommerce frontend filtering hooks.
     *
     * @return void
     */
    public function register() {
        add_filter(
            'posts_where',
            array($this, 'filter_posts_where'),
            20,
            2
        );
        add_filter(
            'woocommerce_product_is_visible',
            array($this, 'filter_product_is_visible'),
            20,
            2
        );
        add_filter( 'template_redirect', array($this, 'handle_direct_product_access'), 5 );
        if ( !empty( $this->settings['block_direct_cart'] ) ) {
            add_filter(
                'woocommerce_is_purchasable',
                array($this, 'filter_is_purchasable'),
                20,
                2
            );
            add_filter(
                'woocommerce_variation_is_purchasable',
                array($this, 'filter_is_purchasable'),
                20,
                2
            );
            add_filter(
                'woocommerce_add_to_cart_validation',
                array($this, 'validate_add_to_cart'),
                20,
                3
            );
        }
        if ( !empty( $this->settings['filter_rest_api'] ) ) {
            add_filter(
                'woocommerce_rest_prepare_product_object',
                array($this, 'filter_rest_product'),
                20,
                2
            );
            add_filter(
                'rest_request_after_callbacks',
                array($this, 'filter_store_api_response'),
                20,
                3
            );
        }
        // Keep WooCommerce shortcode / block related-product caches separated per visitor role hash.
        add_filter( 'woocommerce_get_product_subcategories_cache_key', array($this, 'append_role_cache_key') );
        add_filter( 'woocommerce_shortcode_products_query', array($this, 'tag_product_query'), 20 );
        // Cleanup rules when a product or taxonomy term is removed.
        add_action( 'deleted_post', array($this->repository, 'delete_rules_for_product') );
        add_action(
            'delete_term',
            array($this, 'on_delete_term'),
            10,
            3
        );
    }

    /**
     * Mark WooCommerce shortcode product queries so posts_where filters them reliably.
     *
     * @param array<string, mixed> $query_args WP_Query arguments.
     * @return array<string, mixed>
     */
    public function tag_product_query( $query_args ) {
        $query_args['crvw_filter_products'] = true;
        return $query_args;
    }

    /**
     * Append current effective role fingerprint to transient keys.
     *
     * @param string $key Existing cache key.
     * @return string
     */
    public function append_role_cache_key( $key ) {
        if ( $this->evaluator->is_exempt() ) {
            return $key . '_crvw_mgr';
        }
        $roles = $this->evaluator->get_effective_roles();
        sort( $roles );
        return $key . '_crvw_' . md5( implode( '|', $roles ) . '|' . $this->repository->get_cache_version() );
    }

    /**
     * Add indexed NOT EXISTS conditions to product queries instead of unbounded post__not_in lists.
     *
     * @param string   $where Existing SQL WHERE clause.
     * @param WP_Query $query Active query object.
     * @return string
     */
    public function filter_posts_where( $where, $query ) {
        if ( !$this->should_filter_query( $query ) ) {
            return $where;
        }
        if ( $this->evaluator->is_exempt() ) {
            return $where;
        }
        $has_product_rules = $this->repository->has_any_rules( 'product', 'hide_catalog' );
        $restricted_tt_ids = array();
        if ( !$has_product_rules && empty( $restricted_tt_ids ) ) {
            return $where;
        }
        global $wpdb;
        $table = $this->repository->table_name();
        $posts_table = $wpdb->posts;
        $roles = $this->evaluator->get_effective_roles();
        $role_holders = implode( ',', array_fill( 0, count( $roles ), '%s' ) );
        $clauses = array();
        // Only $wpdb->posts and generated %s/%d placeholder lists are interpolated; all values go through prepare().
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        if ( $has_product_rules ) {
            // Direct 'hide' rule matches one of visitor's roles.
            $hide_args = array_merge( array($table), $roles );
            $clauses[] = $wpdb->prepare( "NOT EXISTS (\r\n\t\t\t\t\tSELECT 1 FROM %i crvw_h\r\n\t\t\t\t\tWHERE crvw_h.object_type = 'product'\r\n\t\t\t\t\t  AND crvw_h.action_type = 'hide_catalog'\r\n\t\t\t\t\t  AND crvw_h.object_id = {$posts_table}.ID\r\n\t\t\t\t\t  AND crvw_h.mode = 'hide'\r\n\t\t\t\t\t  AND crvw_h.role_key IN ({$role_holders})\r\n\t\t\t\t)", $hide_args );
            // Direct 'show' rule exists on product, and visitor has none of the allowed roles.
            $show_args = array_merge( array($table, $table), $roles );
            $clauses[] = $wpdb->prepare( "NOT (\r\n\t\t\t\t\tEXISTS (\r\n\t\t\t\t\t\tSELECT 1 FROM %i crvw_s1\r\n\t\t\t\t\t\tWHERE crvw_s1.object_type = 'product'\r\n\t\t\t\t\t\t  AND crvw_s1.action_type = 'hide_catalog'\r\n\t\t\t\t\t\t  AND crvw_s1.object_id = {$posts_table}.ID\r\n\t\t\t\t\t\t  AND crvw_s1.mode = 'show'\r\n\t\t\t\t\t)\r\n\t\t\t\t\tAND NOT EXISTS (\r\n\t\t\t\t\t\tSELECT 1 FROM %i crvw_s2\r\n\t\t\t\t\t\tWHERE crvw_s2.object_type = 'product'\r\n\t\t\t\t\t\t  AND crvw_s2.action_type = 'hide_catalog'\r\n\t\t\t\t\t\t  AND crvw_s2.object_id = {$posts_table}.ID\r\n\t\t\t\t\t\t  AND crvw_s2.mode = 'show'\r\n\t\t\t\t\t\t  AND crvw_s2.role_key IN ({$role_holders})\r\n\t\t\t\t\t)\r\n\t\t\t\t)", $show_args );
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        if ( !empty( $clauses ) ) {
            $where .= ' AND ' . implode( ' AND ', $clauses );
        }
        return $where;
    }

    /**
     * Hide products from direct WooCommerce visibility checks (related, upsells, cross-sells).
     *
     * @param bool $visible    Current visibility status.
     * @param int  $product_id Product ID.
     * @return bool
     */
    public function filter_product_is_visible( $visible, $product_id ) {
        if ( !$visible || is_admin() && !wp_doing_ajax() ) {
            return $visible;
        }
        return !$this->evaluator->is_product_hidden( $product_id );
    }

    /**
     * Prevent hidden products (and their variations) from being purchased via direct links.
     *
     * @param bool       $purchasable Current status.
     * @param WC_Product $product     Product or variation object.
     * @return bool
     */
    public function filter_is_purchasable( $purchasable, $product ) {
        if ( !$purchasable || !is_object( $product ) || is_admin() && !wp_doing_ajax() ) {
            return $purchasable;
        }
        $product_id = ( method_exists( $product, 'is_type' ) && $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id() );
        return !$this->evaluator->is_product_hidden( $product_id );
    }

    /**
     * Block direct ?add-to-cart=ID requests for restricted products.
     *
     * @param bool $passed     Validation result so far.
     * @param int  $product_id Product ID being added.
     * @param int  $quantity   Requested quantity.
     * @return bool
     */
    public function validate_add_to_cart( $passed, $product_id, $quantity ) {
        unset($quantity);
        if ( !$passed ) {
            return false;
        }
        if ( $this->evaluator->is_product_hidden( $product_id ) ) {
            wc_add_notice( esc_html__( 'This product is not available for your account.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ), 'error' );
            return false;
        }
        return true;
    }

    /**
     * Enforce configured direct-URL behavior (404 / login / shop / custom internal URL) on single product pages.
     *
     * @return void
     */
    public function handle_direct_product_access() {
        if ( is_admin() || !is_singular( 'product' ) ) {
            return;
        }
        $product_id = get_queried_object_id();
        if ( !$product_id || !$this->evaluator->is_product_hidden( $product_id ) ) {
            return;
        }
        $this->execute_restricted_response( get_permalink( $product_id ) );
    }

    /**
     * Execute the configured restricted-access response (shared with Pro archive protection).
     *
     * @param string $requested_url Original requested permalink for safe login return.
     * @return void
     */
    public function execute_restricted_response( $requested_url = '' ) {
        $action = ( isset( $this->settings['direct_access_action'] ) ? (string) $this->settings['direct_access_action'] : '404' );
        if ( 'login' === $action ) {
            $account_url = ( function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : wp_login_url() );
            $target = ( $account_url ? $account_url : wp_login_url() );
            if ( !empty( $requested_url ) ) {
                $safe_return = wp_validate_redirect( $requested_url, '' );
                if ( '' !== $safe_return ) {
                    $target = add_query_arg( 'redirect_to', rawurlencode( $safe_return ), $target );
                }
            }
            wp_safe_redirect( $target, 302 );
            exit;
        }
        if ( 'shop' === $action && function_exists( 'wc_get_page_permalink' ) ) {
            $shop_url = wc_get_page_permalink( 'shop' );
            if ( $shop_url ) {
                wp_safe_redirect( $shop_url, 302 );
                exit;
            }
        }
        if ( 'custom' === $action && !empty( $this->settings['custom_redirect_url'] ) ) {
            $custom = wp_validate_redirect( (string) $this->settings['custom_redirect_url'], home_url( '/' ) );
            wp_safe_redirect( $custom, 302 );
            exit;
        }
        // Default: clean HTTP 404.
        global $wp_query;
        if ( $wp_query ) {
            $wp_query->set_404();
        }
        status_header( 404 );
        nocache_headers();
        $template = get_query_template( '404' );
        if ( $template ) {
            include $template;
        } else {
            wp_die( esc_html__( 'Page not found.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ), esc_html__( '404 Not Found', 'ffurduj-catalog-controls-by-role-for-woocommerce' ), array(
                'response' => 404,
            ) );
        }
        exit;
    }

    /**
     * Block direct WooCommerce REST API single-product fetch for hidden items.
     *
     * @param WP_REST_Response $response REST response.
     * @param WC_Product       $product  Product object.
     * @return WP_REST_Response|WP_Error
     */
    public function filter_rest_product( $response, $product ) {
        if ( $this->evaluator->is_exempt() || !is_object( $product ) ) {
            return $response;
        }
        if ( $this->evaluator->is_product_hidden( $product->get_id() ) ) {
            return new WP_Error('crvw_product_restricted', __( 'Sorry, this product is not accessible for your user role.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ), array(
                'status' => 404,
            ));
        }
        return $response;
    }

    /**
     * Ensure WooCommerce Store API (/wc/store/.../products) does not return hidden products to blocks.
     *
     * @param WP_REST_Response|WP_Error $response Response object.
     * @param array<string, mixed>      $handler  Matched route handler.
     * @param WP_REST_Request           $request  Request object.
     * @return WP_REST_Response|WP_Error
     */
    public function filter_store_api_response( $response, $handler, $request ) {
        unset($handler);
        if ( is_wp_error( $response ) || !$response instanceof WP_REST_Response || $this->evaluator->is_exempt() ) {
            return $response;
        }
        $route = ( method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '' );
        if ( !preg_match( '#/wc/store/(?:v\\d+/)?products(?:/\\d+)?/?$#', $route ) ) {
            return $response;
        }
        $data = $response->get_data();
        if ( !is_array( $data ) ) {
            return $response;
        }
        // Single Store API product response.
        if ( isset( $data['id'] ) && is_numeric( $data['id'] ) ) {
            if ( $this->evaluator->is_product_hidden( absint( $data['id'] ) ) ) {
                return new WP_Error('crvw_product_restricted', __( 'Product not found.', 'ffurduj-catalog-controls-by-role-for-woocommerce' ), array(
                    'status' => 404,
                ));
            }
            return $response;
        }
        // Collection Store API response.
        $filtered = array();
        foreach ( $data as $item ) {
            if ( is_array( $item ) && isset( $item['id'] ) && $this->evaluator->is_product_hidden( absint( $item['id'] ) ) ) {
                continue;
            }
            $filtered[] = $item;
        }
        $response->set_data( $filtered );
        return $response;
    }

    /**
     * Hook bridge for WordPress delete_term signature.
     *
     * @param int    $term_id  Term ID.
     * @param int    $tt_id    Term taxonomy ID.
     * @param string $taxonomy Taxonomy name.
     * @return void
     */
    public function on_delete_term( $term_id, $tt_id, $taxonomy ) {
        unset($tt_id);
        $this->repository->delete_rules_for_term( $term_id, $taxonomy );
    }

    /**
     * Determine whether a WP_Query targets frontend WooCommerce products.
     *
     * @param WP_Query $query Query instance.
     * @return bool
     */
    private function should_filter_query( $query ) {
        if ( !$query instanceof WP_Query ) {
            return false;
        }
        if ( $query->get( 'crvw_bypass' ) ) {
            return false;
        }
        // Never filter WP Admin listing screens (except frontend AJAX / REST Store API calls).
        if ( is_admin() && !wp_doing_ajax() ) {
            return false;
        }
        // Single product requests are handled explicitly by handle_direct_product_access() for clean redirects.
        if ( $query->is_main_query() && $query->is_singular( 'product' ) ) {
            return false;
        }
        if ( $query->get( 'crvw_filter_products' ) ) {
            return true;
        }
        $post_type = $query->get( 'post_type' );
        if ( 'product' === $post_type || is_array( $post_type ) && in_array( 'product', $post_type, true ) ) {
            return true;
        }
        if ( $query->is_search() && empty( $post_type ) ) {
            return true;
        }
        if ( $query->is_tax( array('product_cat', 'product_tag') ) ) {
            return true;
        }
        return false;
    }

    /**
     * Collect restricted term_taxonomy_ids across product_cat and product_tag for Pro SQL filtering.
     *
     * @return array<int, int>
     */
    private function get_all_restricted_tt_ids() {
        $tt_ids = array();
        foreach ( array('product_cat', 'product_tag') as $taxonomy ) {
            $term_ids = $this->evaluator->get_restricted_term_ids( $taxonomy, 'hide_catalog' );
            if ( !empty( $term_ids ) ) {
                $tt_ids = array_merge( $tt_ids, $this->repository->get_term_taxonomy_ids( $term_ids, $taxonomy ) );
            }
        }
        return array_values( array_unique( $tt_ids ) );
    }

}
