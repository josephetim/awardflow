<?php
/**
 * Tests for nominations.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Service;

use AwardFlow\Audit\AuditLogger;
use AwardFlow\Install\Tables;
use AwardFlow\Plugin;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\PostTypes\PostType;
use AwardFlow\Repository\AuditRepository;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Service\NominationResult;
use AwardFlow\Service\NominationService;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;

/**
 * Covers AwardFlow\Service\NominationService.
 */
final class NominationServiceTest extends TestCase {

	use NominationFixtures;

	/**
	 * The service under test.
	 *
	 * @var NominationService
	 */
	private NominationService $service;

	/**
	 * Starts each test with a fresh IP address and no logged-in user.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->use_fresh_ip();
		wp_set_current_user( 0 );
		$this->service = Plugin::nominations();
	}

	/**
	 * A valid nomination creates the entry, its details row and an audit record, and fires the hook.
	 */
	public function test_valid_nomination_is_stored(): void {
		global $wpdb;

		$category = $this->open_category();
		$fired    = array();
		add_action(
			'awardflow_nomination_created',
			static function ( int $entry_id, int $category_id ) use ( &$fired ): void {
				$fired[] = array( $entry_id, $category_id );
			},
			10,
			2
		);

		$result = $this->service->submit( $this->valid_input( $category, array( 'nominee_email' => 'Ada@Example.com ' ) ) );

		$this->assertTrue( $result->is_created() );
		$post = get_post( $result->entry_id );
		$this->assertNotNull( $post );
		$this->assertSame( PostType::Entry->value, $post->post_type );
		$this->assertSame( EntryStatus::Submitted->value, $post->post_status );
		$this->assertSame( $category, $post->post_parent );
		$this->assertSame( 'Delivered 40 homes ahead of schedule.', $post->post_content );

		$entry = ( new EntryRepository( $wpdb, new Tables( $wpdb ) ) )->find( $result->entry_id );
		$this->assertNotNull( $entry );
		$this->assertSame( 'ada@example.com', $entry['nominee_email'], 'Emails are stored in lower case.' );
		$this->assertSame( 'Example Homes Ltd', $entry['nominee_company'] );
		$this->assertNotEmpty( $entry['consent_at'] );

		$history = ( new AuditRepository( $wpdb, new Tables( $wpdb ) ) )->for_object( 'entry', $result->entry_id );
		$this->assertCount( 1, $history );
		$this->assertSame( AuditLogger::ENTRY_CREATED, $history[0]['action'] );
		$this->assertSame( array( 'category_id' => $category ), $history[0]['context'] );
		$this->assertNull( $history[0]['actor_id'] );

		$this->assertSame( array( array( $result->entry_id, $category ) ), $fired );
	}

	/**
	 * The audit log never holds the nominee's details.
	 */
	public function test_audit_log_has_no_personal_data(): void {
		global $wpdb;

		$this->nominate( $this->open_category() );

		$log = (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', ( new Tables( $wpdb ) )->audit_log() ) ) );
		$this->assertStringNotContainsString( 'ada@example.com', $log );
		$this->assertStringNotContainsString( 'Ada Example', $log );
		$this->assertStringNotContainsString( 'Grace', $log );
		$this->assertStringNotContainsString( (string) $_SERVER['REMOTE_ADDR'], $log );
	}

	/**
	 * Nominations are refused before the window opens and after it closes, whatever the form shows.
	 *
	 * @dataProvider closed_windows
	 *
	 * @param int $opens_offset  Seconds from now when nominations open.
	 * @param int $closes_offset Seconds from now when nominations close.
	 */
	public function test_closed_window_is_refused( int $opens_offset, int $closes_offset ): void {
		$category = $this->open_category(
			array(
				'nomination_opens'  => time() + $opens_offset,
				'nomination_closes' => time() + $closes_offset,
			)
		);

		$result = $this->service->submit( $this->valid_input( $category ) );

		$this->assertSame( NominationResult::CLOSED, $result->outcome );
		$this->assertSame( 'Nominations for this category are closed.', $result->errors['category_id'] );
		$this->assertSame( 0, $this->entry_count() );
	}

	/**
	 * Windows that are closed now.
	 *
	 * @return array<string, array{0: int, 1: int}>
	 */
	public static function closed_windows(): array {
		return array(
			'not open yet'   => array( HOUR_IN_SECONDS, DAY_IN_SECONDS ),
			'already closed' => array( -DAY_IN_SECONDS, -1 ),
		);
	}

	/**
	 * A category with no dates set is closed.
	 */
	public function test_category_without_dates_is_closed(): void {
		$category = $this->open_category(
			array(
				'nomination_opens'  => null,
				'nomination_closes' => null,
			)
		);

		$this->assertSame( NominationResult::CLOSED, $this->service->submit( $this->valid_input( $category ) )->outcome );
	}

	/**
	 * Draft, missing and non-category posts can't be nominated into.
	 */
	public function test_unknown_category_is_refused(): void {
		$draft = $this->open_category( array(), array( 'post_status' => 'draft' ) );
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );

		foreach ( array( $draft, $page, 0, 999999 ) as $id ) {
			$result = $this->service->submit( $this->valid_input( $draft, array( 'category_id' => (string) $id ) ) );
			$this->assertSame( NominationResult::INVALID, $result->outcome, "Category {$id}" );
			$this->assertSame( 'Choose an award category.', $result->errors['category_id'] );
		}
	}

