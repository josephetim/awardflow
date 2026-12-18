<?php
/**
 * Client IP address handling.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Support;

/**
 * Reads the visitor's IP address and turns it into a salted hash.
 *
 * The raw address is never stored. Only REMOTE_ADDR is trusted, because
 * forwarding headers can be set by anyone. Sites behind a proxy can supply
 * the real address with the `awardflow_client_ip` filter.
 */
final class ClientIp {

	/**
	 * The visitor's IP address, or an empty string if unknown (for example on the command line).
	 */
	public static function address(): string {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * Filters the visitor's IP address, for sites behind a trusted proxy.
		 *
		 * @param string $address IP address from REMOTE_ADDR.
		 */
		$address = (string) apply_filters( 'awardflow_client_ip', $address );

		return false !== filter_var( $address, FILTER_VALIDATE_IP ) ? $address : '';
	}

	/**
	 * A salted SHA-256 hash of the visitor's address, or null if it is unknown.
	 *
	 * The salt comes from the site's secret keys, so the hash can't be reversed
	 * by trying every possible address without them.
	 */
	public static function hash(): ?string {
		$address = self::address();

		return '' === $address ? null : hash_hmac( 'sha256', $address, wp_salt( 'nonce' ) . 'awardflow' );
	}
}
