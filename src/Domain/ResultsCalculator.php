<?php
/**
 * Turns submitted scores into ranked results.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Domain;

/**
 * Calculates and ranks a category's results. Pure PHP: no WordPress, no database.
 *
 * Each judge's weighted score for an entry is
 * Σ(score ÷ max_score × weight) ÷ Σ(weight), scaled to 100. An entry's score
 * is the mean of its judges' weighted scores.
 *
 * With normalisation on, each judge's weighted scores are first turned into
 * z-scores across the entries that judge scored, so a harsh judge and a
 * lenient judge count equally. The mean z-score is then put back on the
 * category's 0 to 100 scale (overall mean + z × overall standard deviation),
 * so the number still reads like a score.
 */
final class ResultsCalculator {

	/**
	 * Scores closer than this are treated as equal, so rounding noise never decides a rank.
	 */
	private const EPSILON = 0.00001;

	/**
	 * Calculates every entry's result and ranks the complete ones.
	 *
	 * @param array<int, Criterion>                                                    $criteria    The category's criteria.
	 * @param array<int, int>                                                          $entry_ids   Every entry to report on, including entries nobody has scored.
	 * @param array<int, array{entry_id: int, judge_id: int, scores: array<int, int>}> $submissions Submitted scores, one item per judge and entry, keyed by criterion ID.
	 * @param int                                                                      $min_judges  Submitted judges an entry needs before it's ranked.
	 * @param bool                                                                     $normalise   Whether to normalise each judge's scores.
	 * @param (callable(EntryResult, EntryResult): int)|null                           $tiebreak    Orders two entries with equal scores: negative puts the first ahead, 0 leaves them tied. Null uses the default.
	 * @return list<EntryResult> Ranked entries first, best first, then incomplete entries in ID order.
	 */
	public static function calculate( array $criteria, array $entry_ids, array $submissions, int $min_judges, bool $normalise, ?callable $tiebreak = null ): array {
		$included = array_fill_keys( $entry_ids, true );
		$weighted = array();
		$by_entry = array();

		foreach ( $submissions as $submission ) {
			if ( ! isset( $included[ $submission['entry_id'] ] ) ) {
				continue;
			}

			$value = self::weighted( $criteria, $submission['scores'] );

			if ( null !== $value ) {
				$weighted[ $submission['entry_id'] ][ $submission['judge_id'] ] = $value;
				$by_entry[ $submission['entry_id'] ][]                          = $submission['scores'];
			}
		}

		$normalised = $normalise ? self::normalised( $weighted ) : array();
		$tiebreak ??= self::default_tiebreak( $criteria );
		$complete   = array();
		$incomplete = array();

		foreach ( array_unique( $entry_ids ) as $entry_id ) {
			$values = array_values( $weighted[ $entry_id ] ?? array() );
			$raw    = array() === $values ? null : self::mean( $values );
			$result = new EntryResult(
				$entry_id,
				count( $values ),
				$normalise && null !== $raw ? $normalised[ $entry_id ] : $raw,
				$raw,
				array() === $values ? null : self::std_dev( $values ),
				self::criterion_means( $criteria, $by_entry[ $entry_id ] ?? array() ),
				null,
				false,
				count( $values ) < max( 1, $min_judges )
			);

			if ( $result->incomplete ) {
				$incomplete[ $entry_id ] = $result;
			} else {
				$complete[] = $result;
			}
		}

		$compare = static function ( EntryResult $a, EntryResult $b ) use ( $tiebreak ): int {
			$difference = (float) $b->score - (float) $a->score;

			if ( abs( $difference ) > self::EPSILON ) {
				return $difference > 0 ? 1 : -1;
			}

			return $tiebreak( $a, $b );
		};

		usort(
			$complete,
			static function ( EntryResult $a, EntryResult $b ) use ( $compare ): int {
				$order = $compare( $a, $b );

				// Equal entries keep a stable, predictable order.
				return 0 !== $order ? $order : $a->entry_id <=> $b->entry_id;
			}
		);

		$ranked = array();
		foreach ( $complete as $index => $result ) {
			$previous = $ranked[ $index - 1 ] ?? null;

			if ( null !== $previous && 0 === $compare( $previous, $result ) ) {
				$ranked[ $index - 1 ] = $previous->ranked( $previous->rank, true );
				$ranked[ $index ]     = $result->ranked( $previous->rank, true );
				continue;
			}

			$ranked[ $index ] = $result->ranked( $index + 1, false );
		}

		ksort( $incomplete );

		return array_merge( array_values( $ranked ), array_values( $incomplete ) );
	}

