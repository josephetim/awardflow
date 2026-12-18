<?php
/**
 * Category meta keys.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\PostTypes;

/**
 * Names, types and defaults of the meta stored on each category.
 */
final class CategoryMeta {

	public const NOMINATION_OPENS      = 'awardflow_nomination_opens';
	public const NOMINATION_CLOSES     = 'awardflow_nomination_closes';
	public const JUDGING_OPENS         = 'awardflow_judging_opens';
	public const JUDGING_CLOSES        = 'awardflow_judging_closes';
	public const ELIGIBILITY_FROM      = 'awardflow_eligibility_from';
	public const ELIGIBILITY_TO        = 'awardflow_eligibility_to';
	public const BLIND_JUDGING         = 'awardflow_blind_judging';
	public const JUDGES_PER_ENTRY      = 'awardflow_judges_per_entry';
	public const MIN_JUDGES            = 'awardflow_min_judges';
	public const SHORTLIST_SIZE        = 'awardflow_shortlist_size';
	public const ALLOW_SELF_NOMINATION = 'awardflow_allow_self_nomination';
	public const NORMALISE_SCORES      = 'awardflow_normalise_scores';

	/**
	 * Every key with its type and default. Times are UTC timestamps, with 0 meaning "not set".
	 *
	 * @return array<string, array{type: 'integer'|'boolean'|'string', default: int|bool|string}>
	 */
	public static function definitions(): array {
		return array(
			self::NOMINATION_OPENS      => self::definition( 'integer', 0 ),
			self::NOMINATION_CLOSES     => self::definition( 'integer', 0 ),
			self::JUDGING_OPENS         => self::definition( 'integer', 0 ),
			self::JUDGING_CLOSES        => self::definition( 'integer', 0 ),
			self::ELIGIBILITY_FROM      => self::definition( 'string', '' ),
			self::ELIGIBILITY_TO        => self::definition( 'string', '' ),
			self::BLIND_JUDGING         => self::definition( 'boolean', true ),
			self::JUDGES_PER_ENTRY      => self::definition( 'integer', 3 ),
			self::MIN_JUDGES            => self::definition( 'integer', 2 ),
			self::SHORTLIST_SIZE        => self::definition( 'integer', 5 ),
			self::ALLOW_SELF_NOMINATION => self::definition( 'boolean', false ),
			self::NORMALISE_SCORES      => self::definition( 'boolean', false ),
		);
	}

	/**
	 * Builds one definition.
	 *
	 * @param 'integer'|'boolean'|'string' $type    Meta type.
	 * @param int|bool|string              $default_value Default value.
	 * @return array{type: 'integer'|'boolean'|'string', default: int|bool|string}
	 */
	private static function definition( string $type, int|bool|string $default_value ): array {
		return array(
			'type'    => $type,
			'default' => $default_value,
		);
	}
}
