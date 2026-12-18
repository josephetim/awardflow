<?php
/**
 * The entries list.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Admin;

use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\Repository\AssignmentRepository;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Service\EntryStatusService;
use WP_List_Table;

/**
 * Lists entries with filters, search, sorting, paging and bulk actions.
 *
 * Every query goes through EntryRepository. Filter values are read once in
 * EntriesPage::filters() and passed in, so this class never reads the request.
 */
final class EntriesListTable extends WP_List_Table {

	/**
	 * Judges per entry on the current page.
	 *
	 * @var array<int, array{active: int, submitted: int}>
	 */
	private array $judge_counts = array();

	/**
	 * Sets the dependencies.
	 *
	 * @param EntryRepository                                                                         $entries Entry storage.
	 * @param array{category_id: int, status: string, search: string, orderby: string, order: string} $filters Current filters.
	 * @param string                                                                                  $base    Address of the entries page.
	 * @param AssignmentRepository|null                                                               $assignments Assignment storage, for the Judges column.
	 */
	public function __construct(
		private readonly EntryRepository $entries,
		private readonly array $filters,
		private readonly string $base,
		private readonly ?AssignmentRepository $assignments = null,
	) {
		parent::__construct(
			array(
				'singular' => 'entry',
				'plural'   => 'entries',
				'ajax'     => false,
				'screen'   => 'toplevel_page_awardflow',
			)
		);
	}

	/**
	 * Loads the current page of entries.
	 */
	public function prepare_items(): void {
		$per_page = $this->get_items_per_page( EntriesPage::PER_PAGE_OPTION, 20 );
		$total    = $this->entries->count( $this->filters );

		$this->items = $this->entries->search( $this->filters, $per_page, $this->get_pagenum() );

		// One query for the whole page, not one per row.
		$this->judge_counts = null !== $this->assignments ? $this->assignments->counts_for_entries( array_column( $this->items, 'id' ) ) : array();
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'nominee' );
	}

	/**
	 * Column headings.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'cb'        => '<input type="checkbox" />',
			'nominee'   => __( 'Nominee', 'awardflow' ),
			'company'   => __( 'Company', 'awardflow' ),
			'category'  => __( 'Category', 'awardflow' ),
			'status'    => __( 'Status', 'awardflow' ),
			'judges'    => __( 'Judges (submitted)', 'awardflow' ),
			'submitted' => __( 'Submitted', 'awardflow' ),
		);
	}

	/**
	 * Sortable columns. Keys must match EntryRepository's sort list.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'nominee'   => array( 'nominee', false ),
			'company'   => array( 'company', false ),
			'category'  => array( 'category', false ),
			'status'    => array( 'status', false ),
			'submitted' => array( 'submitted', true ),
		);
	}

	/**
	 * Bulk actions.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		return array(
			'awardflow_eligible'   => __( 'Mark eligible', 'awardflow' ),
			'awardflow_ineligible' => __( 'Mark ineligible', 'awardflow' ),
			'awardflow_assign'     => __( 'Auto-assign judges', 'awardflow' ),
			'awardflow_export'     => __( 'Export CSV', 'awardflow' ),
		);
	}

	/**
	 * Status links above the table, with counts.
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		$counts  = $this->entries->status_counts( $this->filters['category_id'] );
		$current = $this->filters['status'];
		$base    = remove_query_arg( array( 'entry_status', 'paged' ), $this->base_with_category() );
		$views   = array(
			'all' => sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url( $base ),
				'' === $current ? ' class="current" aria-current="page"' : '',
				esc_html__( 'All', 'awardflow' ),
				esc_html( number_format_i18n( array_sum( array_intersect_key( $counts, array_flip( array_column( EntryStatus::cases(), 'value' ) ) ) ) ) )
			),
		);

		foreach ( EntryStatus::cases() as $status ) {
			$views[ $status->value ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url( add_query_arg( 'entry_status', $status->value, $base ) ),
				$status->value === $current ? ' class="current" aria-current="page"' : '',
				esc_html( EntryStatusService::label( $status ) ),
				esc_html( number_format_i18n( $counts[ $status->value ] ?? 0 ) )
			);
		}

		return $views;
	}

	/**
	 * The reason field for "Mark ineligible", next to the bulk actions.
	 *
	 * @param string $which Top or bottom of the table.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		?>
		<div class="alignleft actions">
			<label for="awardflow-bulk-reason"><?php esc_html_e( 'Reason (needed to mark ineligible)', 'awardflow' ); ?></label>
			<input type="text" id="awardflow-bulk-reason" name="awardflow_reason" maxlength="<?php echo esc_attr( (string) EntryStatusService::MAX_REASON_LENGTH ); ?>">
		</div>
		<?php
	}

	/**
	 * Message when nothing matches.
	 */
	public function no_items(): void {
		esc_html_e( 'No entries found.', 'awardflow' );
	}

	/**
	 * The checkbox column.
	 *
	 * @param array{id: int, nominee_name: string} $item Entry row.
	 */
	protected function column_cb( $item ): string {
		return sprintf(
			'<label class="screen-reader-text" for="awardflow-entry-%1$d">%2$s</label><input type="checkbox" id="awardflow-entry-%1$d" name="entry[]" value="%1$d">',
			$item['id'],
			/* translators: %s: nominee name. */
			esc_html( sprintf( __( 'Select %s', 'awardflow' ), $item['nominee_name'] ) )
		);
	}

	/**
	 * The nominee column, with a link to the entry.
	 *
	 * @param array{id: int, nominee_name: string} $item Entry row.
	 */
	protected function column_nominee( array $item ): string {
		$url = add_query_arg( 'entry', $item['id'], $this->base );

		return sprintf( '<strong><a class="row-title" href="%s">%s</a></strong>', esc_url( $url ), esc_html( $item['nominee_name'] ) )
			. $this->row_actions( array( 'view' => sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html__( 'View', 'awardflow' ) ) ) );
	}

	/**
	 * Other columns.
	 *
	 * @param array{id: int, nominee_company: string, category_id: int, category: string, status: string, submitted_at: string} $item        Entry row.
	 * @param string                                                                                                            $column_name Column key.
	 */
	protected function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'company':
				return esc_html( $item['nominee_company'] );
			case 'category':
				return sprintf( '<a href="%s">%s</a>', esc_url( add_query_arg( 'awardflow_category', $item['category_id'], $this->base ) ), esc_html( $item['category'] ) );
			case 'status':
				$status = EntryStatus::tryFrom( $item['status'] );
				return esc_html( null !== $status ? EntryStatusService::label( $status ) : $item['status'] );
			case 'judges':
				$counts = $this->judge_counts[ $item['id'] ] ?? array(
					'active'    => 0,
					'submitted' => 0,
				);
				/* translators: 1: judges assigned, 2: judges who submitted. */
				return esc_html( sprintf( __( '%1$d (%2$d)', 'awardflow' ), $counts['active'], $counts['submitted'] ) );
			case 'submitted':
				return esc_html( get_date_from_gmt( $item['submitted_at'], (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ) ) );
			default:
				return '';
		}
	}

	/**
	 * The page address with the category filter kept.
	 */
	private function base_with_category(): string {
		return $this->filters['category_id'] > 0 ? add_query_arg( 'awardflow_category', $this->filters['category_id'], $this->base ) : $this->base;
	}
}
