<?php
/**
 * Smart Insights Impact Calculator Class
 *
 * Converts a detected signal (or a correlated story) into an absolute business
 * impact: how many visitors the leak costs per analysis window, and - when a
 * WooCommerce order history is readable - the revenue exposure behind them.
 *
 * The engine ranks "largest leak first": a 50% drop on a 100-session page loses
 * 50 visitors, while a 10% drop on a 10,000-session page loses 1,000. Relative
 * percentages alone would invert that order, so `users_lost` is the primary
 * ranking key and the classic 0-100 priority score stays untouched for backward
 * compatibility.
 *
 * Everything here is deterministic and explainable: every number is a documented
 * arithmetic step over stored aggregate metrics, never an estimate produced by a
 * model. When the inputs for a basis are missing the calculator returns null and
 * the insight keeps rendering through the classic card path.
 *
 * @package opti-behavior
 * @since   1.3.8
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Smart Insights Impact Calculator Class.
 *
 * @since 1.3.8
 */
class Opti_Behavior_Smart_Insights_Impact_Calculator {

	/**
	 * Impact payload schema version.
	 */
	const SCHEMA_VERSION = 1;

	/**
	 * Maximum cause attributions persisted per impact payload.
	 */
	const MAX_CAUSE_ATTRIBUTIONS = 6;

	/**
	 * Option holding the manually configured value of one conversion.
	 *
	 * Shape: `array( 'amount' => float, 'currency' => string )`.
	 */
	const CONVERSION_VALUE_OPTION = 'opti_behavior_smart_insights_conversion_value';

	/**
	 * Revenue source identifier for the manually configured conversion value.
	 */
	const REVENUE_SOURCE_MANUAL = 'manual_conversion_value';

	/**
	 * Version of the money rule. Rule 1 priced every lost visitor of any funnel,
	 * form or page at one site-wide WooCommerce order (a 3-page reading funnel
	 * showed "$2,686 at risk"). A stored revenue block of an older rule is never
	 * shown again: see current_revenue().
	 */
	const REVENUE_RULE = 2;

	/**
	 * WooCommerce orders needed over the period before an average order is
	 * trusted as a value (filter `opti_behavior_smart_insights_revenue_min_orders`).
	 */
	const MIN_ORDERS = 20;

	/**
	 * Basis identifiers, ordered from most to least specific.
	 */
	const BASIS_FUNNEL_DROPOFF   = 'funnel_dropoff';
	const BASIS_FORM_ABANDONMENT = 'form_abandonment';
	const BASIS_ERROR_IMPACT     = 'error_impact';
	const BASIS_CONVERSION_GAP   = 'conversion_gap';
	const BASIS_ENGAGEMENT_GAP   = 'engagement_gap';
	const BASIS_FRICTION         = 'friction';

	/**
	 * Observations: they describe a change, nothing is lost (OPT-515 D2).
	 */
	const NO_LOSS_SIGNALS = array( 'traffic_spike_observation' );

	/**
	 * Page signals priced on the one gap they describe (OPT-530): a bounce card
	 * counts the bounce gap, never the conversion or scroll gap of the page,
	 * which gave every card of a page story the same figure. `engagement` =
	 * widest engagement gap, without the conversion gap. Not measurable = no
	 * figure.
	 */
	const OWN_GAP_SIGNALS = array(
		'basic_bounce_alert'              => 'bounce',
		'high_exit_rate_page'             => 'exit',
		'low_scroll_depth_important_page' => 'scroll',
		'high_traffic_low_engagement'     => 'engagement',
		// OPT-1627: a source card compares bounce only; "8 conversions lost"
		// was priced on a conversion gap the card never measured.
		'low_quality_traffic_source'      => 'bounce',
	);

	/**
	 * Metric keys that hold the size of the population an insight was measured
	 * on, most specific first. Pro site-wide rows carry no `sessions` key of
	 * their own on older builds: their population is the two error cohorts.
	 */
	const SAMPLE_KEYS = array( 'sessions', 'starts', 'entries', 'pageviews', 'segment_sessions', 'returning_sessions', 'click_sessions', 'recordings' );

	/**
	 * Visits (sessions, form starts, funnel entries…) an insight was measured on.
	 *
	 * One definition for the generator's observation gate and the weekly brief,
	 * so "Observation on N sessions" always names the sample the gate used.
	 *
	 * @param array $insight Insight (or a bare metrics array).
	 * @return int 0 when the volume is unknown.
	 */
	public static function sample_size( $insight ) {
		$metrics = isset( $insight['metrics'] ) && is_array( $insight['metrics'] ) ? $insight['metrics'] : ( is_array( $insight ) ? $insight : array() );
		foreach ( self::SAMPLE_KEYS as $key ) {
			if ( isset( $metrics[ $key ] ) && is_numeric( $metrics[ $key ] ) && (int) $metrics[ $key ] > 0 ) {
				return (int) $metrics[ $key ];
			}
		}
		$cohorts = ( isset( $metrics['error_cohort_sessions'] ) && is_numeric( $metrics['error_cohort_sessions'] ) ? (int) $metrics['error_cohort_sessions'] : 0 )
			+ ( isset( $metrics['non_error_cohort_sessions'] ) && is_numeric( $metrics['non_error_cohort_sessions'] ) ? (int) $metrics['non_error_cohort_sessions'] : 0 );
		if ( $cohorts > 0 ) {
			return $cohorts;
		}

		return 0;
	}

	/**
	 * Memoized revenue context per date-range key.
	 *
	 * @var array
	 */
	private $revenue_context_cache = array();

	/**
	 * Purchase-funnel answers per funnel id (one query per funnel per request).
	 *
	 * @var array
	 */
	private $purchase_funnel_cache = array();

	/**
	 * Absolute impact: losing this share of all the site's visits (x 100)
	 * scores 100. See absolute_impact_score().
	 */
	const ABSOLUTE_IMPACT_FACTOR = 400;

	/**
	 * Absolute impact score of a loss against every visit of the site in the
	 * range. Pure.
	 *
	 * @param float $users_lost    Visits lost.
	 * @param int   $site_sessions Site visits in the range.
	 * @param float $factor        Factor (ABSOLUTE_IMPACT_FACTOR).
	 * @return int|null 0-100, null when the site total is unknown.
	 */
	public static function absolute_impact_score( $users_lost, $site_sessions, $factor = self::ABSOLUTE_IMPACT_FACTOR ) {
		$site_sessions = (int) $site_sessions;
		if ( $site_sessions <= 0 ) {
			return null;
		}

		return (int) round( min( 100, max( 0, (float) $users_lost ) / $site_sessions * (float) $factor ) );
	}

