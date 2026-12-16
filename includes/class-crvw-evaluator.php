<?php

/**
 * Deterministic rule evaluation engine with human-readable match diagnostics.
 *
 * @package CleanRoleVisibility
 */
defined( 'ABSPATH' ) || exit;
class CRVW_Evaluator {
    /**
     * @var CRVW_Repository
     */
    private $repository;

    /**
     * @var array<string, mixed>
     */
    private $settings;

    /**
     * @param CRVW_Repository      $repository Rule storage.
     * @param array<string, mixed> $settings   Plugin settings.
     */
    public function __construct( $repository, $settings ) {
        $this->repository = $repository;
        $this->settings = $settings;
    }

    /**
     * Resolve effective role keys for the current visitor (or a simulated single role).
     *
     * @param string|null $simulated_role Optional single role key for admin diagnostics.
     * @return array<int, string>
     */
    public function get_effective_roles( $simulated_role = null ) {
        if ( null !== $simulated_role ) {
            if ( CRVW_Repository::ROLE_GUEST === $simulated_role ) {
                return array(CRVW_Repository::ROLE_GUEST);
            }
            if ( CRVW_Repository::ROLE_LOGGED_IN === $simulated_role ) {
                return array(CRVW_Repository::ROLE_LOGGED_IN);
            }
            return array(CRVW_Repository::ROLE_LOGGED_IN, sanitize_key( $simulated_role ));
        }
        if ( !is_user_logged_in() ) {
            return array(CRVW_Repository::ROLE_GUEST);
        }
        $user = wp_get_current_user();
        $roles = array(CRVW_Repository::ROLE_LOGGED_IN);
        if ( $user && !empty( $user->roles ) && is_array( $user->roles ) ) {
            foreach ( $user->roles as $role ) {
                $roles[] = sanitize_key( $role );
            }
        }
        return array_values( array_unique( $roles ) );
    }

    /**
     * Whether the active user is exempt from visibility rules (Admins / Shop Managers).
     *
     * @param string|null $simulated_role Simulated role key or null for active user.
     * @return bool
     */
    public function is_exempt( $simulated_role = null ) {
        if ( empty( $this->settings['exempt_managers'] ) ) {
            return false;
        }
        if ( null !== $simulated_role ) {
            return in_array( $simulated_role, array('administrator', 'shop_manager'), true );
        }
        return is_user_logged_in() && current_user_can( 'manage_woocommerce' );
    }

    /**
     * Evaluate a single normalized rule against a set of effective roles.
     *
     * Returns:
     * - 'restricted' when the rule blocks access/display.
     * - 'allowed'    when the rule explicitly permits access/display.
     * - 'none'       when mode is 'inherit' (no decision).
     *
     * @param array{mode: string, roles: array<int, string>} $rule            Normalized rule.
     * @param array<int, string>                             $effective_roles Active role keys.
     * @return string restricted|allowed|none
     */
    public function match_rule( $rule, $effective_roles ) {
        $mode = ( isset( $rule['mode'] ) ? (string) $rule['mode'] : 'inherit' );
        $roles = ( isset( $rule['roles'] ) && is_array( $rule['roles'] ) ? $rule['roles'] : array() );
        if ( 'allow' === $mode ) {
            return 'allowed';
        }
        if ( 'hide' === $mode && !empty( $roles ) ) {
            $intersect = array_intersect( $effective_roles, $roles );
            return ( !empty( $intersect ) ? 'restricted' : 'allowed' );
        }
        if ( 'show' === $mode && !empty( $roles ) ) {
            $intersect = array_intersect( $effective_roles, $roles );
            return ( !empty( $intersect ) ? 'allowed' : 'restricted' );
        }
        return 'none';
    }

