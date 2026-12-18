<?php
/**
 * Tests for the nomination rules.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Unit\Domain;

use AwardFlow\Domain\NominationRules;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Covers AwardFlow\Domain\NominationRules.
 */
final class NominationRulesTest extends TestCase {

	/**
	 * Field definitions like the real ones.
	 *
	 * @var array<string, array{type: string, required: bool, max_length?: int, max_words?: int}>
	 */
	private const FIELDS = array(
		'nominee_name'    => array(
			'type'       => 'text',
			'required'   => true,
			'max_length' => 191,
		),
		'nominee_email'   => array(
			'type'     => 'email',
			'required' => true,
		),
		'nominator_email' => array(
			'type'     => 'email',
			'required' => true,
		),
		'statement'       => array(
			'type'      => 'textarea',
			'required'  => true,
			'max_words' => 750,
		),
		'supporting_url'  => array(
			'type'     => 'url',
			'required' => false,
		),
		'consent'         => array(
			'type'     => 'checkbox',
			'required' => true,
		),
	);

	/**
	 * Valid input.
	 *
	 * @return array<string, string>
	 */
	private static function valid(): array {
		return array(
			'nominee_name'    => 'Ada Example',
			'nominee_email'   => 'ada@example.com',
			'nominator_email' => 'grace@example.com',
			'statement'       => 'Led the team through a difficult year.',
			'supporting_url'  => '',
			'consent'         => '1',
		);
	}

	/**
	 * Valid input passes.
	 */
	public function test_valid_input_has_no_errors(): void {
		$this->assertSame( array(), NominationRules::validate( self::valid(), self::FIELDS, false ) );
	}

	/**
	 * Each rule gives its own code.
	 *
	 * @dataProvider invalid_values
	 *
	 * @param string $field    Field to change.
	 * @param string $value    Value to use.
	 * @param string $expected Expected code.
	 */
	public function test_each_rule_gives_its_own_code( string $field, string $value, string $expected ): void {
		$input           = self::valid();
		$input[ $field ] = $value;

		$this->assertSame( array( $field => $expected ), NominationRules::validate( $input, self::FIELDS, false ) );
	}

	/**
	 * Invalid values and their codes.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function invalid_values(): array {
		return array(
			'missing name'           => array( 'nominee_name', '', 'required' ),
			'only spaces'            => array( 'nominee_name', '   ', 'required' ),
			'name too long'          => array( 'nominee_name', str_repeat( 'a', 192 ), 'too_long' ),
			'name too long in UTF-8' => array( 'nominee_name', str_repeat( 'é', 192 ), 'too_long' ),
			'bad email'              => array( 'nominee_email', 'not-an-email', 'invalid_email' ),
			'751 words'              => array( 'statement', trim( str_repeat( 'word ', 751 ) ), 'too_many_words' ),
			'javascript link'        => array( 'supporting_url', 'javascript:alert(1)', 'invalid_url' ),
			'ftp link'               => array( 'supporting_url', 'ftp://example.com/file', 'invalid_url' ),
			'link without a scheme'  => array( 'supporting_url', 'example.com', 'invalid_url' ),
			'consent not given'      => array( 'consent', '', 'consent_required' ),
		);
	}

	/**
	 * Exactly 750 words and 191 characters are allowed.
	 */
	public function test_limits_are_inclusive(): void {
		$input                 = self::valid();
		$input['statement']    = trim( str_repeat( 'word ', 750 ) );
		$input['nominee_name'] = str_repeat( 'é', 191 );

		$this->assertSame( array(), NominationRules::validate( $input, self::FIELDS, false ) );
	}

	/**
	 * Optional fields may be empty, but must be valid when filled in.
	 */
	public function test_optional_url_accepts_https(): void {
		$input                   = self::valid();
		$input['supporting_url'] = 'https://example.com/work';

		$this->assertSame( array(), NominationRules::validate( $input, self::FIELDS, false ) );
	}

	/**
	 * The same email for nominee and nominator is refused unless allowed, ignoring case.
	 */
	public function test_self_nomination_depends_on_the_category(): void {
		$input                    = self::valid();
		$input['nominator_email'] = 'ADA@example.com';

		$this->assertSame( array( 'nominee_email' => 'self_nomination' ), NominationRules::validate( $input, self::FIELDS, false ) );
		$this->assertSame( array(), NominationRules::validate( $input, self::FIELDS, true ) );
	}

	/**
	 * Words are counted on any whitespace, including line breaks and repeated spaces.
	 */
	public function test_word_count(): void {
		$this->assertSame( 0, NominationRules::word_count( "  \n " ) );
		$this->assertSame( 4, NominationRules::word_count( "One  two\nthree\tfour" ) );
		$this->assertSame( 2, NominationRules::word_count( 'Zoë Ånström' ) );
	}
}