	/**
	 * Attach impact payloads to a correlated candidate batch.
	 *
	 * The candidate order is preserved on purpose: the correlator already sorted
	 * story primaries before their children so the generator can resolve
	 * `parent_insight_id` after persistence. Ranking is expressed through the
	 * stored `impact_rank` / `impact_score` fields, not through array order.
	 *
	 * @param array $candidates Candidate records (`insight`, `metrics`, `baselines`).
	 * @param array $date_range Generation date range.
	 * @param array $args       Generation args.
	 * @return array
	 */
	public function apply_to_candidates( $candidates, $date_range = array(), $args = array() ) {
		if ( empty( $candidates ) || ! is_array( $candidates ) ) {
			return is_array( $candidates ) ? $candidates : array();
		}

		$candidates = array_values( $candidates );
		$date_range = is_array( $date_range ) ? $date_range : array();
		$args       = is_array( $args ) ? $args : array();

		$impacts        = array();
		$max_users_lost = 0.0;

		foreach ( $candidates as $index => $candidate ) {
			if ( empty( $candidate['insight'] ) || ! is_array( $candidate['insight'] ) ) {
				continue;
			}

			$impact = $this->calculate_impact(
				$candidate['insight'],
				array(
					'metrics'    => isset( $candidate['metrics'] ) && is_array( $candidate['metrics'] ) ? $candidate['metrics'] : array(),
					'baselines'  => isset( $candidate['baselines'] ) && is_array( $candidate['baselines'] ) ? $candidate['baselines'] : array(),
					'date_range' => $date_range,
					'args'       => $args,
				)
			);

			if ( empty( $impact ) ) {
				continue;
			}

			$impacts[ $index ] = $impact;
		}

		$impacts = self::drop_repeated_child_impacts( $candidates, $impacts );
		foreach ( $impacts as $impact ) {
			$max_users_lost = max( $max_users_lost, (float) $impact['users_lost'] );
		}

		if ( empty( $impacts ) ) {
			return $candidates;
		}

		$ranking = $impacts;
		uasort(
			$ranking,
			function ( $left, $right ) {
				if ( (float) $left['users_lost'] === (float) $right['users_lost'] ) {
					return (float) $right['revenue']['amount'] <=> (float) $left['revenue']['amount'];
				}

				return (float) $right['users_lost'] <=> (float) $left['users_lost'];
			}
		);

		// Relative (share of the batch's biggest leak) blended with absolute
		// (share of ALL the site's visits in the range): the biggest leak of a
		// quiet site is no longer 100 by construction.
		$site_sessions = isset( $args['site_sessions'] ) ? max( 0, (int) $args['site_sessions'] ) : 0;
		/**
		 * Absolute impact factor: impact_absolute = users_lost / site sessions x factor
		 * (400 = losing 25 % of all the site's visits scores 100).
		 *
		 * @param float $factor Factor.
		 */
		$absolute_factor = (float) apply_filters( 'opti_behavior_smart_insights_absolute_impact_factor', self::ABSOLUTE_IMPACT_FACTOR );

		$rank = 0;
		foreach ( array_keys( $ranking ) as $index ) {
			++$rank;
			$lost     = (float) $impacts[ $index ]['users_lost'];
			$relative = $max_users_lost > 0 ? (int) round( min( 100, ( $lost / $max_users_lost ) * 100 ) ) : 0;
			$absolute = self::absolute_impact_score( $lost, $site_sessions, $absolute_factor );
			$impacts[ $index ]['impact_rank']           = $rank;
			$impacts[ $index ]['impact_relative']       = $relative;
			$impacts[ $index ]['impact_absolute']       = $absolute;
			$impacts[ $index ]['impact_score']          = null === $absolute ? $relative : (int) round( 0.5 * $relative + 0.5 * $absolute );
			$impacts[ $index ]['batch_peak_users_lost'] = (int) round( $max_users_lost );
			$impacts[ $index ]['site_sessions']         = $site_sessions;
		}

		foreach ( $impacts as $index => $impact ) {
			$insight = $candidates[ $index ]['insight'];

			$insight['impact']           = $impact;
			$insight['scores']           = isset( $insight['scores'] ) && is_array( $insight['scores'] ) ? $insight['scores'] : array();
			$insight['scores']['impact'] = array(
				'users_lost'        => (int) $impact['users_lost'],
				'impact_score'      => (int) $impact['impact_score'],
				'impact_rank'       => (int) $impact['impact_rank'],
				'basis'             => $impact['basis'],
				'revenue_available' => ! empty( $impact['revenue']['available'] ),
			);

			$insight = $this->apply_evidence_confidence( $insight );

			$candidates[ $index ]['insight'] = $insight;
		}

		return $candidates;
	}

	/**
	 * Drop the loss of a story child that only repeats its primary's loss.
	 *
	 * Same basis and same figure = the child priced the primary's gap, not its
	 * own: it gets no figure rather than the parent's (OPT-530).
	 *
	 * @param array $candidates Candidate records (`story_role`, `story_scope_key`).
	 * @param array $impacts    Impact payloads keyed by candidate index.
	 * @return array Impacts without the repeated child figures.
	 */
	public static function drop_repeated_child_impacts( $candidates, $impacts ) {
		$primaries = array();
		foreach ( $impacts as $index => $impact ) {
			$candidate = isset( $candidates[ $index ] ) && is_array( $candidates[ $index ] ) ? $candidates[ $index ] : array();
			if ( isset( $candidate['story_role'], $candidate['story_scope_key'] ) && 'primary' === $candidate['story_role'] && '' !== (string) $candidate['story_scope_key'] ) {
				$primaries[ (string) $candidate['story_scope_key'] ] = $impact;
			}
		}

		foreach ( $impacts as $index => $impact ) {
			$candidate = isset( $candidates[ $index ] ) && is_array( $candidates[ $index ] ) ? $candidates[ $index ] : array();
			if ( ! isset( $candidate['story_role'], $candidate['story_scope_key'] ) || 'child' !== $candidate['story_role'] ) {
				continue;
			}

			$key = (string) $candidate['story_scope_key'];
			if ( isset( $primaries[ $key ] )
				&& (int) $primaries[ $key ]['users_lost'] === (int) $impact['users_lost']
				&& (string) $primaries[ $key ]['basis'] === (string) $impact['basis'] ) {
				unset( $impacts[ $index ] );
			}
		}

		return $impacts;
	}

