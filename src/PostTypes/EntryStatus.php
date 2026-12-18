<?php
/**
 * Entry status names.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\PostTypes;

/**
 * Every post status the plugin registers.
 *
 * Names can have at most 20 characters, because that is the size of the
 * `post_status` column in WordPress. Unlike post types, WordPress does not
 * report a status name that is too long.
 */
enum EntryStatus: string {

	case Submitted  = 'awardflow_submitted';
	case Eligible   = 'awardflow_eligible';
	case Ineligible = 'awardflow_ineligible';
	case Shortlist  = 'awardflow_shortlist';
	case Winner     = 'awardflow_winner';
	case Withdrawn  = 'awardflow_withdrawn';

	/**
	 * Whether judges may score an entry in this status: only once it is eligible, and until results are final.
	 */
	public function is_judgeable(): bool {
		return self::Eligible === $this || self::Shortlist === $this;
	}
}
