<?php
/**
 * Tests for the category settings box.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Admin;

use AwardFlow\Admin\CategorySettingsBox;
use AwardFlow\Install\Roles;
use AwardFlow\PostTypes\CategoryMeta;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\PostTypes\PostType;
use AwardFlow\Tests\Integration\TestCase;

/**
 * Covers AwardFlow\Admin\CategorySettingsBox.
 */
final class CategorySettingsBoxTest extends TestCase {

	/**
	 * Category post ID.
	 *
	 * @var int
	 */
	private int $category;

	/**
	 * Uses London time, so summer dates are an hour ahead of UTC.
	 */
	public function set_up(): void {
		parent::set_up();

		update_option( 'timezone_string', 'Europe/London' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$this->category = self::factory()->post->create( array( 'post_type' => PostType::Category->value ) );
	}

	/**
	 * Clears the submitted form.
	 */
	public function tear_down(): void {
		$_POST = array();

		parent::tear_down();
	}

	/**
	 * Valid settings are stored, with times converted from the site time zone to UTC.
	 */
	public function test_valid_settings_are_saved_in_utc(): void {
		$this->submit(
			array(
				'nomination_opens'  => '2027-06-01T09:00',
				'nomination_closes' => '2027-06-30T17:00',
				'judging_opens'     => '2027-07-01T09:00',
				'judging_closes'    => '2027-07-31T17:00',
				'eligibility_from'  => '2026-07-01',
				'eligibility_to'    => '2027-05-31',
				'judges_per_entry'  => '4',
				'min_judges'        => '3',
				'shortlist_size'    => '6',
				'normalise_scores'  => '1',
			)
		);

		$settings = ( new CategorySettingsStore() )->get( $this->category );

		$this->assertSame( gmmktime( 8, 0, 0, 6, 1, 2027 ), $settings->nomination_opens, '09:00 in London in June is 08:00 UTC.' );
		$this->assertSame( gmmktime( 16, 0, 0, 7, 31, 2027 ), $settings->judging_closes );
		$this->assertSame( '2027-05-31', $settings->eligibility_to );
		$this->assertSame( 4, $settings->judges_per_entry );
		$this->assertSame( 3, $settings->min_judges );
		$this->assertSame( 6, $settings->shortlist_size );
		$this->assertTrue( $settings->normalise_scores );
		$this->assertFalse( $settings->blind_judging, 'An unticked box turns the setting off.' );
	}

	/**
	 * Invalid settings save nothing, and the problem is shown once with the input kept.
	 */
	public function test_invalid_settings_are_explained_and_not_saved(): void {
		$this->submit(
			array(
				'nomination_opens'  => '2027-06-30T17:00',
				'nomination_closes' => '2027-06-01T09:00',
				'judges_per_entry'  => '3',
				'min_judges'        => '2',
				'shortlist_size'    => '5',
			)
		);

		$this->assertSame( 0, (int) get_post_meta( $this->category, CategoryMeta::NOMINATION_OPENS, true ) );

		$box = new CategorySettingsBox( new CategorySettingsStore() );

		$form = get_echo( array( $box, 'render' ), array( get_post( $this->category ) ) );
		$this->assertStringContainsString( 'value="2027-06-30T17:00"', $form, 'The form shows what was typed.' );

		set_current_screen( PostType::Category->value );
		$GLOBALS['post'] = get_post( $this->category ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The admin screen sets this global.

		$this->assertStringContainsString( 'Nominations must close after they open.', get_echo( array( $box, 'render_notice' ) ) );
		$this->assertSame( '', get_echo( array( $box, 'render_notice' ) ), 'The notice is shown only once.' );
	}

	/**
	 * Dates that don't exist are reported, not silently changed into other dates.
	 */
	public function test_impossible_dates_are_reported(): void {
		$result = ( new CategorySettingsBox( new CategorySettingsStore() ) )->parse(
			array(
				'nomination_opens' => '2027-02-30T09:00',
				'eligibility_from' => '2027-13-01',
				'judges_per_entry' => '3',
				'min_judges'       => '2',
				'shortlist_size'   => '5',
			)
		);

		$this->assertSame( array( 'invalid_nomination_opens', 'invalid_eligibility_from' ), $result['errors'] );
	}

	/**
	 * A forged request without a valid nonce changes nothing.
	 */
	public function test_a_request_without_a_valid_nonce_is_ignored(): void {
		$this->submit( $this->valid_input(), 'not-a-real-nonce' );

		$this->assertSame( 3, (int) get_post_meta( $this->category, CategoryMeta::JUDGES_PER_ENTRY, true ) );
	}

	/**
	 * A user who can't manage awards can't change settings, even with a valid nonce.
	 */
	public function test_a_user_without_permission_changes_nothing(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->submit( $this->valid_input() );

		$this->assertSame( 3, (int) get_post_meta( $this->category, CategoryMeta::JUDGES_PER_ENTRY, true ) );
	}

	/**
	 * Valid input that changes judges per entry.
	 *
	 * @return array<string, string>
	 */
	private function valid_input(): array {
		return array(
			'judges_per_entry' => '7',
			'min_judges'       => '2',
			'shortlist_size'   => '5',
		);
	}

	/**
	 * Submits the form as the current user, as the save_post hook does.
	 *
	 * @param array<string, string> $fields Form fields.
	 * @param string|null           $nonce  Nonce to send, or null for a valid one.
	 */
	private function submit( array $fields, ?string $nonce = null ): void {
		$_POST = array(
			CategorySettingsBox::NONCE_FIELD => $nonce ?? wp_create_nonce( CategorySettingsBox::NONCE_ACTION ),
			CategorySettingsBox::FIELD       => $fields,
		);

		// The box is only hooked in the admin, so call its save handler as WordPress would.
		( new CategorySettingsBox( new CategorySettingsStore() ) )->save( $this->category );
	}
}
