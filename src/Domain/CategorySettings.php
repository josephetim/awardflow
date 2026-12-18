<?php
/**
 * Category settings and their rules.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Domain;

/**
 * The settings of one award category. Pure PHP, so the rules are unit-testable.
 *
 * Times are Unix timestamps (UTC). Eligibility dates are `Y-m-d` strings.
 * A missing time is null, and a window with a missing end is closed.
 */
final class CategorySettings {

	public const MAX_JUDGES_PER_ENTRY = 20;
	public const MAX_SHORTLIST_SIZE   = 100;

	/**
	 * Creates the settings.
	 *
	 * @param int|null    $nomination_opens      When nominations open.
	 * @param int|null    $nomination_closes     When nominations close.
	 * @param int|null    $judging_opens         When judging opens.
	 * @param int|null    $judging_closes        When judging closes.
	 * @param string|null $eligibility_from      First day of the eligibility period.
	 * @param string|null $eligibility_to        Last day of the eligibility period.
	 * @param bool        $blind_judging         Hide nominee details from judges.
	 * @param int         $judges_per_entry      Judges assigned to each entry.
	 * @param int         $min_judges            Submitted judges needed before an entry is ranked.
	 * @param int         $shortlist_size        Entries shortlisted.
	 * @param bool        $allow_self_nomination Allow nominating yourself.
	 * @param bool        $normalise_scores      Adjust for harsh and lenient judges.
	 */
	public function __construct(
		public readonly ?int $nomination_opens = null,
		public readonly ?int $nomination_closes = null,
		public readonly ?int $judging_opens = null,
		public readonly ?int $judging_closes = null,
		public readonly ?string $eligibility_from = null,
		public readonly ?string $eligibility_to = null,
		public readonly bool $blind_judging = true,
		public readonly int $judges_per_entry = 3,
		public readonly int $min_judges = 2,
		public readonly int $shortlist_size = 5,
		public readonly bool $allow_self_nomination = false,
		public readonly bool $normalise_scores = false,
	) {}

	/**
	 * Lists the rules these settings break, as stable codes.
	 *
	 * @return list<string>
	 */
	public function validate(): array {
		$errors = array();

		if ( null !== $this->nomination_opens && null !== $this->nomination_closes && $this->nomination_closes <= $this->nomination_opens ) {
			$errors[] = 'nomination_window_order';
		}

		if ( null !== $this->judging_opens && null !== $this->judging_closes && $this->judging_closes <= $this->judging_opens ) {
			$errors[] = 'judging_window_order';
		}

		if ( null !== $this->judging_opens && null !== $this->nomination_closes && $this->judging_opens < $this->nomination_closes ) {
			$errors[] = 'judging_before_nominations_close';
		}

		// Y-m-d strings sort in date order.
		if ( null !== $this->eligibility_from && null !== $this->eligibility_to && $this->eligibility_to < $this->eligibility_from ) {
			$errors[] = 'eligibility_order';
		}

		if ( $this->judges_per_entry < 1 || $this->judges_per_entry > self::MAX_JUDGES_PER_ENTRY ) {
			$errors[] = 'judges_per_entry_range';
		}

		if ( $this->min_judges < 1 || $this->min_judges > $this->judges_per_entry ) {
			$errors[] = 'min_judges_range';
		}

		if ( $this->shortlist_size < 1 || $this->shortlist_size > self::MAX_SHORTLIST_SIZE ) {
			$errors[] = 'shortlist_size_range';
		}

		return $errors;
	}

	/**
	 * Whether nominations are accepted at the given time.
	 *
	 * @param int $now Unix timestamp.
	 */
	public function nominations_open_at( int $now ): bool {
		return self::within( $now, $this->nomination_opens, $this->nomination_closes );
	}

	/**
	 * Whether judges may score at the given time.
	 *
	 * @param int $now Unix timestamp.
	 */
	public function judging_open_at( int $now ): bool {
		return self::within( $now, $this->judging_opens, $this->judging_closes );
	}

	/**
	 * Whether a time is inside a window that includes its start and excludes its end.
	 *
	 * @param int      $now   Time to check.
	 * @param int|null $opens Start of the window.
	 * @param int|null $closes End of the window.
	 */
	private static function within( int $now, ?int $opens, ?int $closes ): bool {
		return null !== $opens && null !== $closes && $now >= $opens && $now < $closes;
	}
}
