<?php
/**
 * Tests for the judging and results REST routes.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Rest;

use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\Domain\CategorySettings;

/**
 * Covers auto-balance, /judge/assignments and /results.
 */
final class JudgingRestTest extends RestTestCase {

	/**
	 * A blind-judged category needing one judge per entry to be ranked.
	 *
	 * @var int
	 */
	private int $category;

	/**
	 * An eligible entry with distinctive nominee details.
	 *
	 * @var int
	 */
	private int $entry;

	/**
	 * Its judge.
	 *
	 * @var int
	 */
	private int $judge;

	/**
	 * The judge's assignment.
	 *
	 * @var int
	 */
	private int $assignment;

	/**
	 * Criteria IDs: out of 10, then out of 5.
	 *
	 * @var list<int>
	 */
	private array $criteria;

	/**
	 * Builds one assignment and logs in its judge.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->category   = $this->judging_category(
			array(
				'blind_judging' => true,
				'min_judges'    => 1,
			)
		);
		$this->criteria   = $this->criteria_ids( $this->category );
		$this->entry      = $this->eligible_entry(
			$this->category,
			array(
				'nominee_name'    => 'Hidden Nominee',
				'nominee_company' => 'Hidden Company Ltd',
				'nominator_name'  => 'Hidden Nominator',
			)
		);
		$this->judge      = $this->judge();
		$this->assignment = $this->assign_directly( $this->entry, $this->judge );

		wp_set_current_user( $this->judge );
	}

	/**
	 * The judge's list and assignment hold no nominee details under blind judging.
	 */
	public function test_blind_judging_over_rest(): void {
		$list = $this->request( 'GET', '/judge/assignments' );
		$item = $this->request( 'GET', '/judge/assignments/' . $this->assignment );

		$this->assertSame( 200, $item->get_status() );
		$this->assertSame( array( $this->assignment ), array_column( $this->body( $list ), 'id' ) );
		$this->assertSame( array( 'id', 'reference', 'statement' ), array_keys( $this->body( $item )['entry'] ) );
		$this->assertCount( 2, $this->body( $item )['criteria'] );

		$everything = (string) wp_json_encode( array( $list->get_data(), $item->get_data() ) );
		foreach ( array( 'Hidden Nominee', 'Hidden Company Ltd', 'Hidden Nominator', '@example.com' ) as $private ) {
			$this->assertStringNotContainsString( $private, $everything );
		}
	}

	/**
	 * Invalid scores get 422 with a code per criterion.
	 */
	public function test_invalid_scores_return_422(): void {
		$response = $this->request(
			'PUT',
			'/judge/assignments/' . $this->assignment . '/scores',
			array(
				'scores' => array(
					$this->criteria[0] => 11,
					$this->criteria[1] => 2,
				),
			)
		);

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( array( (string) $this->criteria[0] => 'score_range' ), $this->body( $response )['data']['errors'] );
	}

	/**
	 * A draft saves, a submission locks, and a second write is a conflict.
	 */
	public function test_draft_submit_and_lock(): void {
		$route = '/judge/assignments/' . $this->assignment . '/scores';

		$draft = $this->request(
			'PUT',
			$route,
			array(
				'scores'   => array( $this->criteria[0] => 7 ),
				'comments' => array( $this->criteria[0] => 'Strong' ),
			)
		);
		$this->assertSame( 200, $draft->get_status() );
		$this->assertSame( 'assigned', $this->body( $draft )['status'] );
		$this->assertSame(
			array(
				'score'   => 7,
				'comment' => 'Strong',
			),
			$this->body( $draft )['scores'][ (string) $this->criteria[0] ]
		);

		$submit = $this->request(
			'PUT',
			$route,
			array(
				'scores' => array(
					$this->criteria[0] => 7,
					$this->criteria[1] => 4,
				),
				'submit' => true,
			)
		);
		$this->assertSame( 200, $submit->get_status() );
		$this->assertSame( 'submitted', $this->body( $submit )['status'] );

		$again = $this->request( 'PUT', $route, array( 'scores' => array( $this->criteria[0] => 1 ) ) );
		$this->assertSame( 409, $again->get_status() );
		$this->assertSame( 'awardflow_scores_locked', $this->error_code( $again ) );
	}

	/**
	 * Scores can't be written once the judging window has closed.
	 */
	public function test_closed_window_returns_409(): void {
		$store    = new CategorySettingsStore();
		$settings = $store->get( $this->category );
		$store->save(
			$this->category,
			new CategorySettings(
				$settings->nomination_opens,
				$settings->nomination_closes,
				time() - 2 * DAY_IN_SECONDS,
				time() - DAY_IN_SECONDS,
				blind_judging: true,
				judges_per_entry: 2,
				min_judges: 1
			)
		);

		$response = $this->request( 'PUT', '/judge/assignments/' . $this->assignment . '/scores', array( 'scores' => array( $this->criteria[0] => 7 ) ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'awardflow_judging_closed', $this->error_code( $response ) );
	}

	/**
	 * Declaring a conflict needs a reason, then blocks scoring.
	 */
	public function test_declare_conflict(): void {
		$route = '/judge/assignments/' . $this->assignment . '/conflict';

		$this->assertSame( 400, $this->request( 'POST', $route, array() )->get_status(), 'The reason is required.' );

		$response = $this->request( 'POST', $route, array( 'reason' => 'I mentor the nominee.' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'conflicted', $this->body( $response )['status'] );
		$this->assertSame( AssignmentStatus::Conflicted, $this->assignment_repository()->find( $this->assignment )?->status );
		$this->assertSame( 403, $this->request( 'GET', '/judge/assignments/' . $this->assignment )->get_status() );
	}

	/**
	 * Auto-balance assigns the pool and reports entries still short of judges.
	 */
	public function test_auto_balance(): void {
		$other = $this->eligible_entry( $this->category );
		$this->pool( $this->category, array( $this->judge, $this->judge() ) );
		wp_set_current_user( $this->manager() );

		$response = $this->request( 'POST', '/categories/' . $this->category . '/assignments/auto-balance', array( 'entry_ids' => array( $other ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'assigned' => 2,
				'short'    => array(),
			),
			$this->body( $response )
		);
		$this->assertSame( 404, $this->request( 'POST', '/categories/' . $this->entry . '/assignments/auto-balance' )->get_status() );
	}

	/**
	 * Results list ranked entries with their scores and the total header.
	 */
	public function test_results(): void {
		$this->request(
			'PUT',
			'/judge/assignments/' . $this->assignment . '/scores',
			array(
				'scores' => array(
					$this->criteria[0] => 7,
					$this->criteria[1] => 3,
				),
				'submit' => true,
			)
		);
		wp_set_current_user( $this->manager() );

		$response = $this->request( 'GET', '/results/' . $this->category );
		$body     = $this->body( $response );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '1', $response->get_headers()['X-WP-Total'] );
		$this->assertSame( 1, $body[0]['rank'] );
		$this->assertSame( 'Hidden Nominee', $body[0]['nominee_name'] );
		// (7/10 × 2 + 3/5) ÷ 3 × 100.
		$this->assertEqualsWithDelta( 66.6667, $body[0]['score'], 0.0001 );
		$this->assertSame( 404, $this->request( 'GET', '/results/' . $this->entry )->get_status() );
	}
}
