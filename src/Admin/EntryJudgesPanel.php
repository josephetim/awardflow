<?php
/**
 * Judges on the single-entry screen.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Admin;

use AwardFlow\Capabilities;
use AwardFlow\Domain\AssignmentStatus;
use AwardFlow\PostTypes\JudgePool;
use AwardFlow\Repository\AssignmentRepository;
use AwardFlow\Service\AssignmentService;
use AwardFlow\Service\ScoringService;
use WP_Error;

/**
 * Lists an entry's judges and lets managers add, remove or reopen them.
 */
final class EntryJudgesPanel {

	public const ASSIGN_ACTION   = 'awardflow_assign_judge';
	public const UNASSIGN_ACTION = 'awardflow_unassign_judge';
	public const REOPEN_ACTION   = 'awardflow_reopen_scores';

	/**
	 * Sets the dependencies.
	 *
	 * @param AssignmentRepository $repository Assignment storage.
	 * @param AssignmentService    $service    Assignments.
	 * @param ScoringService       $scoring    Scoring, for reopening.
	 */
	public function __construct(
		private readonly AssignmentRepository $repository,
		private readonly AssignmentService $service,
		private readonly ScoringService $scoring,
	) {}

	/**
	 * Adds the form handlers.
	 */
	public function register(): void {
		foreach ( array( self::ASSIGN_ACTION, self::UNASSIGN_ACTION, self::REOPEN_ACTION ) as $action ) {
			add_action( 'admin_post_' . $action, array( $this, 'handle_request' ) );
		}
	}

	/**
	 * Handles one of the panel's forms, then returns to the entry.
	 */
	public function handle_request(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in handle().
		$post   = wp_unslash( $_POST );
		$entry  = isset( $post['entry_id'] ) && is_scalar( $post['entry_id'] ) ? absint( $post['entry_id'] ) : 0;
		$result = $this->handle( $post );

		wp_safe_redirect(
			add_query_arg(
				array(
					'entry'            => $entry,
					'awardflow_notice' => true === $result ? 'judges_updated' : $result->get_error_code(),
				),
				admin_url( 'admin.php?page=' . EntriesPage::SLUG )
			)
		);
		exit;
	}