	/**
	 * Calculate the impact payload for a single insight.
	 *
	 * @param array $insight Insight payload.
	 * @param array $context Optional context (`metrics`, `baselines`, `date_range`, `args`).
	 * @return array|null Impact payload, or null when no basis is measurable.
	 */
	public function calculate_impact( $insight, $context = array() ) {
		if ( ! is_array( $insight ) ) {
			return null;
		}

		$context = is_array( $context ) ? $context : array();
		$basis   = $this->resolve_basis( $insight, $context );
		if ( empty( $basis ) ) {
			return null;
		}

		$users_lost = (int) round( $basis['users_lost'] );
		if ( $users_lost < 1 ) {
			return null;
		}

		$correlation = isset( $insight['correlation'] ) && is_array( $insight['correlation'] ) ? $insight['correlation'] : array();
		$revenue     = $this->calculate_revenue_exposure( $users_lost, $basis, $insight, $context );

		$impact = array(
			'version'               => self::SCHEMA_VERSION,
			'users_lost'            => $users_lost,
			'population'            => (int) round( $basis['population'] ),
			'loss_rate'             => round( (float) $basis['loss_rate'], 4 ),
			'basis'                 => $basis['basis'],
			'basis_label'           => $basis['basis_label'],
			'population_label'      => $basis['population_label'],
			'headline'              => $this->build_headline( $users_lost, $basis['basis'], isset( $insight['detection']['worst_transition'] ) && is_array( $insight['detection']['worst_transition'] ) ? $insight['detection']['worst_transition'] : array() ),
			'impact_score'          => 0,
			'impact_rank'           => 0,
			'batch_peak_users_lost' => $users_lost,
			'causes'                => $this->attribute_causes( $users_lost, $correlation ),
			'revenue'               => $revenue,
			'calculated_at'         => $this->now(),
		);

		/**
		 * Filter a calculated absolute-impact payload.
		 *
		 * @since 1.3.8
		 *
		 * @param array $impact  Impact payload.
		 * @param array $insight Insight payload.
		 * @param array $context Calculation context.
		 */
		$impact = apply_filters( 'opti_behavior_smart_insights_impact', $impact, $insight, $context );

		return is_array( $impact ) && ! empty( $impact['users_lost'] ) ? $impact : null;
	}

	/**
	 * Read the absolute users-lost value from a stored or in-flight insight.
	 *
	 * @param array $insight Insight payload.
	 * @return int|null Users lost, or null when the insight carries no impact block.
	 */
	public static function get_users_lost( $insight ) {
		if ( ! is_array( $insight ) ) {
			return null;
		}

		foreach ( array( 'impact', 'scores' ) as $bag_key ) {
			$bag = isset( $insight[ $bag_key ] ) && is_array( $insight[ $bag_key ] ) ? $insight[ $bag_key ] : array();
			if ( 'scores' === $bag_key ) {
				$bag = isset( $bag['impact'] ) && is_array( $bag['impact'] ) ? $bag['impact'] : array();
			}

			if ( isset( $bag['users_lost'] ) && is_numeric( $bag['users_lost'] ) ) {
				return (int) $bag['users_lost'];
			}
		}

		return null;
	}

	/**
	 * Read the measurable revenue exposure from a stored or in-flight insight.
	 *
	 * Only an `available` revenue block returns a number: a locked Free hint or a
	 * missing commerce source is not an amount and must never rank an insight.
	 *
	 * @since 1.3.9
	 *
	 * @param array $insight Insight payload.
	 * @return float|null Amount, or null when the insight carries no readable revenue.
	 */
	public static function get_revenue_amount( $insight ) {
		if ( ! is_array( $insight ) || empty( $insight['impact']['revenue'] ) || ! is_array( $insight['impact']['revenue'] ) ) {
			return null;
		}

		$revenue = self::current_revenue( $insight['impact']['revenue'] );
		if ( empty( $revenue['available'] ) || ! isset( $revenue['amount'] ) || ! is_numeric( $revenue['amount'] ) ) {
			return null;
		}

		return (float) $revenue['amount'];
	}

	/**
	 * Largest-leak-first comparator for two decoded insight rows.
	 *
	 * Money wins when both sides carry a measured amount: a euro figure is the
	 * number the site owner acts on. Otherwise the comparison falls back to the
	 * absolute visitor loss.
	 *
	 * The comparison is only decisive when BOTH rows carry an impact block. A
	 * mixed pair (one legacy row, one measured row) returns 0 on purpose so the
	 * caller keeps its existing priority ordering and no install regresses just
	 * because part of its history predates impact scoring.
	 *
	 * @param array $left  Left insight.
	 * @param array $right Right insight.
	 * @return int Negative when left ranks first, positive when right ranks first, 0 when undecided.
	 */
	public static function compare_by_impact( $left, $right ) {
		$left_revenue  = self::get_revenue_amount( $left );
		$right_revenue = self::get_revenue_amount( $right );

		if ( null !== $left_revenue && null !== $right_revenue && $left_revenue !== $right_revenue ) {
			return $right_revenue <=> $left_revenue;
		}

		$left_users  = self::get_users_lost( $left );
		$right_users = self::get_users_lost( $right );

		if ( null === $left_users || null === $right_users || $left_users === $right_users ) {
			return 0;
		}

		return $right_users <=> $left_users;
	}

	/**
	 * Build the translated absolute-impact headline.
	 *
	 * @param int    $users_lost Users lost.
	 * @param string $basis      Basis identifier.
	 * @return string
	 */
	public function build_headline( $users_lost, $basis = '', $step = array() ) {
		$users_lost = max( 0, (int) $users_lost );
		$formatted  = function_exists( 'number_format_i18n' ) ? number_format_i18n( $users_lost ) : (string) $users_lost;

		switch ( $basis ) {
			case self::BASIS_FUNNEL_DROPOFF:
				// The step the rule measured (worst transition), when it is known.
				if ( ! empty( $step['from_label'] ) && ! empty( $step['to_label'] ) ) {
					/* translators: 1: number of visits, 2: step name, 3: next step name. */
					return sprintf( _n( '%1$s visit left between “%2$s” and “%3$s”', '%1$s visits left between “%2$s” and “%3$s”', $users_lost, 'opti-behavior' ), $formatted, sanitize_text_field( (string) $step['from_label'] ), sanitize_text_field( (string) $step['to_label'] ) );
				}
				// Funnel entries are visits, not people: one visitor can enter twice.
				/* translators: %s: number of visits. */
				return sprintf( _n( '%s visit dropped out of this funnel', '%s visits dropped out of this funnel', $users_lost, 'opti-behavior' ), $formatted );
			case self::BASIS_FRICTION:
				/* translators: %s: number of visits. */
				return sprintf( _n( '%s visit hit rage or dead clicks', '%s visits hit rage or dead clicks', $users_lost, 'opti-behavior' ), $formatted );
			case self::BASIS_FORM_ABANDONMENT:
				/* translators: %s: number of form attempts. */
				return sprintf( _n( '%s attempt abandoned on this form', '%s attempts abandoned on this form', $users_lost, 'opti-behavior' ), $formatted );
			case self::BASIS_ERROR_IMPACT:
				/* translators: %s: number of visitors. */
				return sprintf( _n( '%s visitor hit an error here', '%s visitors hit an error here', $users_lost, 'opti-behavior' ), $formatted );
			// OB-07: a gap to a reference rate is an estimate, never a loss
			// (mobile is compared with desktop, a page with the site).
			case self::BASIS_CONVERSION_GAP:
				/* translators: %s: number of conversions. */
				return sprintf( _n( 'About %s conversion fewer than at the comparison rate (estimate)', 'About %s conversions fewer than at the comparison rate (estimate)', $users_lost, 'opti-behavior' ), $formatted );
			default:
				/* translators: %s: number of visits. */
				return sprintf( _n( 'About %s visit under the comparison (estimate)', 'About %s visits under the comparison (estimate)', $users_lost, 'opti-behavior' ), $formatted );
		}
	}

