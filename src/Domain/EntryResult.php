<?php
/**
 * One entry's result.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Domain;

/**
 * An entry's score, spread and rank within its category.
 */
final class EntryResult {

	/**
	 * Sets the values.
	 *
	 * @param int               $entry_id   Entry post ID.
	 * @param int               $judges     Judges whose submitted scores count.
	 * @param float|null        $score      The score used for ranking, 0 to 100: the raw score, or the normalised one when normalisation is on. Null when no judge has submitted.
	 * @param float|null        $raw_score  Mean of the judges' weighted scores, 0 to 100.
	 * @param float|null        $std_dev    Population standard deviation of the judges' weighted scores.
	 * @param array<int, float> $criteria   Mean score per criterion as a percentage of its maximum, keyed by criterion ID.
	 * @param int|null          $rank       Rank in the category, from 1. Null when incomplete.
	 * @param bool              $tied       Whether the entry shares its rank and the tie-break couldn't separate it.
	 * @param bool              $incomplete Whether fewer judges than the category's minimum have submitted.
	 */
	public function __construct(
		public readonly int $entry_id,
		public readonly int $judges,
		public readonly ?float $score,
		public readonly ?float $raw_score,
		public readonly ?float $std_dev,
		public readonly array $criteria,
		public readonly ?int $rank,
		public readonly bool $tied,
		public readonly bool $incomplete,
	) {}

	/**
	 * A copy with a rank.
	 *
	 * @param int|null $rank Rank.
	 * @param bool     $tied Whether the rank is shared after the tie-break.
	 */
	public function ranked( ?int $rank, bool $tied ): self {
		return new self( $this->entry_id, $this->judges, $this->score, $this->raw_score, $this->std_dev, $this->criteria, $rank, $tied, $this->incomplete );
	}

	/**
	 * Plain values, for caching.
	 *
	 * @return array{entry_id: int, judges: int, score: float|null, raw_score: float|null, std_dev: float|null, criteria: array<int, float>, rank: int|null, tied: bool, incomplete: bool}
	 */
	public function to_array(): array {
		return array(
			'entry_id'   => $this->entry_id,
			'judges'     => $this->judges,
			'score'      => $this->score,
			'raw_score'  => $this->raw_score,
			'std_dev'    => $this->std_dev,
			'criteria'   => $this->criteria,
			'rank'       => $this->rank,
			'tied'       => $this->tied,
			'incomplete' => $this->incomplete,
		);
	}

	/**
	 * Rebuilds a result from to_array() output.
	 *
	 * @param array<string, mixed> $data Cached values.
	 */
	public static function from_array( array $data ): self {
		$number = static fn ( mixed $value ): ?float => is_numeric( $value ) ? (float) $value : null;

		return new self(
			(int) ( $data['entry_id'] ?? 0 ),
			(int) ( $data['judges'] ?? 0 ),
			$number( $data['score'] ?? null ),
			$number( $data['raw_score'] ?? null ),
			$number( $data['std_dev'] ?? null ),
			is_array( $data['criteria'] ?? null ) ? array_map( 'floatval', $data['criteria'] ) : array(),
			isset( $data['rank'] ) && is_numeric( $data['rank'] ) ? (int) $data['rank'] : null,
			(bool) ( $data['tied'] ?? false ),
			(bool) ( $data['incomplete'] ?? false ),
		);
	}
}
