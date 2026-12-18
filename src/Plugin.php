<?php
/**
 * Plugin wiring.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow;

use AwardFlow\Admin\CategorySettingsBox;
use AwardFlow\Install\Installer;
use AwardFlow\Install\Roles;
use AwardFlow\Install\Tables;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\PostTypes\Registrar;
use AwardFlow\Repository\AssignmentRepository;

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
	 * Creates tables, roles and capabilities. Runs on plugin activation.
	 */
	public static function activate(): void {
		self::installer()->maybe_upgrade();
	}

	/**
	 * Builds the installer for the current site.
	 */
	public static function installer(): Installer {
		global $wpdb;

		return new Installer( $wpdb, new Tables( $wpdb ), new Roles() );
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
		global $wpdb;

		$tables       = new Tables( $wpdb );
		$installer    = self::installer();
		$capabilities = new Capabilities( new AssignmentRepository( $wpdb, $tables ) );

		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'init', array( new Registrar(), 'register' ) );
		add_action( 'plugins_loaded', array( $installer, 'maybe_upgrade' ) );
		add_action( 'admin_notices', array( $installer, 'render_error_notice' ) );
		add_filter( 'map_meta_cap', array( $capabilities, 'map_meta_cap' ), 10, 4 );

		( new CategorySettingsBox( new CategorySettingsStore() ) )->register();
	}
}
