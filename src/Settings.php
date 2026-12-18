<?php
/**
 * Plugin settings.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow;

/**
 * Reads and cleans the plugin's site-wide settings, stored in one option.
 */
final class Settings {

	public const OPTION = 'awardflow_settings';

	/**
	 * Every setting with its default.
	 *
	 * @var array{delete_data_on_uninstall: bool, notify_managers: bool, notification_email: string}
	 */
	public const DEFAULTS = array(
		'delete_data_on_uninstall' => false,
		'notify_managers'          => true,
		'notification_email'       => '',
	);

	/**
	 * Current settings, with defaults for anything missing.
	 *
	 * @return array{delete_data_on_uninstall: bool, notify_managers: bool, notification_email: string}
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );

		return self::sanitise( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Cleans submitted or stored values. Unknown keys are dropped.
	 *
	 * Checkboxes are missing from a form submission when unticked, so a
	 * missing boolean means false here. Defaults apply only through all().
	 *
	 * @param mixed $input Submitted values.
	 * @return array{delete_data_on_uninstall: bool, notify_managers: bool, notification_email: string}
	 */
	public static function sanitise( mixed $input ): array {
		$input = is_array( $input ) ? $input : array();
		$email = isset( $input['notification_email'] ) && is_string( $input['notification_email'] ) ? sanitize_email( $input['notification_email'] ) : '';

		return array(
			'delete_data_on_uninstall' => ! empty( $input['delete_data_on_uninstall'] ),
			'notify_managers'          => array_key_exists( 'notify_managers', $input ) ? ! empty( $input['notify_managers'] ) : self::DEFAULTS['notify_managers'],
			'notification_email'       => is_email( $email ) ? $email : '',
		);
	}
}
