<?php
/**
 * Audit logging.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Audit;

use AwardFlow\Repository\AuditRepository;
use AwardFlow\Support\ClientIp;

/**
 * Records important actions, such as status changes.
 *
 * Context holds IDs and codes only, never names, emails or free text. Values
 * that are not integers, booleans or short codes are dropped, so a careless
 * caller can't put personal data in the log.
 */
final class AuditLogger {

	public const ENTRY_CREATED        = 'entry.created';
	public const ENTRY_STATUS_CHANGED = 'entry.status_changed';

	/**
	 * Sets the storage.
	 *
	 * @param AuditRepository $repository Audit log storage.
	 */
	public function __construct( private readonly AuditRepository $repository ) {}

	/**
	 * Records an action by the current user, or by a visitor if nobody is logged in.
	 *
	 * @param string                              $action      What happened.
	 * @param string                              $object_type Kind of object.
	 * @param int                                 $object_id   ID of the object.
	 * @param array<string, int|bool|string|null> $context     IDs and codes.
	 */
	public function log( string $action, string $object_type, int $object_id, array $context = array() ): void {
		$user = get_current_user_id();

		$this->repository->insert(
			$user > 0 ? $user : null,
			$action,
			$object_type,
			$object_id,
			(string) wp_json_encode( self::safe_context( $context ) ),
			ClientIp::hash()
		);
	}

	/**
	 * Keeps integers, booleans, nulls and codes: short strings of lowercase letters, digits, dots, dashes and underscores.
	 *
	 * @param array<string, mixed> $context Context to clean.
	 * @return array<string, int|bool|string|null>
	 */
	public static function safe_context( array $context ): array {
		$safe = array();

		foreach ( $context as $key => $value ) {
			if ( is_int( $value ) || is_bool( $value ) || null === $value ) {
				$safe[ $key ] = $value;
			} elseif ( is_string( $value ) && 1 === preg_match( '/^[a-z0-9_.-]{1,64}$/', $value ) ) {
				$safe[ $key ] = $value;
			}
		}

		return $safe;
	}
}
