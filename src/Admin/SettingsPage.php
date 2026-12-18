<?php
/**
 * The settings screen.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Admin;

use AwardFlow\Capabilities;
use AwardFlow\Settings;

/**
 * Site-wide settings, saved with the Settings API.
 */
final class SettingsPage {

	public const SLUG  = 'awardflow-settings';
	public const GROUP = 'awardflow_settings';

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 30 );
		add_action( 'admin_init', array( self::class, 'register_setting' ) );
		add_action( 'rest_api_init', array( self::class, 'register_setting' ) );

		// Awards managers can save these settings without manage_options.
		add_filter( 'option_page_capability_' . self::GROUP, static fn (): string => Capabilities::MANAGE_AWARDS );
	}

	/**
	 * Registers the option and how it is cleaned.
	 */
	public static function register_setting(): void {
		register_setting(
			self::GROUP,
			Settings::OPTION,
			array(
				'type'              => 'object',
				'sanitize_callback' => array( Settings::class, 'sanitise' ),
				'default'           => Settings::DEFAULTS,
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Adds the screen under the Awards menu.
	 */
	public function add_menu(): void {
		add_submenu_page( EntriesPage::SLUG, __( 'AwardFlow settings', 'awardflow' ), __( 'Settings', 'awardflow' ), Capabilities::MANAGE_AWARDS, self::SLUG, array( $this, 'render' ) );
	}

	/**
	 * Draws the form.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_AWARDS ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'awardflow' ), 403 );
		}

		$settings = Settings::all();
		$name     = Settings::OPTION;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'AwardFlow settings', 'awardflow' ); ?></h1>
			<?php settings_errors(); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Emails', 'awardflow' ); ?></th>
						<td>
							<input type="hidden" name="<?php echo esc_attr( $name ); ?>[notify_managers]" value="0">
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[notify_managers]" value="1" <?php checked( $settings['notify_managers'] ); ?>>
								<?php esc_html_e( 'Email awards managers when a nomination arrives', 'awardflow' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="awardflow-notification-email"><?php esc_html_e( 'Notification address', 'awardflow' ); ?></label></th>
						<td>
							<input type="email" id="awardflow-notification-email" class="regular-text" name="<?php echo esc_attr( $name ); ?>[notification_email]" value="<?php echo esc_attr( $settings['notification_email'] ); ?>" aria-describedby="awardflow-notification-email-hint">
							<p class="description" id="awardflow-notification-email-hint"><?php esc_html_e( 'Send nomination notifications here instead of to every awards manager. Leave empty to email the managers.', 'awardflow' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Uninstall', 'awardflow' ); ?></th>
						<td>
							<input type="hidden" name="<?php echo esc_attr( $name ); ?>[delete_data_on_uninstall]" value="0">
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[delete_data_on_uninstall]" value="1" <?php checked( $settings['delete_data_on_uninstall'] ); ?> aria-describedby="awardflow-uninstall-hint">
								<?php esc_html_e( 'Delete all awards data when the plugin is deleted', 'awardflow' ); ?>
							</label>
							<p class="description" id="awardflow-uninstall-hint"><?php esc_html_e( 'Categories, entries, scores, the audit log and settings will be removed permanently. Deactivating the plugin never deletes data.', 'awardflow' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