	/**
	 * Add evidence-anchored confidence points to a scored insight.
	 *
	 * Confidence rises with the number of independent corroborating probes, the
	 * sample sizes behind them, and the number of distinct signals that fired on
	 * the same scope. Uncorrelated insights are returned untouched.
	 *
	 * @param array $insight Insight payload.
	 * @return array
	 */
	public function apply_evidence_confidence( $insight ) {
		if ( ! is_array( $insight ) || empty( $insight['correlation'] ) || ! is_array( $insight['correlation'] ) ) {
			return $insight;
		}

		if ( ! class_exists( 'Opti_Behavior_Smart_Insights_Scorer' ) ) {
			return $insight;
		}

		$scorer  = new Opti_Behavior_Smart_Insights_Scorer();
		$scores  = isset( $insight['scores'] ) && is_array( $insight['scores'] ) ? $insight['scores'] : array();
		$updated = $scorer->apply_evidence_confidence( $scores, $insight['correlation'] );

		if ( is_array( $updated ) ) {
			$insight['scores'] = $updated;
		}

		return $insight;
	}

	/**
	 * Resolve the measurable loss basis for an insight.
	 *
	 * Bases are evaluated most-specific first so a funnel story is measured on
	 * its entrants rather than on the page sessions behind it.
	 *
	 * @param array $insight Insight payload.
	 * @param array $context Calculation context.
	 * @return array|null
	 */
	private function resolve_basis( $insight, $context ) {
		$metrics   = $this->collect_metric_bag( $insight, $context );
		$detection = isset( $insight['detection'] ) && is_array( $insight['detection'] ) ? $insight['detection'] : array();

		// A traffic spike loses nothing, and a signal that could not measure its
		// own loss (`impact_none`) gets no figure: pricing either on the page or
		// funnel row would repeat the number of the card it sits under (OPT-515 D2).
		$signal_id = isset( $insight['signal_id'] ) ? (string) $insight['signal_id'] : '';
		if ( ! empty( $detection['impact_none'] ) || in_array( $signal_id, self::NO_LOSS_SIGNALS, true ) ) {
			return null;
		}

		$override = $this->resolve_basis_override( $detection, $metrics );
		if ( null !== $override ) {
			return $override;
		}

		$own_gaps = self::OWN_GAP_SIGNALS;
		// A source card whose rule DID compare conversions keeps the conversion gap.
		if ( 'low_quality_traffic_source' === $signal_id && isset( $insight['detection']['reason'] ) && 'conversion_low_bounce_high' === $insight['detection']['reason'] ) {
			unset( $own_gaps[ $signal_id ] );
		}
		if ( isset( $own_gaps[ $signal_id ] ) ) {
			$sessions = $this->positive_int( $metrics, array( 'sessions', 'pageviews', 'users' ) );
			$gap      = $sessions > 0 ? $this->resolve_engagement_gap( $metrics, $own_gaps[ $signal_id ] ) : null;

			return null === $gap ? null : $this->build_basis( self::BASIS_ENGAGEMENT_GAP, $sessions, $gap / 100, $metrics );
		}

		$entries      = $this->positive_int( $metrics, array( 'entries', 'step_entries', 'funnel_entries' ) );
		$dropoff_rate = $this->percentage( $metrics, array( 'dropoff_rate', 'drop_off_rate', 'step_dropoff_rate' ) );
		if ( $entries > 0 && null !== $dropoff_rate && $dropoff_rate > 0 ) {
			return $this->build_basis( self::BASIS_FUNNEL_DROPOFF, $entries, $dropoff_rate / 100 );
		}

		$starts           = $this->positive_int( $metrics, array( 'starts', 'form_starts' ) );
		$abandonment_rate = $this->percentage( $metrics, array( 'abandonment_rate', 'form_abandonment_rate' ) );
		if ( $starts > 0 && null !== $abandonment_rate && $abandonment_rate > 0 ) {
			return $this->build_basis( self::BASIS_FORM_ABANDONMENT, $starts, $abandonment_rate / 100 );
		}

		$sessions       = $this->positive_int( $metrics, array( 'sessions', 'pageviews', 'users' ) );

		// Rage / dead clicks are priced on the visits that hit them, never on the
		// visits that had a script error (the same site-wide row carries both).
		// No friction session count (older Pro) = no loss figure at all.
		if ( isset( $insight['signal_id'] ) && 'dead_or_rage_click_signal' === $insight['signal_id'] ) {
			$friction = $this->positive_int( $metrics, array( 'friction_sessions' ) );
			if ( $friction <= 0 ) {
				return null;
			}
			$population = max( $friction, $sessions, self::sample_size( $metrics ) );

			return $this->build_basis( self::BASIS_FRICTION, $population, $friction / $population );
		}

		$error_sessions = $this->positive_int( $metrics, array( 'error_sessions', 'affected_sessions' ) );
		if ( $error_sessions > 0 ) {
			$population = $sessions > 0 ? max( $sessions, $error_sessions ) : $error_sessions;

			return $this->build_basis( self::BASIS_ERROR_IMPACT, $population, $error_sessions / $population );
		}

		if ( $sessions > 0 ) {
			$conversion_gap = $this->positive_gap(
				$this->percentage( $metrics, array( 'site_avg_conversion_rate' ) ),
				$this->percentage( $metrics, array( 'conversion_rate' ) )
			);
			if ( null !== $conversion_gap ) {
				return $this->build_basis( self::BASIS_CONVERSION_GAP, $sessions, $conversion_gap / 100 );
			}

			$engagement_gap = $this->resolve_engagement_gap( $metrics );
			if ( null !== $engagement_gap ) {
				return $this->build_basis( self::BASIS_ENGAGEMENT_GAP, $sessions, $engagement_gap / 100, $metrics );
			}
		}

		return null;
	}

