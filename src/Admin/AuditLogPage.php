<?php
/**
 * The audit log screen.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Admin;

use AwardFlow\Audit\AuditLogger;
use AwardFlow\Capabilities;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\Repository\AuditRepository;
use AwardFlow\Service\EntryStatusService;

/**
 * Lists audit records, newest first.
 */
final class AuditLogPage {

	public const SLUG      = 'awardflow-audit-log';
	private const PER_PAGE = 50;

	/**
	 * Sets the storage.
	 *
	 * @param AuditRepository $audit Audit log storage.
	 */
	public function __construct( private readonly AuditRepository $audit ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 20 );
	}

	/**
	 * Adds the screen under the Awards menu.
	 */
	public function add_menu(): void {
		add_submenu_page( EntriesPage::SLUG, __( 'Audit log', 'awardflow' ), __( 'Audit log', 'awardflow' ), Capabilities::MANAGE_AWARDS, self::SLUG, array( $this, 'render' ) );
	}

	/**
	 * Draws one page of the log.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_AWARDS ) ) {
			wp_die( esc_html__( 'You are not allowed to view the audit log.', 'awardflow' ), 403 );
		}

		$page  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
		$total = $this->audit->count();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Audit log', 'awardflow' ); ?></h1>
			<p><?php esc_html_e( 'Important actions, newest first. The log stores IDs and codes only, never names or email addresses.', 'awardflow' ); ?></p>
			<?php self::render_records( $this->audit->page( self::PER_PAGE, $page ), true ); ?>
			<?php
			$links = paginate_links(
				array(
					'base'    => add_query_arg( 'paged', '%#%' ),
					'format'  => '',
					'current' => $page,
					'total'   => (int) ceil( $total / self::PER_PAGE ),
				)
			);
			if ( is_string( $links ) ) {
				echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>';
			}
			?>
		</div>
		<?php
	}

	/**
	 * Draws a table of records. Also used for one entry's history.
	 *
	 * @param list<array{id: int, actor_id: int|null, action: string, context: array<string, mixed>, created_at: string, object_type?: string, object_id?: int}> $records     Records.
	 * @param bool                                                                                                                                               $show_object Whether to add a column naming the object.
	 */
	public static function render_records( array $records, bool $show_object ): void {
		if ( array() === $records ) {
			echo '<p>' . esc_html__( 'Nothing recorded yet.', 'awardflow' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'When', 'awardflow' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Who', 'awardflow' ); ?></th>
					<th scope="col"><?php esc_html_e( 'What', 'awardflow' ); ?></th>
					<?php if ( $show_object ) : ?>
						<th scope="col"><?php esc_html_e( 'Item', 'awardflow' ); ?></th>
					<?php endif; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $records as $record ) : ?>
					<tr>
						<td><?php echo esc_html( EntriesPage::local_time( $record['created_at'] ) ); ?></td>
						<td><?php echo esc_html( self::actor( $record['actor_id'] ) ); ?></td>
						<td><?php echo esc_html( self::describe( $record['action'], $record['context'] ) ); ?></td>
						<?php if ( $show_object ) : ?>
							<td>
								<?php if ( 'entry' === ( $record['object_type'] ?? '' ) && ( $record['object_id'] ?? 0 ) > 0 ) : ?>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . EntriesPage::SLUG . '&entry=' . (int) $record['object_id'] ) ); ?>">
										<?php
										/* translators: %d: entry ID. */
										echo esc_html( sprintf( __( 'Entry #%d', 'awardflow' ), (int) $record['object_id'] ) );
										?>
									</a>
								<?php else : ?>
									—
								<?php endif; ?>
							</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Describes a record in words.
	 *
	 * @param string               $action  Action code.
	 * @param array<string, mixed> $context Record context.
	 */
	public static function describe( string $action, array $context ): string {
		switch ( $action ) {
			case AuditLogger::ENTRY_CREATED:
				return __( 'Nomination received', 'awardflow' );
			case AuditLogger::ENTRY_STATUS_CHANGED:
				return sprintf(
					/* translators: 1: previous status, 2: new status. */
					__( 'Status changed from %1$s to %2$s', 'awardflow' ),
					self::status_label( $context['from'] ?? '' ),
					self::status_label( $context['to'] ?? '' )
				);
			case 'entries.exported':
				/* translators: %d: number of entries. */
				return sprintf( __( 'Exported %d entries to CSV', 'awardflow' ), (int) ( $context['count'] ?? 0 ) );
			case 'assignment.created':
				/* translators: %s: judge name. */
				return sprintf( __( 'Judge assigned: %s', 'awardflow' ), self::actor( self::int( $context['judge_id'] ?? null ) ) );
			case 'assignment.removed':
				/* translators: %s: judge name. */
				return sprintf( __( 'Judge removed: %s', 'awardflow' ), self::actor( self::int( $context['judge_id'] ?? null ) ) );
			case 'assignments.balanced':
				/* translators: %d: number of assignments. */
				return sprintf( __( 'Judges auto-assigned: %d new assignments', 'awardflow' ), (int) ( $context['assigned'] ?? 0 ) );
			case 'scores.submitted':
				/* translators: %s: judge name. */
				return sprintf( __( 'Scores submitted by %s', 'awardflow' ), self::actor( self::int( $context['judge_id'] ?? null ) ) );
			case 'assignment.conflicted':
				/* translators: %s: judge name. */
				return sprintf( __( 'Conflict of interest declared by %s', 'awardflow' ), self::actor( self::int( $context['judge_id'] ?? null ) ) );
			case 'assignment.reopened':
				/* translators: %s: judge name. */
				return sprintf( __( 'Scores reopened for %s', 'awardflow' ), self::actor( self::int( $context['judge_id'] ?? null ) ) );
			case 'results.shortlisted':
				/* translators: %d: number of entries. */
				return sprintf( __( 'Shortlisted the top entries: %d moved to the shortlist', 'awardflow' ), (int) ( $context['shortlisted'] ?? 0 ) );
			case 'judge.reminded':
				/* translators: %s: judge name. */
				return sprintf( __( 'Reminder sent to %s', 'awardflow' ), self::actor( self::int( $context['judge_id'] ?? null ) ) );
			default:
				return $action;
		}
	}

	/**
	 * A status label from a stored code.
	 *
	 * @param mixed $value Stored status code.
	 */
	private static function status_label( mixed $value ): string {
		$status = EntryStatus::tryFrom( is_string( $value ) ? $value : '' );

		return null !== $status ? EntryStatusService::label( $status ) : ( is_string( $value ) ? $value : '' );
	}

	/**
	 * A stored ID as an integer, or null.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function int( mixed $value ): ?int {
		return is_int( $value ) ? $value : null;
	}

	/**
	 * The name of the user who acted.
	 *
	 * @param int|null $actor_id User ID, or null.
	 */
	private static function actor( ?int $actor_id ): string {
		if ( null === $actor_id ) {
			return __( 'Visitor', 'awardflow' );
		}

		$user = get_userdata( $actor_id );

		/* translators: %d: user ID. */
		return false !== $user ? $user->display_name : sprintf( __( 'Deleted user #%d', 'awardflow' ), $actor_id );
	}
}
