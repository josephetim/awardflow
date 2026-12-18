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
}
