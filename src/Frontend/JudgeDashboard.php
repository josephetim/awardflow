<?php
/**
 * The judge dashboard and scoring form.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Frontend;

use AwardFlow\Capabilities;
use AwardFlow\Service\JudgingView;
use AwardFlow\Service\ScoringService;
use WP_Error;

/**
 * Renders a judge's assignments and the scoring form, and handles its submissions.
 *
 * Used by the `[awardflow_judge_dashboard]` shortcode and by the "My judging"
 * admin screen, so both behave the same. As with the nomination form, a
 * successful save redirects, and an error renders the form again in the
 * same request with what the judge typed.
 */
final class JudgeDashboard {

	public const SHORTCODE       = 'awardflow_judge_dashboard';
	public const ACTION_SCORES   = 'awardflow_save_scores';
	public const ACTION_CONFLICT = 'awardflow_declare_conflict';
	public const ASSIGNMENT_ARG  = 'awardflow_assignment';
	public const NOTICE_ARG      = 'awardflow_judging';

	/**
	 * The error from this request's submission, if any.
	 *
	 * @var WP_Error|null
	 */
	private ?WP_Error $error = null;

	/**
	 * Submitted values, to fill the form again after an error.
	 *
	 * @var array{scores: array<int|string, mixed>, comments: array<int|string, mixed>, reason: string}
	 */
	private array $submitted = array(
		'scores'   => array(),
		'comments' => array(),
		'reason'   => '',
	);

	/**
	 * Sets the dependencies.
	 *
	 * @param JudgingView    $view      What judges may see.
	 * @param ScoringService $scoring   Scoring.
	 * @param TemplateLoader $templates Templates.
	 * @param string         $assets    URL of the plugin's assets folder, with a trailing slash.
	 * @param string         $version   Plugin version, for cache busting.
	 */
	public function __construct(
		private readonly JudgingView $view,
		private readonly ScoringService $scoring,
		private readonly TemplateLoader $templates,
		private readonly string $assets,
		private readonly string $version,
	) {}

	/**
	 * Adds the shortcode and its submission handler.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'render_shortcode' ) );
		add_action(
			'template_redirect',
			function (): void {
				$this->maybe_handle_submission( $this->page_url() );
			}
		);
	}

	/**
	 * Handles a submission if this request is one, then redirects on success.
	 *
	 * @param string $base Address of the dashboard.
	 */
	public function maybe_handle_submission( string $base ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- handle() checks the nonce before using any value.
		if ( ! isset( $_SERVER['REQUEST_METHOD'], $_POST['awardflow_action'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}

		if ( ! in_array( $_POST['awardflow_action'], array( self::ACTION_SCORES, self::ACTION_CONFLICT ), true ) ) {
			return;
		}

		$redirect = $this->handle( wp_unslash( $_POST ), $base );
		// phpcs:enable

		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect, 303 );
			exit;
		}
	}

	/**
	 * Processes a scoring or conflict form. Returns where to redirect on success, or null to show the form again.
	 *
	 * @param array<string, mixed> $post Unslashed form values.
	 * @param string               $base Address of the dashboard.
	 */
	public function handle( array $post, string $base ): ?string {
		$assignment = isset( $post['assignment_id'] ) && is_scalar( $post['assignment_id'] ) ? absint( $post['assignment_id'] ) : 0;
		$nonce      = isset( $post['_wpnonce'] ) && is_string( $post['_wpnonce'] ) ? $post['_wpnonce'] : '';
		$action     = isset( $post['awardflow_action'] ) && is_string( $post['awardflow_action'] ) ? $post['awardflow_action'] : '';

		$this->submitted = array(
			'scores'   => isset( $post['scores'] ) && is_array( $post['scores'] ) ? $post['scores'] : array(),
			'comments' => isset( $post['comments'] ) && is_array( $post['comments'] ) ? $post['comments'] : array(),
			'reason'   => isset( $post['reason'] ) && is_string( $post['reason'] ) ? $post['reason'] : '',
		);

		if ( false === wp_verify_nonce( $nonce, self::nonce_action( $assignment ) ) ) {
			$this->error = new WP_Error( 'awardflow_expired', __( 'Your session expired. Check your scores and send them again.', 'awardflow' ) );
			return null;
		}

		if ( self::ACTION_CONFLICT === $action ) {
			$result = $this->scoring->declare_conflict( $assignment, $this->submitted['reason'] );
			$notice = 'conflict';
		} else {
			$submit = isset( $post['awardflow_submit'] ) && 'submit' === $post['awardflow_submit'];
			$result = $this->scoring->save( $assignment, $this->submitted['scores'], $this->submitted['comments'], $submit );
			$notice = $submit ? 'submitted' : 'saved';
		}

		if ( true !== $result ) {
			$this->error = $result;
			return null;
		}

		$args = array( self::NOTICE_ARG => $notice );
		if ( 'saved' === $notice ) {
			$args[ self::ASSIGNMENT_ARG ] = $assignment;
		}

		return add_query_arg( $args, remove_query_arg( array( self::ASSIGNMENT_ARG, self::NOTICE_ARG ), $base ) );
	}

