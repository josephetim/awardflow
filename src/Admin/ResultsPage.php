<?php
/**
 * The results screen.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Admin;

use AwardFlow\Capabilities;
use AwardFlow\Domain\EntryResult;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\PostTypes\PostType;
use AwardFlow\Repository\CriteriaRepository;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Service\EntryStatusService;
use AwardFlow\Service\ResultsService;

/**
 * Ranked results per category, shortlisting, winners and CSV exports.
 */
final class ResultsPage {

	public const SLUG             = 'awardflow-results';
	public const SHORTLIST_ACTION = 'awardflow_shortlist';
	public const WINNER_ACTION    = 'awardflow_mark_winner';
	public const EXPORT_RESULTS   = 'awardflow_export_results';
	public const EXPORT_SCORES    = 'awardflow_export_scores';
	private const NOTICE_ARG      = 'awardflow_notice';

	/**
	 * Sets the dependencies.
	 *
	 * @param ResultsService        $results  Results.
	 * @param EntryRepository       $entries  Entry storage.
	 * @param CriteriaRepository    $criteria Criteria storage.
	 * @param CategorySettingsStore $settings Category settings.
	 */
	public function __construct(
		private readonly ResultsService $results,
		private readonly EntryRepository $entries,
		private readonly CriteriaRepository $criteria,
		private readonly CategorySettingsStore $settings,
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 16 );
		add_action( 'admin_post_' . self::SHORTLIST_ACTION, array( $this, 'handle_shortlist' ) );
		add_action( 'admin_post_' . self::WINNER_ACTION, array( $this, 'handle_winner' ) );
		add_action( 'admin_post_' . self::EXPORT_RESULTS, array( $this, 'handle_export_results' ) );
		add_action( 'admin_post_' . self::EXPORT_SCORES, array( $this, 'handle_export_scores' ) );
	}

	/**
	 * Adds the screen under the Awards menu.
	 */
	public function add_menu(): void {
		add_submenu_page( EntriesPage::SLUG, __( 'Results', 'awardflow' ), __( 'Results', 'awardflow' ), Capabilities::VIEW_RESULTS, self::SLUG, array( $this, 'render' ) );
	}

	/**
	 * Shortlists the top entries of a category, then returns to its results.
	 */
	public function handle_shortlist(): void {
		$category = isset( $_POST['category_id'] ) ? absint( $_POST['category_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked on the next line.
		check_admin_referer( self::SHORTLIST_ACTION . '_' . $category );

		$result = $this->results->shortlist( $category );
		$args   = is_wp_error( $result )
			? array( self::NOTICE_ARG => $result->get_error_code() )
			: array(
				self::NOTICE_ARG  => 'shortlisted',
				'awardflow_count' => $result['shortlisted'],
			);

		$this->back( $category, $args );
	}

	/**
	 * Marks an entry as a winner, then returns to its category's results.
	 */
	public function handle_winner(): void {
		$entry = isset( $_POST['entry_id'] ) ? absint( $_POST['entry_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked on the next line.
		check_admin_referer( self::WINNER_ACTION . '_' . $entry );

		$result = $this->results->mark_winner( $entry );

		$this->back( (int) wp_get_post_parent_id( $entry ), array( self::NOTICE_ARG => true === $result ? 'winner' : $result->get_error_code() ) );
	}

	/**
	 * Streams a category's results as CSV.
	 */
	public function handle_export_results(): void {
		$category = $this->export_category( self::EXPORT_RESULTS );
		$results  = $this->results->for_category( $category );

		if ( is_wp_error( $results ) ) {
			wp_die( esc_html( $results->get_error_message() ), 403 );
		}

		$handle = $this->open_download( 'results', $category );
		ResultsCsv::write_results( $handle, $results, $this->criteria->for_category( $category ), $this->entry_details( $results ) );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming to the browser.
		exit;
	}

	/**
	 * Streams every individual score in a category as CSV, for audit.
	 */
	public function handle_export_scores(): void {
		$category = $this->export_category( self::EXPORT_SCORES );
		$handle   = $this->open_download( 'scores', $category );

		$this->write_scores( $handle, $category );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming to the browser.
		exit;
	}

	/**
	 * Writes a category's individual scores to a stream. Separate from the handler so it can be tested.
	 *
	 * @param resource $handle      Writable stream.
	 * @param int      $category_id Category post ID.
	 */
	public function write_scores( $handle, int $category_id ): void {
		$names = array();

		ResultsCsv::write_scores(
			$handle,
			$this->results->score_rows( $category_id ),
			function ( int $entry_id ) use ( &$names ): string {
				if ( ! isset( $names[ $entry_id ] ) ) {
					$entry              = $this->entries->find( $entry_id );
					$names[ $entry_id ] = null !== $entry ? (string) $entry['nominee_name'] : '';
				}

				return $names[ $entry_id ];
			},
			static function ( int $judge_id ): string {
				$user = get_userdata( $judge_id );

				return false !== $user ? $user->display_name : '#' . $judge_id;
			}
		);
	}

	/**
	 * Draws the category list, one category's results, or a confirmation step.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::VIEW_RESULTS ) ) {
			wp_die( esc_html__( 'You are not allowed to see results.', 'awardflow' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		$category = isset( $_GET['category'] ) ? absint( $_GET['category'] ) : 0;
		$confirm  = isset( $_GET['confirm'] ) ? sanitize_key( wp_unslash( $_GET['confirm'] ) ) : '';
		$entry    = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;
		// phpcs:enable

		echo '<div class="wrap">';
		$this->render_notice();

		if ( 0 === $category ) {
			$this->render_categories();
		} elseif ( 'shortlist' === $confirm ) {
			$this->render_confirm_shortlist( $category );
		} elseif ( 'winner' === $confirm && $entry > 0 ) {
			$this->render_confirm_winner( $category, $entry );
		} else {
			$this->render_results( $category );
		}

		echo '</div>';
	}

	/**
	 * Address of this screen, optionally for one category.
	 *
	 * @param int                  $category_id Category post ID, or 0.
	 * @param array<string, mixed> $args        More query arguments.
	 */
	public function url( int $category_id = 0, array $args = array() ): string {
		$base = admin_url( 'admin.php?page=' . self::SLUG );

		return add_query_arg( $args + ( $category_id > 0 ? array( 'category' => $category_id ) : array() ), $base );
	}

	/**
	 * Lists categories to choose from.
	 */
	private function render_categories(): void {
		$categories = get_posts(
			array(
				'post_type'      => PostType::Category->value,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		?>
		<h1><?php esc_html_e( 'Results', 'awardflow' ); ?></h1>
		<?php if ( array() === $categories ) : ?>
			<p><?php esc_html_e( 'There are no award categories yet.', 'awardflow' ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'Choose a category to see its ranked entries.', 'awardflow' ); ?></p>
			<ul class="ul-disc">
				<?php foreach ( $categories as $category ) : ?>
					<li><a href="<?php echo esc_url( $this->url( $category->ID ) ); ?>"><?php echo esc_html( get_the_title( $category ) ); ?></a></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php
	}

	/**
	 * Draws a category's ranked results.
	 *
	 * @param int $category_id Category post ID.
	 */
	private function render_results( int $category_id ): void {
		$results = $this->results->for_category( $category_id );

		if ( is_wp_error( $results ) ) {
			echo '<h1>' . esc_html__( 'Results', 'awardflow' ) . '</h1><p>' . esc_html( $results->get_error_message() ) . '</p>';
			return;
		}

		$settings = $this->settings->get( $category_id );
		$criteria = $this->criteria->for_category( $category_id );
		$details  = $this->entry_details( $results );
		$manager  = current_user_can( Capabilities::MANAGE_AWARDS );
		?>
		<h1>
			<?php
			/* translators: %s: category name. */
			echo esc_html( sprintf( __( 'Results: %s', 'awardflow' ), get_the_title( $category_id ) ) );
			?>
		</h1>
		<p><a href="<?php echo esc_url( $this->url() ); ?>"><?php esc_html_e( 'All categories', 'awardflow' ); ?></a></p>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: minimum judges, 2: shortlist size. */
					__( 'Entries need %1$d submitted judges to be ranked. The shortlist size is %2$d.', 'awardflow' ),
					$settings->min_judges,
					$settings->shortlist_size
				)
			);
			echo ' ';
			echo esc_html(
				$settings->normalise_scores
					? __( 'Scores are normalised, so harsh and lenient judges count equally. The raw score is shown for comparison.', 'awardflow' )
					: __( 'Scores are the mean of each judge\'s weighted score, out of 100.', 'awardflow' )
			);
			?>
		</p>

		<p class="awardflow-results-actions">
			<?php if ( $manager ) : ?>
				<a class="button button-primary" href="<?php echo esc_url( $this->url( $category_id, array( 'confirm' => 'shortlist' ) ) ); ?>">
					<?php
					/* translators: %d: shortlist size. */
					echo esc_html( sprintf( __( 'Shortlist top %d', 'awardflow' ), $settings->shortlist_size ) );
					?>
				</a>
			<?php endif; ?>
			<?php if ( current_user_can( Capabilities::EXPORT_RESULTS ) ) : ?>
				<a class="button" href="<?php echo esc_url( $this->export_url( self::EXPORT_RESULTS, $category_id ) ); ?>"><?php esc_html_e( 'Export results (CSV)', 'awardflow' ); ?></a>
				<a class="button" href="<?php echo esc_url( $this->export_url( self::EXPORT_SCORES, $category_id ) ); ?>"><?php esc_html_e( 'Export all scores (CSV)', 'awardflow' ); ?></a>
			<?php endif; ?>
		</p>

		<?php if ( array() === $results ) : ?>
			<p><?php esc_html_e( 'No eligible entries in this category yet.', 'awardflow' ); ?></p>
			<?php return; ?>
		<?php endif; ?>

		<table class="widefat striped awardflow-results">
			<caption class="screen-reader-text"><?php esc_html_e( 'Entries ranked by score, best first. Incomplete entries are listed last.', 'awardflow' ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Rank', 'awardflow' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Entry', 'awardflow' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'awardflow' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Score', 'awardflow' ); ?></th>
					<?php if ( $settings->normalise_scores ) : ?>
						<th scope="col"><?php esc_html_e( 'Raw score', 'awardflow' ); ?></th>
					<?php endif; ?>
					<th scope="col"><?php esc_html_e( 'Judges', 'awardflow' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Spread (SD)', 'awardflow' ); ?></th>
					<?php foreach ( $criteria as $criterion ) : ?>
						<th scope="col">
							<?php
							/* translators: %s: criterion name. */
							echo esc_html( sprintf( __( '%s (avg %%)', 'awardflow' ), $criterion->label ) );
							?>
						</th>
					<?php endforeach; ?>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'awardflow' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $results as $result ) : ?>
					<?php $detail = $details[ $result->entry_id ] ?? null; ?>
					<tr>
						<td>
							<?php
							if ( $result->incomplete ) {
								echo '<span class="awardflow-flag">' . esc_html__( 'Incomplete', 'awardflow' ) . '</span>';
							} else {
								echo esc_html( (string) $result->rank );
								if ( $result->tied ) {
									echo ' <strong class="awardflow-flag">' . esc_html__( 'Tie: needs a decision', 'awardflow' ) . '</strong>';
								}
							}
							?>
						</td>
						<td><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . EntriesPage::SLUG . '&entry=' . $result->entry_id ) ); ?>"><?php echo esc_html( null !== $detail && '' !== $detail['name'] ? $detail['name'] : '#' . $result->entry_id ); ?></a></td>
						<td><?php echo esc_html( null !== $detail ? $detail['status'] : '' ); ?></td>
						<td><?php echo esc_html( self::number( $result->score ) ); ?></td>
						<?php if ( $settings->normalise_scores ) : ?>
							<td><?php echo esc_html( self::number( $result->raw_score ) ); ?></td>
						<?php endif; ?>
						<td><?php echo esc_html( (string) $result->judges ); ?></td>
						<td><?php echo esc_html( self::number( $result->std_dev ) ); ?></td>
						<?php foreach ( $criteria as $criterion ) : ?>
							<td><?php echo esc_html( self::number( $result->criteria[ $criterion->id ] ?? null ) ); ?></td>
						<?php endforeach; ?>
						<td>
							<?php if ( $manager && EntryStatus::Shortlist->value === get_post_status( $result->entry_id ) ) : ?>
								<a class="button button-small" href="
								<?php
								echo esc_url(
									$this->url(
										$category_id,
										array(
											'confirm' => 'winner',
											'entry'   => $result->entry_id,
										)
									)
								);
								?>
																		">
									<?php esc_html_e( 'Mark winner', 'awardflow' ); ?>
									<span class="screen-reader-text"><?php echo esc_html( null !== $detail ? $detail['name'] : '' ); ?></span>
								</a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Shows which entries "Shortlist top N" would change, and asks to confirm.
	 *
	 * @param int $category_id Category post ID.
	 */
	private function render_confirm_shortlist( int $category_id ): void {
		$candidates = $this->results->shortlist_candidates( $category_id );
		?>
		<h1><?php esc_html_e( 'Shortlist entries', 'awardflow' ); ?></h1>
		<?php if ( is_wp_error( $candidates ) ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $candidates->get_error_message() ); ?></p></div>
			<p><a href="<?php echo esc_url( $this->url( $category_id ) ); ?>"><?php esc_html_e( 'Back to results', 'awardflow' ); ?></a></p>
			<?php return; ?>
		<?php endif; ?>
		<?php $details = $this->entry_details( $candidates['entries'] ); ?>
		<p>
			<?php
			/* translators: %s: category name. */
			echo esc_html( sprintf( __( 'These entries in %s will move to the shortlist. Entries already shortlisted or marked winner stay as they are. The change is recorded in the audit log.', 'awardflow' ), get_the_title( $category_id ) ) );
			?>
		</p>
		<ol>
			<?php foreach ( $candidates['entries'] as $result ) : ?>
				<li><?php echo esc_html( ( $details[ $result->entry_id ]['name'] ?? '#' . $result->entry_id ) . ' (' . self::number( $result->score ) . ')' ); ?></li>
			<?php endforeach; ?>
		</ol>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SHORTLIST_ACTION ); ?>">
			<input type="hidden" name="category_id" value="<?php echo esc_attr( (string) $category_id ); ?>">
			<?php wp_nonce_field( self::SHORTLIST_ACTION . '_' . $category_id ); ?>
			<?php submit_button( __( 'Confirm shortlist', 'awardflow' ), 'primary', 'submit', false ); ?>
			<a class="button" href="<?php echo esc_url( $this->url( $category_id ) ); ?>"><?php esc_html_e( 'Cancel', 'awardflow' ); ?></a>
		</form>
		<?php
	}

	/**
	 * Asks to confirm marking an entry as a winner.
	 *
	 * @param int $category_id Category post ID.
	 * @param int $entry_id    Entry post ID.
	 */
	private function render_confirm_winner( int $category_id, int $entry_id ): void {
		$entry = $this->entries->find( $entry_id );
		?>
		<h1><?php esc_html_e( 'Mark winner', 'awardflow' ); ?></h1>
		<?php if ( null === $entry || (int) $entry['category_id'] !== $category_id ) : ?>
			<p><?php esc_html_e( 'Entry not found.', 'awardflow' ); ?></p>
			<?php return; ?>
		<?php endif; ?>
		<p>
			<?php
			/* translators: 1: nominee name, 2: category name. */
			echo esc_html( sprintf( __( 'Mark %1$s as a winner of %2$s? The change is recorded in the audit log, and can be undone by moving the entry back to the shortlist.', 'awardflow' ), (string) $entry['nominee_name'], get_the_title( $category_id ) ) );
			?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::WINNER_ACTION ); ?>">
			<input type="hidden" name="entry_id" value="<?php echo esc_attr( (string) $entry_id ); ?>">
			<?php wp_nonce_field( self::WINNER_ACTION . '_' . $entry_id ); ?>
			<?php submit_button( __( 'Confirm winner', 'awardflow' ), 'primary', 'submit', false ); ?>
			<a class="button" href="<?php echo esc_url( $this->url( $category_id ) ); ?>"><?php esc_html_e( 'Cancel', 'awardflow' ); ?></a>
		</form>
		<?php
	}

	/**
	 * Shows the result of the last action.
	 */
	private function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only.
		$notice = isset( $_GET[ self::NOTICE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE_ARG ] ) ) : '';
		$count  = isset( $_GET['awardflow_count'] ) ? absint( $_GET['awardflow_count'] ) : 0;
		// phpcs:enable

		if ( '' === $notice ) {
			return;
		}

		$type    = 'error';
		$message = match ( $notice ) {
			'awardflow_tie_at_cutoff'   => __( 'Entries are tied across the shortlist cut-off. Resolve the tie by changing entry statuses yourself.', 'awardflow' ),
			'awardflow_nothing_ranked'  => __( 'No entry has enough submitted scores to be ranked yet.', 'awardflow' ),
			'awardflow_not_shortlisted' => __( 'Only shortlisted entries can win.', 'awardflow' ),
			'awardflow_forbidden'       => __( 'You are not allowed to do that.', 'awardflow' ),
			default                     => __( 'Something went wrong. Try again.', 'awardflow' ),
		};

		if ( 'shortlisted' === $notice ) {
			$type = 'success';
			/* translators: %d: number of entries. */
			$message = sprintf( _n( '%d entry shortlisted.', '%d entries shortlisted.', $count, 'awardflow' ), $count );
		} elseif ( 'winner' === $notice ) {
			$type    = 'success';
			$message = __( 'Winner marked.', 'awardflow' );
		}

		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( $message ) );
	}

	/**
	 * Nominee name, company and status label for each result, in one query.
	 *
	 * @param array<int, EntryResult> $results Results.
	 * @return array<int, array{name: string, company: string, status: string}> Keyed by entry ID.
	 */
	private function entry_details( array $results ): array {
		$details = array();

		foreach ( $this->entries->find_many( array_map( static fn ( EntryResult $result ): int => $result->entry_id, $results ) ) as $entry ) {
			$status                        = EntryStatus::tryFrom( (string) $entry['status'] );
			$details[ (int) $entry['id'] ] = array(
				'name'    => (string) $entry['nominee_name'],
				'company' => (string) $entry['nominee_company'],
				'status'  => null !== $status ? EntryStatusService::label( $status ) : (string) $entry['status'],
			);
		}

		return $details;
	}

	/**
	 * Checks an export request's nonce and capability, and returns its category.
	 *
	 * @param string $action Export action.
	 */
	private function export_category( string $action ): int {
		$category = isset( $_GET['category'] ) ? absint( $_GET['category'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked on the next line.
		check_admin_referer( $action . '_' . $category );

		if ( ! current_user_can( Capabilities::EXPORT_RESULTS ) ) {
			wp_die( esc_html__( 'You are not allowed to export results.', 'awardflow' ), 403 );
		}

		if ( PostType::Category->value !== get_post_type( $category ) ) {
			wp_die( esc_html__( 'Category not found.', 'awardflow' ), 404 );
		}

		return $category;
	}

	/**
	 * Sends download headers and opens the response body as a stream.
	 *
	 * @param string $kind        results or scores.
	 * @param int    $category_id Category post ID.
	 * @return resource
	 */
	private function open_download( string $kind, int $category_id ) {
		$name = sanitize_file_name( 'awardflow-' . $kind . '-' . get_post_field( 'post_name', $category_id ) . '-' . gmdate( 'Y-m-d' ) . '.csv' );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		$handle = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming to the browser.

		if ( false === $handle ) {
			wp_die( esc_html__( 'The export could not be started.', 'awardflow' ), 500 );
		}

		return $handle;
	}

	/**
	 * A signed link to an export.
	 *
	 * @param string $action      Export action.
	 * @param int    $category_id Category post ID.
	 */
	private function export_url( string $action, int $category_id ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . $action . '&category=' . $category_id ), $action . '_' . $category_id );
	}

	/**
	 * Redirects back to a category's results.
	 *
	 * @param int                  $category_id Category post ID.
	 * @param array<string, mixed> $args        Notice arguments.
	 */
	private function back( int $category_id, array $args ): void {
		wp_safe_redirect( $this->url( $category_id, $args ) );
		exit;
	}

	/**
	 * A score with two decimals, or a dash.
	 *
	 * @param float|null $value Score.
	 */
	private static function number( ?float $value ): string {
		return null === $value ? '—' : number_format_i18n( $value, 2 );
	}
}
