<?php
/**
 * A scoring criterion.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Domain;

/**
 * One thing judges score an entry on, such as "Impact".
 */
final class Criterion {

	/**
	 * Creates a criterion.
	 *
	 * @param int    $id          Criterion ID, or 0 before it is saved.
	 * @param int    $category_id Category post ID.
	 * @param string $label       Short name.
	 * @param string $description Guidance for judges.
	 * @param float  $weight      Relative importance.
	 * @param int    $max_score   Highest score allowed. The lowest is 0.
	 * @param int    $sort_order  Position in the form.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $category_id,
		public readonly string $label,
		public readonly string $description,
		public readonly float $weight,
		public readonly int $max_score,
		public readonly int $sort_order,
	) {}

	/**
	 * Builds a criterion from a database row.
	 *
	 * @param array<string, mixed> $row Database row.
	 */
	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(int) $row['category_id'],
			(string) $row['label'],
			(string) $row['description'],
			(float) $row['weight'],
			(int) $row['max_score'],
			(int) $row['sort_order'],
		);
	}
}
