<?php
/**
 * Plugin wiring.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow;

use AwardFlow\Admin\AuditLogPage;
use AwardFlow\Admin\CategoryJudgingBox;
use AwardFlow\Admin\CategorySettingsBox;
use AwardFlow\Admin\EntriesPage;
use AwardFlow\Admin\EntryJudgesPanel;
use AwardFlow\Admin\JudgingPage;
use AwardFlow\Admin\MyJudgingPage;
use AwardFlow\Admin\ResultsPage;
use AwardFlow\Admin\SettingsPage;
use AwardFlow\Audit\AuditLogger;
use AwardFlow\Frontend\JudgeDashboard;
use AwardFlow\Frontend\NominationForm;
use AwardFlow\Frontend\TemplateLoader;
use AwardFlow\Install\Installer;
use AwardFlow\Install\Roles;
use AwardFlow\Install\Tables;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\PostTypes\JudgePool;
use AwardFlow\PostTypes\Registrar;
use AwardFlow\Repository\AssignmentRepository;
use AwardFlow\Repository\AuditRepository;
use AwardFlow\Repository\CriteriaRepository;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Repository\ScoreRepository;
use AwardFlow\Service\AssignmentService;
use AwardFlow\Service\EntryStatusService;
use AwardFlow\Service\JudgingNotifier;
use AwardFlow\Service\JudgingView;
use AwardFlow\Service\Mailer;
use AwardFlow\Service\NominationService;
use AwardFlow\Service\Notifier;
use AwardFlow\Service\ProgressService;
use AwardFlow\Service\RateLimiter;
use AwardFlow\Service\ResultsService;
use AwardFlow\Service\ScoringService;
use AwardFlow\Rest\EntriesController;
use AwardFlow\Rest\JudgingController;
use AwardFlow\Rest\NominationsController;
use AwardFlow\Rest\ResultsController;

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
	 * Builds the assignment service for the current site.
	 */
	public static function assignments(): AssignmentService {
		global $wpdb;

		$tables = new Tables( $wpdb );

		return new AssignmentService(
			new AssignmentRepository( $wpdb, $tables ),
			new ScoreRepository( $wpdb, $tables ),
			new EntryRepository( $wpdb, $tables ),
			new CategorySettingsStore(),
			new JudgePool(),
			new AuditLogger( new AuditRepository( $wpdb, $tables ) )
		);
	}

	/**
	 * Builds the scoring service for the current site. Every scoring write path shares it.
	 */
	public static function scoring(): ScoringService {
		global $wpdb;

		$tables = new Tables( $wpdb );

		return new ScoringService(
			new AssignmentRepository( $wpdb, $tables ),
			new ScoreRepository( $wpdb, $tables ),
			new CriteriaRepository( $wpdb, $tables ),
			new CategorySettingsStore(),
			new AuditLogger( new AuditRepository( $wpdb, $tables ) )
		);
	}

	/**
	 * Builds what a judge may see, with blind judging applied.
	 */
	public static function judging_view(): JudgingView {
		global $wpdb;

		$tables = new Tables( $wpdb );

		return new JudgingView(
			new AssignmentRepository( $wpdb, $tables ),
			new EntryRepository( $wpdb, $tables ),
			new CriteriaRepository( $wpdb, $tables ),
			new ScoreRepository( $wpdb, $tables ),
			new CategorySettingsStore()
		);
	}

	/**
	 * Builds the progress and reminder service.
	 */
	public static function progress(): ProgressService {
		global $wpdb;

		$tables = new Tables( $wpdb );

		return new ProgressService(
			new AssignmentRepository( $wpdb, $tables ),
			new CategorySettingsStore(),
			new RateLimiter(),
			new Mailer(),
			new AuditLogger( new AuditRepository( $wpdb, $tables ) )
		);
	}

	/**
	 * Builds the results service for the current site.
	 */
	public static function results(): ResultsService {
		global $wpdb;

		$tables = new Tables( $wpdb );
		$logger = new AuditLogger( new AuditRepository( $wpdb, $tables ) );

		return new ResultsService(
			new ScoreRepository( $wpdb, $tables ),
			new CriteriaRepository( $wpdb, $tables ),
			new EntryRepository( $wpdb, $tables ),
			new CategorySettingsStore(),
			new EntryStatusService( $logger ),
			$logger
		);
	}

	/**
	 * The judge dashboard, shared by the shortcode and the admin screen.
	 */
	private function judge_dashboard(): JudgeDashboard {
		return new JudgeDashboard( self::judging_view(), self::scoring(), new TemplateLoader( plugin_dir_path( $this->file ) ), plugin_dir_url( $this->file ) . 'assets/', AWARDFLOW_VERSION );
	}

	/**
	 * Registers the awardflow/v1 REST routes. Controllers are built only when a REST request needs them.
	 */
	public function register_rest_routes(): void {
		global $wpdb;

		$tables  = new Tables( $wpdb );
		$entries = new EntryRepository( $wpdb, $tables );
		$logger  = new AuditLogger( new AuditRepository( $wpdb, $tables ) );

		( new NominationsController( self::nominations(), new CategorySettingsStore() ) )->register_routes();
		( new EntriesController( $entries, new EntryStatusService( $logger ) ) )->register_routes();
		( new JudgingController( self::assignments(), self::scoring(), self::judging_view() ) )->register_routes();
		( new ResultsController( self::results(), $entries ) )->register_routes();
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
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'plugins_loaded', array( $installer, 'maybe_upgrade' ) );
		add_action( 'admin_notices', array( $installer, 'render_error_notice' ) );
		add_filter( 'map_meta_cap', array( $capabilities, 'map_meta_cap' ), 10, 4 );

		$entries     = new EntryRepository( $wpdb, $tables );
		$audit       = new AuditRepository( $wpdb, $tables );
		$assignments = new AssignmentRepository( $wpdb, $tables );
		$logger      = new AuditLogger( $audit );
		$mailer      = new Mailer();
		$dir         = plugin_dir_path( $this->file );

		add_action( 'awardflow_nomination_created', array( new Notifier( $entries, $mailer ), 'nomination_created' ), 10, 2 );
		( new JudgingNotifier( $mailer ) )->register();
		// Scores can be submitted from the front end too, so cached results are cleared on every request type.
		$results = self::results();
		$results->register();

		( new NominationForm( self::nominations(), new TemplateLoader( $dir ), plugin_dir_url( $this->file ) . 'assets/', AWARDFLOW_VERSION ) )->register();
		$this->judge_dashboard()->register();

		if ( is_admin() ) {
			$assigner = self::assignments();
			$judges   = new EntryJudgesPanel( $assignments, $assigner, self::scoring() );
			$judges->register();

			( new CategorySettingsBox( new CategorySettingsStore() ) )->register();
			( new CategoryJudgingBox( new CriteriaRepository( $wpdb, $tables ), new ScoreRepository( $wpdb, $tables ), new JudgePool() ) )->register();
			( new EntriesPage( $entries, $audit, new EntryStatusService( $logger ), $logger, $judges, $assigner, $assignments ) )->register();
			( new JudgingPage( self::progress(), $assigner ) )->register();
			( new MyJudgingPage( $this->judge_dashboard() ) )->register();
			( new ResultsPage( $results, $entries, new CriteriaRepository( $wpdb, $tables ), new CategorySettingsStore() ) )->register();
			( new AuditLogPage( $audit ) )->register();
		}

		( new SettingsPage() )->register();
	}
}
