<?php
/**
 * Entries and their personal details.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Repository;

use AwardFlow\Install\Tables;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\PostTypes\PostType;
use wpdb;

/**
 * All SQL for entries: the post row, and the details row in the entries table.
 *
 * List queries join `wp_posts` (filtered by post_type, post_parent and
 * post_status, all indexed) with the details table on its primary key,
 * instead of using WP_Query with meta queries.
 */
final class EntryRepository {

	/**
	 * Columns a list can be sorted by. Request values are mapped through this
	 * list, never put into SQL directly.
	 */
	private const SORTABLE = array(
		'nominee'   => 'e.nominee_name',
		'company'   => 'e.nominee_company',
		'category'  => 'c.post_title',
		'status'    => 'p.post_status',
		'submitted' => 'p.post_date_gmt',
	);

	/**
	 * Detail columns, in table order.
	 */
	public const DETAIL_FIELDS = array(
		'nominee_name',
		'nominee_company',
		'nominee_email',
		'nominee_role',
		'nominator_name',
		'nominator_email',
		'nominator_relationship',
		'supporting_url',
	);

	/**
	 * Sets the connection and table names.
	 *
	 * @param wpdb   $wpdb   Database connection.
	 * @param Tables $tables Table names.
	 */
	public function __construct( private readonly wpdb $wpdb, private readonly Tables $tables ) {}

	/**
	 * Stores the personal details of a new entry.
	 *
	 * @param int                   $entry_id Entry post ID.
	 * @param array<string, string> $details  Values for DETAIL_FIELDS.
	 * @param string                $consent_at When consent was given, in UTC (Y-m-d H:i:s).
	 */
	public function insert_details( int $entry_id, array $details, string $consent_at ): bool {
		$row = array( 'entry_id' => $entry_id );

		foreach ( self::DETAIL_FIELDS as $field ) {
			$row[ $field ] = $details[ $field ] ?? '';
		}

		$row['consent_at'] = $consent_at;
		$row['created_at'] = current_time( 'mysql', true );

		return false !== $this->wpdb->insert( $this->tables->entries(), $row, array_merge( array( '%d' ), array_fill( 0, count( self::DETAIL_FIELDS ), '%s' ), array( '%s', '%s' ) ) );
	}

	/**
	 * Loads one entry with its details and category name.
	 *
	 * @param int $entry_id Entry post ID.
	 * @return array<string, string|int|null>|null
	 */
	public function find( int $entry_id ): ?array {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT p.ID AS id, p.post_status AS status, p.post_parent AS category_id, p.post_content AS statement, p.post_date_gmt AS submitted_at,
					c.post_title AS category, e.nominee_name, e.nominee_company, e.nominee_email, e.nominee_role, e.nominator_name,
					e.nominator_email, e.nominator_relationship, e.supporting_url, e.consent_at, e.anonymised_at
				FROM %i p
				INNER JOIN %i e ON e.entry_id = p.ID
				LEFT JOIN %i c ON c.ID = p.post_parent
				WHERE p.ID = %d AND p.post_type = %s',
				$wpdb->posts,
				$this->tables->entries(),
				$wpdb->posts,
				$entry_id,
				PostType::Entry->value
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		$row['id']          = (int) $row['id'];
		$row['category_id'] = (int) $row['category_id'];

		return $row;
	}

	/**
	 * Loads several entries with their details, in ID order, for export.
	 *
	 * @param array<int, int> $entry_ids Entry post IDs.
	 * @return list<array<string, string|int|null>>
	 */
	public function find_many( array $entry_ids ): array {
		$entry_ids = array_values( array_unique( array_filter( array_map( 'intval', $entry_ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $entry_ids ) {
			return array();
		}

		$wpdb         = $this->wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $entry_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders holds %d only.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID AS id, p.post_status AS status, p.post_date_gmt AS submitted_at, c.post_title AS category,
					e.nominee_name, e.nominee_company, e.nominee_role, e.nominee_email, e.nominator_name, e.nominator_email,
					e.nominator_relationship, e.supporting_url
				FROM %i p
				INNER JOIN %i e ON e.entry_id = p.ID
				LEFT JOIN %i c ON c.ID = p.post_parent
				WHERE p.post_type = %s AND p.ID IN ({$placeholders})
				ORDER BY p.ID",
				array_merge( array( $wpdb->posts, $this->tables->entries(), $wpdb->posts, PostType::Entry->value ), $entry_ids )
			),
			ARRAY_A
		);
		// phpcs:enable

		$entries = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row['id'] = (int) $row['id'];
			$entries[] = $row;
		}

		return $entries;
	}

