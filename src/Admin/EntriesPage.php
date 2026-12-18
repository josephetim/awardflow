<?php
/**
 * The Awards menu and the Entries screens.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Admin;

use AwardFlow\Audit\AuditLogger;
use AwardFlow\Capabilities;
use AwardFlow\Domain\EntryStatusTransitions;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\PostTypes\PostType;
use AwardFlow\Repository\AssignmentRepository;
use AwardFlow\Repository\AuditRepository;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Service\AssignmentService;
use AwardFlow\Service\EntryStatusService;
use AwardFlow\Service\NominationFields;
use WP_Error;

/**
 * Adds the top-level Awards menu, whose first screen lists entries, and the single-entry screen.
 *
 * Request handling is split from output: bulk actions and exports run on the
 * screen's load hook, before any HTML, so they can redirect or stream a file.
 * The parts that change data take plain arrays, so tests can call them.
 */
final class EntriesPage {

	public const SLUG          = 'awardflow';
	public const STATUS_ACTION = 'awardflow_change_status';
	private const BULK_NONCE   = 'bulk-entries';
	private const NOTICE_ARG   = 'awardflow_notice';
	private const MAX_EXPORT   = 5000;

	/**
	 * Screen option for entries per page.
	 *
	 * It lives here, not on EntriesListTable: reading a class constant loads the
	 * class, and its parent WP_List_Table isn't loaded when the plugin starts.
	 */
	public const PER_PAGE_OPTION = 'awardflow_entries_per_page';

	/**
	 * Sets the dependencies.
	 *
	 * @param EntryRepository           $entries Entry storage.
	 * @param AuditRepository           $audit   Audit log storage.
	 * @param EntryStatusService        $status  Status changes.
	 * @param AuditLogger               $logger  Audit log.
	 * @param EntryJudgesPanel|null     $judges      Judges section of the entry screen.
	 * @param AssignmentService|null    $assigner    Assignments, for the bulk action.
	 * @param AssignmentRepository|null $assignments Assignment storage, for the list's Judges column.
	 */
	public function __construct(
		private readonly EntryRepository $entries,
		private readonly AuditRepository $audit,
		private readonly EntryStatusService $status,
		private readonly AuditLogger $logger,
		private readonly ?EntryJudgesPanel $judges = null,
		private readonly ?AssignmentService $assigner = null,
		private readonly ?AssignmentRepository $assignments = null,
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		// Before priority 10, when WordPress adds the Categories screen under this menu.
		add_action( 'admin_menu', array( $this, 'add_menu' ), 9 );
		add_action( 'admin_post_' . self::STATUS_ACTION, array( $this, 'handle_status_request' ) );
		add_filter( 'set_screen_option_' . self::PER_PAGE_OPTION, array( self::class, 'save_per_page' ), 10, 3 );
	}

	/**
	 * Adds the Awards menu and its Entries screen.
	 */
	public function add_menu(): void {
		$hook = add_menu_page(
			__( 'Entries', 'awardflow' ),
			__( 'Awards', 'awardflow' ),
			Capabilities::REVIEW_ENTRIES,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-awards',
			26
		);
		add_submenu_page( self::SLUG, __( 'Entries', 'awardflow' ), __( 'Entries', 'awardflow' ), Capabilities::REVIEW_ENTRIES, self::SLUG, array( $this, 'render' ) );

		add_action( 'load-' . $hook, array( $this, 'load' ) );
	}

