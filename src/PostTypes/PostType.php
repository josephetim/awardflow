<?php
/**
 * Post type names.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\PostTypes;

/**
 * Every post type the plugin registers.
 *
 * Names can have at most 20 characters, because that is the size of the
 * `post_type` column in WordPress.
 */
enum PostType: string {

	case Category = 'awardflow_category';
	case Entry    = 'awardflow_entry';
}