    /**
     * Evaluate whether a product is restricted for a given action_type.
     *
     * Precedence:
     * 1. Store manager exemption (if enabled).
     * 2. Direct per-product rule (allow / hide / show overrides category & tag rules).
     * 3. Category & tag rules when $include_taxonomies is true (Pro): restrictive wins.
     * 4. Default: visible / allowed.
     *
     * @param int         $product_id         Product ID.
     * @param string      $action_type        hide_catalog|hide_price|hide_cart.
     * @param bool        $include_taxonomies Whether to inspect product_cat and product_tag rules.
     * @param string|null $simulated_role     Optional single role key for testing.
     * @return array{restricted: bool, reason: string, source: string}
     */
    public function evaluate_product(
        $product_id,
        $action_type = 'hide_catalog',
        $include_taxonomies = false,
        $simulated_role = null
    ) {
        $product_id = absint( $product_id );
        if ( 0 === $product_id ) {
            return array(
                'restricted' => false,
                'reason'     => 'Invalid product ID (default allow).',
                'source'     => 'default',
            );
        }
        if ( $this->is_exempt( $simulated_role ) ) {
            return array(
                'restricted' => false,
                'reason'     => 'Exempt administrator or shop manager.',
                'source'     => 'exemption',
            );
        }
        $effective_roles = $this->get_effective_roles( $simulated_role );
        $product_rule = $this->repository->get_object_rule( 'product', $product_id, $action_type );
        $product_match = $this->match_rule( $product_rule, $effective_roles );
        if ( 'restricted' === $product_match ) {
            return array(
                'restricted' => true,
                'reason'     => sprintf( 'Direct product rule (%s: %s).', $product_rule['mode'], implode( ', ', $product_rule['roles'] ) ),
                'source'     => 'product',
            );
        }
        if ( 'allowed' === $product_match ) {
            return array(
                'restricted' => false,
                'reason'     => ( 'allow' === $product_rule['mode'] ? 'Direct product override (always visible).' : sprintf( 'Allowed by direct product rule (%s: %s).', $product_rule['mode'], implode( ', ', $product_rule['roles'] ) ) ),
                'source'     => 'product',
            );
        }
        return array(
            'restricted' => false,
            'reason'     => 'No restricting rule matched (default visible).',
            'source'     => 'default',
        );
    }

    /**
     * Convenience boolean wrapper checking if a product should be hidden in the catalog.
     *
     * @param int         $product_id     Product ID.
     * @param string|null $simulated_role Optional simulated role.
     * @return bool
     */
    public function is_product_hidden( $product_id, $simulated_role = null ) {
        $include_tax = false;
        $decision = $this->evaluate_product(
            $product_id,
            'hide_catalog',
            $include_tax,
            $simulated_role
        );
        return $decision['restricted'];
    }

    /**
     * Return all restricted term IDs for a taxonomy and effective role set (expanded to children if configured).
     *
     * @param string      $taxonomy       product_cat|product_tag.
     * @param string      $action_type    hide_catalog|hide_price|hide_cart.
     * @param string|null $simulated_role Optional simulated role.
     * @return array<int, int>
     */
    public function get_restricted_term_ids( $taxonomy, $action_type = 'hide_catalog', $simulated_role = null ) {
        if ( $this->is_exempt( $simulated_role ) ) {
            return array();
        }
        $all_rules = $this->repository->get_all_rules_by_id( $taxonomy, $action_type );
        if ( empty( $all_rules ) ) {
            return array();
        }
        $effective_roles = $this->get_effective_roles( $simulated_role );
        $matched = array();
        foreach ( $all_rules as $term_id => $rule ) {
            if ( 'restricted' === $this->match_rule( $rule, $effective_roles ) ) {
                $matched[] = absint( $term_id );
            }
        }
        if ( empty( $matched ) ) {
            return array();
        }
        return $this->repository->expand_term_ids( $matched, $taxonomy, !empty( $this->settings['include_child_terms'] ) );
    }

    /**
     * Evaluate whether a payment gateway or shipping method slug is restricted.
     * Supports matching exact shipping instance IDs (e.g. 'flat_rate:3') as well as base method IDs ('flat_rate').
     *
     * @param string      $object_type    payment_gateway|shipping_method.
     * @param string      $slug           Method ID or instance ID.
     * @param string|null $simulated_role Optional simulated role.
     * @return bool
     */
    public function is_method_hidden( $object_type, $slug, $simulated_role = null ) {
        if ( $this->is_exempt( $simulated_role ) ) {
            return false;
        }
        $all_rules = $this->repository->get_all_rules_by_slug( $object_type );
        if ( empty( $all_rules ) ) {
            return false;
        }
        $effective_roles = $this->get_effective_roles( $simulated_role );
        if ( isset( $all_rules[$slug] ) ) {
            return 'restricted' === $this->match_rule( $all_rules[$slug], $effective_roles );
        }
        if ( false !== strpos( $slug, ':' ) ) {
            $base = strtok( $slug, ':' );
            if ( isset( $all_rules[$base] ) ) {
                return 'restricted' === $this->match_rule( $all_rules[$base], $effective_roles );
            }
        }
        return false;
    }

}