	/**
	 * Renders the shortcode for the current visitor.
	 */
	public function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return '<p class="awardflow-notice">' . sprintf(
				/* translators: %s: login link. */
				esc_html__( 'Please %s to see the entries assigned to you.', 'awardflow' ),
				'<a href="' . esc_url( wp_login_url( $this->page_url() ) ) . '">' . esc_html__( 'log in', 'awardflow' ) . '</a>'
			) . '</p>';
		}

		if ( ! current_user_can( Capabilities::JUDGE_ENTRIES ) ) {
			return '<p class="awardflow-notice">' . esc_html__( 'This page is for awards judges.', 'awardflow' ) . '</p>';
		}

		return $this->render_for( get_current_user_id(), $this->page_url() );
	}

	/**
	 * Renders the dashboard, or the scoring form when an assignment is chosen.
	 *
	 * @param int    $judge_id Judge user ID.
	 * @param string $base     Address of the dashboard.
	 */
	public function render_for( int $judge_id, string $base ): string {
		wp_enqueue_style( 'awardflow-nomination-form', $this->assets . 'css/nomination-form.css', array(), $this->version );
		wp_enqueue_style( 'awardflow-judging', $this->assets . 'css/judging.css', array( 'awardflow-nomination-form' ), $this->version );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation and notices.
		$assignment = isset( $_GET[ self::ASSIGNMENT_ARG ] ) ? absint( $_GET[ self::ASSIGNMENT_ARG ] ) : 0;
		$notice     = isset( $_GET[ self::NOTICE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE_ARG ] ) ) : '';
		// phpcs:enable

		$base = remove_query_arg( array( self::ASSIGNMENT_ARG, self::NOTICE_ARG ), $base );

		if ( $assignment > 0 ) {
			$data = $this->view->scoring( $assignment, $judge_id );

			if ( ! is_wp_error( $data ) ) {
				return $this->templates->render(
					'judge-scoring.php',
					array(
						'data'        => $data,
						'error'       => $this->error,
						'submitted'   => null !== $this->error ? $this->submitted : null,
						'notice'      => $notice,
						'back'        => $base,
						'action_url'  => add_query_arg( self::ASSIGNMENT_ARG, $assignment, $base ),
						'nonce'       => wp_create_nonce( self::nonce_action( $assignment ) ),
						'actions'     => array(
							'scores'   => self::ACTION_SCORES,
							'conflict' => self::ACTION_CONFLICT,
						),
						'date_format' => (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ),
					)
				);
			}

			$this->error = $data;
		}

		return $this->templates->render(
			'judge-dashboard.php',
			array(
				'groups'         => $this->view->dashboard( $judge_id ),
				'notice'         => $notice,
				'error'          => $this->error,
				'base'           => $base,
				'assignment_arg' => self::ASSIGNMENT_ARG,
				'date_format'    => (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ),
			)
		);
	}

	/**
	 * The nonce action for one assignment's forms.
	 *
	 * @param int $assignment_id Assignment ID.
	 */
	public static function nonce_action( int $assignment_id ): string {
		return 'awardflow_judging_' . $assignment_id;
	}

	/**
	 * The address of the page the shortcode is on.
	 */
	private function page_url(): string {
		$permalink = is_singular() ? get_permalink() : false;

		return false !== $permalink ? $permalink : home_url( '/' );
	}
}
