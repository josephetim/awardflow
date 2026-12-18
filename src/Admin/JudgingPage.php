<?php
/**
 * The judging progress screen.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Admin;

use AwardFlow\Capabilities;
use AwardFlow\Service\AssignmentService;
use AwardFlow\Service\ProgressService;

/**
 * Completion per category and per judge, overdue judges, reminders, and auto-assignment.
 */
final class JudgingPage {

	public const SLUG          = 'awardflow-judging';
	public const ASSIGN_ACTION = 'awardflow_auto_assign';
	public const REMIND_ACTION = 'awardflow_send_reminder';
	private const NOTICE_ARG   = 'awardflow_notice';

	/**
	 * Sets the dependencies.
	 *
	 * @param ProgressService   $progress    Progress and reminders.
	 * @param AssignmentService $assignments Assignments.
	 */
	public function __construct(
		private readonly ProgressService $progress,
		private readonly AssignmentService $assignments,
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 15 );
		add_action( 'admin_post_' . self::ASSIGN_ACTION, array( $this, 'handle_assign' ) );
		add_action( 'admin_post_' . self::REMIND_ACTION, array( $this, 'handle_remind' ) );
	}

	/**
	 * Adds the screen under the Awards menu.
	 */
	public function add_menu(): void {
		add_submenu_page( EntriesPage::SLUG, __( 'Judging progress', 'awardflow' ), __( 'Judging', 'awardflow' ), Capabilities::ASSIGN_JUDGES, self::SLUG, array( $this, 'render' ) );
	}

	/**
	 * Runs auto-assignment for a category, then returns to the screen.
	 */
	public function handle_assign(): void {
		$category = isset( $_POST['category_id'] ) ? absint( $_POST['category_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked on the next line.
		check_admin_referer( self::ASSIGN_ACTION . '_' . $category );

		$result = $this->assignments->auto_assign( $category );

		$args = is_wp_error( $result )
			? array( self::NOTICE_ARG => $result->get_error_code() )
			: array(
				self::NOTICE_ARG  => 'assigned',
				'awardflow_count' => $result['assigned'],
				'awardflow_short' => count( $result['short'] ),
			);

		wp_safe_redirect( add_query_arg( $args + array( 'category' => $category ), $this->url() ) );
		exit;
	}

	/**
	 * Sends a reminder to one judge, then returns to the screen.
	 */
	public function handle_remind(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked on the next line.
		$category = isset( $_POST['category_id'] ) ? absint( $_POST['category_id'] ) : 0;
		$judge    = isset( $_POST['judge_id'] ) ? absint( $_POST['judge_id'] ) : 0;
		// phpcs:enable
		check_admin_referer( self::REMIND_ACTION . '_' . $category . '_' . $judge );

		$result = $this->progress->remind( $category, $judge );

		wp_safe_redirect(
			add_query_arg(
				array(
					'category'       => $category,
					self::NOTICE_ARG => true === $result ? 'reminded' : $result->get_error_code(),
				),
				$this->url()
			)
		);
		exit;
	}

	/**
	 * Draws the overview, or one category when ?category= is set.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::ASSIGN_JUDGES ) ) {
			wp_die( esc_html__( 'You are not allowed to manage judging.', 'awardflow' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view.
		$category = isset( $_GET['category'] ) ? absint( $_GET['category'] ) : 0;

		echo '<div class="wrap">';
		$this->render_notice();

		if ( $category > 0 ) {
			$this->render_category( $category );
		} else {
			$this->render_overview();
		}

		echo '</div>';
	}

	/**
	 * Address of this screen.
	 */
	public function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Draws completion for every category.
	 */
	private function render_overview(): void {
		?>
		<h1><?php esc_html_e( 'Judging progress', 'awardflow' ); ?></h1>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Category', 'awardflow' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Submitted', 'awardflow' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Conflicts', 'awardflow' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Judging closes', 'awardflow' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $this->progress->categories() as $row ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( add_query_arg( 'category', $row['category_id'], $this->url() ) ); ?>"><?php echo esc_html( $row['category'] ); ?></a></td>
						<td><?php echo esc_html( self::completion( $row['submitted'], $row['active'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $row['conflicted'] ) ); ?></td>
						<td><?php echo esc_html( self::date( $row['judging_closes'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Draws one category: auto-assignment and completion per judge.
	 *
	 * @param int $category_id Category post ID.
	 */
	private function render_category( int $category_id ): void {
		$judges = $this->progress->judges( $category_id );
		?>
		<h1>
			<?php
			/* translators: %s: category name. */
			echo esc_html( sprintf( __( 'Judging: %s', 'awardflow' ), get_the_title( $category_id ) ) );
			?>
		</h1>
		<p><a href="<?php echo esc_url( $this->url() ); ?>"><?php esc_html_e( 'All categories', 'awardflow' ); ?></a></p>

		<h2><?php esc_html_e( 'Assign judges', 'awardflow' ); ?></h2>
		<p><?php esc_html_e( 'Gives every eligible entry the number of judges set for the category, choosing from its judge pool and spreading the work evenly. Judges with a declared conflict are skipped. Running it again only fills gaps.', 'awardflow' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ASSIGN_ACTION ); ?>">
			<input type="hidden" name="category_id" value="<?php echo esc_attr( (string) $category_id ); ?>">
			<?php wp_nonce_field( self::ASSIGN_ACTION . '_' . $category_id ); ?>
			<?php submit_button( __( 'Auto-assign judges', 'awardflow' ), 'secondary', 'submit', false ); ?>
		</form>

		<h2><?php esc_html_e( 'Judges', 'awardflow' ); ?></h2>
		<?php if ( array() === $judges ) : ?>
			<p><?php esc_html_e( 'No judges are assigned in this category yet.', 'awardflow' ); ?></p>
		<?php else : ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Judge', 'awardflow' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Submitted', 'awardflow' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'awardflow' ); ?></th>
						<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'awardflow' ); ?></span></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $judges as $judge ) : ?>
						<tr>
							<td><?php echo esc_html( $judge['name'] ); ?></td>
							<td><?php echo esc_html( self::completion( $judge['submitted'], $judge['active'] ) ); ?></td>
							<td>
								<?php
								if ( 0 === $judge['remaining'] ) {
									esc_html_e( 'Done', 'awardflow' );
								} elseif ( $judge['overdue'] ) {
									echo '<strong>' . esc_html__( 'Overdue', 'awardflow' ) . '</strong>';
								} else {
									esc_html_e( 'In progress', 'awardflow' );
								}
								?>
							</td>
							<td>
								<?php if ( $judge['remaining'] > 0 ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<input type="hidden" name="action" value="<?php echo esc_attr( self::REMIND_ACTION ); ?>">
										<input type="hidden" name="category_id" value="<?php echo esc_attr( (string) $category_id ); ?>">
										<input type="hidden" name="judge_id" value="<?php echo esc_attr( (string) $judge['judge_id'] ); ?>">
										<?php wp_nonce_field( self::REMIND_ACTION . '_' . $category_id . '_' . $judge['judge_id'] ); ?>
										<button type="submit" class="button button-small">
											<?php esc_html_e( 'Send reminder', 'awardflow' ); ?>
											<span class="screen-reader-text"><?php echo esc_html( $judge['name'] ); ?></span>
										</button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}

	/**
	 * Shows the result of the last action.
	 */
	private function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only.
		$notice = isset( $_GET[ self::NOTICE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE_ARG ] ) ) : '';
		$count  = isset( $_GET['awardflow_count'] ) ? absint( $_GET['awardflow_count'] ) : 0;
		$short  = isset( $_GET['awardflow_short'] ) ? absint( $_GET['awardflow_short'] ) : 0;
		// phpcs:enable

		if ( '' === $notice ) {
			return;
		}

		$type    = 'error';
		$message = match ( $notice ) {
			'awardflow_empty_pool'             => __( 'Choose the judges for this category first, in its Judges box.', 'awardflow' ),
			'awardflow_reminder_rate_limited'  => __( 'A reminder was already sent to this judge in the last 24 hours.', 'awardflow' ),
			'awardflow_nothing_to_remind'      => __( 'This judge has nothing left to score in this category.', 'awardflow' ),
			'awardflow_forbidden'              => __( 'You are not allowed to do that.', 'awardflow' ),
			default                            => __( 'Something went wrong. Try again.', 'awardflow' ),
		};

		if ( 'reminded' === $notice ) {
			$type    = 'success';
			$message = __( 'Reminder sent.', 'awardflow' );
		} elseif ( 'assigned' === $notice ) {
			$type = $short > 0 ? 'warning' : 'success';
			/* translators: %d: number of assignments. */
			$message = sprintf( _n( '%d assignment made.', '%d assignments made.', $count, 'awardflow' ), $count );
			if ( $short > 0 ) {
				/* translators: %d: number of entries. */
				$message .= ' ' . sprintf( _n( '%d entry still needs judges: add more judges to the pool.', '%d entries still need judges: add more judges to the pool.', $short, 'awardflow' ), $short );
			}
		}

		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( $message ) );
	}

	/**
	 * "7 of 12 (58%)".
	 *
	 * @param int $done  Submitted.
	 * @param int $total Assigned.
	 */
	private static function completion( int $done, int $total ): string {
		if ( 0 === $total ) {
			return __( 'None assigned', 'awardflow' );
		}

		/* translators: 1: submitted, 2: assigned, 3: percentage. */
		return sprintf( __( '%1$d of %2$d (%3$d%%)', 'awardflow' ), $done, $total, (int) floor( $done / $total * 100 ) );
	}

	/**
	 * A timestamp in the site's date format.
	 *
	 * @param int|null $timestamp Unix timestamp.
	 */
	private static function date( ?int $timestamp ): string {
		return null === $timestamp ? '—' : (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $timestamp );
	}
}
