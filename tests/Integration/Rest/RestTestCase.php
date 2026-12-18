<?php
/**
 * Base for REST API tests.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Tests\Integration\Rest;

use AwardFlow\Tests\Integration\JudgingFixtures;
use AwardFlow\Tests\Integration\NominationFixtures;
use AwardFlow\Tests\Integration\TestCase;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Sends requests through a fresh REST server, as a real API call would.
 */
abstract class RestTestCase extends TestCase {

	use NominationFixtures;
	use JudgingFixtures;

	/**
	 * Starts a REST server with every route registered.
	 */
	public function set_up(): void {
		global $wp_rest_server;

		parent::set_up();

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- The same set-up as core's REST tests.
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		// phpcs:enable
	}

	/**
	 * Throws the server away.
	 */
	public function tear_down(): void {
		global $wp_rest_server;

		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- See set_up().

		parent::tear_down();
	}

	/**
	 * Sends a request to an awardflow/v1 route.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route after the namespace, such as /entries.
	 * @param array<string, mixed> $params Query parameters for GET, a JSON body otherwise.
	 */
	protected function request( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/awardflow/v1' . $route );

		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} elseif ( array() !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A response's body as an array.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return array<int|string, mixed>
	 */
	protected function body( WP_REST_Response $response ): array {
		$data = json_decode( (string) wp_json_encode( $response->get_data() ), true );
		$this->assertIsArray( $data );

		return $data;
	}

	/**
	 * A response's error code, or an empty string.
	 *
	 * @param WP_REST_Response $response Response.
	 */
	protected function error_code( WP_REST_Response $response ): string {
		$data = $this->body( $response );

		return isset( $data['code'] ) && is_string( $data['code'] ) ? $data['code'] : '';
	}
}
