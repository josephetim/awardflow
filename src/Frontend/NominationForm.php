<?php
/**
 * The nomination form shortcode.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Frontend;

use AwardFlow\PostTypes\PostType;
use AwardFlow\Service\NominationFields;
use AwardFlow\Service\NominationResult;
use AwardFlow\Service\NominationService;
use WP_Post;

/**
 * Renders `[awardflow_nomination_form]` and handles its submission.
 *
 * The form posts back to the page it is on. The submission is handled on
 * `template_redirect`, before any output:
 *
 * - On success, the visitor is redirected to the same page with a flag, so
 *   refreshing doesn't send the nomination twice.
 * - On error, the page renders again with the visitor's input and the errors.
 *   Nothing is stored between requests, so no personal data sits in a
 *   transient.
 */
final class NominationForm {

	public const SHORTCODE    = 'awardflow_nomination_form';
	public const ACTION       = 'awardflow_nominate';
	public const NONCE_FIELD  = 'awardflow_nonce';
	public const SUCCESS_FLAG = 'awardflow_nominated';

	/**
	 * The result of this request's submission, if there was one.
	 *
	 * @var NominationResult|null
	 */
	private ?NominationResult $result = null;

	/**
	 * Submitted values, kept to fill the form again after an error.
	 *
	 * @var array<string, string>
	 */
	private array $submitted = array();

	/**
	 * Sets the dependencies.
	 *
	 * @param NominationService $service   Nominations.
	 * @param TemplateLoader    $templates Templates.
	 * @param string            $assets    URL of the plugin's assets folder, with a trailing slash.
	 * @param string            $version   Plugin version, for cache busting.
	 */
	public function __construct(
		private readonly NominationService $service,
		private readonly TemplateLoader $templates,
		private readonly string $assets,
		private readonly string $version,
	) {}

	/**
	 * Adds the shortcode and the submission handler.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'render' ) );
		add_action( 'template_redirect', array( $this, 'maybe_handle_submission' ) );
	}

	/**
	 * Handles a submission if this request is one.
	 */
	public function maybe_handle_submission(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- handle() checks the nonce before using any value.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! isset( $_POST['awardflow_action'] ) || self::ACTION !== $_POST['awardflow_action'] ) {
			return;
		}

		$redirect = $this->handle( wp_unslash( $_POST ) );
		// phpcs:enable

		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect, 303 );
			exit;
		}
	}

	/**
	 * Processes submitted values. Returns the address to redirect to on success, or null to show the form again.
	 *
	 * @param array<string, mixed> $post Unslashed $_POST values.
	 */
	public function handle( array $post ): ?string {
		$nonce = isset( $post[ self::NONCE_FIELD ] ) && is_string( $post[ self::NONCE_FIELD ] ) ? $post[ self::NONCE_FIELD ] : '';

		$this->submitted = array();
		foreach ( array_merge( array_keys( NominationFields::all() ), array( 'category_id' ) ) as $name ) {
			$this->submitted[ $name ] = isset( $post[ $name ] ) && is_scalar( $post[ $name ] ) ? (string) $post[ $name ] : '';
		}

		if ( false === wp_verify_nonce( $nonce, self::ACTION ) ) {
			$this->result = NominationResult::refused( NominationResult::INVALID, array( 'form' => NominationFields::message( 'expired' ) ) );
			return null;
		}

		$this->result = $this->service->submit( $post );

		if ( $this->result->is_created() ) {
			return add_query_arg( self::SUCCESS_FLAG, '1', $this->current_url() ) . '#awardflow-nomination';
		}

		// A honeypot hit looks like success to the bot, but nothing was stored.
		if ( NominationResult::SPAM === $this->result->outcome ) {
			return add_query_arg( self::SUCCESS_FLAG, '1', $this->current_url() ) . '#awardflow-nomination';
		}

		return null;
	}

	/**
	 * Renders the shortcode.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes: category (slug) and lock (yes or no).
	 */
	public function render( array|string $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'category' => '',
				'lock'     => 'yes',
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);

		wp_enqueue_style( 'awardflow-nomination-form', $this->assets . 'css/nomination-form.css', array(), $this->version );
		wp_enqueue_script( 'awardflow-nomination-form', $this->assets . 'js/nomination-form.js', array(), $this->version, array( 'in_footer' => true ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a thank-you message.
		if ( null === $this->result && isset( $_GET[ self::SUCCESS_FLAG ] ) ) {
			return $this->templates->render( 'nomination-success.php', array() );
		}

		$categories = $this->service->open_categories();
		$preset     = $this->preset_category( $atts['category'], $categories );

		if ( array() === $categories || ( '' !== $atts['category'] && null === $preset ) ) {
			return $this->templates->render( 'nomination-closed.php', array() );
		}

		$values = $this->submitted;
		if ( '' === ( $values['category_id'] ?? '' ) && null !== $preset ) {
			$values['category_id'] = (string) $preset->ID;
		}

		return $this->templates->render(
			'nomination-form.php',
			array(
				'fields'      => NominationFields::all(),
				'categories'  => $categories,
				'locked'      => null !== $preset && 'no' !== strtolower( $atts['lock'] ) ? $preset : null,
				'values'      => $values,
				'errors'      => null !== $this->result ? $this->result->errors : array(),
				'action'      => self::ACTION,
				'nonce_field' => self::NONCE_FIELD,
			)
		);
	}

	/**
	 * The open category with the given slug, if any.
	 *
	 * @param string              $slug       Category slug from the shortcode.
	 * @param array<int, WP_Post> $categories Open categories.
	 */
	private function preset_category( string $slug, array $categories ): ?WP_Post {
		if ( '' === $slug ) {
			return null;
		}

		foreach ( $categories as $category ) {
			if ( PostType::Category->value === $category->post_type && sanitize_title( $slug ) === $category->post_name ) {
				return $category;
			}
		}

		return null;
	}

	/**
	 * The address of the page the form is on, without query flags from earlier submissions.
	 */
	private function current_url(): string {
		$permalink = is_singular() ? get_permalink() : false;

		return remove_query_arg( self::SUCCESS_FLAG, false !== $permalink ? $permalink : home_url( '/' ) );
	}
}
