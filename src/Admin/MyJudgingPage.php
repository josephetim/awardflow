<?php
/**
 * The judge's own screen in the admin.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Admin;

use AwardFlow\Capabilities;
use AwardFlow\Frontend\JudgeDashboard;

/**
 * "My judging": the same dashboard and scoring form as the shortcode, for judges who work in the admin.
 */
final class MyJudgingPage {

	public const SLUG = 'awardflow-my-judging';

	/**
	 * Sets the dashboard.
	 *
	 * @param JudgeDashboard $dashboard Dashboard and scoring form.
	 */
	public function __construct( private readonly JudgeDashboard $dashboard ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
	}

	/**
	 * Adds a top-level menu for anyone who can judge.
	 */
	public function add_menu(): void {
		$hook = add_menu_page( __( 'My judging', 'awardflow' ), __( 'My judging', 'awardflow' ), Capabilities::JUDGE_ENTRIES, self::SLUG, array( $this, 'render' ), 'dashicons-clipboard', 27 );

		add_action(
			'load-' . $hook,
			function (): void {
				$this->dashboard->maybe_handle_submission( $this->url() );
			}
		);
	}

	/**
	 * Draws the dashboard or the scoring form.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::JUDGE_ENTRIES ) ) {
			wp_die( esc_html__( 'This screen is for awards judges.', 'awardflow' ), 403 );
		}

		echo '<div class="wrap"><h1>' . esc_html__( 'My judging', 'awardflow' ) . '</h1>';
		echo $this->dashboard->render_for( get_current_user_id(), $this->url() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Templates escape their own output.
		echo '</div>';
	}

	/**
	 * Address of this screen.
	 */
	public function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}
}
