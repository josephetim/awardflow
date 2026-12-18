<?php
/**
 * Tests for the criteria and judge pool boxes.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Admin;

use AwardFlow\Admin\CategoryJudgingBox;
use AwardFlow\Install\Tables;
use AwardFlow\PostTypes\JudgePool;
use AwardFlow\Repository\CriteriaRepository;
use AwardFlow\Repository\ScoreRepository;
use AwardFlow\Tests\Integration\HtmlAssertions;
use AwardFlow\Tests\Integration\JudgingFixtures;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;

/**
 * Covers AwardFlow\Admin\CategoryJudgingBox.
 */
final class CategoryJudgingBoxTest extends TestCase {

	use NominationFixtures;
	use JudgingFixtures;
	use HtmlAssertions;

	/**
	 * A category open for judging, with two criteria.
	 *
	 * @var int
	 */
	private int $category;

	/**
	 * Creates the category and logs in a manager.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->category = $this->judging_category();
		wp_set_current_user( $this->manager() );
	}

	/**
	 * Clears the submitted form.
	 */
	public function tear_down(): void {
		$_POST = array();

		parent::tear_down();
	}

	/**
	 * Valid criteria replace the old ones; blank rows are ignored.
	 */
	public function test_valid_criteria_are_saved(): void {
		$ids = $this->criteria_ids( $this->category );

		$this->submit(
			array(
				array(
					'id'          => (string) $ids[1],
					'label'       => 'Innovation',
					'description' => 'New ideas',
					'weight'      => '1.5',
					'max_score'   => '10',
				),
				array(
					'id'          => '',
					'label'       => '',
					'description' => '',
					'weight'      => '',
					'max_score'   => '',
				),
			)
		);

		$criteria = $this->criteria()->for_category( $this->category );
		$this->assertCount( 1, $criteria );
		$this->assertSame( $ids[1], $criteria[0]->id );
		$this->assertSame( 1.5, $criteria[0]->weight );
		$this->assertSame( 10, $criteria[0]->max_score );
	}

	/**
	 * Invalid criteria aren't saved, and the problem and input are shown once.
	 */
	public function test_invalid_criteria_are_kept_for_correction(): void {
		$this->submit(
			array(
				array(
					'id'          => '',
					'label'       => 'Impact',
					'description' => '',
					'weight'      => '500',
					'max_score'   => '10',
				),
			)
		);

		$this->assertCount( 2, $this->criteria()->for_category( $this->category ), 'Nothing changed.' );

		$xpath = $this->dom( $this->render_criteria() );
		$this->assertSame( '500', $this->all( $xpath, '//input[@name="awardflow_criteria[0][weight]"]' )[0]->getAttribute( 'value' ) );
		$this->assertStringContainsString( 'Criterion 1: the weight must be', CategoryJudgingBox::message( 1, 'weight_range' ) );

		$again = $this->dom( $this->render_criteria() );
		$this->assertSame( 'Impact', $this->all( $again, '//input[@name="awardflow_criteria[0][label]"]' )[0]->getAttribute( 'value' ), 'Stored criteria are shown after the feedback is used.' );
		$this->assertSame( '2', $this->all( $again, '//input[@name="awardflow_criteria[0][weight]"]' )[0]->getAttribute( 'value' ) );
	}

	/**
	 * Once a judge has saved a score, criteria are read-only and saves are ignored.
	 */
	public function test_criteria_lock_once_scored(): void {
		global $wpdb;

		$assignment = $this->assign_directly( $this->eligible_entry( $this->category ), $this->judge() );
		$found      = $this->assignment_repository()->find( $assignment );
		$this->assertNotNull( $found );
		( new ScoreRepository( $wpdb, new Tables( $wpdb ) ) )->save( $found, array( $this->criteria_ids( $this->category )[0] => 5 ), array() );

		$this->submit(
			array(
				array(
					'id'          => '',
					'label'       => 'Replacement',
					'description' => '',
					'weight'      => '1',
					'max_score'   => '5',
				),
			)
		);

		$this->assertSame( 'Impact', $this->criteria()->for_category( $this->category )[0]->label );
		$xpath = $this->dom( $this->render_criteria() );
		$this->assertSame( array(), $this->all( $xpath, '//input[@type="text" and not(@disabled)]' ) );
		$this->assertCount( 2, $this->all( $xpath, '//tbody/tr' ), 'No blank rows are offered.' );
	}

	/**
	 * Only users who can judge join the pool, and unticking everyone empties it.
	 */
	public function test_judge_pool_is_saved(): void {
		$judge      = $this->judge();
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->submit( null, array( $judge, $subscriber ) );
		$this->assertSame( array( $judge ), ( new JudgePool() )->get( $this->category ) );

		$this->submit( null, array() );
		$this->assertSame( array(), ( new JudgePool() )->get( $this->category ) );
	}

	/**
	 * Without a valid nonce nothing is saved.
	 */
	public function test_bad_nonce_changes_nothing(): void {
		$_POST = array(
			CategoryJudgingBox::NONCE_FIELD => 'forged',
			'awardflow_judges_submitted'    => '1',
			'awardflow_judges'              => array( (string) $this->judge() ),
		);

		$this->box()->save( $this->category );

		$this->assertSame( array(), ( new JudgePool() )->get( $this->category ) );
	}

	/**
	 * Submits the boxes as WordPress would on save.
	 *
	 * @param array<int, array<string, string>>|null $criteria Criteria rows, or null to leave the table out.
	 * @param array<int, int>|null                   $judges   Ticked judges, or null to leave the pool out.
	 */
	private function submit( ?array $criteria, ?array $judges = null ): void {
		$_POST = array( CategoryJudgingBox::NONCE_FIELD => wp_create_nonce( CategoryJudgingBox::NONCE_ACTION ) );

		if ( null !== $criteria ) {
			$_POST['awardflow_criteria'] = $criteria;
		}

		if ( null !== $judges ) {
			$_POST['awardflow_judges_submitted'] = '1';
			$_POST['awardflow_judges']           = array_map( 'strval', $judges );
		}

		$this->box()->save( $this->category );
	}

	/**
	 * The criteria box's HTML.
	 */
	private function render_criteria(): string {
		$post = get_post( $this->category );
		$this->assertInstanceOf( \WP_Post::class, $post );

		ob_start();
		$this->box()->render_criteria( $post );

		return (string) ob_get_clean();
	}

	/**
	 * The box under test.
	 */
	private function box(): CategoryJudgingBox {
		global $wpdb;

		return new CategoryJudgingBox( $this->criteria(), new ScoreRepository( $wpdb, new Tables( $wpdb ) ), new JudgePool() );
	}

	/**
	 * Criteria storage.
	 */
	private function criteria(): CriteriaRepository {
		global $wpdb;

		return new CriteriaRepository( $wpdb, new Tables( $wpdb ) );
	}
}