	/**
	 * Runs before the screen is drawn: adds the per-page option and handles bulk actions.
	 */
	public function load(): void {
		add_screen_option(
			'per_page',
			array(
				'default' => 20,
				'option'  => self::PER_PAGE_OPTION,
			)
		);

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The nonce is checked before anything is done.
		$action = isset( $_POST['action'] ) && '-1' !== $_POST['action'] ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		if ( '' === $action && isset( $_POST['action2'] ) ) {
			$action = sanitize_key( wp_unslash( $_POST['action2'] ) );
		}

		if ( ! in_array( $action, array( 'awardflow_eligible', 'awardflow_ineligible', 'awardflow_export', 'awardflow_assign' ), true ) ) {
			return;
		}

		check_admin_referer( self::BULK_NONCE );

		$ids    = isset( $_POST['entry'] ) && is_array( $_POST['entry'] ) ? array_map( 'absint', wp_unslash( $_POST['entry'] ) ) : array();
		$reason = isset( $_POST['awardflow_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['awardflow_reason'] ) ) : '';
		// phpcs:enable

		if ( 'awardflow_export' === $action ) {
			$this->send_export( array_values( $ids ) );
		}

		$result   = 'awardflow_assign' === $action ? $this->bulk_assign( array_values( $ids ) ) : $this->bulk_change( $action, array_values( $ids ), $reason );
		$redirect = add_query_arg(
			array(
				self::NOTICE_ARG     => 'awardflow_assign' === $action ? 'bulk_assign' : 'bulk',
				'awardflow_done'     => $result['done'],
				'awardflow_failed'   => $result['failed'],
				'awardflow_bulk_err' => $result['error'],
			),
			wp_get_referer() ? wp_get_referer() : $this->url()
		);

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Changes the status of several entries.
	 *
	 * @param string          $action awardflow_eligible or awardflow_ineligible.
	 * @param array<int, int> $ids    Entry IDs.
	 * @param string          $reason Reason, needed for ineligible.
	 * @return array{done: int, failed: int, error: string} Error is the code of the first failure.
	 */
	public function bulk_change( string $action, array $ids, string $reason ): array {
		$to     = 'awardflow_ineligible' === $action ? EntryStatus::Ineligible : EntryStatus::Eligible;
		$result = array(
			'done'   => 0,
			'failed' => 0,
			'error'  => '',
		);

		if ( array() === $ids ) {
			$result['error'] = 'awardflow_nothing_selected';
			return $result;
		}

		if ( EntryStatusTransitions::needs_reason( $to ) && '' === trim( $reason ) ) {
			$result['failed'] = count( $ids );
			$result['error']  = 'awardflow_reason_required';
			return $result;
		}

		foreach ( $ids as $id ) {
			$changed = $this->status->change( $id, $to, $reason );

			if ( true === $changed ) {
				++$result['done'];
				continue;
			}

			++$result['failed'];
			if ( '' === $result['error'] ) {
				$result['error'] = (string) $changed->get_error_code();
			}
		}

		return $result;
	}

	/**
	 * Auto-assigns judges to the selected entries, category by category.
	 *
	 * @param array<int, int> $ids Entry IDs.
	 * @return array{done: int, failed: int, error: string} Done is the number of assignments made, failed the number of entries still short of judges.
	 */
	public function bulk_assign( array $ids ): array {
		$result = array(
			'done'   => 0,
			'failed' => 0,
			'error'  => '',
		);

		if ( array() === $ids || null === $this->assigner ) {
			$result['error'] = 'awardflow_nothing_selected';
			return $result;
		}

		$by_category = array();
		foreach ( $ids as $id ) {
			$category = (int) wp_get_post_parent_id( $id );
			if ( $category > 0 && PostType::Entry->value === get_post_type( $id ) ) {
				$by_category[ $category ][] = $id;
			}
		}

		foreach ( $by_category as $category => $entry_ids ) {
			$assigned = $this->assigner->auto_assign( $category, $entry_ids );

			if ( is_wp_error( $assigned ) ) {
				$result['failed'] += count( $entry_ids );
				$result['error']   = '' === $result['error'] ? (string) $assigned->get_error_code() : $result['error'];
				continue;
			}

			$result['done']   += $assigned['assigned'];
			$result['failed'] += count( $assigned['short'] );
		}

		return $result;
	}

	/**
	 * Writes the selected entries as CSV to a stream, and logs the export.
	 *
	 * @param array<int, int> $ids    Entry IDs.
	 * @param resource        $handle Writable stream.
	 * @return int Number of entries written.
	 */
	public function export( array $ids, $handle ): int {
		$entries = $this->entries->find_many( array_slice( $ids, 0, self::MAX_EXPORT ) );

		EntryCsv::write( $handle, $entries );

		// Names and emails are in the file, never in the log.
		$this->logger->log( 'entries.exported', 'entry', 0, array( 'count' => count( $entries ) ) );

		return count( $entries );
	}

	/**
	 * Handles the status form on the single-entry screen.
	 */
	public function handle_status_request(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in change_status_from_request().
		$post  = wp_unslash( $_POST );
		$entry = isset( $post['entry_id'] ) && is_scalar( $post['entry_id'] ) ? absint( $post['entry_id'] ) : 0;
		// phpcs:enable
		$changed = $this->change_status_from_request( $post );

		wp_safe_redirect(
			add_query_arg(
				array(
					'entry'          => $entry,
					self::NOTICE_ARG => true === $changed ? 'status_changed' : $changed->get_error_code(),
				),
				$this->url()
			)
		);
		exit;
	}

	/**
	 * Checks the nonce and changes one entry's status from submitted form values.
	 *
	 * @param array<string, mixed> $post Unslashed form values.
	 * @return true|WP_Error
	 */
	public function change_status_from_request( array $post ): bool|WP_Error {
		$entry = isset( $post['entry_id'] ) && is_scalar( $post['entry_id'] ) ? absint( $post['entry_id'] ) : 0;
		$nonce = isset( $post['_wpnonce'] ) && is_string( $post['_wpnonce'] ) ? $post['_wpnonce'] : '';

		if ( false === wp_verify_nonce( $nonce, self::STATUS_ACTION . '_' . $entry ) ) {
			return new WP_Error( 'awardflow_expired', __( 'The link has expired. Try again.', 'awardflow' ) );
		}

		$to = EntryStatus::tryFrom( isset( $post['status'] ) && is_string( $post['status'] ) ? $post['status'] : '' );

		if ( null === $to ) {
			return new WP_Error( 'awardflow_invalid_transition', __( 'Choose a status.', 'awardflow' ) );
		}

		return $this->status->change( $entry, $to, isset( $post['reason'] ) && is_string( $post['reason'] ) ? $post['reason'] : '' );
	}

	/**
	 * Draws the list, or one entry when ?entry= is set.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::REVIEW_ENTRIES ) ) {
			wp_die( esc_html__( 'You are not allowed to view entries.', 'awardflow' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view.
		$entry_id = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;

		echo '<div class="wrap">';
		$this->render_notice();

		if ( $entry_id > 0 ) {
			$this->render_entry( $entry_id );
		} else {
			$this->render_list();
		}

		echo '</div>';
	}

	/**
	 * Reads the list filters from the address. Every value is checked against what is allowed.
	 *
	 * @param array<string, mixed> $query Query values, usually $_GET.
	 * @return array{category_id: int, status: string, search: string, orderby: string, order: string}
	 */
	public static function filters( array $query ): array {
		$text = static fn ( string $key ): string => isset( $query[ $key ] ) && is_string( $query[ $key ] ) ? sanitize_text_field( $query[ $key ] ) : '';

		return array(
			'category_id' => isset( $query['awardflow_category'] ) && is_scalar( $query['awardflow_category'] ) ? absint( $query['awardflow_category'] ) : 0,
			'status'      => null !== EntryStatus::tryFrom( $text( 'entry_status' ) ) ? $text( 'entry_status' ) : '',
			'search'      => mb_substr( $text( 's' ), 0, 100 ),
			'orderby'     => sanitize_key( $text( 'orderby' ) ),
			'order'       => 'asc' === strtolower( $text( 'order' ) ) ? 'asc' : 'desc',
		);
	}

	/**
	 * Keeps the per-page screen option within limits.
	 *
	 * @param mixed  $screen_option Value to save, false by default.
	 * @param string $option        Option name.
	 * @param mixed  $value         Submitted value.
	 * @return int|mixed
	 */
	public static function save_per_page( mixed $screen_option, string $option, mixed $value ): mixed {
		return self::PER_PAGE_OPTION === $option ? max( 1, min( 200, absint( $value ) ) ) : $screen_option;
	}

	/**
	 * Address of the entries screen.
	 */
	public function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Streams a CSV file and stops.
	 *
	 * @param array<int, int> $ids Entry IDs.
	 */
	private function send_export( array $ids ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="awardflow-entries-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );

		$handle = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming to the browser.
		if ( false !== $handle ) {
			$this->export( $ids, $handle );
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
		}
		exit;
	}

	/**
	 * Draws the entries list.
	 */
	private function render_list(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$filters = self::filters( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$table   = new EntriesListTable( $this->entries, $filters, $this->url(), $this->assignments );
		$table->prepare_items();

		$categories = get_posts(
			array(
				'post_type'      => PostType::Category->value,
				'post_status'    => array( 'publish', 'draft', 'future', 'private' ),
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Entries', 'awardflow' ); ?></h1>
		<hr class="wp-header-end">
		<?php $table->views(); ?>

		<form method="get" class="awardflow-entries-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
			<?php if ( '' !== $filters['status'] ) : ?>
				<input type="hidden" name="entry_status" value="<?php echo esc_attr( $filters['status'] ); ?>">
			<?php endif; ?>
			<?php $table->search_box( __( 'Search nominees', 'awardflow' ), 'awardflow-entries' ); ?>
			<label for="awardflow-filter-category" class="screen-reader-text"><?php esc_html_e( 'Filter by category', 'awardflow' ); ?></label>
			<select id="awardflow-filter-category" name="awardflow_category">
				<option value="0"><?php esc_html_e( 'All categories', 'awardflow' ); ?></option>
				<?php foreach ( $categories as $category ) : ?>
					<option value="<?php echo esc_attr( (string) $category->ID ); ?>" <?php selected( $filters['category_id'], $category->ID ); ?>><?php echo esc_html( get_the_title( $category ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Filter', 'awardflow' ), '', 'filter_action', false ); ?>
		</form>

		<form method="post">
			<?php $table->display(); ?>
		</form>
		<?php
	}

	/**
	 * Draws one entry: its details, the status form and its history.
	 *
	 * @param int $entry_id Entry ID.
	 */
	private function render_entry( int $entry_id ): void {
		$entry = $this->entries->find( $entry_id );

		if ( null === $entry ) {
			echo '<h1>' . esc_html__( 'Entry not found', 'awardflow' ) . '</h1>';
			printf( '<p><a href="%s">%s</a></p>', esc_url( $this->url() ), esc_html__( 'Back to entries', 'awardflow' ) );
			return;
		}

		$status = EntryStatus::tryFrom( (string) $entry['status'] );
		$fields = NominationFields::all();
		$rows   = array(
			__( 'Category', 'awardflow' ) => (string) $entry['category'],
			__( 'Status', 'awardflow' )   => null !== $status ? EntryStatusService::label( $status ) : (string) $entry['status'],
		);

		foreach ( EntryRepository::DETAIL_FIELDS as $name ) {
			if ( 'supporting_url' !== $name ) {
				$rows[ $fields[ $name ]['label'] ?? $name ] = (string) $entry[ $name ];
			}
		}

		$reason  = (string) get_post_meta( $entry_id, EntryStatusService::REASON_META, true );
		$history = $this->audit->for_object( 'entry', $entry_id );
		?>
		<h1><?php echo esc_html( (string) $entry['nominee_name'] ); ?></h1>
		<p><a href="<?php echo esc_url( $this->url() ); ?>"><?php esc_html_e( 'Back to entries', 'awardflow' ); ?></a></p>

		<table class="form-table" role="presentation">
			<?php foreach ( $rows as $label => $value ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $label ); ?></th>
					<td><?php echo esc_html( '' !== $value ? $value : '—' ); ?></td>
				</tr>
			<?php endforeach; ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Supporting link', 'awardflow' ); ?></th>
				<td>
					<?php if ( '' !== (string) $entry['supporting_url'] ) : ?>
						<a href="<?php echo esc_url( (string) $entry['supporting_url'] ); ?>" rel="nofollow noopener noreferrer" target="_blank"><?php echo esc_html( (string) $entry['supporting_url'] ); ?></a>
					<?php else : ?>
						—
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Submitted', 'awardflow' ); ?></th>
				<td><?php echo esc_html( self::local_time( (string) $entry['submitted_at'] ) ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Consent given', 'awardflow' ); ?></th>
				<td><?php echo esc_html( self::local_time( (string) $entry['consent_at'] ) ); ?></td>
			</tr>
			<?php if ( '' !== $reason ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Reason for status', 'awardflow' ); ?></th>
					<td><?php echo esc_html( $reason ); ?></td>
				</tr>
			<?php endif; ?>
		</table>

		<h2><?php esc_html_e( 'Supporting statement', 'awardflow' ); ?></h2>
		<div class="awardflow-statement"><?php echo wp_kses_post( wpautop( esc_html( (string) $entry['statement'] ) ) ); ?></div>

		<?php if ( null !== $status && array() !== EntryStatusTransitions::next( $status ) ) : ?>
			<h2><?php esc_html_e( 'Change status', 'awardflow' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::STATUS_ACTION ); ?>">
				<input type="hidden" name="entry_id" value="<?php echo esc_attr( (string) $entry_id ); ?>">
				<?php wp_nonce_field( self::STATUS_ACTION . '_' . $entry_id ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="awardflow-status"><?php esc_html_e( 'New status', 'awardflow' ); ?></label></th>
						<td>
							<select id="awardflow-status" name="status">
								<?php foreach ( EntryStatusTransitions::next( $status ) as $next ) : ?>
									<option value="<?php echo esc_attr( $next->value ); ?>"><?php echo esc_html( EntryStatusService::label( $next ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="awardflow-reason"><?php esc_html_e( 'Reason', 'awardflow' ); ?></label></th>
						<td>
							<textarea id="awardflow-reason" name="reason" rows="3" class="large-text" maxlength="<?php echo esc_attr( (string) EntryStatusService::MAX_REASON_LENGTH ); ?>" aria-describedby="awardflow-reason-hint"></textarea>
							<p class="description" id="awardflow-reason-hint"><?php esc_html_e( 'Needed when marking an entry ineligible.', 'awardflow' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Change status', 'awardflow' ) ); ?>
			</form>
		<?php endif; ?>

		<?php $this->judges?->render( $entry_id ); ?>

		<h2><?php esc_html_e( 'History', 'awardflow' ); ?></h2>
		<?php AuditLogPage::render_records( $history, false ); ?>
		<?php
	}

	/**
	 * Shows the result of the last action.
	 */
	private function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only.
		$notice = isset( $_GET[ self::NOTICE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE_ARG ] ) ) : '';

		if ( '' === $notice ) {
			return;
		}

		if ( 'bulk' === $notice ) {
			$done   = isset( $_GET['awardflow_done'] ) ? absint( $_GET['awardflow_done'] ) : 0;
			$failed = isset( $_GET['awardflow_failed'] ) ? absint( $_GET['awardflow_failed'] ) : 0;
			$error  = isset( $_GET['awardflow_bulk_err'] ) ? sanitize_key( wp_unslash( $_GET['awardflow_bulk_err'] ) ) : '';
			// phpcs:enable

			if ( $done > 0 ) {
				/* translators: %d: number of entries. */
				self::notice( 'success', sprintf( _n( '%d entry updated.', '%d entries updated.', $done, 'awardflow' ), $done ) );
			}

			if ( $failed > 0 || '' !== $error ) {
				$message = '' !== $error ? self::error_message( $error ) : '';
				/* translators: 1: number of entries, 2: reason. */
				self::notice( 'error', trim( sprintf( _n( '%1$d entry was not changed. %2$s', '%1$d entries were not changed. %2$s', $failed, 'awardflow' ), $failed, $message ) ) );
			}

			return;
		}

		if ( 'bulk_assign' === $notice ) {
			$done   = isset( $_GET['awardflow_done'] ) ? absint( $_GET['awardflow_done'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
			$failed = isset( $_GET['awardflow_failed'] ) ? absint( $_GET['awardflow_failed'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
			$error  = isset( $_GET['awardflow_bulk_err'] ) ? sanitize_key( wp_unslash( $_GET['awardflow_bulk_err'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.

			/* translators: %d: number of assignments. */
			self::notice( '' === $error && 0 === $failed ? 'success' : 'warning', sprintf( _n( '%d assignment made.', '%d assignments made.', $done, 'awardflow' ), $done ) . ( '' !== $error ? ' ' . self::error_message( $error ) : '' ) . ( $failed > 0 && '' === $error ? ' ' . sprintf( /* translators: %d: number of entries. */ _n( '%d entry still needs judges: add more judges to its category.', '%d entries still need judges: add more judges to their categories.', $failed, 'awardflow' ), $failed ) : '' ) );
			return;
		}

		if ( 'judges_updated' === $notice ) {
			self::notice( 'success', __( 'Judges updated.', 'awardflow' ) );
			return;
		}

		if ( 'status_changed' === $notice ) {
			self::notice( 'success', __( 'Status changed.', 'awardflow' ) );
			return;
		}

		self::notice( 'error', self::error_message( $notice ) );
	}

	/**
	 * Explains an error code from a redirect.
	 *
	 * @param string $code Error code.
	 */
	private static function error_message( string $code ): string {
		return match ( $code ) {
			'awardflow_reason_required'    => __( 'Give a reason for marking entries ineligible.', 'awardflow' ),
			'awardflow_reason_too_long'    => __( 'The reason is too long.', 'awardflow' ),
			'awardflow_invalid_transition' => __( 'That status change is not allowed from the entry\'s current status.', 'awardflow' ),
			'awardflow_nothing_selected'   => __( 'Select at least one entry.', 'awardflow' ),
			'awardflow_already_assigned'   => __( 'That judge is already assigned to this entry.', 'awardflow' ),
			'awardflow_not_a_judge'        => __( 'That user cannot judge entries.', 'awardflow' ),
			'awardflow_not_in_judging'     => __( 'Only eligible or shortlisted entries can be judged. Mark the entry eligible first.', 'awardflow' ),
			'awardflow_scores_locked'      => __( 'This judge has submitted scores. Reopen them instead of removing the judge.', 'awardflow' ),
			'awardflow_not_submitted'      => __( 'Only submitted scores can be reopened.', 'awardflow' ),
			'awardflow_assignment_not_found' => __( 'Assignment not found.', 'awardflow' ),
			'awardflow_empty_pool'         => __( 'Choose the judges for the category first, in its Judges box.', 'awardflow' ),
			'awardflow_forbidden'          => __( 'You are not allowed to change entry statuses.', 'awardflow' ),
			'awardflow_entry_not_found'    => __( 'Entry not found.', 'awardflow' ),
			'awardflow_expired'            => __( 'The form expired. Try again.', 'awardflow' ),
			default                        => __( 'Something went wrong. Try again.', 'awardflow' ),
		};
	}

	/**
	 * Prints an admin notice.
	 *
	 * @param string $type    success or error.
	 * @param string $message Message.
	 */
	private static function notice( string $type, string $message ): void {
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( $message ) );
	}

	/**
	 * A UTC database time in the site's time zone and date format.
	 *
	 * @param string $utc UTC time, Y-m-d H:i:s.
	 */
	public static function local_time( string $utc ): string {
		if ( '' === $utc || '0000-00-00 00:00:00' === $utc ) {
			return '—';
		}

		return get_date_from_gmt( $utc, (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ) );
	}
}