	/**
	 * The same nominee can't be nominated twice in one category, but can in another.
	 */
	public function test_duplicate_nominee_is_refused_with_category_name(): void {
		$category = $this->open_category();
		$other    = $this->open_category( array(), array( 'post_title' => 'Site Manager of the Year' ) );
		$this->nominate( $category );

		$result = $this->service->submit(
			$this->valid_input(
				$category,
				array(
					'nominee_email'   => 'ADA@example.com',
					'nominator_name'  => 'Someone Else',
					'nominator_email' => 'someone@example.com',
				)
			)
		);

		$this->assertSame( NominationResult::DUPLICATE, $result->outcome );
		$this->assertStringContainsString( 'Best Newcomer', $result->errors['nominee_email'] );
		$this->assertStringNotContainsString( 'Grace', $result->errors['nominee_email'], 'The first nominator is never revealed.' );
		$this->assertSame( 1, $this->entry_count() );

		$this->nominate( $other );
		$this->assertSame( 2, $this->entry_count() );
	}

	/**
	 * A withdrawn nomination doesn't block a new one.
	 */
	public function test_withdrawn_entry_does_not_count_as_duplicate(): void {
		$category = $this->open_category();
		$first    = $this->nominate( $category );
		wp_update_post(
			array(
				'ID'          => $first,
				'post_status' => EntryStatus::Withdrawn->value,
			)
		);

		$this->nominate( $category );

		$this->assertSame( 2, $this->entry_count() );
	}

	/**
	 * Self-nomination is refused unless the category allows it.
	 */
	public function test_self_nomination_follows_the_category_setting(): void {
		$strict  = $this->open_category();
		$relaxed = $this->open_category( array( 'allow_self_nomination' => true ) );
		$self    = array( 'nominator_email' => 'ada@example.com' );

		$result = $this->service->submit( $this->valid_input( $strict, $self ) );
		$this->assertSame( NominationResult::INVALID, $result->outcome );
		$this->assertSame(
			'This category does not accept self-nominations. The nominee email must be different from your email.',
			$result->errors['nominee_email']
		);

		$this->nominate( $relaxed, $self );
	}

	/**
	 * A filled-in honeypot is treated as spam and nothing is stored.
	 */
	public function test_honeypot_stops_bots(): void {
		$result = $this->service->submit( $this->valid_input( $this->open_category(), array( 'website' => 'http://spam.example' ) ) );

		$this->assertSame( NominationResult::SPAM, $result->outcome );
		$this->assertSame( 0, $this->entry_count() );
	}

	/**
	 * The sixth nomination in an hour from one address is refused, and other addresses are unaffected.
	 */
	public function test_rate_limit_per_address(): void {
		$category = $this->open_category();

		for ( $i = 1; $i <= 5; $i++ ) {
			$this->nominate( $category, array( 'nominee_email' => "nominee{$i}@example.com" ) );
		}

		$result = $this->service->submit( $this->valid_input( $category, array( 'nominee_email' => 'nominee6@example.com' ) ) );
		$this->assertSame( NominationResult::RATE_LIMITED, $result->outcome );
		$this->assertSame( 'You have sent several nominations in a short time. Please wait an hour and try again.', $result->errors['form'] );

		$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
		$this->nominate( $category, array( 'nominee_email' => 'nominee6@example.com' ) );
		$this->assertSame( 6, $this->entry_count() );
	}

