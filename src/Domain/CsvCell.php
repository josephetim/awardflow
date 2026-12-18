<?php
/**
 * Safe CSV cells.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Domain;

/**
 * Protects spreadsheet users against CSV formula injection.
 *
 * A cell that starts with =, +, -, @, a tab or a carriage return can be run as
 * a formula when the file is opened in a spreadsheet. Such cells get a leading
 * apostrophe, which spreadsheets treat as "this is text".
 */
final class CsvCell {

	/**
	 * Makes a value safe to write as a CSV cell.
	 *
	 * @param string|int|float|bool|null $value Cell value.
	 */
	public static function safe( string|int|float|bool|null $value ): string {
		if ( null === $value ) {
			return '';
		}

		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}

		// Numbers can't contain a formula, and must stay numbers, including negatives.
		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}

		return 1 === preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	/**
	 * Makes every value in a row safe.
	 *
	 * @param array<string|int|float|bool|null> $row Row values.
	 * @return list<string>
	 */
	public static function row( array $row ): array {
		return array_values( array_map( array( self::class, 'safe' ), $row ) );
	}
}
