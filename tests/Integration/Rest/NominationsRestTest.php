<?php
/**
 * Tests for the public REST routes.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Rest;

use AwardFlow\Install\Tables;
use AwardFlow\Repository\EntryRepository;

/**
 * Covers GET /categories and POST /nominations.
 */
final class NominationsRestTest extends RestTestCase {

	/**
	 * Starts each test as a visitor with its own address.
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( 0 );
		$this->use_fresh_ip();
	}

	/**
	 * Only categories open for nominations are listed.
	 */
	public function test_categories_lists_only_open_categories(): void {
		$open = $this->open_category( array(), array( 'post_title' => 'Open Award' ) );
		$this->open_category(
			array(
				'nomination_opens'  => time() - 2 * DAY_IN_SECONDS,
				'nomination_closes' => time() - DAY_IN_SECONDS,
			),
			array( 'post_title' => 'Closed Award' )
		);

		$response = $this->request( 'GET', '/categories' );
		$body     = $this->body( $response );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $open ), array_column( $body, 'id' ) );
		$this->assertSame( 'Open Award', $body[0]['name'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $body[0]['nominations_close'] );
		$this->assertSame( '1', $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * A valid nomination is stored and answered with 201, without revealing the entry ID.
	 */
	public function test_valid_nomination_is_created(): void {
		global $wpdb;

		$category = $this->open_category();
		$input    = $this->valid_input( $category );
		unset( $input['website'] );
		$input['consent']     = true;
		$input['category_id'] = $category;

		$response = $this->request( 'POST', '/nominations', $input );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'received', $this->body( $response )['status'] );
		$this->assertArrayNotHasKey( 'id', $this->body( $response ) );
		$this->assertSame( 1, ( new EntryRepository( $wpdb, new Tables( $wpdb ) ) )->count( array( 'category_id' => $category ) ) );
	}

	/**
	 * Invalid fields get 422 with a message per field, from the same rules as the form.
	 */
	public function test_invalid_nomination_returns_field_errors(): void {
		$category = $this->open_category();

		$response = $this->request(
			'POST',
			'/nominations',
			array(
				'category_id'   => $category,
				'nominee_name'  => '',
				'nominee_email' => 'not-an-email',
				'consent'       => false,
			)
		);
		$errors   = $this->body( $response )['data']['errors'] ?? array();

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'awardflow_invalid_nomination', $this->error_code( $response ) );
		$this->assertIsArray( $errors );
		$this->assertArrayHasKey( 'nominee_name', $errors );
		$this->assertArrayHasKey( 'nominee_email', $errors );
		$this->assertArrayHasKey( 'consent', $errors );
	}

	/**
	 * A closed category and a duplicate nominee are conflicts (409).
	 */
	public function test_closed_and_duplicate_are_conflicts(): void {
		$closed = $this->open_category(
			array(
				'nomination_opens'  => time() + DAY_IN_SECONDS,
				'nomination_closes' => time() + 2 * DAY_IN_SECONDS,
			)
		);
		$this->assertSame( 409, $this->request( 'POST', '/nominations', array( 'category_id' => $closed ) + $this->valid_input( $closed ) )->get_status() );

		$open = $this->open_category();
		$this->nominate( $open );
		$this->use_fresh_ip();
		$duplicate = $this->request( 'POST', '/nominations', array( 'category_id' => $open ) + $this->valid_input( $open ) );

		$this->assertSame( 409, $duplicate->get_status() );
		$this->assertSame( 'awardflow_duplicate_nomination', $this->error_code( $duplicate ) );
	}

	/**
	 * Too many nominations from one address get 429.
	 */
	public function test_rate_limit_returns_429(): void {
		add_filter( 'awardflow_nomination_rate_limit', static fn (): int => 1 );
		$category = $this->open_category();

		$first  = $this->request( 'POST', '/nominations', array( 'category_id' => $category ) + $this->valid_input( $category ) );
		$second = $this->request( 'POST', '/nominations', array( 'category_id' => $category ) + $this->valid_input( $category, array( 'nominee_email' => 'other@example.com' ) ) );

		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 429, $second->get_status() );
	}

	/**
	 * A category ID that isn't a number is rejected by the schema before the service runs.
	 */
	public function test_schema_rejects_bad_types(): void {
		$response = $this->request( 'POST', '/nominations', array( 'category_id' => 'abc' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $this->error_code( $response ) );
	}
}
