<?php
/**
 * Allowed entry status changes.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Domain;

use AwardFlow\PostTypes\EntryStatus;

/**
 * Which stage an entry may move to from each stage.
 */
final class EntryStatusTransitions {

	/**
	 * Allowed next statuses, keyed by the current one.
	 *
	 * @return array<string, list<EntryStatus>>
	 */
	public static function map(): array {
		return array(
			EntryStatus::Submitted->value  => array( EntryStatus::Eligible, EntryStatus::Ineligible, EntryStatus::Withdrawn ),
			EntryStatus::Eligible->value   => array( EntryStatus::Ineligible, EntryStatus::Shortlist, EntryStatus::Withdrawn ),
			EntryStatus::Ineligible->value => array( EntryStatus::Eligible, EntryStatus::Withdrawn ),
			EntryStatus::Shortlist->value  => array( EntryStatus::Eligible, EntryStatus::Winner, EntryStatus::Withdrawn ),
			EntryStatus::Winner->value     => array( EntryStatus::Shortlist ),
			EntryStatus::Withdrawn->value  => array( EntryStatus::Submitted ),
		);
	}

	/**
	 * The statuses an entry may move to next.
	 *
	 * @param EntryStatus $from Current status.
	 * @return list<EntryStatus>
	 */
	public static function next( EntryStatus $from ): array {
		return self::map()[ $from->value ];
	}

	/**
	 * Whether an entry may move from one status to another.
	 *
	 * @param EntryStatus $from Current status.
	 * @param EntryStatus $to   New status.
	 */
	public static function allowed( EntryStatus $from, EntryStatus $to ): bool {
		return in_array( $to, self::next( $from ), true );
	}

	/**
	 * Whether the change needs a written reason. Marking an entry ineligible
	 * always does, so the nominee can be told why.
	 *
	 * @param EntryStatus $to New status.
	 */
	public static function needs_reason( EntryStatus $to ): bool {
		return EntryStatus::Ineligible === $to;
	}
}
