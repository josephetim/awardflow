<?php
/**
 * Helpers for inspecting tables in tests.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Install;

use AwardFlow\Install\Tables;

/**
 * Reads table structure, and creates throwaway table names.
 *
 * The WordPress test case turns CREATE TABLE and DROP TABLE into their
 * TEMPORARY forms. Tests that install the schema therefore use a separate
 * prefix: the tables exist only for this database connection, and nothing
 * the real plugin uses is touched.
 */
trait SchemaHelpers {

	/**
	 * Table names with a prefix used only by this test.
	 */
	private function throwaway_tables(): Tables {
		global $wpdb;

		return new Tables( $wpdb, $wpdb->prefix . 'tmp_' );
	}

	/**
	 * Drops the tables, which only exist for this connection.
	 *
	 * @param Tables $tables Tables to drop.
	 */
	private function drop_tables( Tables $tables ): void {
		global $wpdb;

		foreach ( $tables->all() as $table ) {
			$wpdb->query( (string) $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
	}

	/**
	 * Whether a table exists. DESCRIBE also sees temporary tables, unlike SHOW TABLES.
	 *
	 * @param string $table Table name.
	 */
	private function table_exists( string $table ): bool {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		$result   = $wpdb->get_results( (string) $wpdb->prepare( 'DESCRIBE %i', $table ) );
		$wpdb->suppress_errors( $suppress );

		return (bool) $result;
	}

	/**
	 * Column names, in order.
	 *
	 * @param string $table Table name.
	 * @return list<string>
	 */
	private function columns( string $table ): array {
		global $wpdb;

		return array_values( array_map( 'strval', $wpdb->get_col( (string) $wpdb->prepare( 'DESCRIBE %i', $table ) ) ) );
	}

	/**
	 * Indexes with their columns in order. Unique indexes get a "unique:" prefix.
	 *
	 * @param string $table Table name.
	 * @return array<string, list<string>>
	 */
	private function indexes( string $table ): array {
		global $wpdb;

		$indexes = array();

		foreach ( (array) $wpdb->get_results( (string) $wpdb->prepare( 'SHOW INDEX FROM %i', $table ) ) as $row ) {
			$name = ( '0' === (string) $row->Non_unique && 'PRIMARY' !== $row->Key_name ? 'unique:' : '' ) . $row->Key_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column names.

			$indexes[ $name ][ (int) $row->Seq_in_index - 1 ] = (string) $row->Column_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column names.
		}

		foreach ( $indexes as $name => $columns ) {
			ksort( $columns );
			$indexes[ $name ] = array_values( $columns );
		}

		ksort( $indexes );

		return $indexes;
	}
}
