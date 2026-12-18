<?php
/**
 * Sending plugin emails.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Service;

use AwardFlow\Capabilities;
use AwardFlow\Settings;

/**
 * Sends plain-text emails through the `awardflow_email_template` filter.
 */
final class Mailer {

	/**
	 * Applies the template filter and sends one email.
	 *
	 * @param string                               $type       Email type, such as nominator_confirmation.
	 * @param array<int, string>                   $recipients Email addresses.
	 * @param array{subject: string, body: string} $template   Default subject and body.
	 * @param int                                  $object_id  Entry or assignment the email is about.
	 * @return bool Whether an email was handed to wp_mail() and accepted.
	 */
	public function send( string $type, array $recipients, array $template, int $object_id ): bool {
		/**
		 * Filters an email before it is sent.
		 *
		 * @param array{subject: string, body: string}|false $template  Subject and plain-text body. Return false to cancel the email.
		 * @param string                                     $type      nominator_confirmation, manager_notification, conflict_declared, assignment_reopened or judge_reminder.
		 * @param int                                        $object_id Entry ID, or assignment ID for judging emails.
		 */
		$filtered = apply_filters( 'awardflow_email_template', $template, $type, $object_id );

		if ( ! is_array( $filtered ) || '' === $filtered['subject'] ) {
			return false;
		}

		$recipients = array_values( array_filter( $recipients, static fn ( string $address ): bool => false !== is_email( $address ) ) );

		if ( array() === $recipients ) {
			return false;
		}

		return wp_mail( $recipients, $filtered['subject'], $filtered['body'] );
	}

	/**
	 * The notification address from settings, or every awards manager.
	 *
	 * @return array<int, string>
	 */
	public static function manager_addresses(): array {
		$override = Settings::all()['notification_email'];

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

	/**
	 * The site name, for email text.
	 */
	public static function site_name(): string {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}
}