	/**
	 * Checks the nonce and runs the requested change.
	 *
	 * @param array<string, mixed> $post Unslashed form values.
	 * @return true|WP_Error
	 */
	public function handle( array $post ): bool|WP_Error {
		$action = isset( $post['action'] ) && is_string( $post['action'] ) ? $post['action'] : '';
		$entry  = isset( $post['entry_id'] ) && is_scalar( $post['entry_id'] ) ? absint( $post['entry_id'] ) : 0;
		$nonce  = isset( $post['_wpnonce'] ) && is_string( $post['_wpnonce'] ) ? $post['_wpnonce'] : '';
		$target = isset( $post['target'] ) && is_scalar( $post['target'] ) ? absint( $post['target'] ) : 0;

		if ( false === wp_verify_nonce( $nonce, $action . '_' . $entry ) ) {
			return new WP_Error( 'awardflow_expired', __( 'The form expired. Try again.', 'awardflow' ) );
		}

		// Assignment IDs from the form must belong to this entry.
		if ( self::ASSIGN_ACTION !== $action ) {
			$assignment = $this->repository->find( $target );
			if ( null === $assignment || $assignment->entry_id !== $entry ) {
				return new WP_Error( 'awardflow_assignment_not_found', __( 'Assignment not found.', 'awardflow' ) );
			}
		}

		$result = match ( $action ) {
			self::ASSIGN_ACTION   => $this->service->assign( $entry, $target ),
			self::UNASSIGN_ACTION => $this->service->unassign( $target ),
			self::REOPEN_ACTION   => $this->scoring->reopen( $target ),
			default               => new WP_Error( 'awardflow_unknown_action', __( 'Unknown action.', 'awardflow' ) ),
		};

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Draws the entry's judges and the forms to change them.
	 *
	 * @param int $entry_id Entry post ID.
	 */
	public function render( int $entry_id ): void {
		if ( ! current_user_can( Capabilities::ASSIGN_JUDGES ) ) {
			return;
		}

		$assignments = $this->repository->for_entry( $entry_id );
		$assigned    = array_map( static fn ( $assignment ): int => $assignment->judge_id, $assignments );
		$available   = array_filter( JudgePool::all_judges(), static fn ( $user ): bool => ! in_array( $user->ID, $assigned, true ) );
		$labels      = array(
			AssignmentStatus::Assigned->value   => __( 'Assigned', 'awardflow' ),
			AssignmentStatus::Reopened->value   => __( 'Reopened', 'awardflow' ),
			AssignmentStatus::Submitted->value  => __( 'Submitted', 'awardflow' ),
			AssignmentStatus::Conflicted->value => __( 'Conflict declared', 'awardflow' ),
		);
		?>
		<h2><?php esc_html_e( 'Judges', 'awardflow' ); ?></h2>
		<?php if ( array() === $assignments ) : ?>
			<p><?php esc_html_e( 'No judges assigned yet.', 'awardflow' ); ?></p>
		<?php else : ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Judge', 'awardflow' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'awardflow' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Conflict reason', 'awardflow' ); ?></th>
						<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'awardflow' ); ?></span></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $assignments as $assignment ) : ?>
						<?php $judge = get_userdata( $assignment->judge_id ); ?>
						<tr>
							<td><?php echo esc_html( false !== $judge ? $judge->display_name : '#' . $assignment->judge_id ); ?></td>
							<td><?php echo esc_html( $labels[ $assignment->status->value ] ); ?></td>
							<td><?php echo esc_html( (string) $this->conflict_reason( $assignment->id ) ); ?></td>
							<td>
								<?php
								if ( AssignmentStatus::Submitted === $assignment->status && current_user_can( Capabilities::MANAGE_AWARDS ) ) {
									$this->button( self::REOPEN_ACTION, $entry_id, $assignment->id, __( 'Reopen scores', 'awardflow' ) );
								} elseif ( AssignmentStatus::Submitted !== $assignment->status ) {
									$this->button( self::UNASSIGN_ACTION, $entry_id, $assignment->id, __( 'Remove', 'awardflow' ) );
								}
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<?php if ( array() !== $available ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="awardflow-assign-judge">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ASSIGN_ACTION ); ?>">
				<input type="hidden" name="entry_id" value="<?php echo esc_attr( (string) $entry_id ); ?>">
				<?php wp_nonce_field( self::ASSIGN_ACTION . '_' . $entry_id ); ?>
				<p>
					<label for="awardflow-add-judge"><?php esc_html_e( 'Add a judge', 'awardflow' ); ?></label>
					<select id="awardflow-add-judge" name="target">
						<?php foreach ( $available as $judge ) : ?>
							<option value="<?php echo esc_attr( (string) $judge->ID ); ?>"><?php echo esc_html( $judge->display_name ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php submit_button( __( 'Assign', 'awardflow' ), 'secondary', 'submit', false ); ?>
				</p>
			</form>
		<?php endif; ?>
		<?php
	}

	/**
	 * A one-button form for an assignment.
	 *
	 * @param string $action        Form action.
	 * @param int    $entry_id      Entry post ID.
	 * @param int    $assignment_id Assignment ID.
	 * @param string $label         Button text.
	 */
	private function button( string $action, int $entry_id, int $assignment_id, string $label ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<input type="hidden" name="entry_id" value="<?php echo esc_attr( (string) $entry_id ); ?>">
			<input type="hidden" name="target" value="<?php echo esc_attr( (string) $assignment_id ); ?>">
			<?php wp_nonce_field( $action . '_' . $entry_id ); ?>
			<button type="submit" class="button button-small"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * The reason a judge gave for a conflict, shown only to people who assign judges.
	 *
	 * @param int $assignment_id Assignment ID.
	 */
	private function conflict_reason( int $assignment_id ): ?string {
		return $this->repository->conflict_reason( $assignment_id );
	}
}
