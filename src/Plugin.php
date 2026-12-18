<?php
/**
 * Plugin wiring.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow;

use AwardFlow\Admin\AuditLogPage;
use AwardFlow\Admin\CategorySettingsBox;
use AwardFlow\Admin\EntriesPage;
use AwardFlow\Admin\SettingsPage;
use AwardFlow\Audit\AuditLogger;
use AwardFlow\Frontend\NominationForm;
use AwardFlow\Frontend\TemplateLoader;
use AwardFlow\Install\Installer;
use AwardFlow\Install\Roles;
use AwardFlow\Install\Tables;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\PostTypes\Registrar;
use AwardFlow\Repository\AssignmentRepository;
use AwardFlow\Repository\AuditRepository;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Service\EntryStatusService;
use AwardFlow\Service\NominationService;
use AwardFlow\Service\Notifier;
use AwardFlow\Service\RateLimiter;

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
	 * Builds the nomination service for the current site. The form, and later the REST API, share it.
	 */
	public static function nominations(): NominationService {
		global $wpdb;

		$tables = new Tables( $wpdb );

		return new NominationService(
			new EntryRepository( $wpdb, $tables ),
			new CategorySettingsStore(),
			new RateLimiter(),
			new AuditLogger( new AuditRepository( $wpdb, $tables ) )
		);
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

		$entries = new EntryRepository( $wpdb, $tables );
		$audit   = new AuditRepository( $wpdb, $tables );
		$logger  = new AuditLogger( $audit );
		$dir     = plugin_dir_path( $this->file );

		add_action( 'awardflow_nomination_created', array( new Notifier( $entries ), 'nomination_created' ), 10, 2 );

		( new NominationForm( self::nominations(), new TemplateLoader( $dir ), plugin_dir_url( $this->file ) . 'assets/', AWARDFLOW_VERSION ) )->register();

		if ( is_admin() ) {
			( new CategorySettingsBox( new CategorySettingsStore() ) )->register();
			( new EntriesPage( $entries, $audit, new EntryStatusService( $logger ), $logger ) )->register();
			( new AuditLogPage( $audit ) )->register();
		}

		( new SettingsPage() )->register();
	}
}