	/**
	 * Honor an explicit users-lost override published by a signal or provider.
	 *
	 * Pro signals that already know their affected population can publish
	 * `detection.impact_users_lost` (plus optional `impact_population` and
	 * `impact_basis`) instead of relying on generic metric-key sniffing.
	 *
	 * @param array $detection Detection payload.
	 * @param array $metrics   Flattened metric bag.
	 * @return array|null
	 */
	private function resolve_basis_override( $detection, $metrics ) {
		if ( ! isset( $detection['impact_users_lost'] ) || ! is_numeric( $detection['impact_users_lost'] ) ) {
			return null;
		}

		$users_lost = max( 0.0, (float) $detection['impact_users_lost'] );
		if ( $users_lost < 1 ) {
			return null;
		}

		$population = isset( $detection['impact_population'] ) && is_numeric( $detection['impact_population'] )
			? max( 0, (int) $detection['impact_population'] )
			: $this->positive_int( $metrics, array( 'entries', 'starts', 'sessions', 'pageviews' ) );
		$population = $population > 0 ? max( $population, (int) ceil( $users_lost ) ) : (int) ceil( $users_lost );

		$basis = isset( $detection['impact_basis'] ) ? sanitize_key( $detection['impact_basis'] ) : self::BASIS_ENGAGEMENT_GAP;
		if ( ! in_array( $basis, $this->get_basis_ids(), true ) ) {
			$basis = self::BASIS_ENGAGEMENT_GAP;
		}

		return $this->build_basis( $basis, $population, $users_lost / $population, $metrics );
	}

	/**
	 * Pick the widest engagement deficit available for a page-like entity.
	 *
	 * @param array  $metrics Flattened metric bag.
	 * @param string $only    One gap (`bounce`, `exit`, `scroll`, `cta`), or ''
	 *                        / `engagement` for the widest one.
	 * @return float|null Percentage-point gap on the 0-100 scale.
	 */
	private function resolve_engagement_gap( $metrics, $only = '' ) {
		// Key order matters: when a signal diagnosed against a peer segment, that
		// comparison wins over the site average so the priced gap is the gap the
		// card describes.
		$candidates = array(
			'bounce' => $this->positive_gap( $this->percentage( $metrics, array( 'bounce_rate' ) ), $this->percentage( $metrics, array( 'comparison_bounce_rate', 'site_avg_bounce_rate' ) ) ),
			'exit'   => $this->positive_gap( $this->percentage( $metrics, array( 'exit_rate' ) ), $this->percentage( $metrics, array( 'comparison_exit_rate', 'site_avg_exit_rate' ) ) ),
			'scroll' => $this->positive_gap( $this->percentage( $metrics, array( 'comparison_scroll_depth', 'site_avg_scroll_depth' ) ), $this->percentage( $metrics, array( 'avg_scroll_depth' ) ) ),
			'cta'    => $this->positive_gap( $this->percentage( $metrics, array( 'comparison_cta_click_rate', 'site_avg_cta_click_rate' ) ), $this->percentage( $metrics, array( 'cta_click_rate' ) ) ),
		);

		if ( array_key_exists( $only, $candidates ) ) {
			return $candidates[ $only ];
		}

		$gap = null;
		foreach ( $candidates as $candidate ) {
			if ( null !== $candidate && ( null === $gap || $candidate > $gap ) ) {
				$gap = $candidate;
			}
		}

		return $gap;
	}

	/**
	 * Compose a normalized basis record.
	 *
	 * @param string $basis      Basis identifier.
	 * @param int    $population Denominator.
	 * @param float  $loss_rate  Loss rate on a 0-1 scale.
	 * @param array  $metrics    Optional metric bag, used to name the comparison.
	 * @return array
	 */
	private function build_basis( $basis, $population, $loss_rate, $metrics = array() ) {
		$population = max( 0, (int) $population );
		$loss_rate  = max( 0.0, min( 1.0, (float) $loss_rate ) );
		$labels     = $this->get_basis_labels();
		$label      = isset( $labels[ $basis ] ) ? $labels[ $basis ] : $labels[ self::BASIS_ENGAGEMENT_GAP ];
		$basis_label = $label['basis'];

		// Name the peer the gap was measured against so the impact line and the
		// diagnosis line on the card cannot claim different baselines.
		if ( self::BASIS_ENGAGEMENT_GAP === $basis
			&& is_array( $metrics )
			&& isset( $metrics['comparison_device'] )
			&& 'desktop' === sanitize_key( (string) $metrics['comparison_device'] )
			&& isset( $metrics['comparison_bounce_rate'] ) ) {
			$basis_label = __( 'Engagement gap vs desktop', 'opti-behavior' );
		}

		return array(
			'basis'            => $basis,
			'basis_label'      => $basis_label,
			'population_label' => $label['population'],
			'population'       => $population,
			'loss_rate'        => $loss_rate,
			'users_lost'       => $population * $loss_rate,
		);
	}

	/**
	 * Known basis identifiers.
	 *
	 * @return array
	 */
	private function get_basis_ids() {
		return array(
			self::BASIS_FUNNEL_DROPOFF,
			self::BASIS_FORM_ABANDONMENT,
			self::BASIS_ERROR_IMPACT,
			self::BASIS_CONVERSION_GAP,
			self::BASIS_ENGAGEMENT_GAP,
			self::BASIS_FRICTION,
		);
	}

	/**
	 * Translated basis labels.
	 *
	 * @return array
	 */
	private function get_basis_labels() {
		return array(
			self::BASIS_FUNNEL_DROPOFF   => array(
				'basis'      => __( 'Funnel drop-off', 'opti-behavior' ),
				'population' => __( 'Funnel entrants', 'opti-behavior' ),
			),
			self::BASIS_FORM_ABANDONMENT => array(
				'basis'      => __( 'Form abandonment', 'opti-behavior' ),
				'population' => __( 'Form starts', 'opti-behavior' ),
			),
			self::BASIS_ERROR_IMPACT     => array(
				'basis'      => __( 'Error exposure', 'opti-behavior' ),
				'population' => __( 'Sessions', 'opti-behavior' ),
			),
			self::BASIS_CONVERSION_GAP   => array(
				'basis'      => __( 'Conversion gap', 'opti-behavior' ),
				'population' => __( 'Sessions', 'opti-behavior' ),
			),
			self::BASIS_ENGAGEMENT_GAP   => array(
				'basis'      => __( 'Engagement gap', 'opti-behavior' ),
				'population' => __( 'Sessions', 'opti-behavior' ),
			),
			self::BASIS_FRICTION         => array(
				'basis'      => __( 'Rage and dead clicks', 'opti-behavior' ),
				'population' => __( 'Sessions', 'opti-behavior' ),
			),
		);
	}

