<?php
/**
 * Tests for the nomination form.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Frontend;

use AwardFlow\Frontend\NominationForm;
use AwardFlow\Frontend\TemplateLoader;
use AwardFlow\Plugin;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Covers AwardFlow\Frontend\NominationForm and the default templates.
 */
final class NominationFormTest extends TestCase {

	use NominationFixtures;

	/**
	 * The form under test.
	 *
	 * @var NominationForm
	 */
	private NominationForm $form;

	/**
	 * Builds the form with the plugin's own templates.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->use_fresh_ip();
		$this->form = new NominationForm( Plugin::nominations(), new TemplateLoader( dirname( __DIR__, 3 ) . '/' ), 'https://example.com/assets/', '1' );
		unset( $_GET[ NominationForm::SUCCESS_FLAG ] );
	}

	/**
	 * Every field has a label, and optional fields say so.
	 */
	public function test_every_field_has_a_label(): void {
		$this->open_category();
		$xpath = $this->render();

		foreach ( $this->all( $xpath, '//form//input[@type!="hidden"] | //form//select | //form//textarea' ) as $control ) {
			$id = $control->getAttribute( 'id' );
			$this->assertNotSame( '', $id );
			$this->assertSame( 1, count( $this->all( $xpath, "//label[@for='{$id}']" ) ), "Label for {$id}" );
		}

		$this->assertStringContainsString( '(optional)', $this->label( $xpath, 'awardflow-supporting_url' ) );
		$this->assertStringNotContainsString( '(optional)', $this->label( $xpath, 'awardflow-nominee_name' ) );
		$this->assertSame( 'awardflow-statement-hint', $this->element( $xpath, 'awardflow-statement' )->getAttribute( 'aria-describedby' ) );
	}

	/**
	 * After an error, the form keeps the input and links an error summary to each field.
	 */
	public function test_errors_are_accessible_and_input_is_kept(): void {
		$category = $this->open_category();
		$input    = $this->valid_input(
			$category,
			array(
				'nominee_email'  => 'not-an-email',
				'nominee_name'   => '',
				'nominator_name' => 'Grace "G" <Example>',
			)
		);

		$this->assertNull( $this->form->handle( $input + array( NominationForm::NONCE_FIELD => wp_create_nonce( NominationForm::ACTION ) ) ) );
		$xpath = $this->render();

		$summary = $this->all( $xpath, '//*[contains(@class,"awardflow-error-summary")]' )[0];
		$this->assertSame( 'alert', $summary->getAttribute( 'role' ) );
		$this->assertSame( '-1', $summary->getAttribute( 'tabindex' ) );
		$links = array();
		foreach ( $this->all( $xpath, '//*[contains(@class,"awardflow-error-summary")]//a' ) as $link ) {
			$links[] = $link->getAttribute( 'href' );
		}
		$this->assertSame( array( '#awardflow-nominee_name', '#awardflow-nominee_email' ), $links );

		$email = $this->element( $xpath, 'awardflow-nominee_email' );
		$this->assertSame( 'true', $email->getAttribute( 'aria-invalid' ) );
		$this->assertSame( 'awardflow-nominee_email-hint awardflow-nominee_email-error', $email->getAttribute( 'aria-describedby' ) );
		$this->assertSame( 'not-an-email', $email->getAttribute( 'value' ) );
		$this->assertStringContainsString( 'valid email address', $this->element( $xpath, 'awardflow-nominee_email-error' )->textContent );

		$this->assertSame( 'Grace "G" <Example>', $this->element( $xpath, 'awardflow-nominator_name' )->getAttribute( 'value' ), 'Input is kept, and escaped.' );
		$this->assertSame( '', $this->element( $xpath, 'awardflow-nominator_email' )->getAttribute( 'aria-invalid' ) );
		$this->assertSame( 'checked', $this->element( $xpath, 'awardflow-consent' )->getAttribute( 'checked' ) );
	}

	/**
	 * A visitor's input can't inject markup into the page.
	 */
	public function test_submitted_markup_is_escaped(): void {
		$category = $this->open_category();
		$this->form->handle(
			$this->valid_input(
				$category,
				array(
					'nominee_email' => 'bad',
					'statement'     => '</textarea><script>alert(1)</script>',
					'nominee_name'  => '"><script>alert(2)</script>',
				)
			) + array( NominationForm::NONCE_FIELD => wp_create_nonce( NominationForm::ACTION ) )
		);

		$html = $this->form->render();

		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringContainsString( '&lt;/textarea&gt;&lt;script&gt;', $html );
	}

	/**
	 * A valid submission redirects with the success flag, and the page then thanks the visitor.
	 */
	public function test_success_redirects_then_shows_thanks(): void {
		$category = $this->open_category();

		$redirect = $this->form->handle( $this->valid_input( $category ) + array( NominationForm::NONCE_FIELD => wp_create_nonce( NominationForm::ACTION ) ) );

		$this->assertIsString( $redirect );
		$this->assertStringContainsString( NominationForm::SUCCESS_FLAG . '=1', $redirect );

		$fresh                                = new NominationForm( Plugin::nominations(), new TemplateLoader( dirname( __DIR__, 3 ) . '/' ), 'https://example.com/assets/', '1' );
		$_GET[ NominationForm::SUCCESS_FLAG ] = '1';
		$this->assertStringContainsString( 'Nomination sent', $fresh->render() );
	}

