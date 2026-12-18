<?php
/**
 * Outcome of a nomination.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Service;

/**
 * What happened to a nomination, in a form the form handler and the REST API can both use.
 */
final class NominationResult {

	public const CREATED      = 'created';
	public const INVALID      = 'invalid';
	public const CLOSED       = 'closed';
	public const DUPLICATE    = 'duplicate';
	public const RATE_LIMITED = 'rate_limited';
	public const SPAM         = 'spam';
	public const FAILED       = 'failed';

	/**
	 * Creates a result.
	 *
	 * @param string                $outcome  One of the constants above.
	 * @param int                   $entry_id New entry ID, or 0.
	 * @param array<string, string> $errors   Messages for the visitor, keyed by field name, or "form" for the whole form.
	 */
	private function __construct(
		public readonly string $outcome,
		public readonly int $entry_id = 0,
		public readonly array $errors = array(),
	) {}

	/**
	 * The nomination was stored.
	 *
	 * @param int $entry_id New entry ID.
	 */
	public static function created( int $entry_id ): self {
		return new self( self::CREATED, $entry_id );
	}

	/**
	 * The nomination was refused.
	 *
	 * @param string                $outcome Why.
	 * @param array<string, string> $errors  Messages, keyed by field name or "form".
	 */
	public static function refused( string $outcome, array $errors = array() ): self {
		return new self( $outcome, 0, $errors );
	}

	/**
	 * Whether the nomination was stored.
	 */
	public function is_created(): bool {
		return self::CREATED === $this->outcome;
	}
}
