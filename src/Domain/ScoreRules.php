<?php
/**
 * Score validation.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Domain;

/**
 * Checks a judge's scores against the category's criteria. Pure PHP.
 */
final class ScoreRules {

	public const MAX_COMMENT_LENGTH = 2000;

	/**
	 * Validates submitted scores.
	 *
	 * A draft may leave criteria blank. A submission must score every one.
	 * A comment is stored with its score, so a comment without a score is refused rather than lost.
	 *
	 * @param array<int, Criterion>    $criteria The category's criteria.
	 * @param array<int|string, mixed> $scores   Submitted scores keyed by criterion ID. Blank means not scored yet.
	 * @param array<int|string, mixed> $comments Submitted comments keyed by criterion ID.
	 * @param bool                     $submit   Whether this is a final submission.
	 * @return array{scores: array<int, int>, comments: array<int, string>, errors: array<int, string>} Errors are codes keyed by criterion ID.
	 */
	public static function validate( array $criteria, array $scores, array $comments, bool $submit ): array {
		$clean_scores   = array();
		$clean_comments = array();
		$errors         = array();

		foreach ( $criteria as $criterion ) {
			$raw     = $scores[ $criterion->id ] ?? '';
			$raw     = is_scalar( $raw ) ? trim( (string) $raw ) : 'invalid';
			$comment = $comments[ $criterion->id ] ?? '';
			$comment = is_string( $comment ) ? trim( $comment ) : '';

			if ( mb_strlen( $comment ) > self::MAX_COMMENT_LENGTH ) {
				$errors[ $criterion->id ] = 'comment_too_long';
				continue;
			}

			if ( '' === $raw ) {
				if ( $submit ) {
					$errors[ $criterion->id ] = 'score_required';
				} elseif ( '' !== $comment ) {
					$errors[ $criterion->id ] = 'comment_needs_score';
				}
				continue;
			}

			if ( 1 !== preg_match( '/^\d+$/', $raw ) || (int) $raw > $criterion->max_score ) {
				$errors[ $criterion->id ] = 'score_range';
				continue;
			}

			$clean_scores[ $criterion->id ]   = (int) $raw;
			$clean_comments[ $criterion->id ] = $comment;
		}

		return array(
			'scores'   => $clean_scores,
			'comments' => $clean_comments,
			'errors'   => $errors,
		);
	}
}
