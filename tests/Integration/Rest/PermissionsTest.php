<?php
/**
 * Tests for REST permissions across every route.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Rest;

/**
 * Who may call each awardflow/v1 route.
 */
final class PermissionsTest extends RestTestCase {

	/**
	 * Only the category list and nominations are public. Every other route has a real permission check.
	 */
	public function test_only_two_routes_are_public(): void {
		$public = array();

		foreach ( rest_get_server()->get_routes( 'awardflow/v1' ) as $route => $handlers ) {
			// WordPress adds an index route for the namespace itself, which only describes the routes.
			if ( '/awardflow/v1' === $route ) {
				continue;
			}

			foreach ( $handlers as $handler ) {
				$callback = $handler['permission_callback'] ?? null;
				$this->assertNotNull( $callback, $route . ' has no permission callback.' );

				if ( '__return_true' === $callback ) {
					$public[] = $route;
				}
			}
		}

		sort( $public );
		$this->assertSame( array( '/awardflow/v1/categories', '/awardflow/v1/nominations' ), $public );
	}

	/**
	 * Each protected route answers 401 to visitors, 403 to the wrong role, and lets the right role through.
	 *
	 * @dataProvider routes
	 *
	 * @param string $method  HTTP method.
	 * @param string $route   Route, with {category}, {entry} and {assignment} placeholders.
	 * @param string $allowed The lowest role that may call it.
	 * @param string $denied  A logged-in role that may not.
	 */
	public function test_route_permissions( string $method, string $route, string $allowed, string $denied ): void {
		$category   = $this->judging_category();
		$entry      = $this->eligible_entry( $category );
		$judge      = $this->judge();
		$assignment = $this->assign_directly( $entry, $judge );
		$route      = strtr(
			$route,
			array(
				'{category}'   => (string) $category,
				'{entry}'      => (string) $entry,
				'{assignment}' => (string) $assignment,
			)
		);
		$users      = array(
			'subscriber' => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
			'judge'      => $judge,
			'manager'    => $this->manager(),
		);
		$body       = 'POST' === $method || 'PUT' === $method ? array(
			'reason' => 'Test',
			'status' => 'eligible',
		) : array();

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->request( $method, $route, $body )->get_status(), 'Visitor' );

		wp_set_current_user( $users[ $denied ] );
		$this->assertSame( 403, $this->request( $method, $route, $body )->get_status(), $denied );

		wp_set_current_user( $users[ $allowed ] );
		$this->assertNotContains( $this->request( $method, $route, $body )->get_status(), array( 401, 403 ), $allowed );
	}

	/**
	 * Every protected route.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	public static function routes(): array {
		return array(
			'list entries'      => array( 'GET', '/entries', 'manager', 'judge' ),
			'show entry'        => array( 'GET', '/entries/{entry}', 'manager', 'judge' ),
			'change status'     => array( 'POST', '/entries/{entry}/status', 'manager', 'judge' ),
			'auto-balance'      => array( 'POST', '/categories/{category}/assignments/auto-balance', 'manager', 'judge' ),
			'judge assignments' => array( 'GET', '/judge/assignments', 'judge', 'subscriber' ),
			'judge assignment'  => array( 'GET', '/judge/assignments/{assignment}', 'judge', 'subscriber' ),
			'declare conflict'  => array( 'POST', '/judge/assignments/{assignment}/conflict', 'judge', 'subscriber' ),
			'save scores'       => array( 'PUT', '/judge/assignments/{assignment}/scores', 'judge', 'subscriber' ),
			'results'           => array( 'GET', '/results/{category}', 'manager', 'judge' ),
		);
	}

	/**
	 * A judge can't open, score or declare a conflict on another judge's assignment.
	 */
	public function test_judges_only_reach_their_own_assignments(): void {
		$category   = $this->judging_category();
		$assignment = $this->assign_directly( $this->eligible_entry( $category ), $this->judge() );
		$criteria   = $this->criteria_ids( $category );

		wp_set_current_user( $this->judge() );

		$this->assertSame( 403, $this->request( 'GET', '/judge/assignments/' . $assignment )->get_status() );
		$this->assertSame( 403, $this->request( 'PUT', '/judge/assignments/' . $assignment . '/scores', array( 'scores' => array( $criteria[0] => 5 ) ) )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/judge/assignments/' . $assignment . '/conflict', array( 'reason' => 'Not mine' ) )->get_status() );
		$this->assertSame( array(), $this->body( $this->request( 'GET', '/judge/assignments' ) ) );
	}
}
