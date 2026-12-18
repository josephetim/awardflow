<?php
/**
 * Entry CSV export.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Admin;

use AwardFlow\Domain\CsvCell;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\Service\EntryStatusService;

/**
 * Writes entries as CSV, with every cell protected against formula injection.
 */
final class EntryCsv {

	/**
	 * Column headings, in order.
	 *
	 * @return list<string>
	 */
	public static function headings(): array {
		return array(
			__( 'Entry ID', 'awardflow' ),
			__( 'Category', 'awardflow' ),
			__( 'Status', 'awardflow' ),
			__( 'Nominee name', 'awardflow' ),
			__( 'Nominee company', 'awardflow' ),
			__( 'Nominee job title', 'awardflow' ),
			__( 'Nominee email', 'awardflow' ),
			__( 'Nominator name', 'awardflow' ),
			__( 'Nominator email', 'awardflow' ),
			__( 'Relationship', 'awardflow' ),
			__( 'Supporting link', 'awardflow' ),
			__( 'Submitted (UTC)', 'awardflow' ),
		);
	}

	/**
	 * Writes the heading row and one row per entry.
	 *
	 * @param resource                             $handle  Writable stream.
	 * @param list<array<string, string|int|null>> $entries Rows from EntryRepository::find_many().
	 */
	public static function write( $handle, array $entries ): void {
		// A byte order mark, so spreadsheet programs read names with accents correctly.
		fwrite( $handle, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writing to an output stream.
		fputcsv( $handle, CsvCell::row( self::headings() ), ',', '"', '' );

		foreach ( $entries as $entry ) {
			$status = EntryStatus::tryFrom( (string) $entry['status'] );

			fputcsv(
				$handle,
				CsvCell::row(
					array(
						(int) $entry['id'],
						(string) $entry['category'],
						null !== $status ? EntryStatusService::label( $status ) : (string) $entry['status'],
						(string) $entry['nominee_name'],
						(string) $entry['nominee_company'],
						(string) $entry['nominee_role'],
						(string) $entry['nominee_email'],
						(string) $entry['nominator_name'],
						(string) $entry['nominator_email'],
						(string) $entry['nominator_relationship'],
						(string) $entry['supporting_url'],
						(string) $entry['submitted_at'],
					)
				),
				',',
				'"',
				''
			);
		}
	}
}