	/**
	 * One judge's weighted score for one entry, 0 to 100. Null when no criterion was scored.
	 *
	 * @param array<int, Criterion> $criteria The category's criteria.
	 * @param array<int, int>       $scores   Scores keyed by criterion ID.
	 */
	public static function weighted( array $criteria, array $scores ): ?float {
		$total   = 0.0;
		$weights = 0.0;

		foreach ( $criteria as $criterion ) {
			if ( ! isset( $scores[ $criterion->id ] ) || $criterion->max_score < 1 || $criterion->weight <= 0 ) {
				continue;
			}

			$total   += min( $scores[ $criterion->id ], $criterion->max_score ) / $criterion->max_score * $criterion->weight;
			$weights += $criterion->weight;
		}

		return $weights > 0 ? $total / $weights * 100 : null;
	}

	/**
	 * The default tie-break: the higher mean on the highest-weighted criterion. Equal weights go to the first criterion.
	 *
	 * @param array<int, Criterion> $criteria The category's criteria.
	 * @return callable(EntryResult, EntryResult): int
	 */
	public static function default_tiebreak( array $criteria ): callable {
		$top = null;

		foreach ( $criteria as $criterion ) {
			if ( null === $top || $criterion->weight > $top->weight || ( $criterion->weight === $top->weight && $criterion->sort_order < $top->sort_order ) ) {
				$top = $criterion;
			}
		}

		$id = null !== $top ? $top->id : 0;

		return static function ( EntryResult $a, EntryResult $b ) use ( $id ): int {
			$difference = ( $b->criteria[ $id ] ?? 0.0 ) - ( $a->criteria[ $id ] ?? 0.0 );

			if ( abs( $difference ) <= self::EPSILON ) {
				return 0;
			}

			return $difference > 0 ? 1 : -1;
		};
	}

	/**
	 * Each entry's normalised score, on the category's scale.
	 *
	 * @param array<int, array<int, float>> $weighted Weighted scores keyed by entry ID, then judge ID.
	 * @return array<int, float> Keyed by entry ID.
	 */
	private static function normalised( array $weighted ): array {
		$by_judge = array();
		$all      = array();

		foreach ( $weighted as $entry_id => $judges ) {
			foreach ( $judges as $judge_id => $value ) {
				$by_judge[ $judge_id ][ $entry_id ] = $value;
				$all[]                              = $value;
			}
		}

		if ( array() === $all ) {
			return array();
		}

		$overall_mean = self::mean( $all );
		$overall_sd   = self::std_dev( $all );
		$z            = array();

		foreach ( $by_judge as $judge_id => $entries ) {
			$mean = self::mean( array_values( $entries ) );
			$sd   = self::std_dev( array_values( $entries ) );

			foreach ( $entries as $entry_id => $value ) {
				// A judge who gave everything the same score, or scored one entry, says nothing about relative merit.
				$z[ $entry_id ][ $judge_id ] = $sd > self::EPSILON ? ( $value - $mean ) / $sd : 0.0;
			}
		}

		$scores = array();
		foreach ( $z as $entry_id => $values ) {
			$scores[ $entry_id ] = $overall_mean + self::mean( array_values( $values ) ) * $overall_sd;
		}

		return $scores;
	}

	/**
	 * Mean score per criterion for one entry, as a percentage of each maximum.
	 *
	 * @param array<int, Criterion>       $criteria The category's criteria.
	 * @param array<int, array<int, int>> $scores   Each counted judge's scores for the entry, keyed by criterion ID.
	 * @return array<int, float>
	 */
	private static function criterion_means( array $criteria, array $scores ): array {
		$means = array();

		foreach ( $criteria as $criterion ) {
			$values = array();

			foreach ( $scores as $judge_scores ) {
				if ( isset( $judge_scores[ $criterion->id ] ) && $criterion->max_score > 0 ) {
					$values[] = min( $judge_scores[ $criterion->id ], $criterion->max_score ) / $criterion->max_score * 100;
				}
			}

			if ( array() !== $values ) {
				$means[ $criterion->id ] = self::mean( $values );
			}
		}

		return $means;
	}

	/**
	 * Arithmetic mean.
	 *
	 * @param array<int, float> $values Values, at least one.
	 */
	private static function mean( array $values ): float {
		return array_sum( $values ) / count( $values );
	}

	/**
	 * Population standard deviation.
	 *
	 * @param array<int, float> $values Values, at least one.
	 */
	private static function std_dev( array $values ): float {
		$mean     = self::mean( $values );
		$variance = 0.0;

		foreach ( $values as $value ) {
			$variance += ( $value - $mean ) ** 2;
		}

		return sqrt( $variance / count( $values ) );
	}
}