	/**
	 * Whether the nominee already has an entry in the category that was not withdrawn.
	 *
	 * Served by the nominee_email index, then the posts primary key.
	 *
	 * @param string $nominee_email Nominee's email address.
	 * @param int    $category_id   Category post ID.
	 */
	public function nominee_exists_in_category( string $nominee_email, int $category_id ): bool {
		$wpdb  = $this->wpdb;
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i e INNER JOIN %i p ON p.ID = e.entry_id
				WHERE e.nominee_email = %s AND p.post_parent = %d AND p.post_type = %s AND p.post_status <> %s
				LIMIT 1',
				$this->tables->entries(),
				$wpdb->posts,
				$nominee_email,
				$category_id,
				PostType::Entry->value,
				EntryStatus::Withdrawn->value
			)
		);

		return null !== $found;
	}

	/**
	 * One page of entries for the admin list.
	 *
	 * @param array{category_id?: int, status?: string, search?: string, orderby?: string, order?: string} $filters  Filters and sorting.
	 * @param int                                                                                          $per_page Entries per page.
	 * @param int                                                                                          $page     Page number, from 1.
	 * @return list<array{id: int, nominee_name: string, nominee_company: string, category_id: int, category: string, status: string, submitted_at: string}>
	 */
	public function search( array $filters, int $per_page, int $page ): array {
		$wpdb                 = $this->wpdb;
		list( $where, $args ) = $this->where( $filters );

		$orderby = self::SORTABLE[ $filters['orderby'] ?? '' ] ?? self::SORTABLE['submitted'];
		$order   = 'asc' === strtolower( $filters['order'] ?? '' ) ? 'ASC' : 'DESC';

		// $where holds placeholders only, and $orderby and $order come from fixed lists above.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// @phpstan-ignore-next-line argument.type -- Built from fixed strings only: placeholders and the sort list.
				"SELECT p.ID AS id, e.nominee_name, e.nominee_company, p.post_parent AS category_id, c.post_title AS category,
					p.post_status AS status, p.post_date_gmt AS submitted_at
				FROM %i p
				INNER JOIN %i e ON e.entry_id = p.ID
				LEFT JOIN %i c ON c.ID = p.post_parent
				WHERE {$where}
				ORDER BY {$orderby} {$order}, p.ID {$order}
				LIMIT %d OFFSET %d",
				array_merge(
					array( $wpdb->posts, $this->tables->entries(), $wpdb->posts ),
					$args,
					array( $per_page, max( 0, ( $page - 1 ) * $per_page ) )
				)
			),
			ARRAY_A
		);
		// phpcs:enable

		$entries = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$entries[] = array(
				'id'              => (int) $row['id'],
				'nominee_name'    => (string) $row['nominee_name'],
				'nominee_company' => (string) $row['nominee_company'],
				'category_id'     => (int) $row['category_id'],
				'category'        => (string) $row['category'],
				'status'          => (string) $row['status'],
				'submitted_at'    => (string) $row['submitted_at'],
			);
		}

		return $entries;
	}

	/**
	 * Number of entries matching the filters, for pagination.
	 *
	 * @param array{category_id?: int, status?: string, search?: string} $filters Filters.
	 */
	public function count( array $filters ): int {
		$wpdb                 = $this->wpdb;
		list( $where, $args ) = $this->where( $filters );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where holds placeholders only.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				// @phpstan-ignore-next-line argument.type -- The WHERE clause holds placeholders only.
				"SELECT COUNT(*) FROM %i p INNER JOIN %i e ON e.entry_id = p.ID WHERE {$where}",
				array_merge( array( $wpdb->posts, $this->tables->entries() ), $args )
			)
		);
		// phpcs:enable

		return (int) $count;
	}

	/**
	 * IDs of a category's entries in the given statuses, lowest first. Served by the post_parent index.
	 *
	 * @param int                     $category_id Category post ID.
	 * @param array<int, EntryStatus> $statuses    Statuses to include.
	 * @return list<int>
	 */
	public function ids_in_category( int $category_id, array $statuses ): array {
		if ( array() === $statuses ) {
			return array();
		}

		$wpdb         = $this->wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders holds %s only.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM %i WHERE post_parent = %d AND post_type = %s AND post_status IN ({$placeholders}) ORDER BY ID",
				array_merge(
					array( $wpdb->posts, $category_id, PostType::Entry->value ),
					array_map( static fn ( EntryStatus $status ): string => $status->value, $statuses )
				)
			)
		);
		// phpcs:enable

		return array_map( 'intval', $ids );
	}

	/**
	 * Number of entries per status, optionally in one category.
	 *
	 * @param int $category_id Category post ID, or 0 for all.
	 * @return array<string, int>
	 */
	public function status_counts( int $category_id = 0 ): array {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_status, COUNT(*) AS total FROM %i WHERE post_type = %s AND ( %d = 0 OR post_parent = %d ) GROUP BY post_status',
				$wpdb->posts,
				PostType::Entry->value,
				$category_id,
				$category_id
			),
			ARRAY_A
		);

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['post_status'] ] = (int) $row['total'];
		}

		return $counts;
	}

	/**
	 * Builds the WHERE clause for the list filters. Every value is a placeholder.
	 *
	 * @param array{category_id?: int, status?: string, search?: string} $filters Filters.
	 * @return array{0: string, 1: list<int|string>}
	 */
	private function where( array $filters ): array {
		$where = array( 'p.post_type = %s' );
		$args  = array( PostType::Entry->value );

		if ( ! empty( $filters['category_id'] ) ) {
			$where[] = 'p.post_parent = %d';
			$args[]  = (int) $filters['category_id'];
		}

		$status = EntryStatus::tryFrom( (string) ( $filters['status'] ?? '' ) );

		if ( null !== $status ) {
			$where[] = 'p.post_status = %s';
			$args[]  = $status->value;
		} else {
			// Only the plugin's own statuses, so autosaves and trashed rows never appear.
			$where[] = 'p.post_status IN (' . implode( ', ', array_fill( 0, count( EntryStatus::cases() ), '%s' ) ) . ')';
			$args    = array_merge( $args, array_map( static fn ( EntryStatus $item ): string => $item->value, EntryStatus::cases() ) );
		}

		$search = trim( (string) ( $filters['search'] ?? '' ) );

		if ( '' !== $search ) {
			$like    = '%' . $this->wpdb->esc_like( $search ) . '%';
			$where[] = '( e.nominee_name LIKE %s OR e.nominee_company LIKE %s )';
			$args[]  = $like;
			$args[]  = $like;
		}

		return array( implode( ' AND ', $where ), $args );
	}
}
