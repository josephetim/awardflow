<?php
/**
 * Spreading entries across judges.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Domain;

/**
 * Decides which judges to add to which entries, keeping workloads even. Pure PHP.
 *
 * For each entry in turn, it picks the judges with the fewest assignments in
 * the category who aren't already on that entry. Ties go to the lower user ID,
 * so the result is the same every time. A judge who declared a conflict on an
 * entry counts as "already on it", so they are never picked for it again.
 */
final class LoadBalancer {

	/**
	 * Plans new assignments.
	 *
	 * @param array<int, list<int>> $entries      Judge IDs already on each entry, including conflicted ones, keyed by entry ID.
	 * @param array<int, int>       $active_counts Active (non-conflicted) judges on each entry, keyed by entry ID.
	 * @param array<int, int>       $loads        Current active assignments per judge in the category, keyed by judge ID. Every judge in the pool must be present.
	 * @param int                   $per_entry    Judges wanted on each entry.
	 * @return array{assign: list<array{entry_id: int, judge_id: int}>, short: array<int, int>} Short lists how many judges each entry still lacks when the pool ran out.
	 */
	public static function plan( array $entries, array $active_counts, array $loads, int $per_entry ): array {
		ksort( $entries );
		$assign = array();
		$short  = array();

		foreach ( $entries as $entry_id => $taken ) {
			$needed = $per_entry - ( $active_counts[ $entry_id ] ?? 0 );

			while ( $needed > 0 ) {
				$judge = self::least_loaded( $loads, $taken );

				if ( null === $judge ) {
					$short[ $entry_id ] = $needed;
					break;
				}

				$assign[] = array(
					'entry_id' => $entry_id,
					'judge_id' => $judge,
				);
				$taken[]  = $judge;
				++$loads[ $judge ];
				--$needed;
			}
		}

		return array(
			'assign' => $assign,
			'short'  => $short,
		);
	}

	/**
	 * The judge with the fewest assignments who isn't excluded, lowest ID first on a tie.
	 *
	 * @param array<int, int> $loads    Assignments per judge.
	 * @param array<int, int> $excluded Judges already on the entry.
	 */
	private static function least_loaded( array $loads, array $excluded ): ?int {
		$best = null;

		foreach ( $loads as $judge => $load ) {
			if ( in_array( $judge, $excluded, true ) ) {
				continue;
			}

			if ( null === $best || $load < $loads[ $best ] || ( $load === $loads[ $best ] && $judge < $best ) ) {
				$best = $judge;
			}
		}

		return $best;
	}
}
