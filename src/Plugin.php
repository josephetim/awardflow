<?php
/**
 * Plugin wiring.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow;

/**
 * Connects WordPress hooks to the classes that do the work.
 */
final class Plugin {

	/**
	 * The running instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Stores the main plugin file path.
	 *
	 * @param string $file Absolute path to awardflow.php.
	 */
	private function __construct( private readonly string $file ) {}

	/**
	 * Starts the plugin. Later calls return the same instance, so hooks are only added once.
	 *
	 * @param string $file Absolute path to awardflow.php.
	 * @return self
	 */
	public static function boot( string $file ): self {
		if ( null === self::$instance ) {
			self::$instance = new self( $file );
			self::$instance->register_hooks();
		}

		return self::$instance;
	}

	/**
	 * Loads translations shipped in the plugin's languages folder.
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'awardflow', false, dirname( plugin_basename( $this->file ) ) . '/languages' );
	}

	/**
	 * Adds every hook the plugin uses.
	 *
	 * @return void
	 */
	private function register_hooks(): void {
		add_action( 'init', array( $this, 'load_textdomain' ) );
	}
}
