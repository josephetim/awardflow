<?php
/**
 * Nomination fields and messages.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Service;

use AwardFlow\Domain\NominationRules;

/**
 * Defines the nomination fields, and turns problem codes into messages.
 */
final class NominationFields {

	/**
	 * Every field, in form order. Filterable with `awardflow_nomination_fields`.
	 *
	 * @return array<string, array{label: string, type: string, required: bool, hint?: string, max_length?: int, max_words?: int, autocomplete?: string}>
	 */
	public static function all(): array {
		$fields = array(
			'nominee_name'           => array(
				'label'        => __( 'Nominee name', 'awardflow' ),
				'type'         => 'text',
				'required'     => true,
				'max_length'   => 191,
				'autocomplete' => 'off',
			),
			'nominee_company'        => array(
				'label'        => __( 'Nominee company', 'awardflow' ),
				'type'         => 'text',
				'required'     => true,
				'max_length'   => 191,
				'autocomplete' => 'off',
			),
			'nominee_role'           => array(
				'label'        => __( 'Nominee job title', 'awardflow' ),
				'type'         => 'text',
				'required'     => false,
				'max_length'   => 191,
				'autocomplete' => 'off',
			),
			'nominee_email'          => array(
				'label'        => __( 'Nominee email', 'awardflow' ),
				'type'         => 'email',
				'required'     => true,
				'max_length'   => 191,
				'hint'         => __( 'We use this to tell the nominee about their nomination.', 'awardflow' ),
				'autocomplete' => 'off',
			),
			'nominator_name'         => array(
				'label'        => __( 'Your name', 'awardflow' ),
				'type'         => 'text',
				'required'     => true,
				'max_length'   => 191,
				'autocomplete' => 'name',
			),
			'nominator_email'        => array(
				'label'        => __( 'Your email', 'awardflow' ),
				'type'         => 'email',
				'required'     => true,
				'max_length'   => 191,
				'autocomplete' => 'email',
			),
			'nominator_relationship' => array(
				'label'      => __( 'How do you know the nominee?', 'awardflow' ),
				'type'       => 'text',
				'required'   => true,
				'max_length' => 191,
				'hint'       => __( 'For example: colleague, client or manager.', 'awardflow' ),
			),
			'statement'              => array(
				'label'      => __( 'Supporting statement', 'awardflow' ),
				'type'       => 'textarea',
				'required'   => true,
				'max_words'  => NominationRules::MAX_STATEMENT_WORDS,
				'max_length' => 10000,
				'hint'       => sprintf(
					/* translators: %d: maximum number of words. */
					__( 'Why do they deserve this award? Up to %d words.', 'awardflow' ),
					NominationRules::MAX_STATEMENT_WORDS
				),
			),
			'supporting_url'         => array(
				'label'      => __( 'Supporting link', 'awardflow' ),
				'type'       => 'url',
				'required'   => false,
				'max_length' => 2048,
				'hint'       => __( 'Optional. A web page about their work, starting with https://', 'awardflow' ),
			),
			'consent'                => array(
				'label'    => __( 'I confirm the nominee would be happy to be nominated, and I agree to these details being stored to run the awards.', 'awardflow' ),
				'type'     => 'checkbox',
				'required' => true,
			),
		);

		/**
		 * Filters the nomination fields, for example to change labels or hints.
		 *
		 * Removing a required field, or changing its name, is not supported.
		 *
		 * @param array<string, array{label: string, type: string, required: bool, hint?: string, max_length?: int, max_words?: int, autocomplete?: string}> $fields Field definitions, keyed by name.
		 */
		return apply_filters( 'awardflow_nomination_fields', $fields );
	}

	/**
	 * Explains a problem with a field.
	 *
	 * @param string                                                       $code  Problem code.
	 * @param array{label: string, max_length?: int, max_words?: int}|null $field Field definition, if the problem is about one field.
	 * @param array<string, string>                                        $data  Extra values, such as the category name.
	 */
	public static function message( string $code, ?array $field = null, array $data = array() ): string {
		$label = null !== $field ? $field['label'] : '';

		switch ( $code ) {
			case 'required':
				/* translators: %s: field label. */
				return sprintf( __( 'Enter %s.', 'awardflow' ), self::lower( $label ) );
			case 'consent_required':
				return __( 'Confirm that the nominee would be happy to be nominated.', 'awardflow' );
			case 'too_long':
				/* translators: 1: field label, 2: maximum number of characters. */
				return sprintf( __( '%1$s must be %2$d characters or fewer.', 'awardflow' ), $label, $field['max_length'] ?? 0 );
			case 'too_many_words':
				/* translators: 1: field label, 2: maximum number of words. */
				return sprintf( __( '%1$s must be %2$d words or fewer.', 'awardflow' ), $label, $field['max_words'] ?? 0 );
			case 'invalid_email':
				/* translators: %s: field label. */
				return sprintf( __( '%s must be a valid email address, like name@example.com.', 'awardflow' ), $label );
			case 'invalid_url':
				/* translators: %s: field label. */
				return sprintf( __( '%s must be a web address starting with http:// or https://.', 'awardflow' ), $label );
			case 'self_nomination':
				return __( 'This category does not accept self-nominations. The nominee email must be different from your email.', 'awardflow' );
			case 'unknown_category':
				return __( 'Choose an award category.', 'awardflow' );
			case 'closed':
				return __( 'Nominations for this category are closed.', 'awardflow' );
			case 'duplicate':
				/* translators: %s: award category name. */
				return sprintf( __( 'This person has already been nominated for %s. Thank you for your support: each person can only be nominated once in each category.', 'awardflow' ), $data['category'] ?? '' );
			case 'rate_limited':
				return __( 'You have sent several nominations in a short time. Please wait an hour and try again.', 'awardflow' );
			case 'expired':
				return __( 'Your session expired. Check your answers and send the form again.', 'awardflow' );
			default:
				return __( 'Your nomination could not be saved. Please try again.', 'awardflow' );
		}
	}

	/**
	 * Lowercases the first letter of a label for use mid-sentence, as in "Enter nominee name".
	 *
	 * @param string $label Field label.
	 */
	private static function lower( string $label ): string {
		return '' === $label ? $label : mb_strtolower( mb_substr( $label, 0, 1 ) ) . mb_substr( $label, 1 );
	}
}
