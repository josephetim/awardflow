<?php
/**
 * Entry status changes.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Service;

use AwardFlow\Audit\AuditLogger;
use AwardFlow\Capabilities;
use AwardFlow\Domain\EntryStatusTransitions;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\PostTypes\PostType;
use WP_Error;

/**
 * The only way an entry's status changes: checks permission, the allowed
 * transitions and the reason, then logs the change and fires a hook.
 */
final class EntryStatusService {

	/**
	 * Post meta key for the reason an entry was marked ineligible.
	 */
	public const REASON_META = 'awardflow_status_reason';

	public const MAX_REASON_LENGTH = 1000;

	/**
	 * Sets the dependencies.
	 *
	 * @param AuditLogger $audit Audit log.
	 */
	public function __construct( private readonly AuditLogger $audit ) {}

	/**
	 * Moves an entry to a new status on behalf of the current user.
	 *
	 * @param int         $entry_id Entry post ID.
	 * @param EntryStatus $to       New status.
	 * @param string      $reason   Why, required when marking ineligible.
	 * @return true|WP_Error
	 */
	public function change( int $entry_id, EntryStatus $to, string $reason = '' ): bool|WP_Error {
		$post = $entry_id > 0 ? get_post( $entry_id ) : null;

		if ( $entry_id < 1 || null === $post || PostType::Entry->value !== $post->post_type ) {
			return new WP_Error( 'awardflow_entry_not_found', __( 'Entry not found.', 'awardflow' ), array( 'status' => 404 ) );
		}

		if ( ! current_user_can( Capabilities::REVIEW_ENTRIES ) ) {
			return new WP_Error( 'awardflow_forbidden', __( 'You are not allowed to change entry statuses.', 'awardflow' ), array( 'status' => 403 ) );
		}

		$from = EntryStatus::tryFrom( $post->post_status );

		if ( null === $from || ! EntryStatusTransitions::allowed( $from, $to ) ) {
			return new WP_Error(
				'awardflow_invalid_transition',
				sprintf(
					/* translators: 1: current status, 2: requested status. */
					__( 'An entry cannot move from %1$s to %2$s.', 'awardflow' ),
					null === $from ? $post->post_status : self::label( $from ),
					self::label( $to )
				),
				array( 'status' => 409 )
			);
		}

		$reason = trim( sanitize_textarea_field( $reason ) );

		if ( EntryStatusTransitions::needs_reason( $to ) && '' === $reason ) {
			return new WP_Error( 'awardflow_reason_required', __( 'Give a reason for marking the entry ineligible.', 'awardflow' ), array( 'status' => 400 ) );
		}

		if ( mb_strlen( $reason ) > self::MAX_REASON_LENGTH ) {
			return new WP_Error(
				'awardflow_reason_too_long',
				/* translators: %d: maximum number of characters. */
				sprintf( __( 'The reason must be %d characters or fewer.', 'awardflow' ), self::MAX_REASON_LENGTH ),
				array( 'status' => 400 )
			);
		}

		$updated = wp_update_post(
			array(
				'ID'          => $entry_id,
				'post_status' => $to->value,
			),
			true
		);

		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		if ( '' !== $reason ) {
			update_post_meta( $entry_id, self::REASON_META, $reason );
		} else {
			delete_post_meta( $entry_id, self::REASON_META );
		}

		// The reason is free text, so only whether there was one goes in the log.
		$this->audit->log(
			AuditLogger::ENTRY_STATUS_CHANGED,
			'entry',
			$entry_id,
			array(
				'from'       => $from->value,
				'to'         => $to->value,
				'has_reason' => '' !== $reason,
			)
		);

		/**
		 * Fires after an entry's status changes.
		 *
		 * @param int         $entry_id Entry post ID.
		 * @param EntryStatus $to       New status.
		 * @param EntryStatus $from     Previous status.
		 */
		do_action( 'awardflow_entry_status_changed', $entry_id, $to, $from );

		return true;
	}

	/**
	 * The translated name of a status.
	 *
	 * @param EntryStatus $status Status.
	 */
	public static function label( EntryStatus $status ): string {
		return match ( $status ) {
			EntryStatus::Submitted  => __( 'Submitted', 'awardflow' ),
			EntryStatus::Eligible   => __( 'Eligible', 'awardflow' ),
			EntryStatus::Ineligible => __( 'Ineligible', 'awardflow' ),
			EntryStatus::Shortlist  => __( 'Shortlisted', 'awardflow' ),
			EntryStatus::Winner     => __( 'Winner', 'awardflow' ),
			EntryStatus::Withdrawn  => __( 'Withdrawn', 'awardflow' ),
		};
	}
}
