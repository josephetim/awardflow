<?php
/**
 * Criteria validation.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Domain;

/**
 * Checks the criteria a manager enters for a category. Pure PHP.
 */
final class CriteriaRules {

	public const MAX_CRITERIA  = 20;
	public const MIN_WEIGHT    = 0.1;
	public const MAX_WEIGHT    = 100.0;
	public const MAX_SCORE_CAP = 100;

	/**
	 * Turns submitted rows into criteria, or lists the problems.
	 *
	 * Rows with every field empty are ignored, so a form can offer blank rows.
	 *
	 * @param int                               $category_id Category post ID.
	 * @param array<int, array<string, string>> $rows        Submitted rows: id, label, description, weight, max_score.
	 * @return array{criteria: list<Criterion>, errors: array<int, string>} Errors are codes keyed by row number, from 1.
	 */
	public static function parse( int $category_id, array $rows ): array {
		$criteria = array();
		$errors   = array();
		$number   = 0;

		foreach ( array_values( $rows ) as $row ) {
			$label       = trim( $row['label'] ?? '' );
			$description = trim( $row['description'] ?? '' );
			$weight      = trim( $row['weight'] ?? '' );
			$max         = trim( $row['max_score'] ?? '' );

			if ( '' === $label && '' === $description && '' === $weight && '' === $max ) {
				continue;
			}

			++$number;
			$error = self::check( $label, $weight, $max );

			if ( null !== $error ) {
				$errors[ $number ] = $error;
				continue;
			}

			$criteria[] = new Criterion( max( 0, (int) ( $row['id'] ?? 0 ) ), $category_id, $label, $description, round( (float) $weight, 2 ), (int) $max, $number );
		}

		if ( $number > self::MAX_CRITERIA ) {
			$errors[0] = 'too_many';
		}

		return array(
			'criteria' => array() === $errors ? $criteria : array(),
			'errors'   => $errors,
		);
	}

	/**
	 * Finds the first problem with one row.
	 *
	 * @param string $label  Label.
	 * @param string $weight Weight as typed.
	 * @param string $max    Maximum score as typed.
	 */
	private static function check( string $label, string $weight, string $max ): ?string {
		if ( '' === $label ) {
			return 'label_required';
		}

		if ( mb_strlen( $label ) > 191 ) {
			return 'label_too_long';
		}

		if ( ! is_numeric( $weight ) || (float) $weight < self::MIN_WEIGHT || (float) $weight > self::MAX_WEIGHT ) {
			return 'weight_range';
		}

		if ( 1 !== preg_match( '/^\d+$/', $max ) || (int) $max < 1 || (int) $max > self::MAX_SCORE_CAP ) {
			return 'max_score_range';
		}

		return null;
	}
}