	/**
	 * Split the absolute loss across the ranked correlation causes.
	 *
	 * Shares are measured overlaps, not a partition, so they can exceed 100% in
	 * total. Each attribution therefore reports its own measured slice and never
	 * pretends the causes are mutually exclusive.
	 *
	 * @param int   $users_lost  Users lost.
	 * @param array $correlation Correlation payload.
	 * @return array
	 */
	private function attribute_causes( $users_lost, $correlation ) {
		$causes = isset( $correlation['causes'] ) && is_array( $correlation['causes'] ) ? $correlation['causes'] : array();
		if ( empty( $causes ) ) {
			return array();
		}

		$attributions = array();
		foreach ( $causes as $cause ) {
			if ( ! is_array( $cause ) || ! isset( $cause['share'] ) || ! is_numeric( $cause['share'] ) ) {
				continue;
			}

			$share = max( 0.0, min( 1.0, (float) $cause['share'] ) );
			if ( $share <= 0 ) {
				continue;
			}

			$attributions[] = array(
				'probe'      => isset( $cause['probe'] ) ? sanitize_key( $cause['probe'] ) : '',
				'label'      => isset( $cause['label'] ) ? (string) $cause['label'] : '',
				'share'      => round( $share, 4 ),
				'share_pct'  => round( $share * 100, 1 ),
				'users_lost' => (int) round( $users_lost * $share ),
				'rank'       => isset( $cause['rank'] ) ? (int) $cause['rank'] : count( $attributions ) + 1,
			);

			if ( count( $attributions ) >= self::MAX_CAUSE_ATTRIBUTIONS ) {
				break;
			}
		}

		return $attributions;
	}

	/**
	 * Money at risk behind a leak — only when the leak is tied to a sale.
	 *
	 * - A funnel that ends at the checkout or the order confirmation (or that
	 *   the `opti_behavior_smart_insights_purchase_funnel` filter flags) is
	 *   valued at lost visitors x the funnel's own completion rate x the value
	 *   of one order: a lost visitor buys at the rate of an average entrant of
	 *   that funnel, not certainly.
	 * - A form abandonment is valued only with the owner's own "value of one
	 *   conversion" x the form's submit rate.
	 * - Anything else (content funnels, errors, slow pages, engagement gaps)
	 *   has no money figure: the insight shows the visitors it loses.
	 * An average WooCommerce order needs MIN_ORDERS orders over the period;
	 * below that the owner's own value is used when set, else no money.
	 *
	 * Revenue is a Pro-tier disclosure unless it comes from the owner's own
	 * value: the capability layer replaces it with a locked hint for Free.
	 *
	 * @param int   $users_lost Users lost.
	 * @param array $basis      Basis record.
	 * @param array $insight    Insight payload.
	 * @param array $context    Calculation context.
	 * @return array
	 */
	private function calculate_revenue_exposure( $users_lost, $basis, $insight, $context ) {
		$unavailable = function ( $reason ) {
			return array(
				'available' => false,
				'amount'    => 0.0,
				'currency'  => '',
				'tier'      => 'pro',
				'reason'    => $reason,
				'rule'      => self::REVENUE_RULE,
			);
		};

		$metrics = $this->collect_metric_bag( $insight, $context );
		if ( self::BASIS_FUNNEL_DROPOFF === $basis['basis'] ) {
			$funnel_id = isset( $metrics['funnel_id'] ) && is_numeric( $metrics['funnel_id'] ) ? absint( $metrics['funnel_id'] ) : 0;
			if ( ! $this->is_purchase_funnel( $funnel_id ) ) {
				return $unavailable( 'not_purchase_linked' );
			}
			$kind   = 'funnel';
			$base   = $this->positive_int( $metrics, array( 'entries', 'funnel_entries' ) );
			$done   = $this->positive_int( $metrics, array( 'completions', 'completed', 'funnel_completions' ) );
			$factor = $base > 0 ? min( 1.0, $done / $base ) : 0.0;
		} elseif ( self::BASIS_FORM_ABANDONMENT === $basis['basis'] ) {
			$kind   = 'form';
			$base   = $this->positive_int( $metrics, array( 'starts', 'form_starts' ) );
			$done   = $this->positive_int( $metrics, array( 'submits', 'submissions', 'form_submissions' ) );
			$factor = $base > 0 ? min( 1.0, $done / $base ) : 0.0;
		} else {
			return $unavailable( 'not_purchase_linked' );
		}
		if ( $factor <= 0 ) {
			return $unavailable( 'no_conversion_observed' );
		}

		$date_range = isset( $context['date_range'] ) && is_array( $context['date_range'] ) ? $context['date_range'] : array();
		$revenue    = $this->get_revenue_context( $date_range );
		$manual     = self::get_manual_conversion_value();
		$use_manual = 'form' === $kind
			|| ( 'woocommerce' === $revenue['source'] && (int) $revenue['orders_sampled'] < $this->min_orders() );
		if ( $use_manual && self::REVENUE_SOURCE_MANUAL !== $revenue['source'] ) {
			if ( empty( $manual ) ) {
				return $unavailable( 'form' === $kind ? 'no_conversion_value' : 'too_few_orders' );
			}
			$revenue = array(
				'available'           => true,
				'average_order_value' => (float) $manual['amount'],
				'currency'            => (string) $manual['currency'],
				'orders_sampled'      => 0,
				'source'              => self::REVENUE_SOURCE_MANUAL,
			);
		}
		if ( empty( $revenue['available'] ) || $revenue['average_order_value'] <= 0 ) {
			return $unavailable( 'revenue_source_unavailable' );
		}

		// A value the site owner typed in themselves is not a Pro disclosure: it
		// is their own number handed back to them, so it stays readable on Free.
		$is_manual = self::REVENUE_SOURCE_MANUAL === $revenue['source'];

		return array(
			'available'           => true,
			'amount'              => round( $users_lost * $factor * $revenue['average_order_value'], 2 ),
			'currency'            => $revenue['currency'],
			'average_order_value' => round( (float) $revenue['average_order_value'], 2 ),
			'conversion_factor'   => round( (float) $factor, 4 ),
			'orders_sampled'      => (int) $revenue['orders_sampled'],
			'source'              => $revenue['source'],
			'kind'                => $kind,
			'period_days'         => $this->period_days( $date_range ),
			'rule'                => self::REVENUE_RULE,
			'tier'                => $is_manual ? 'free' : 'pro',
		);
	}

