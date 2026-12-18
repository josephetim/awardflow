<?php
/**
 * Fixed-window rate limiting.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Service;

/**
 * Counts attempts per key in a fixed time window, using transients.
 *
 * Transients use the object cache when there is one, and the options table
 * otherwise. Two requests at the same instant can both read the same count,
 * so the limit can be exceeded by a request or two. That is acceptable for
 * stopping floods, which is all this is for.
 */
final class RateLimiter {

	/**
	 * Records an attempt and says whether it is within the limit.
	 *
	 * @param string $bucket Name of the limit, such as nomination.
	 * @param string $key    Who is making the attempt, such as a hashed IP address.
	 * @param int    $limit  Attempts allowed per window.
	 * @param int    $window Window length in seconds.
	 * @return bool False if the limit has already been reached.
	 */
	public function attempt( string $bucket, string $key, int $limit, int $window ): bool {
		$name  = 'awardflow_rl_' . md5( $bucket . '|' . $key );
		$state = get_transient( $name );
		$now   = time();

		if ( ! is_array( $state ) || ! isset( $state['count'], $state['reset'] ) || (int) $state['reset'] <= $now ) {
			$state = array(
				'count' => 0,
				'reset' => $now + $window,
			);
		}

		if ( (int) $state['count'] >= $limit ) {
			return false;
		}

		$state['count'] = (int) $state['count'] + 1;
		set_transient( $name, $state, max( 1, (int) $state['reset'] - $now ) );

		return true;
	}
}
