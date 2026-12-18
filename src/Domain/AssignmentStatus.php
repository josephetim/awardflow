<?php
/**
 * Assignment states.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Domain;

/**
 * The states of a judge's assignment to an entry, as stored in the database.
 */
enum AssignmentStatus: string {

	case Assigned   = 'assigned';
	case Conflicted = 'conflicted';
	case Submitted  = 'submitted';
	case Reopened   = 'reopened';

	/**
	 * Whether the judge can still save scores: the assignment is neither conflicted nor submitted.
	 */
	public function is_open(): bool {
		return self::Assigned === $this || self::Reopened === $this;
	}
}
