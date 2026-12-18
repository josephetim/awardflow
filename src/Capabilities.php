<?php
/**
 * Capabilities and the scoring permission rule.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow;

use AwardFlow\PostTypes\PostType;
use AwardFlow\Repository\AssignmentRepository;

/**
 * Names every capability and decides who may score an entry.
 */
final class Capabilities {

	public const MANAGE_AWARDS  = 'awardflow_manage_awards';
	public const REVIEW_ENTRIES = 'awardflow_review_entries';
	public const ASSIGN_JUDGES  = 'awardflow_assign_judges';
	public const JUDGE_ENTRIES  = 'awardflow_judge_entries';
	public const VIEW_RESULTS   = 'awardflow_view_results';
	public const EXPORT_RESULTS = 'awardflow_export_results';

	/**
	 * Meta capability: may this user score this entry? Check it with the entry ID,
	 * for example `current_user_can( Capabilities::SCORE_ENTRY, $entry_id )`.
	 */
	public const SCORE_ENTRY = 'awardflow_score_entry';

	/**
	 * Every primitive capability the plugin adds.
	 */
	public const ALL = array(
		self::MANAGE_AWARDS,
		self::REVIEW_ENTRIES,
		self::ASSIGN_JUDGES,
		self::JUDGE_ENTRIES,
		self::VIEW_RESULTS,
		self::EXPORT_RESULTS,
	);

	/**
	 * Sets the assignment lookup.
	 *
	 * @param AssignmentRepository $assignments Judge assignments.
	 */
	public function __construct( private readonly AssignmentRepository $assignments ) {}

	/**
	 * Maps `awardflow_score_entry` to the capabilities a user really needs.
	 *
	 * A user may score an entry only if they can judge and hold an assignment to
	 * that entry that is not conflicted. Anything else maps to `do_not_allow`,
	 * which even a multisite super admin can't override.
	 *
	 * Whether scores are still editable (not yet submitted, judging window open)
	 * is a separate question answered by the scoring service, so that callers can
	 * tell "not allowed" (403) apart from "not now" (409).
	 *
	 * @param string[] $caps    Primitive capabilities mapped so far.
	 * @param string   $cap     Capability being checked.
	 * @param int      $user_id User being checked.
	 * @param mixed[]  $args    Extra arguments. For awardflow_score_entry, the entry ID.
	 * @return string[]
	 */
	public function map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
		if ( self::SCORE_ENTRY !== $cap ) {
			return $caps;
		}

		$entry_id = isset( $args[0] ) && is_numeric( $args[0] ) ? (int) $args[0] : 0;

		if ( $user_id <= 0 || $entry_id <= 0 || PostType::Entry->value !== get_post_type( $entry_id ) ) {
			return array( 'do_not_allow' );
		}

		if ( ! $this->assignments->has_active_assignment( $entry_id, $user_id ) ) {
			return array( 'do_not_allow' );
		}

		return array( self::JUDGE_ENTRIES );
	}
}
