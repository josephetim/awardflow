<?php
/**
 * Minimum version checks.
 *
 * @package AwardFlow
 */

namespace AwardFlow;

/**
 * Compares the server with the versions AwardFlow needs.
 *
 * WordPress checks the plugin header on activation only. This class also covers
 * a site that is moved to an older server while the plugin is already active.
 */
final class Requirements {

	/**
	 * Minimum PHP version.
	 *
	 * @var string
	 */
	private $min_php;

	/**
	 * Minimum WordPress version.
	 *
	 * @var string
	 */
	private $min_wp;

	/**
	 * Sets the minimum versions.
	 *
	 * @param string $min_php Minimum PHP version.
	 * @param string $min_wp  Minimum WordPress version.
	 */
	public function __construct( $min_php, $min_wp ) {
		$this->min_php = $min_php;
		$this->min_wp  = $min_wp;
	}

	/**
	 * Lists the requirements the given versions do not meet.
	 *
	 * @param string $php_version Current PHP version.
	 * @param string $wp_version  Current WordPress version.
	 * @return list<array{name: string, required: string, current: string}>
	 */
	public function problems( $php_version, $wp_version ) {
		$problems = array();

		if ( version_compare( $php_version, $this->min_php, '<' ) ) {
			$problems[] = array(
				'name'     => 'php',
				'required' => $this->min_php,
				'current'  => $php_version,
			);
		}

		// A pre-release such as 6.5-RC1 already has the APIs of 6.5, so only the number counts.
		$wp_number = (string) preg_replace( '/-.*$/', '', $wp_version );

		if ( version_compare( $wp_number, $this->min_wp, '<' ) ) {
			$problems[] = array(
				'name'     => 'wp',
				'required' => $this->min_wp,
				'current'  => $wp_version,
			);
		}

		return $problems;
	}

	/**
	 * Explains the problems to administrators who can act on them.
	 *
	 * Text is translated inside the hook, because WordPress reports translations
	 * that are requested before `init` as an error.
	 *
	 * @param array<int, array{name: string, required?: string, current?: string}> $problems Problems to show.
	 * @return void
	 */
	public static function show_notice_on_admin( array $problems ) {
		add_action(
			'admin_notices',
			static function () use ( $problems ) {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}

				foreach ( $problems as $problem ) {
					printf(
						'<div class="notice notice-error"><p>%s</p></div>',
						esc_html( self::message( $problem ) )
					);
				}
			}
		);
	}

	/**
	 * Turns a problem into a sentence.
	 *
	 * @param array{name: string, required?: string, current?: string} $problem Problem to describe.
	 * @return string
	 */
	private static function message( array $problem ) {
		$required = isset( $problem['required'] ) ? $problem['required'] : '';
		$current  = isset( $problem['current'] ) ? $problem['current'] : '';

		switch ( $problem['name'] ) {
			case 'php':
				/* translators: 1: required PHP version, 2: current PHP version. */
				return sprintf( __( 'AwardFlow is not running. It needs PHP %1$s or later, and this site uses PHP %2$s.', 'awardflow' ), $required, $current );

			case 'wp':
				/* translators: 1: required WordPress version, 2: current WordPress version. */
				return sprintf( __( 'AwardFlow is not running. It needs WordPress %1$s or later, and this site uses WordPress %2$s.', 'awardflow' ), $required, $current );

			default:
				return __( 'AwardFlow is not running because its vendor folder is missing. Install the release zip, or run "composer install" in the plugin folder.', 'awardflow' );
		}
	}
}
