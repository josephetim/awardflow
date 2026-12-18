<?php
/**
 * Criteria and judges for a category.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Admin;

use AwardFlow\Domain\CriteriaRules;
use AwardFlow\PostTypes\JudgePool;
use AwardFlow\PostTypes\PostType;
use AwardFlow\Repository\CriteriaRepository;
use AwardFlow\Repository\ScoreRepository;
use WP_Post;

/**
 * Two boxes on the category edit screen: scoring criteria, and the judge pool.
 *
 * Criteria are locked once any judge has saved a score in the category,
 * because changing a maximum or deleting a criterion would silently change
 * scores already given.
 */
final class CategoryJudgingBox {

	public const NONCE_ACTION = 'awardflow_save_judging';
	public const NONCE_FIELD  = 'awardflow_judging_nonce';
	private const BLANK_ROWS  = 3;

	/**
	 * Sets the dependencies.
	 *
	 * @param CriteriaRepository $criteria Criteria storage.
	 * @param ScoreRepository    $scores   Score storage.
	 * @param JudgePool          $pool     Judge pools.
	 */
	public function __construct(
		private readonly CriteriaRepository $criteria,
		private readonly ScoreRepository $scores,
		private readonly JudgePool $pool,
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'add_meta_boxes_' . PostType::Category->value, array( $this, 'add' ) );
		add_action( 'save_post_' . PostType::Category->value, array( $this, 'save' ) );
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
	}

	/**
	 * Adds the boxes.
	 */
	public function add(): void {
		add_meta_box( 'awardflow-criteria', __( 'Scoring criteria', 'awardflow' ), array( $this, 'render_criteria' ), PostType::Category->value, 'normal', 'default' );
		add_meta_box( 'awardflow-judges', __( 'Judges', 'awardflow' ), array( $this, 'render_pool' ), PostType::Category->value, 'side', 'default' );
	}

	/**
	 * Draws the criteria table, with blank rows for new criteria.
	 *
	 * @param WP_Post $post The category.
	 */
	public function render_criteria( WP_Post $post ): void {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		$locked = $this->scores->category_has_scores( $post->ID );
		// Notices are drawn before boxes, so the box is the last to read the feedback, and forgets it.
		$feedback = $this->feedback( $post->ID, true );
		$rows     = null !== $feedback ? $feedback['rows'] : array_map(
			static fn ( $criterion ): array => array(
				'id'          => (string) $criterion->id,
				'label'       => $criterion->label,
				'description' => $criterion->description,
				'weight'      => (string) $criterion->weight,
				'max_score'   => (string) $criterion->max_score,
			),
			$this->criteria->for_category( $post->ID )
		);

		if ( ! $locked ) {
			for ( $i = 0; $i < self::BLANK_ROWS; $i++ ) {
				$rows[] = array(
					'id'          => '',
					'label'       => '',
					'description' => '',
					'weight'      => '',
					'max_score'   => '',
				);
			}
		}
		?>
		<p>
			<?php
			if ( $locked ) {
				esc_html_e( 'Judges have started scoring, so the criteria can no longer change.', 'awardflow' );
			} else {
				esc_html_e( 'Judges score each criterion from 0 to its maximum. The weight sets how much it counts towards the total. Leave a row empty to remove it.', 'awardflow' );
			}
			?>
		</p>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Criterion', 'awardflow' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Guidance for judges', 'awardflow' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Weight', 'awardflow' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Maximum score', 'awardflow' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $index => $row ) : ?>
					<?php $number = $index + 1; ?>
					<tr>
						<td>
							<input type="hidden" name="awardflow_criteria[<?php echo esc_attr( (string) $index ); ?>][id]" value="<?php echo esc_attr( $row['id'] ); ?>">
							<label class="screen-reader-text" for="awardflow-criterion-<?php echo esc_attr( (string) $number ); ?>-label">
								<?php
								/* translators: %d: row number. */
								echo esc_html( sprintf( __( 'Criterion %d name', 'awardflow' ), $number ) );
								?>
							</label>
							<input type="text" class="widefat" id="awardflow-criterion-<?php echo esc_attr( (string) $number ); ?>-label" name="awardflow_criteria[<?php echo esc_attr( (string) $index ); ?>][label]" value="<?php echo esc_attr( $row['label'] ); ?>" maxlength="191" <?php disabled( $locked ); ?>>
						</td>
						<td>
							<label class="screen-reader-text" for="awardflow-criterion-<?php echo esc_attr( (string) $number ); ?>-description">
								<?php
								/* translators: %d: row number. */
								echo esc_html( sprintf( __( 'Criterion %d guidance', 'awardflow' ), $number ) );
								?>
							</label>
							<input type="text" class="widefat" id="awardflow-criterion-<?php echo esc_attr( (string) $number ); ?>-description" name="awardflow_criteria[<?php echo esc_attr( (string) $index ); ?>][description]" value="<?php echo esc_attr( $row['description'] ); ?>" <?php disabled( $locked ); ?>>
						</td>
						<td>
							<label class="screen-reader-text" for="awardflow-criterion-<?php echo esc_attr( (string) $number ); ?>-weight">
								<?php
								/* translators: %d: row number. */
								echo esc_html( sprintf( __( 'Criterion %d weight', 'awardflow' ), $number ) );
								?>
							</label>
							<input type="number" class="small-text" id="awardflow-criterion-<?php echo esc_attr( (string) $number ); ?>-weight" name="awardflow_criteria[<?php echo esc_attr( (string) $index ); ?>][weight]" value="<?php echo esc_attr( $row['weight'] ); ?>" min="0.1" max="100" step="0.1" <?php disabled( $locked ); ?>>
						</td>
						<td>
							<label class="screen-reader-text" for="awardflow-criterion-<?php echo esc_attr( (string) $number ); ?>-max">
								<?php
								/* translators: %d: row number. */
								echo esc_html( sprintf( __( 'Criterion %d maximum score', 'awardflow' ), $number ) );
								?>
							</label>
							<input type="number" class="small-text" id="awardflow-criterion-<?php echo esc_attr( (string) $number ); ?>-max" name="awardflow_criteria[<?php echo esc_attr( (string) $index ); ?>][max_score]" value="<?php echo esc_attr( $row['max_score'] ); ?>" min="1" max="100" step="1" <?php disabled( $locked ); ?>>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Draws the judge pool checkboxes.
	 *
	 * @param WP_Post $post The category.
	 */
	public function render_pool( WP_Post $post ): void {
		$judges = JudgePool::all_judges();
		$chosen = $this->pool->get( $post->ID );

		if ( array() === $judges ) {
			echo '<p>' . esc_html__( 'No users can judge yet. Give users the Awards Judge role first.', 'awardflow' ) . '</p>';
			return;
		}
		?>
		<fieldset>
			<legend><?php esc_html_e( 'Judges who can be assigned to this category\'s entries', 'awardflow' ); ?></legend>
			<input type="hidden" name="awardflow_judges_submitted" value="1">
			<?php foreach ( $judges as $judge ) : ?>
				<label style="display:block">
					<input type="checkbox" name="awardflow_judges[]" value="<?php echo esc_attr( (string) $judge->ID ); ?>" <?php checked( in_array( $judge->ID, $chosen, true ) ); ?>>
					<?php echo esc_html( $judge->display_name ); ?>
				</label>
			<?php endforeach; ?>
		</fieldset>
		<?php
	}

	/**
	 * Saves the criteria and the judge pool.
	 *
	 * @param int $post_id Category post ID.
	 */
	public function save( int $post_id ): void {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
			return;
		}

		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( isset( $_POST['awardflow_judges_submitted'] ) ) {
			$judges = isset( $_POST['awardflow_judges'] ) && is_array( $_POST['awardflow_judges'] ) ? array_map( 'absint', wp_unslash( $_POST['awardflow_judges'] ) ) : array();
			$this->pool->set( $post_id, array_values( $judges ) );
		}

		// Disabled fields aren't submitted, so a locked table sends nothing.
		if ( ! isset( $_POST['awardflow_criteria'] ) || ! is_array( $_POST['awardflow_criteria'] ) || $this->scores->category_has_scores( $post_id ) ) {
			return;
		}

		$rows = array();
		foreach ( wp_unslash( $_POST['awardflow_criteria'] ) as $row ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is sanitised below.
			if ( is_array( $row ) ) {
				$rows[] = array(
					'id'          => isset( $row['id'] ) && is_string( $row['id'] ) ? (string) absint( $row['id'] ) : '',
					'label'       => isset( $row['label'] ) && is_string( $row['label'] ) ? sanitize_text_field( $row['label'] ) : '',
					'description' => isset( $row['description'] ) && is_string( $row['description'] ) ? sanitize_text_field( $row['description'] ) : '',
					'weight'      => isset( $row['weight'] ) && is_string( $row['weight'] ) ? sanitize_text_field( $row['weight'] ) : '',
					'max_score'   => isset( $row['max_score'] ) && is_string( $row['max_score'] ) ? sanitize_text_field( $row['max_score'] ) : '',
				);
			}
		}

		$result = CriteriaRules::parse( $post_id, $rows );

		if ( array() !== $result['errors'] ) {
			set_transient(
				$this->feedback_key( $post_id ),
				array(
					'errors' => $result['errors'],
					'rows'   => array_values( array_filter( $rows, static fn ( array $row ): bool => '' !== $row['label'] . $row['description'] . $row['weight'] . $row['max_score'] ) ),
				),
				MINUTE_IN_SECONDS
			);
			return;
		}

		delete_transient( $this->feedback_key( $post_id ) );
		$this->criteria->replace( $post_id, $result['criteria'] );
	}

	/**
	 * Explains criteria that weren't saved.
	 */
	public function render_notice(): void {
		$screen = get_current_screen();
		$post   = get_post();

		if ( null === $screen || PostType::Category->value !== $screen->id || null === $post ) {
			return;
		}

		$feedback = $this->feedback( $post->ID, false );

		if ( null === $feedback ) {
			return;
		}

		echo '<div class="notice notice-error"><p>' . esc_html__( 'The scoring criteria were not saved:', 'awardflow' ) . '</p><ul class="ul-disc">';

		foreach ( $feedback['errors'] as $row => $code ) {
			echo '<li>' . esc_html( self::message( $row, $code ) ) . '</li>';
		}

		echo '</ul></div>';
	}

	/**
	 * Explains a criteria problem.
	 *
	 * @param int    $row  Row number, from 1, or 0 for the whole table.
	 * @param string $code Problem code.
	 */
	public static function message( int $row, string $code ): string {
		$text = match ( $code ) {
			'label_required'  => __( 'enter a name for the criterion.', 'awardflow' ),
			'label_too_long'  => __( 'the name must be 191 characters or fewer.', 'awardflow' ),
			/* translators: 1: lowest weight, 2: highest weight. */
			'weight_range'    => sprintf( __( 'the weight must be a number from %1$s to %2$s.', 'awardflow' ), number_format_i18n( CriteriaRules::MIN_WEIGHT, 1 ), number_format_i18n( CriteriaRules::MAX_WEIGHT ) ),
			/* translators: %d: highest allowed maximum score. */
			'max_score_range' => sprintf( __( 'the maximum score must be a whole number from 1 to %d.', 'awardflow' ), CriteriaRules::MAX_SCORE_CAP ),
			/* translators: %d: most criteria allowed. */
			'too_many'        => sprintf( __( 'a category can have at most %d criteria.', 'awardflow' ), CriteriaRules::MAX_CRITERIA ),
			default           => __( 'check this row.', 'awardflow' ),
		};

		/* translators: 1: row number, 2: what is wrong. */
		return 0 === $row ? ucfirst( $text ) : sprintf( __( 'Criterion %1$d: %2$s', 'awardflow' ), $row, $text );
	}

	/**
	 * The rows and errors from a save that failed, if any.
	 *
	 * @param int  $post_id Category post ID.
	 * @param bool $forget  Whether to delete them after reading.
	 * @return array{errors: array<int, string>, rows: list<array{id: string, label: string, description: string, weight: string, max_score: string}>}|null
	 */
	private function feedback( int $post_id, bool $forget ): ?array {
		$feedback = get_transient( $this->feedback_key( $post_id ) );

		if ( $forget ) {
			delete_transient( $this->feedback_key( $post_id ) );
		}

		if ( ! is_array( $feedback ) || ! isset( $feedback['errors'], $feedback['rows'] ) || ! is_array( $feedback['errors'] ) || ! is_array( $feedback['rows'] ) ) {
			return null;
		}

		$rows = array();
		foreach ( $feedback['rows'] as $row ) {
			$rows[] = array(
				'id'          => (string) ( $row['id'] ?? '' ),
				'label'       => (string) ( $row['label'] ?? '' ),
				'description' => (string) ( $row['description'] ?? '' ),
				'weight'      => (string) ( $row['weight'] ?? '' ),
				'max_score'   => (string) ( $row['max_score'] ?? '' ),
			);
		}

		return array(
			'errors' => array_map( 'strval', $feedback['errors'] ),
			'rows'   => $rows,
		);
	}

	/**
	 * Where a failed save is remembered for the next page load.
	 *
	 * @param int $post_id Category post ID.
	 */
	private function feedback_key( int $post_id ): string {
		return 'awardflow_criteria_feedback_' . get_current_user_id() . '_' . $post_id;
	}
}