	/**
	 * A stored or in-flight revenue block, or an unavailable block when it was
	 * computed by an older money rule (those amounts are not shown any more).
	 *
	 * @param mixed $revenue Revenue block.
	 * @return array
	 */
	public static function current_revenue( $revenue ) {
		if ( is_array( $revenue ) && ! empty( $revenue['available'] ) && isset( $revenue['rule'] ) && (int) $revenue['rule'] >= self::REVENUE_RULE ) {
			return $revenue;
		}
		if ( is_array( $revenue ) && empty( $revenue['available'] ) ) {
			return $revenue;
		}

		return array(
			'available' => false,
			'amount'    => 0.0,
			'currency'  => '',
			'tier'      => 'pro',
			'reason'    => 'revenue_rule_outdated',
			'rule'      => self::REVENUE_RULE,
		);
	}

	/**
	 * Whether a funnel ends where money changes hands: the WooCommerce checkout
	 * or its order confirmation.
	 *
	 * @param int $funnel_id Funnel id.
	 * @return bool
	 */
	private function is_purchase_funnel( $funnel_id ) {
		$funnel_id = absint( $funnel_id );
		if ( isset( $this->purchase_funnel_cache[ $funnel_id ] ) ) {
			return $this->purchase_funnel_cache[ $funnel_id ];
		}

		$steps = array();
		if ( $funnel_id > 0 ) {
			global $wpdb;
			$table  = Opti_Behavior_DB::table( 'opti_behavior_funnels' );
			$errors = $wpdb->suppress_errors( true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from $wpdb->prefix; one-row read of a plugin table, memoized per request.
			$raw = Opti_Behavior_DB::db()->get_var( $wpdb->prepare( "SELECT steps FROM {$table} WHERE id = %d", $funnel_id ) );
			$wpdb->suppress_errors( $errors );
			$decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;
			$steps   = is_array( $decoded ) ? array_values( $decoded ) : array();
		}

		$is = false;
		if ( ! empty( $steps ) ) {
			$last    = end( $steps );
			$pattern = is_array( $last ) && isset( $last['url_pattern'] ) ? strtolower( (string) $last['url_pattern'] ) : '';
			$any     = is_array( $last ) && isset( $last['match_type'] ) && 'any' === $last['match_type'];
			if ( '' !== $pattern && '*' !== $pattern && ! $any ) {
				$needles = array( 'order-received' );
				if ( function_exists( 'wc_get_page_id' ) ) {
					$checkout = (int) wc_get_page_id( 'checkout' );
					$path     = $checkout > 0 ? (string) wp_parse_url( (string) get_permalink( $checkout ), PHP_URL_PATH ) : '';
					$path     = strtolower( untrailingslashit( $path ) );
					if ( '' !== $path ) {
						$needles[] = $path;
					}
				}
				foreach ( $needles as $needle ) {
					if ( false !== strpos( $pattern, $needle ) ) {
						$is = true;
						break;
					}
				}
			}
		}

		/**
		 * Whether a funnel ends at a purchase (its drop-offs can be priced).
		 *
		 * @since 1.9.1.2
		 *
		 * @param bool  $is        Detected: last step = checkout or order confirmation.
		 * @param int   $funnel_id Funnel id.
		 * @param array $steps     Funnel steps.
		 */
		$is = (bool) apply_filters( 'opti_behavior_smart_insights_purchase_funnel', $is, $funnel_id, $steps );

		$this->purchase_funnel_cache[ $funnel_id ] = $is;

		return $is;
	}

	/**
	 * Orders needed before an average WooCommerce order is used.
	 *
	 * @return int
	 */
	private function min_orders() {
		/**
		 * Minimum number of WooCommerce orders over the period before the
		 * average order is used to price a leak.
		 *
		 * @since 1.9.1.2
		 *
		 * @param int $min Minimum orders.
		 */
		return max( 1, (int) apply_filters( 'opti_behavior_smart_insights_revenue_min_orders', self::MIN_ORDERS ) );
	}

	/**
	 * Days covered by a date range, 0 when unknown.
	 *
	 * @param array $date_range { from, to }.
	 * @return int
	 */
	private function period_days( $date_range ) {
		$from = isset( $date_range['from'] ) ? strtotime( substr( (string) $date_range['from'], 0, 10 ) ) : false;
		$to   = isset( $date_range['to'] ) ? strtotime( substr( (string) $date_range['to'], 0, 10 ) ) : false;
		if ( ! $from || ! $to || $to < $from ) {
			return 0;
		}

		return (int) round( ( $to - $from ) / DAY_IN_SECONDS ) + 1;
	}

	/**
	 * Resolve the WooCommerce revenue context for a date range.
	 *
	 * @param array $date_range Date range.
	 * @return array
	 */
	private function get_revenue_context( $date_range ) {
		$from = isset( $date_range['from'] ) ? (string) $date_range['from'] : '';
		$to   = isset( $date_range['to'] ) ? (string) $date_range['to'] : '';
		$key  = $from . '|' . $to;

		if ( isset( $this->revenue_context_cache[ $key ] ) ) {
			return $this->revenue_context_cache[ $key ];
		}

		$context = array(
			'available'           => false,
			'average_order_value' => 0.0,
			'currency'            => '',
			'orders_sampled'      => 0,
			'source'              => '',
		);

		/**
		 * Short-circuit the WooCommerce average-order-value lookup.
		 *
		 * Return an array with `average_order_value`, `currency`, and optionally
		 * `orders_sampled` / `source` to publish revenue exposure from another
		 * commerce plugin, or `false` to disable revenue entirely.
		 *
		 * @since 1.3.8
		 *
		 * @param array|false|null $pre        Pre-computed revenue context.
		 * @param array            $date_range Date range.
		 */
		$pre = apply_filters( 'opti_behavior_smart_insights_impact_revenue_context', null, $date_range );
		if ( false === $pre ) {
			$this->revenue_context_cache[ $key ] = $context;

			return $context;
		}

		if ( is_array( $pre ) && isset( $pre['average_order_value'] ) && is_numeric( $pre['average_order_value'] ) && (float) $pre['average_order_value'] > 0 ) {
			$context = array(
				'available'           => true,
				'average_order_value' => (float) $pre['average_order_value'],
				'currency'            => isset( $pre['currency'] ) ? sanitize_text_field( (string) $pre['currency'] ) : '',
				'orders_sampled'      => isset( $pre['orders_sampled'] ) ? absint( $pre['orders_sampled'] ) : 0,
				'source'              => isset( $pre['source'] ) ? sanitize_key( $pre['source'] ) : 'filter',
			);

			$this->revenue_context_cache[ $key ] = $context;

			return $context;
		}

		$woocommerce = $this->get_woocommerce_average_order_value( $from, $to );
		if ( ! empty( $woocommerce ) ) {
			$context = $woocommerce;
		} else {
			$manual = self::get_manual_conversion_value();
			if ( ! empty( $manual ) ) {
				$context = array(
					'available'           => true,
					'average_order_value' => (float) $manual['amount'],
					'currency'            => (string) $manual['currency'],
					'orders_sampled'      => 0,
					'source'              => self::REVENUE_SOURCE_MANUAL,
				);
			}
		}

		$this->revenue_context_cache[ $key ] = $context;

		return $context;
	}

	/**
	 * Read the manually configured value of one conversion.
	 *
	 * Sites without a readable order history can declare what one conversion is
	 * worth to them. The value is used exactly like a WooCommerce average order
	 * value: the existing conversion factor still decides how many of the lost
	 * visitors would plausibly have converted, so nothing is invented here.
	 *
	 * @since 1.3.9
	 *
	 * @return array|null `array( 'amount' => float, 'currency' => string )`, or null when unset.
	 */
	public static function get_manual_conversion_value() {
		$stored = get_option( self::CONVERSION_VALUE_OPTION, array() );
		if ( ! is_array( $stored ) || ! isset( $stored['amount'] ) || ! is_numeric( $stored['amount'] ) ) {
			return null;
		}

		$amount = (float) $stored['amount'];
		if ( $amount <= 0 ) {
			return null;
		}

		return array(
			'amount'   => $amount,
			'currency' => self::sanitize_currency_code( isset( $stored['currency'] ) ? $stored['currency'] : '' ),
		);
	}

	/**
	 * Normalize a free-text currency code to a 3-letter ISO-4217 style code.
	 *
	 * @since 1.3.9
	 *
	 * @param string $currency Raw currency input.
	 * @return string Sanitized code, or an empty string when unusable.
	 */
	public static function sanitize_currency_code( $currency ) {
		$code = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $currency ) );

