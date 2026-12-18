<?php
/**
 * Nomination emails.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Service;

use AwardFlow\Repository\EntryRepository;
use AwardFlow\Settings;

/**
 * Sends a confirmation to the nominator and a notification to awards managers.
 *
 * The manager notification holds no personal details, only a link to the
 * entry, because email is often forwarded and stored outside the site.
 */
final class Notifier {

	public const NOMINATOR_CONFIRMATION = 'nominator_confirmation';
	public const MANAGER_NOTIFICATION   = 'manager_notification';

	/**
	 * Sets the dependencies.
	 *
	 * @param EntryRepository $entries Entry storage.
	 * @param Mailer          $mailer  Email sending.
	 */
	public function __construct( private readonly EntryRepository $entries, private readonly Mailer $mailer ) {}

	/**
	 * Sends both emails for a new nomination. Hooked to `awardflow_nomination_created`.
	 *
	 * @param int $entry_id    New entry ID.
	 * @param int $category_id Category post ID.
	 */
	public function nomination_created( int $entry_id, int $category_id ): void {
		$entry = $this->entries->find( $entry_id );

		if ( null === $entry ) {
			return;
		}

		$category = (string) get_the_title( $category_id );

		$this->mailer->send(
			self::NOMINATOR_CONFIRMATION,
			array( (string) $entry['nominator_email'] ),
			array(
				/* translators: %s: award category name. */
				'subject' => sprintf( __( 'Thank you for your nomination: %s', 'awardflow' ), $category ),
				'body'    => sprintf(
					/* translators: 1: nominator name, 2: nominee name, 3: award category name, 4: site name. */
					__( "Hello %1\$s,\n\nThank you for nominating %2\$s for %3\$s. We have received your nomination.\n\nOur team will check that it meets the entry rules, and we will be in touch if we need anything else.\n\n%4\$s", 'awardflow' ),
					(string) $entry['nominator_name'],
					(string) $entry['nominee_name'],
					$category,
					Mailer::site_name()
				),
			),
			$entry_id
		);

		if ( ! Settings::all()['notify_managers'] ) {
			return;
		}

		$this->mailer->send(
			self::MANAGER_NOTIFICATION,
			Mailer::manager_addresses(),
			array(
				/* translators: %s: award category name. */
				'subject' => sprintf( __( 'New nomination: %s', 'awardflow' ), $category ),
				'body'    => sprintf(
					/* translators: 1: award category name, 2: link to the entry in the admin. */
					__( "A new nomination has been received for %1\$s.\n\nReview it here:\n%2\$s", 'awardflow' ),
					$category,
					admin_url( 'admin.php?page=awardflow&entry=' . $entry_id )
				),
			),
			$entry_id
		);
	}
}
