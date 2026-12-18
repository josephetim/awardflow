<?php
/**
 * Public categories and nominations.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Rest;

use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\Service\NominationFields;
use AwardFlow\Service\NominationResult;
use AwardFlow\Service\NominationService;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET /categories and POST /nominations: the only public routes.
 */
final class NominationsController extends Controller {

	/**
	 * Sets the dependencies.
	 *
	 * @param NominationService     $nominations Nominations.
	 * @param CategorySettingsStore $settings    Category settings.
	 */
	public function __construct(
		private readonly NominationService $nominations,
		private readonly CategorySettingsStore $settings,
	) {}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/categories',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'categories' ),
					// Public by design: it lists only categories already open for nominations.
					'permission_callback' => '__return_true',
				),
				'schema' => array( $this, 'category_schema' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/nominations',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					// Public by design: the service checks the window, rate-limits by hashed IP and validates every field.
					'permission_callback' => '__return_true',
					'args'                => $this->nomination_args(),
				),
			)
		);
	}

	/**
	 * Lists categories open for nominations.
	 */
	public function categories(): WP_REST_Response {
		$items = array_map(
			function ( WP_Post $category ): array {
				$settings = $this->settings->get( $category->ID );

				return array(
					'id'                => $category->ID,
					'name'              => get_the_title( $category ),
					'slug'              => $category->post_name,
					'description'       => wp_strip_all_tags( $category->post_excerpt ),
					'nominations_close' => self::time( $settings->nomination_closes ),
				);
			},
			$this->nominations->open_categories()
		);

		return self::collection( $items, count( $items ), max( 1, count( $items ) ) );
	}

	/**
	 * Submits a nomination through the same service as the form.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$input = array();
		foreach ( array_keys( $this->nomination_args() ) as $name ) {
			$value = $request->get_param( $name );

			if ( is_bool( $value ) ) {
				$input[ $name ] = $value ? '1' : '';
			} elseif ( is_scalar( $value ) ) {
				$input[ $name ] = (string) $value;
			}
		}

		$result = $this->nominations->submit( $input );

		return match ( $result->outcome ) {
			// A honeypot hit looks like success, so bots learn nothing.
			NominationResult::CREATED, NominationResult::SPAM => new WP_REST_Response(
				array(
					'status'  => 'received',
					'message' => __( 'Thank you. Your nomination has been received.', 'awardflow' ),
				),
				201
			),
			NominationResult::INVALID      => self::refused( 'awardflow_invalid_nomination', __( 'Some details need correcting.', 'awardflow' ), 422, $result ),
			NominationResult::CLOSED       => self::refused( 'awardflow_nominations_closed', __( 'Nominations for this category are closed.', 'awardflow' ), 409, $result ),
			NominationResult::DUPLICATE    => self::refused( 'awardflow_duplicate_nomination', __( 'This person has already been nominated in this category.', 'awardflow' ), 409, $result ),
			NominationResult::RATE_LIMITED => self::refused( 'awardflow_rate_limited', __( 'Too many nominations from this address. Please try again later.', 'awardflow' ), 429, $result ),
			default                        => self::refused( 'awardflow_nomination_failed', __( 'The nomination could not be saved. Please try again.', 'awardflow' ), 500, $result ),
		};
	}

	/**
	 * The schema for one category in the public list.
	 *
	 * @return array<string, mixed>
	 */
	public function category_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'awardflow-category',
			'type'       => 'object',
			'properties' => array(
				'id'                => array(
					'type'        => 'integer',
					'description' => __( 'Category ID. Send it as category_id when nominating.', 'awardflow' ),
				),
				'name'              => array( 'type' => 'string' ),
				'slug'              => array( 'type' => 'string' ),
				'description'       => array( 'type' => 'string' ),
				'nominations_close' => array(
					'type'   => array( 'string', 'null' ),
					'format' => 'date-time',
				),
			),
		);
	}

	/**
	 * The nomination fields, taken from the same list as the form.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function nomination_args(): array {
		$args = array(
			'category_id' => self::arg(
				array(
					'description' => __( 'The category to nominate in.', 'awardflow' ),
					'type'        => 'integer',
					'minimum'     => 1,
					'required'    => true,
				)
			),
		);

		foreach ( NominationFields::all() as $name => $field ) {
			$args[ $name ] = self::arg(
				'checkbox' === $field['type']
					? array(
						'description' => $field['label'],
						'type'        => 'boolean',
						'default'     => false,
					)
					: array(
						'description' => $field['label'],
						'type'        => 'string',
						'default'     => '',
					)
			);
		}

		// The form's honeypot. Real clients leave it out.
		$args['website'] = self::arg(
			array(
				'description' => __( 'Leave empty.', 'awardflow' ),
				'type'        => 'string',
				'default'     => '',
			)
		);

		return $args;
	}

	/**
	 * An error carrying the service's per-field messages.
	 *
	 * @param string           $code    Error code.
	 * @param string           $message Summary.
	 * @param int              $status  HTTP status.
	 * @param NominationResult $result  Service result.
	 */
	private static function refused( string $code, string $message, int $status, NominationResult $result ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			array(
				'status' => $status,
				'errors' => (object) $result->errors,
			)
		);
	}
}
