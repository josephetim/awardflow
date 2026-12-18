<?php
/**
 * Results route.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Rest;

use AwardFlow\Capabilities;
use AwardFlow\Domain\EntryResult;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Service\ResultsService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET /results/{category_id}.
 */
final class ResultsController extends Controller {

	/**
	 * Sets the dependencies.
	 *
	 * @param ResultsService  $results Results.
	 * @param EntryRepository $entries Entry storage.
	 */
	public function __construct(
		private readonly ResultsService $results,
		private readonly EntryRepository $entries,
	) {}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/results/(?P<category_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => self::requires( Capabilities::VIEW_RESULTS ),
					'args'                => self::id_arg( __( 'Category ID.', 'awardflow' ), 'category_id' ),
				),
			)
		);
	}

	/**
	 * A category's results, ranked entries first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$results = $this->results->for_category( (int) $request->get_param( 'category_id' ) );

		if ( is_wp_error( $results ) ) {
			return $results;
		}

		$details = array();
		foreach ( $this->entries->find_many( array_map( static fn ( EntryResult $result ): int => $result->entry_id, $results ) ) as $entry ) {
			$details[ (int) $entry['id'] ] = $entry;
		}

		$items = array_map(
			static function ( EntryResult $result ) use ( $details ): array {
				$entry  = $details[ $result->entry_id ] ?? array();
				$status = EntryStatus::tryFrom( (string) ( $entry['status'] ?? '' ) );

				$criteria = array();
				foreach ( $result->criteria as $criterion_id => $mean ) {
					$criteria[ (string) $criterion_id ] = round( $mean, 4 );
				}

				return array(
					'rank'            => $result->rank,
					'entry_id'        => $result->entry_id,
					'nominee_name'    => (string) ( $entry['nominee_name'] ?? '' ),
					'nominee_company' => (string) ( $entry['nominee_company'] ?? '' ),
					'status'          => null !== $status ? self::status_name( $status ) : '',
					'score'           => self::number( $result->score ),
					'raw_score'       => self::number( $result->raw_score ),
					'judges'          => $result->judges,
					'std_dev'         => self::number( $result->std_dev ),
					'criteria'        => (object) $criteria,
					'tied'            => $result->tied,
					'incomplete'      => $result->incomplete,
				);
			},
			$results
		);

		return self::collection( $items, count( $items ), max( 1, count( $items ) ) );
	}
}
