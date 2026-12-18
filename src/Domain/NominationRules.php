<?php
/**
 * Nomination validation rules.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Domain;

/**
 * Checks nomination input. Pure PHP, so every rule is unit-testable.
 *
 * Field definitions come from the caller, so the same rules serve the form,
 * the REST API and any fields a site adds with a filter.
 */
final class NominationRules {

	public const MAX_STATEMENT_WORDS = 750;

	/**
	 * Lists the first problem with each field, as a code.
	 *
	 * @param array<string, string>                                                                 $input            Sanitised values, keyed by field name.
	 * @param array<string, array{type: string, required: bool, max_length?: int, max_words?: int}> $fields           Field definitions.
	 * @param bool                                                                                  $allow_self       Whether nominee and nominator may be the same person.
	 * @return array<string, string> Problem codes, keyed by field name.
	 */
	public static function validate( array $input, array $fields, bool $allow_self ): array {
		$errors = array();

		foreach ( $fields as $name => $field ) {
			$value = trim( $input[ $name ] ?? '' );
			$error = self::check( $value, $field );

			if ( null !== $error ) {
				$errors[ $name ] = $error;
			}
		}

		if ( ! $allow_self && ! isset( $errors['nominee_email'] ) && ! isset( $errors['nominator_email'] ) && self::same_email( $input['nominee_email'] ?? '', $input['nominator_email'] ?? '' ) ) {
			$errors['nominee_email'] = 'self_nomination';
		}

		return $errors;
	}

	/**
	 * Counts words in any language, splitting on whitespace.
	 *
	 * @param string $text Text to count.
	 */
	public static function word_count( string $text ): int {
		$words = preg_split( '/\s+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );

		return is_array( $words ) ? count( $words ) : 0;
	}

	/**
	 * Finds the first problem with one value.
	 *
	 * @param string                                                                 $value Trimmed value.
	 * @param array{type: string, required: bool, max_length?: int, max_words?: int} $field Field definition.
	 */
	private static function check( string $value, array $field ): ?string {
		if ( '' === $value ) {
			if ( ! $field['required'] ) {
				return null;
			}

			return 'checkbox' === $field['type'] ? 'consent_required' : 'required';
		}

		if ( isset( $field['max_length'] ) && mb_strlen( $value ) > $field['max_length'] ) {
			return 'too_long';
		}

		if ( isset( $field['max_words'] ) && self::word_count( $value ) > $field['max_words'] ) {
			return 'too_many_words';
		}

		if ( 'email' === $field['type'] && false === filter_var( $value, FILTER_VALIDATE_EMAIL ) ) {
			return 'invalid_email';
		}

		if ( 'url' === $field['type'] && ! self::is_web_url( $value ) ) {
			return 'invalid_url';
		}

		return null;
	}

	/**
	 * Whether a value is an http or https address.
	 *
	 * @param string $value Value to check.
	 */
	private static function is_web_url( string $value ): bool {
		$scheme = strtolower( (string) parse_url( $value, PHP_URL_SCHEME ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure PHP domain class.

		return false !== filter_var( $value, FILTER_VALIDATE_URL ) && in_array( $scheme, array( 'http', 'https' ), true );
	}

	/**
	 * Compares two email addresses, ignoring case.
	 *
	 * @param string $first  First address.
	 * @param string $second Second address.
	 */
	private static function same_email( string $first, string $second ): bool {
		return '' !== trim( $first ) && strtolower( trim( $first ) ) === strtolower( trim( $second ) );
	}
}
