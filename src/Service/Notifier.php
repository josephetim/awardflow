<?php
/**
 * Nomination emails.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Service;

use AwardFlow\Capabilities;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Settings;

/**
 * Sends a confirmation to the nominator and a notification to awards managers.
 *
 * Emails are plain text. Each one passes through the `awardflow_email_template`
 * filter, so a site can change the wording. The manager notification holds no
 * personal details, only a link to the entry, because email is often
 * forwarded and stored outside the site.
 */
final class Notifier {

	public const NOMINATOR_CONFIRMATION = 'nominator_confirmation';
	public const MANAGER_NOTIFICATION   = 'manager_notification';

	/**
	 * Sets the dependencies.
	 *
	 * @param EntryRepository $entries Entry storage.
	 */
	public function __construct( private readonly EntryRepository $entries ) {}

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
		$site     = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );

		$this->send(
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
					$site
				),
			),
			$entry_id
		);

		$settings = Settings::all();

		if ( ! $settings['notify_managers'] ) {
			return;
		}

		$this->send(
			self::MANAGER_NOTIFICATION,
			$this->manager_addresses( $settings['notification_email'] ),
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

	/**
	 * Applies the template filter and sends one email.
	 *
	 * @param string                               $type       Email type, one of the constants above.
	 * @param array<int, string>                   $recipients Email addresses.
	 * @param array{subject: string, body: string} $template   Default subject and body.
	 * @param int                                  $entry_id   Entry the email is about.
	 */
	private function send( string $type, array $recipients, array $template, int $entry_id ): void {
		/**
		 * Filters an email before it is sent.
		 *
		 * @param array{subject: string, body: string}|false $template Subject and plain-text body. Return false to cancel the email.
		 * @param string                               $type     nominator_confirmation or manager_notification.
		 * @param int                                  $entry_id Entry the email is about.
		 */
		$filtered = apply_filters( 'awardflow_email_template', $template, $type, $entry_id );

		if ( ! is_array( $filtered ) || '' === $filtered['subject'] ) {
			return;
		}

		$recipients = array_values( array_filter( $recipients, static fn ( string $address ): bool => false !== is_email( $address ) ) );

		if ( array() === $recipients ) {
			return;
		}

		wp_mail( $recipients, (string) $filtered['subject'], (string) $filtered['body'] );
	}

	/**
	 * The notification address from settings, or every awards manager.
	 *
	 * @param string $override Address from settings, or empty.
	 * @return list<string>
	 */
	private function manager_addresses( string $override ): array {
		if ( '' !== $override ) {
			return array( $override );
		}

		$users = get_users(
			array(
				'capability' => Capabilities::MANAGE_AWARDS,
				'fields'     => 'user_email',
				'number'     => 50,
			)
		);

		return array_values( array_map( 'strval', $users ) );
	}
}