		return 3 === strlen( $code ) ? $code : '';
	}

	/**
	 * Read the WooCommerce average order value for a date range.
	 *
	 * @param string $from Range start (Y-m-d).
	 * @param string $to   Range end (Y-m-d).
	 * @return array|null
	 */
	private function get_woocommerce_average_order_value( $from, $to ) {
		if ( ! function_exists( 'wc_get_orders' ) || ! class_exists( 'WooCommerce' ) ) {
			return null;
		}

		$query_args = array(
			'limit'    => 500,
			'status'   => array( 'wc-completed', 'wc-processing' ),
			'type'     => 'shop_order',
			'return'   => 'objects',
			'orderby'  => 'date',
			'order'    => 'DESC',
			'paginate' => false,
		);

		if ( '' !== $from && '' !== $to ) {
			$query_args['date_created'] = $from . '...' . $to;
		}

		try {
			$orders = wc_get_orders( $query_args );
		} catch ( Exception $e ) {
			return null;
		}

		if ( empty( $orders ) || ! is_array( $orders ) ) {
			return null;
		}

		$total = 0.0;
		$count = 0;
		foreach ( $orders as $order ) {
			if ( ! is_object( $order ) || ! is_callable( array( $order, 'get_total' ) ) ) {
				continue;
			}

			$order_total = (float) $order->get_total();
			if ( $order_total <= 0 ) {
				continue;
			}

			$total += $order_total;
			++$count;
		}

		if ( $count < 1 ) {
			return null;
		}

		return array(
			'available'           => true,
			'average_order_value' => $total / $count,
			'currency'            => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'orders_sampled'      => $count,
			'source'              => 'woocommerce',
		);
	}

	/**
	 * Flatten the metric sources an insight can expose.
	 *
	 * @param array $insight Insight payload.
	 * @param array $context Calculation context.
	 * @return array
	 */
	private function collect_metric_bag( $insight, $context ) {
		$bag = array();

		foreach ( array( 'baselines', 'metrics' ) as $context_key ) {
			if ( isset( $context[ $context_key ] ) && is_array( $context[ $context_key ] ) ) {
				$bag = array_merge( $bag, $context[ $context_key ] );
			}
		}

		$insight_metrics = isset( $insight['metrics'] ) && is_array( $insight['metrics'] ) ? $insight['metrics'] : array();
		$bag             = array_merge( $bag, $insight_metrics );

		foreach ( array( 'signal_metrics', 'baseline' ) as $nested_key ) {
			if ( isset( $insight_metrics[ $nested_key ] ) && is_array( $insight_metrics[ $nested_key ] ) ) {
				$bag = array_merge( $bag, $insight_metrics[ $nested_key ] );
			}
		}

		// A signal that diagnosed against a peer segment (mobile vs desktop)
		// publishes what it compared against. Pricing the story against the site
		// average instead would put two different baselines on the same card.
		$detection = isset( $insight['detection'] ) && is_array( $insight['detection'] ) ? $insight['detection'] : array();
		foreach ( array( 'comparison_bounce_rate', 'comparison_scroll_depth', 'comparison_exit_rate', 'comparison_cta_click_rate' ) as $comparison_key ) {
			if ( isset( $detection[ $comparison_key ] ) && is_numeric( $detection[ $comparison_key ] ) ) {
				$bag[ $comparison_key ] = $detection[ $comparison_key ];
			}
		}
		if ( ! empty( $detection['comparison_device'] ) && is_string( $detection['comparison_device'] ) ) {
			$bag['comparison_device'] = sanitize_key( $detection['comparison_device'] );
		}

		return $bag;
	}

	/**
	 * First positive integer found under any of the given keys.
	 *
	 * @param array $bag  Metric bag.
	 * @param array $keys Candidate keys.
	 * @return int
	 */
	private function positive_int( $bag, $keys ) {
		foreach ( (array) $keys as $key ) {
			if ( isset( $bag[ $key ] ) && is_numeric( $bag[ $key ] ) && (int) $bag[ $key ] > 0 ) {
				return (int) $bag[ $key ];
			}
		}

		return 0;
	}

	/**
	 * First usable percentage found under any of the given keys.
	 *
	 * @param array $bag  Metric bag.
	 * @param array $keys Candidate keys.
	 * @return float|null
	 */
	private function percentage( $bag, $keys ) {
		foreach ( (array) $keys as $key ) {
			if ( isset( $bag[ $key ] ) && null !== $bag[ $key ] && is_numeric( $bag[ $key ] ) ) {
				return (float) $bag[ $key ];
			}
		}

		return null;
	}

	/**
	 * Positive difference between two percentages, or null.
	 *
	 * @param float|null $left  Left value.
	 * @param float|null $right Right value.
	 * @return float|null
	 */
	private function positive_gap( $left, $right ) {
		if ( null === $left || null === $right ) {
			return null;
		}

		$gap = (float) $left - (float) $right;

		return $gap > 0 ? $gap : null;
	}

	/**
	 * Current site time, tolerating CLI bootstraps.
	 *
	 * @return string
	 */
	private function now() {
		return function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );
	}
}
