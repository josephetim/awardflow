<?php
/**
 * Reads and writes category settings.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\PostTypes;

use AwardFlow\Domain\CategorySettings;

/**
 * Converts between category post meta and CategorySettings.
 */
final class CategorySettingsStore {

	/**
	 * Loads a category's settings. Missing meta falls back to the registered defaults.
	 *
	 * @param int $category_id Category post ID.
	 */
	public function get( int $category_id ): CategorySettings {
		$raw = static fn ( string $key ): mixed => get_post_meta( $category_id, $key, true );

		$time = static function ( string $key ) use ( $raw ): ?int {
			$value = $raw( $key );
			return is_numeric( $value ) && (int) $value > 0 ? (int) $value : null;
		};
		$date = static function ( string $key ) use ( $raw ): ?string {
			$value = $raw( $key );
			return is_string( $value ) && '' !== $value ? $value : null;
		};
		$int  = static fn ( string $key ): int => is_numeric( $raw( $key ) ) ? (int) $raw( $key ) : 0;
		$bool = static fn ( string $key ): bool => (bool) $raw( $key );

		return new CategorySettings(
			nomination_opens: $time( CategoryMeta::NOMINATION_OPENS ),
			nomination_closes: $time( CategoryMeta::NOMINATION_CLOSES ),
			judging_opens: $time( CategoryMeta::JUDGING_OPENS ),
			judging_closes: $time( CategoryMeta::JUDGING_CLOSES ),
			eligibility_from: $date( CategoryMeta::ELIGIBILITY_FROM ),
			eligibility_to: $date( CategoryMeta::ELIGIBILITY_TO ),
			blind_judging: $bool( CategoryMeta::BLIND_JUDGING ),
			judges_per_entry: $int( CategoryMeta::JUDGES_PER_ENTRY ),
			min_judges: $int( CategoryMeta::MIN_JUDGES ),
			shortlist_size: $int( CategoryMeta::SHORTLIST_SIZE ),
			allow_self_nomination: $bool( CategoryMeta::ALLOW_SELF_NOMINATION ),
			normalise_scores: $bool( CategoryMeta::NORMALISE_SCORES ),
		);
	}

	/**
	 * Saves a category's settings. Call validate() first.
	 *
	 * @param int              $category_id Category post ID.
	 * @param CategorySettings $settings    Settings to store.
	 */
	public function save( int $category_id, CategorySettings $settings ): void {
		$values = array(
			CategoryMeta::NOMINATION_OPENS      => $settings->nomination_opens ?? 0,
			CategoryMeta::NOMINATION_CLOSES     => $settings->nomination_closes ?? 0,
			CategoryMeta::JUDGING_OPENS         => $settings->judging_opens ?? 0,
			CategoryMeta::JUDGING_CLOSES        => $settings->judging_closes ?? 0,
			CategoryMeta::ELIGIBILITY_FROM      => $settings->eligibility_from ?? '',
			CategoryMeta::ELIGIBILITY_TO        => $settings->eligibility_to ?? '',
			CategoryMeta::BLIND_JUDGING         => $settings->blind_judging,
			CategoryMeta::JUDGES_PER_ENTRY      => $settings->judges_per_entry,
			CategoryMeta::MIN_JUDGES            => $settings->min_judges,
			CategoryMeta::SHORTLIST_SIZE        => $settings->shortlist_size,
			CategoryMeta::ALLOW_SELF_NOMINATION => $settings->allow_self_nomination,
			CategoryMeta::NORMALISE_SCORES      => $settings->normalise_scores,
		);

		foreach ( $values as $key => $value ) {
			// Booleans are stored as 1 or 0, because false would be stored as an empty string.
			update_post_meta( $category_id, $key, is_bool( $value ) ? (int) $value : $value );
		}
	}
}