	/**
	 * A missing or forged nonce stores nothing and asks the visitor to send again, keeping their input.
	 */
	public function test_bad_nonce_is_refused(): void {
		$category = $this->open_category();

		$this->assertNull( $this->form->handle( $this->valid_input( $category ) + array( NominationForm::NONCE_FIELD => 'forged' ) ) );

		$html = $this->form->render();
		$this->assertStringContainsString( 'Your session expired', $html );
		$this->assertStringContainsString( 'value="Ada Example"', $html );
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'   => 'awardflow_entry',
					'post_status' => 'any',
				)
			)
		);
	}

	/**
	 * The category attribute locks the form to that category, or offers a choice with lock="no".
	 */
	public function test_category_attribute(): void {
		$this->open_category(
			array(),
			array(
				'post_title' => 'Best Newcomer',
				'post_name'  => 'best-newcomer',
			)
		);
		$other = $this->open_category(
			array(),
			array(
				'post_title' => 'Site Manager',
				'post_name'  => 'site-manager',
			)
		);

		$locked = $this->dom( $this->form->render( array( 'category' => 'site-manager' ) ) );
		$this->assertSame( 0, count( $this->all( $locked, '//select[@name="category_id"]' ) ) );
		$this->assertSame( (string) $other, $this->all( $locked, '//input[@name="category_id"]' )[0]->getAttribute( 'value' ) );

		$choice = $this->dom(
			$this->form->render(
				array(
					'category' => 'site-manager',
					'lock'     => 'no',
				)
			)
		);
		$this->assertSame( (string) $other, $this->all( $choice, '//select[@name="category_id"]/option[@selected]' )[0]->getAttribute( 'value' ) );
		$this->assertSame( 3, count( $this->all( $choice, '//select[@name="category_id"]/option' ) ) );
	}

	/**
	 * With nothing open, or a closed category named, the form is replaced by a message.
	 */
	public function test_closed_message(): void {
		$this->open_category( array( 'nomination_closes' => time() - 1 ), array( 'post_name' => 'closed-one' ) );

		$this->assertStringContainsString( 'Nominations are closed', $this->form->render() );
		$this->assertStringNotContainsString( '<form', $this->form->render( array( 'category' => 'closed-one' ) ) );
	}

	/**
	 * A theme can replace the template.
	 */
	public function test_theme_can_override_the_template(): void {
		$this->open_category();
		$file = get_temp_dir() . 'awardflow-test-template.php';
		file_put_contents( $file, '<p>Theme form</p>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		add_filter( 'awardflow_template', static fn ( string $template, string $name ): string => 'nomination-form.php' === $name ? $file : $template, 10, 2 );

		$this->assertSame( '<p>Theme form</p>', $this->form->render() );

		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture.
	}

	/**
	 * The shortcode is registered and enqueues its assets.
	 */
	public function test_shortcode_and_assets(): void {
		$this->open_category();
		$this->form->register();

		$this->assertStringContainsString( 'awardflow-form', do_shortcode( '[awardflow_nomination_form]' ) );
		$this->assertTrue( wp_style_is( 'awardflow-nomination-form', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'awardflow-nomination-form', 'enqueued' ) );
	}

	/**
	 * Renders the form and parses it.
	 */
	private function render(): DOMXPath {
		return $this->dom( $this->form->render() );
	}

	/**
	 * Parses HTML.
	 *
	 * @param string $html HTML.
	 */
	private function dom( string $html ): DOMXPath {
		$document = new DOMDocument();
		libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>' );
		libxml_clear_errors();

		return new DOMXPath( $document );
	}

	/**
	 * Elements matching an XPath expression.
	 *
	 * @param DOMXPath $xpath      Parsed page.
	 * @param string   $expression XPath expression.
	 * @return list<DOMElement>
	 */
	private function all( DOMXPath $xpath, string $expression ): array {
		$nodes = $xpath->query( $expression );
		$this->assertNotFalse( $nodes, $expression );

		$elements = array();
		foreach ( $nodes as $node ) {
			if ( $node instanceof DOMElement ) {
				$elements[] = $node;
			}
		}

		return $elements;
	}

	/**
	 * An element by ID.
	 *
	 * @param DOMXPath $xpath Parsed page.
	 * @param string   $id    Element ID.
	 */
	private function element( DOMXPath $xpath, string $id ): DOMElement {
		$elements = $this->all( $xpath, "//*[@id='{$id}']" );
		$this->assertCount( 1, $elements, $id );

		return $elements[0];
	}

	/**
	 * The text of a field's label.
	 *
	 * @param DOMXPath $xpath Parsed page.
	 * @param string   $id    Field ID.
	 */
	private function label( DOMXPath $xpath, string $id ): string {
		return $this->all( $xpath, "//label[@for='{$id}']" )[0]->textContent;
	}
}
