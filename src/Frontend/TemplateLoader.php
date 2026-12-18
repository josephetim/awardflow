<?php
/**
 * Overridable templates.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Frontend;

/**
 * Renders a template from the theme's awardflow folder if it has one, otherwise the plugin's.
 */
final class TemplateLoader {

	/**
	 * Sets the plugin's template folder.
	 *
	 * @param string $plugin_dir Plugin folder, with a trailing slash.
	 */
	public function __construct( private readonly string $plugin_dir ) {}

	/**
	 * The file that will be used for a template.
	 *
	 * @param string $name Template file name, such as nomination-form.php.
	 */
	public function locate( string $name ): string {
		$name  = basename( $name );
		$theme = locate_template( 'awardflow/' . $name );
		$file  = '' !== $theme ? $theme : $this->plugin_dir . 'templates/' . $name;

		/**
		 * Filters the template file used.
		 *
		 * @param string $file Absolute path to the template.
		 * @param string $name Template file name.
		 */
		return (string) apply_filters( 'awardflow_template', $file, $name );
	}

	/**
	 * Renders a template and returns the output.
	 *
	 * @param string               $name Template file name.
	 * @param array<string, mixed> $args Values the template can read from $args.
	 */
	public function render( string $name, array $args ): string {
		ob_start();
		load_template( $this->locate( $name ), false, $args );

		return (string) ob_get_clean();
	}
}
