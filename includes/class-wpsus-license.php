<?php
/**
 * Licence wrapper: Free by default, ready for a paid Pro plan later.
 *
 * Every Pro check goes through WPSUS_License::can(). The default state is the
 * Free plan with no Pro features. A licence provider (for example the Freemius
 * SDK in a later build) changes the state with the wpsus_license_state filter.
 *
 * This class makes no network calls. It never blocks form submission or sync.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_License {

	const PLAN_FREE   = 'free';
	const PLAN_PRO    = 'pro';
	const PLAN_AGENCY = 'agency';

	/**
	 * Plans accepted from the state filter.
	 *
	 * @return string[]
	 */
	public static function plans() {
		return array( self::PLAN_FREE, self::PLAN_PRO, self::PLAN_AGENCY );
	}

	/**
	 * Default Pro feature slugs. Kept in line with the Pro table in
	 * docs/project/13-freemium-strategy.md. A filter can add more.
	 *
	 * @return string[]
	 */
	public static function default_pro_features() {
		return array(
			'oauth_one_click',
			'two_way_sync',
			'entries_page',
			'multi_destination',
			'woocommerce_sync',
			'conditional_logic',
			'extra_providers',
			'sheet_tools_advanced',
			'log_export',
			'priority_support',
		);
	}

	/**
	 * Pro feature slugs that need a Pro plan.
	 *
	 * @return string[]
	 */
	public static function pro_features() {
		$default  = self::default_pro_features();
		$features = apply_filters( 'wpsus_license_pro_features', $default );
		if ( ! is_array( $features ) ) {
			return $default;
		}

		$out = array();
		foreach ( $features as $feature ) {
			if ( ! is_scalar( $feature ) ) {
				continue;
			}
			$feature = sanitize_key( (string) $feature );
			if ( '' !== $feature && ! in_array( $feature, $out, true ) ) {
				$out[] = $feature;
			}
		}
		return $out;
	}

	/**
	 * Whether a feature slug is a Pro feature.
	 *
	 * @param string $feature Feature slug.
	 * @return bool
	 */
	public static function is_pro_feature( $feature ) {
		$feature = sanitize_key( (string) $feature );
		return '' !== $feature && in_array( $feature, self::pro_features(), true );
	}

	/**
	 * Default licence state: Free plan, no Pro features.
	 *
	 * @return array{plan:string,is_pro:bool,features:string[],expires_at:int,source:string}
	 */
	public static function default_state() {
		return array(
			'plan'       => self::PLAN_FREE,
			'is_pro'     => false,
			'features'   => array(),
			'expires_at' => 0,
			'source'     => 'free',
		);
	}

	/**
	 * Current licence state. Filtered and cleaned. Never throws.
	 *
	 * @return array{plan:string,is_pro:bool,features:string[],expires_at:int,source:string}
	 */
	public static function get_state() {
		// is_pro is left out of the input so a filter can change only the plan.
		$input = self::default_state();
		unset( $input['is_pro'] );

		$filtered = apply_filters( 'wpsus_license_state', $input );
		if ( ! is_array( $filtered ) ) {
			$filtered = array();
		}

		$plan = isset( $filtered['plan'] ) && is_scalar( $filtered['plan'] ) ? sanitize_key( (string) $filtered['plan'] ) : self::PLAN_FREE;
		if ( ! in_array( $plan, self::plans(), true ) ) {
			$plan = self::PLAN_FREE;
		}

		$expires_at = isset( $filtered['expires_at'] ) && is_scalar( $filtered['expires_at'] ) ? absint( $filtered['expires_at'] ) : 0;
		$expired    = $expires_at > 0 && $expires_at <= time();

		if ( isset( $filtered['is_pro'] ) ) {
			$is_pro = (bool) $filtered['is_pro'];
		} else {
			$is_pro = self::PLAN_FREE !== $plan;
		}
		$is_pro = $is_pro && self::PLAN_FREE !== $plan && ! $expired;

		$features = array();
		if ( $is_pro && isset( $filtered['features'] ) && is_array( $filtered['features'] ) ) {
			$allowed = self::pro_features();
			foreach ( $filtered['features'] as $feature ) {
				if ( ! is_scalar( $feature ) ) {
					continue;
				}
				$feature = sanitize_key( (string) $feature );
				if ( '' !== $feature && in_array( $feature, $allowed, true ) && ! in_array( $feature, $features, true ) ) {
					$features[] = $feature;
				}
			}
		}

		$source = isset( $filtered['source'] ) && is_scalar( $filtered['source'] ) ? sanitize_key( (string) $filtered['source'] ) : '';

		return array(
			'plan'       => $is_pro ? $plan : self::PLAN_FREE,
			'is_pro'     => $is_pro,
			'features'   => $features,
			'expires_at' => $expires_at,
			'source'     => $source,
		);
	}

	/**
	 * Current plan slug: free, pro, or agency. An expired licence reads as free.
	 *
	 * @return string
	 */
	public static function plan() {
		$state = self::get_state();
		return (string) $state['plan'];
	}

	/**
	 * Whether a paid plan is active.
	 *
	 * @return bool
	 */
	public static function is_pro() {
		$state = self::get_state();
		return ! empty( $state['is_pro'] );
	}

	/**
	 * Enabled Pro features. Empty with a Pro plan means all Pro features.
	 *
	 * @return string[]
	 */
	public static function features() {
		$state = self::get_state();
		return (array) $state['features'];
	}

	/**
	 * Whether a feature is allowed on this site.
	 *
	 * Free features always return true. A Pro feature needs an active paid plan;
	 * when the plan lists single features, the feature must be in that list.
	 *
	 * @param string $feature Feature slug.
	 * @return bool
	 */
	public static function can( $feature ) {
		$feature = sanitize_key( (string) $feature );
		$state   = self::get_state();

		if ( '' === $feature || ! self::is_pro_feature( $feature ) ) {
			$allowed = true;
		} else {
			$allowed = ! empty( $state['is_pro'] )
				&& ( empty( $state['features'] ) || in_array( $feature, $state['features'], true ) );
		}

		return (bool) apply_filters( 'wpsus_license_can', $allowed, $feature, $state );
	}
}
