<?php
/**
 * Tests for the entries REST routes.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Rest;

use AwardFlow\PostTypes\EntryStatus;

/**
 * Covers GET /entries, GET /entries/{id} and POST /entries/{id}/status.
 */
final class EntriesRestTest extends RestTestCase {

	/**
	 * A category open for nominations.
	 *
	 * @var int
	 */
	private int $category;

	/**
	 * Logs in a manager.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->category = $this->judging_category();
		wp_set_current_user( $this->manager() );
	}

	/**
	 * The list pages, filters and sends the total headers.
	 */
	public function test_list_pages_and_filters(): void {
		$entries = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$entries[] = $this->eligible_entry( $this->category );
		}
		$this->use_fresh_ip();
		$submitted = $this->nominate(
			$this->category,
			array(
				'nominee_name'  => 'Zara Submitted',
				'nominee_email' => 'zara@example.com',
			)
		);

		$page = $this->request(
			'GET',
			'/entries',
			array(
				'category' => $this->category,
				'per_page' => 2,
				'page'     => 2,
				'orderby'  => 'submitted',
				'order'    => 'asc',
			)
		);
		$this->assertSame( 200, $page->get_status() );
		$this->assertSame( '4', $page->get_headers()['X-WP-Total'] );
		$this->assertSame( '2', $page->get_headers()['X-WP-TotalPages'] );
		$this->assertCount( 2, $this->body( $page ) );

		$eligible = $this->body( $this->request( 'GET', '/entries', array( 'status' => 'eligible' ) ) );
		$this->assertEqualsCanonicalizing( $entries, array_column( $eligible, 'id' ) );
		$this->assertSame( 'eligible', $eligible[0]['status'] );

		$search = $this->body( $this->request( 'GET', '/entries', array( 'search' => 'Zara' ) ) );
		$this->assertSame( array( $submitted ), array_column( $search, 'id' ) );
		$this->assertArrayNotHasKey( 'nominee_email', $search[0], 'The list leaves out contact details.' );
	}

	/**
	 * Out-of-range paging and unknown values are rejected with 400.
	 *
	 * @dataProvider bad_queries
	 *
	 * @param array<string, mixed> $query Query parameters.
	 */
	public function test_bad_queries_are_rejected( array $query ): void {
		$this->assertSame( 400, $this->request( 'GET', '/entries', $query )->get_status() );
	}

	/**
	 * Queries the schema refuses.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function bad_queries(): array {
		return array(
			'per_page too big' => array( array( 'per_page' => 101 ) ),
			'page zero'        => array( array( 'page' => 0 ) ),
			'unknown status'   => array( array( 'status' => 'publish' ) ),
			'unknown sort'     => array( array( 'orderby' => 'nominee_email' ) ),
		);
	}

	/**
	 * One entry returns its full details; a missing one is 404.
	 */
	public function test_show_entry(): void {
		$entry = $this->eligible_entry( $this->category, array( 'nominator_name' => 'Grace Example' ) );

		$body = $this->body( $this->request( 'GET', '/entries/' . $entry ) );

		$this->assertSame( $entry, $body['id'] );
		$this->assertSame( 'Grace Example', $body['nominator']['name'] );
		$this->assertSame( 'eligible', $body['status'] );
		$this->assertSame( 404, $this->request( 'GET', '/entries/' . $this->category )->get_status() );
		$this->assertSame( 404, $this->request( 'GET', '/entries/999999' )->get_status() );
	}

	/**
	 * Status changes go through the status service, with its rules and codes.
	 */
	public function test_change_status(): void {
		$entry = $this->eligible_entry( $this->category );

		$missing_reason = $this->request( 'POST', '/entries/' . $entry . '/status', array( 'status' => 'ineligible' ) );
		$this->assertSame( 400, $missing_reason->get_status() );
		$this->assertSame( 'awardflow_reason_required', $this->error_code( $missing_reason ) );

		$jump = $this->request( 'POST', '/entries/' . $entry . '/status', array( 'status' => 'winner' ) );
		$this->assertSame( 409, $jump->get_status() );

		$changed = $this->request(
			'POST',
			'/entries/' . $entry . '/status',
			array(
				'status' => 'ineligible',
				'reason' => 'Outside the eligibility period',
			)
		);
		$this->assertSame( 200, $changed->get_status() );
		$this->assertSame( 'ineligible', $this->body( $changed )['status'] );
		$this->assertSame( 'Outside the eligibility period', $this->body( $changed )['status_reason'] );
		$this->assertSame( EntryStatus::Ineligible->value, get_post_status( $entry ) );

		$this->assertSame( 400, $this->request( 'POST', '/entries/' . $entry . '/status', array( 'status' => 'publish' ) )->get_status() );
	}
}
