<?php
/**
 * Tests for nomination emails.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Service;

use AwardFlow\Install\Roles;
use AwardFlow\Settings;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;
use MockPHPMailer;

/**
 * Covers AwardFlow\Service\Notifier, through the awardflow_nomination_created hook.
 */
final class NotifierTest extends TestCase {

	use NominationFixtures;

	/**
	 * Clears sent mail and creates one awards manager.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->use_fresh_ip();
		reset_phpmailer_instance();
		self::factory()->user->create(
			array(
				'role'       => Roles::MANAGER,
				'user_email' => 'manager@example.com',
			)
		);
	}

	/**
	 * The nominator gets a confirmation, and managers get a notification without personal details.
	 */
	public function test_confirmation_and_manager_notification(): void {
		$entry = $this->nominate( $this->open_category() );
		$sent  = $this->mailer()->mock_sent;

		$this->assertCount( 2, $sent );

		$this->assertSame( 'grace@example.com', $sent[0]['to'][0][0] );
		$this->assertSame( 'Thank you for your nomination: Best Newcomer', $sent[0]['subject'] );
		$this->assertStringContainsString( 'Hello Grace Example', $sent[0]['body'] );
		$this->assertStringContainsString( 'nominating Ada Example for Best Newcomer', $sent[0]['body'] );

		$managers = array_column( $sent[1]['to'], 0 );
		$this->assertContains( 'manager@example.com', $managers );
		$this->assertContains( (string) get_option( 'admin_email' ), $managers, 'Administrators manage awards too.' );
		$this->assertSame( 'New nomination: Best Newcomer', $sent[1]['subject'] );
		$this->assertStringContainsString( 'page=awardflow&entry=' . $entry, $sent[1]['body'] );
		$this->assertStringNotContainsString( 'Ada', $sent[1]['body'] );
		$this->assertStringNotContainsString( 'example.com/ada', $sent[1]['body'] );
	}

	/**
	 * A notification address in settings replaces the manager list, and notifications can be turned off.
	 */
	public function test_manager_notification_follows_settings(): void {
		update_option(
			Settings::OPTION,
			array(
				'notify_managers'    => true,
				'notification_email' => 'awards@example.com',
			)
		);
		$category = $this->open_category();
		$this->nominate( $category );
		$this->assertSame( array( 'awards@example.com' ), array_column( $this->mailer()->mock_sent[1]['to'], 0 ) );

		reset_phpmailer_instance();
		update_option( Settings::OPTION, array( 'notify_managers' => false ) );
		$this->nominate( $category, array( 'nominee_email' => 'second@example.com' ) );
		$this->assertCount( 1, $this->mailer()->mock_sent, 'Only the nominator is emailed.' );
	}

	/**
	 * Templates can be changed, or an email cancelled, with the filter.
	 */
	public function test_templates_are_filterable(): void {
		add_filter(
			'awardflow_email_template',
			static function ( array $template, string $type ): array|false {
				if ( 'manager_notification' === $type ) {
					return false;
				}
				$template['subject'] = 'Custom subject';
				return $template;
			},
			10,
			2
		);

		$this->nominate( $this->open_category() );

		$this->assertCount( 1, $this->mailer()->mock_sent );
		$this->assertSame( 'Custom subject', $this->mailer()->mock_sent[0]['subject'] );
	}

	/**
	 * The mock mailer used by the test suite.
	 */
	private function mailer(): MockPHPMailer {
		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertInstanceOf( MockPHPMailer::class, $mailer );

		return $mailer;
	}
}
