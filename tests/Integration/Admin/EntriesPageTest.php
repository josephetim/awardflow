<?php
/**
 * Tests for the entries screens.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Admin;

use AwardFlow\Admin\EntriesListTable;
use AwardFlow\Admin\EntriesPage;
use AwardFlow\Audit\AuditLogger;
use AwardFlow\Install\Roles;
use AwardFlow\Install\Tables;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\Repository\AuditRepository;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Service\EntryStatusService;
use AwardFlow\Settings;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;

/**
 * Covers AwardFlow\Admin\EntriesPage, EntriesListTable, EntryCsv and Settings.
 */
final class EntriesPageTest extends TestCase {

	use NominationFixtures;

	/**
	 * Screen under test.
	 *
	 * @var EntriesPage
	 */
	private EntriesPage $page;

	/**
	 * Audit storage.
	 *
	 * @var AuditRepository
	 */
	private AuditRepository $audit;

	/**
	 * Two submitted entries.
	 *
	 * @var array{0: int, 1: int}
	 */
	private array $entries;

	/**
	 * Creates entries and logs in a manager.
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();

		$this->use_fresh_ip();
		$category      = $this->open_category();
		$this->entries = array(
			$this->nominate( $category ),
			$this->nominate(
				$category,
				array(
					'nominee_email' => 'ben@example.com',
					'nominee_name'  => '=HYPERLINK("http://evil.example")',
				)
			),
		);

		$tables      = new Tables( $wpdb );
		$this->audit = new AuditRepository( $wpdb, $tables );
		$logger      = new AuditLogger( $this->audit );
		$this->page  = new EntriesPage( new EntryRepository( $wpdb, $tables ), $this->audit, new EntryStatusService( $logger ), $logger );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	/**
	 * Bulk "mark eligible" changes every selected entry.
	 */
	public function test_bulk_mark_eligible(): void {
		$result = $this->page->bulk_change( 'awardflow_eligible', $this->entries, '' );

		$this->assertSame(
			array(
				'done'   => 2,
				'failed' => 0,
				'error'  => '',
			),
			$result
		);
		$this->assertSame( EntryStatus::Eligible->value, get_post_status( $this->entries[1] ) );
	}

	/**
	 * Bulk "mark ineligible" without a reason changes nothing.
	 */
	public function test_bulk_ineligible_requires_reason(): void {
		$result = $this->page->bulk_change( 'awardflow_ineligible', $this->entries, ' ' );

		$this->assertSame( 2, $result['failed'] );
		$this->assertSame( 'awardflow_reason_required', $result['error'] );
		$this->assertSame( EntryStatus::Submitted->value, get_post_status( $this->entries[0] ) );

		$this->assertSame( 2, $this->page->bulk_change( 'awardflow_ineligible', $this->entries, 'Outside the region.' )['done'] );
	}

	/**
	 * Entries that can't make the change are counted as failures, and the rest still change.
	 */
	public function test_bulk_reports_partial_failures(): void {
		$this->page->bulk_change( 'awardflow_eligible', array( $this->entries[0] ), '' );
		$post = self::factory()->post->create();

		$result = $this->page->bulk_change( 'awardflow_eligible', array( $this->entries[0], $this->entries[1], $post ), '' );

		$this->assertSame( 1, $result['done'] );
		$this->assertSame( 2, $result['failed'] );
		$this->assertSame( 'awardflow_invalid_transition', $result['error'] );
	}

	/**
	 * The CSV has a heading row, one row per entry, and neutralised formulas. The export is logged without names.
	 */
	public function test_export_csv(): void {
		$handle = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream.
		$this->assertIsResource( $handle );

		$this->assertSame( 2, $this->page->export( $this->entries, $handle ) );

		rewind( $handle );
		$csv = (string) stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream.

		$this->assertStringStartsWith( "\xEF\xBB\xBF", $csv );
		$rows = array_map( static fn ( string $line ): array => str_getcsv( $line, ',', '"', '' ), array_filter( explode( "\n", substr( $csv, 3 ) ) ) );
		$this->assertCount( 3, $rows );
		$this->assertSame( 'Entry ID', $rows[0][0] );
		$this->assertSame( 'Ada Example', $rows[1][3] );
		$this->assertSame( 'Submitted', $rows[1][2] );
		$this->assertSame( '\'=HYPERLINK("http://evil.example")', $rows[2][3] );

		$log = $this->audit->page( 1, 1 )[0];
		$this->assertSame( 'entries.exported', $log['action'] );
		$this->assertSame( array( 'count' => 2 ), $log['context'] );
	}

	/**
	 * The status form needs a nonce for that entry.
	 */
	public function test_status_form_checks_nonce(): void {
		$forged = $this->page->change_status_from_request(
			array(
				'entry_id' => $this->entries[0],
				'status'   => EntryStatus::Eligible->value,
				'_wpnonce' => wp_create_nonce( EntriesPage::STATUS_ACTION . '_' . $this->entries[1] ),
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $forged );
		$this->assertSame( EntryStatus::Submitted->value, get_post_status( $this->entries[0] ) );

		$this->assertTrue(
			$this->page->change_status_from_request(
				array(
					'entry_id' => $this->entries[0],
					'status'   => EntryStatus::Eligible->value,
					'_wpnonce' => wp_create_nonce( EntriesPage::STATUS_ACTION . '_' . $this->entries[0] ),
				)
			)
		);
	}

	/**
	 * Filter values from the address are limited to what is allowed.
	 */
	public function test_filters_from_the_address_are_cleaned(): void {
		$this->assertSame(
			array(
				'category_id' => 0,
				'status'      => '',
				'search'      => 'x\' OR 1=1',
				'orderby'     => 'nomineedroptable',
				'order'       => 'desc',
			),
			EntriesPage::filters(
				array(
					'awardflow_category' => array( 'nested' ),
					'entry_status'       => 'publish',
					's'                  => "x' OR 1=1<script>",
					'orderby'            => 'nominee; DROP TABLE',
					'order'              => 'sideways',
				)
			)
		);
	}

	/**
	 * The list table shows entries and escapes their content.
	 */
	public function test_list_table_renders_escaped_rows(): void {
		global $wpdb;

		set_current_screen( 'toplevel_page_awardflow' );
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		$table = new EntriesListTable( new EntryRepository( $wpdb, new Tables( $wpdb ) ), EntriesPage::filters( array() ), admin_url( 'admin.php?page=awardflow' ) );
		$table->prepare_items();

		ob_start();
		$table->views();
		$table->display();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Ada Example', $html );
		$this->assertStringContainsString( 'Submitted <span class="count">(2)</span>', $html );
		$this->assertStringContainsString( 'name="awardflow_reason"', $html );
		$this->assertStringNotContainsString( '"http://evil.example")</a>', $html, 'Names are escaped.' );
	}

	/**
	 * Settings keep only known keys, and unticked boxes save as false.
	 */
	public function test_settings_are_cleaned(): void {
		$this->assertSame(
			array(
				'delete_data_on_uninstall' => true,
				'notify_managers'          => false,
				'notification_email'       => '',
			),
			Settings::sanitise(
				array(
					'delete_data_on_uninstall' => '1',
					'notify_managers'          => '0',
					'notification_email'       => 'not an email',
					'unknown'                  => 'dropped',
				)
			)
		);
		$this->assertSame( Settings::DEFAULTS, Settings::all() );
	}
}