	/**
	 * Submissions with mistakes don't count, so correcting a form never locks a visitor out.
	 */
	public function test_invalid_submissions_do_not_count_towards_the_limit(): void {
		$category = $this->open_category();

		for ( $i = 1; $i <= 10; $i++ ) {
			$this->assertSame( NominationResult::INVALID, $this->service->submit( $this->valid_input( $category, array( 'nominee_email' => 'typo' ) ) )->outcome );
		}

		$this->nominate( $category );
	}

	/**
	 * Duplicate checks count, so the limit slows down anyone probing who has been nominated.
	 */
	public function test_duplicate_probes_count_towards_the_limit(): void {
		$category = $this->open_category();
		$this->nominate( $category );

		for ( $i = 1; $i <= 4; $i++ ) {
			$this->assertSame( NominationResult::DUPLICATE, $this->service->submit( $this->valid_input( $category ) )->outcome );
		}

		$this->assertSame( NominationResult::RATE_LIMITED, $this->service->submit( $this->valid_input( $category ) )->outcome );
	}

	/**
	 * The limit can be changed with a filter.
	 */
	public function test_rate_limit_is_filterable(): void {
		add_filter( 'awardflow_nomination_rate_limit', static fn (): int => 1 );
		$category = $this->open_category();

		$this->nominate( $category );
		$result = $this->service->submit( $this->valid_input( $category, array( 'nominee_email' => 'other@example.com' ) ) );

		$this->assertSame( NominationResult::RATE_LIMITED, $result->outcome );
	}

	/**
	 * Every invalid field gets a message the visitor can act on, and nothing is stored.
	 */
	public function test_validation_messages(): void {
		$result = $this->service->submit(
			$this->valid_input(
				$this->open_category(),
				array(
					'nominee_name'    => '',
					'nominee_email'   => 'not-an-email',
					'statement'       => trim( str_repeat( 'word ', 751 ) ),
					'supporting_url'  => 'javascript:alert(1)',
					'consent'         => '',
					'nominee_company' => str_repeat( 'x', 192 ),
				)
			)
		);

		$this->assertSame( NominationResult::INVALID, $result->outcome );
		$this->assertSame(
			array(
				'nominee_name'    => 'Enter nominee name.',
				'nominee_company' => 'Nominee company must be 191 characters or fewer.',
				'nominee_email'   => 'Nominee email must be a valid email address, like name@example.com.',
				'statement'       => 'Supporting statement must be 750 words or fewer.',
				'supporting_url'  => 'Supporting link must be a web address starting with http:// or https://.',
				'consent'         => 'Confirm that the nominee would be happy to be nominated.',
			),
			$result->errors
		);
		$this->assertSame( 0, $this->entry_count() );
	}

	/**
	 * HTML and scripts are removed from text fields before storage.
	 */
	public function test_markup_is_stripped(): void {
		global $wpdb;

		$entry_id = $this->nominate(
			$this->open_category(),
			array(
				'nominee_name' => '<script>alert(1)</script>Ada <b>Example</b>',
				'statement'    => "Line one<script>alert(1)</script>\nLine two",
			)
		);

		$entry = ( new EntryRepository( $wpdb, new Tables( $wpdb ) ) )->find( $entry_id );
		$this->assertNotNull( $entry );
		$this->assertSame( 'Ada Example', $entry['nominee_name'] );
		$this->assertSame( "Line one\nLine two", $entry['statement'] );
	}

	/**
	 * Sites can add their own rule through the filter.
	 */
	public function test_validation_errors_are_filterable(): void {
		add_filter(
			'awardflow_nomination_validation_errors',
			static function ( array $errors, array $values ): array {
				if ( ! str_ends_with( $values['nominee_email'], '@example.org' ) ) {
					$errors['nominee_email'] = 'Use a work address.';
				}
				return $errors;
			},
			10,
			2
		);

		$result = $this->service->submit( $this->valid_input( $this->open_category() ) );

		$this->assertSame( array( 'nominee_email' => 'Use a work address.' ), $result->errors );
	}

	/**
	 * Only categories open now are offered, by title.
	 */
	public function test_open_categories(): void {
		$open   = $this->open_category( array(), array( 'post_title' => 'B category' ) );
		$first  = $this->open_category( array(), array( 'post_title' => 'A category' ) );
		$closed = $this->open_category( array( 'nomination_closes' => time() - 1 ) );

		$ids = array_map( static fn ( \WP_Post $post ): int => $post->ID, $this->service->open_categories() );

		$this->assertSame( array( $first, $open ), $ids );
		$this->assertNotContains( $closed, $ids );
	}

	/**
	 * Number of entry posts.
	 */
	private function entry_count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', $wpdb->posts, PostType::Entry->value ) );
	}
}
