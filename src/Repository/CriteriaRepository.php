<?php
/**
 * Criteria storage.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Repository;

use AwardFlow\Domain\Criterion;
use AwardFlow\Install\Tables;
use wpdb;

/**
 * All SQL for the criteria table.
 */
final class CriteriaRepository {

	/**
	 * Sets the connection and table names.
	 *
	 * @param wpdb   $wpdb   Database connection.
	 * @param Tables $tables Table names.
	 */
	public function __construct( private readonly wpdb $wpdb, private readonly Tables $tables ) {}

	/**
	 * A category's criteria in display order. Served by the (category_id, sort_order) index.
	 *
	 * @param int $category_id Category post ID.
	 * @return list<Criterion>
	 */
	public function for_category( int $category_id ): array {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, category_id, label, description, weight, max_score, sort_order FROM %i WHERE category_id = %d ORDER BY sort_order, id',
				$this->tables->criteria(),
				$category_id
			),
			ARRAY_A
		);

		$criteria = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$criteria[] = Criterion::from_row( $row );
		}

		return $criteria;
	}

	/**
	 * Replaces a category's criteria: updates rows that keep their ID, adds new ones and deletes the rest.
	 *
	 * Keeping IDs matters, because scores refer to criteria by ID.
	 *
	 * @param int                   $category_id Category post ID.
	 * @param array<int, Criterion> $criteria    The full new list.
	 */
	public function replace( int $category_id, array $criteria ): void {
		$existing = array_map( static fn ( Criterion $criterion ): int => $criterion->id, $this->for_category( $category_id ) );
		$kept     = array();

		foreach ( $criteria as $criterion ) {
			$row     = array(
				'category_id' => $category_id,
				'label'       => $criterion->label,
				'description' => $criterion->description,
				'weight'      => $criterion->weight,
				'max_score'   => $criterion->max_score,
				'sort_order'  => $criterion->sort_order,
			);
			$formats = array( '%d', '%s', '%s', '%f', '%d', '%d' );

			if ( in_array( $criterion->id, $existing, true ) ) {
				$this->wpdb->update( $this->tables->criteria(), $row, array( 'id' => $criterion->id ), $formats, array( '%d' ) );
				$kept[] = $criterion->id;
			} else {
				$this->wpdb->insert( $this->tables->criteria(), $row, $formats );
			}
		}

		foreach ( array_diff( $existing, $kept ) as $id ) {
			$this->wpdb->delete( $this->tables->criteria(), array( 'id' => $id ), array( '%d' ) );
		}
	}
}
