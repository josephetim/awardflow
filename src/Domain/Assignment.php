<?php
/**
 * An assignment.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Domain;

/**
 * One judge's assignment to one entry.
 */
final class Assignment {

	/**
	 * Creates an assignment.
	 *
	 * @param int              $id           Assignment ID.
	 * @param int              $entry_id     Entry post ID.
	 * @param int              $judge_id     Judge user ID.
	 * @param int              $category_id  Category post ID.
	 * @param AssignmentStatus $status       Current state.
	 * @param string           $assigned_at  When it was made, UTC.
	 * @param string|null      $submitted_at When scores were submitted, UTC.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $entry_id,
		public readonly int $judge_id,
		public readonly int $category_id,
		public readonly AssignmentStatus $status,
		public readonly string $assigned_at,
		public readonly ?string $submitted_at,
	) {}

	/**
	 * Builds an assignment from a database row.
	 *
	 * @param array<string, mixed> $row Database row.
	 */
	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(int) $row['entry_id'],
			(int) $row['judge_id'],
			(int) $row['category_id'],
			AssignmentStatus::tryFrom( (string) $row['status'] ) ?? AssignmentStatus::Assigned,
			(string) $row['assigned_at'],
			null === $row['submitted_at'] ? null : (string) $row['submitted_at'],
		);
	}
}
