<?php
/**
 * Entries for reviewers.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Rest;

use AwardFlow\Capabilities;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Service\EntryStatusService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET /entries, GET /entries/{id} and POST /entries/{id}/status.
 */
final class EntriesController extends Controller {

	private const SORTABLE = array( 'nominee', 'company', 'category', 'status', 'submitted' );

	/**
	 * Sets the dependencies.
	 *
	 * @param EntryRepository    $entries Entry storage.
	 * @param EntryStatusService $status  Status changes.
	 */
	public function __construct(
		private readonly EntryRepository $entries,
		private readonly EntryStatusService $status,
	) {}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/entries',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list' ),
					'permission_callback' => self::requires( Capabilities::REVIEW_ENTRIES ),
					'args'                => self::list_args(),
				),
				'schema' => array( $this, 'schema' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/entries/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => self::requires( Capabilities::REVIEW_ENTRIES ),
					'args'                => self::id_arg( __( 'Entry ID.', 'awardflow' ) ),
				),
				'schema' => array( $this, 'schema' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/entries/(?P<id>\d+)/status',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'change_status' ),
					'permission_callback' => self::requires( Capabilities::REVIEW_ENTRIES ),
					'args'                => self::id_arg( __( 'Entry ID.', 'awardflow' ) ) + array(
						'status' => self::arg(
							array(
								'description' => __( 'The new status.', 'awardflow' ),
								'type'        => 'string',
								'enum'        => self::status_names(),
								'required'    => true,
							)
						),
						'reason' => self::arg(
							array(
								'description' => __( 'Why. Required when marking an entry ineligible.', 'awardflow' ),
								'type'        => 'string',
								'default'     => '',
								'maxLength'   => EntryStatusService::MAX_REASON_LENGTH,
							)
						),
					),
				),
			)
		);
	}

	/**
	 * One page of entries.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function list( WP_REST_Request $request ): WP_REST_Response {
		$status   = self::status_from_name( (string) $request->get_param( 'status' ) );
		$per_page = (int) $request->get_param( 'per_page' );
		$filters  = array(
			'category_id' => (int) $request->get_param( 'category' ),
			'status'      => null !== $status ? $status->value : '',
			'search'      => (string) $request->get_param( 'search' ),
			'orderby'     => (string) $request->get_param( 'orderby' ),
			'order'       => (string) $request->get_param( 'order' ),
		);

		$items = array_map(
			static fn ( array $row ): array => array(
				'id'              => $row['id'],
				'category_id'     => $row['category_id'],
				'category'        => $row['category'],
				'status'          => self::status_label_name( $row['status'] ),
				'nominee_name'    => $row['nominee_name'],
				'nominee_company' => $row['nominee_company'],
				'submitted_at'    => self::date( $row['submitted_at'] ),
			),
			$this->entries->search( $filters, $per_page, (int) $request->get_param( 'page' ) )
		);

		return self::collection( $items, $this->entries->count( $filters ), $per_page );
	}

	/**
	 * One entry with its full details.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$entry = $this->detail( (int) $request->get_param( 'id' ) );

		return null !== $entry ? new WP_REST_Response( $entry ) : self::not_found();
	}

	/**
	 * Moves an entry to a new status, through the same service as the admin screen.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function change_status( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id     = (int) $request->get_param( 'id' );
		$status = self::status_from_name( (string) $request->get_param( 'status' ) );

		if ( null === $status ) {
			return new WP_Error( 'awardflow_invalid_status', __( 'Unknown status.', 'awardflow' ), array( 'status' => 400 ) );
		}

		$changed = $this->status->change( $id, $status, (string) $request->get_param( 'reason' ) );

		if ( is_wp_error( $changed ) ) {
			return $changed;
		}

		$entry = $this->detail( $id );

		return null !== $entry ? new WP_REST_Response( $entry ) : self::not_found();
	}

	/**
	 * The schema for one entry.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$text     = array( 'type' => 'string' );
		$nullable = array( 'type' => array( 'string', 'null' ) );

		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'awardflow-entry',
			'type'       => 'object',
			'properties' => array(
				'id'             => array( 'type' => 'integer' ),
				'category_id'    => array( 'type' => 'integer' ),
				'category'       => $text,
				'status'         => array(
					'type' => 'string',
					'enum' => self::status_names(),
				),
				'status_reason'  => $text + array( 'context' => array( 'view' ) ),
				'statement'      => $text,
				'nominee'        => array(
					'type'       => 'object',
					'properties' => array(
						'name'    => $text,
						'company' => $text,
						'role'    => $text,
						'email'   => $text,
					),
				),
				'nominator'      => array(
					'type'       => 'object',
					'properties' => array(
						'name'         => $text,
						'email'        => $text,
						'relationship' => $text,
					),
				),
				'supporting_url' => $text,
				'submitted_at'   => $nullable + array( 'format' => 'date-time' ),
				'consent_at'     => $nullable + array( 'format' => 'date-time' ),
			),
		);
	}

	/**
	 * The arguments for the entries list.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function list_args(): array {
		return array(
			'category' => self::arg(
				array(
					'description' => __( 'Only entries in this category.', 'awardflow' ),
					'type'        => 'integer',
					'minimum'     => 0,
					'default'     => 0,
				)
			),
			'status'   => self::arg(
				array(
					'description' => __( 'Only entries with this status.', 'awardflow' ),
					'type'        => 'string',
					'enum'        => array_merge( array( '' ), self::status_names() ),
					'default'     => '',
				)
			),
			'search'   => self::arg(
				array(
					'description' => __( 'Matches nominee name, company or email.', 'awardflow' ),
					'type'        => 'string',
					'maxLength'   => 191,
					'default'     => '',
				)
			),
			'page'     => self::arg(
				array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				)
			),
			'per_page' => self::arg(
				array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 100,
					'default' => 20,
				)
			),
			'orderby'  => self::arg(
				array(
					'type'    => 'string',
					'enum'    => self::SORTABLE,
					'default' => 'submitted',
				)
			),
			'order'    => self::arg(
				array(
					'type'    => 'string',
					'enum'    => array( 'asc', 'desc' ),
					'default' => 'desc',
				)
			),
		);
	}

	/**
	 * An entry formatted for the API, or null.
	 *
	 * @param int $entry_id Entry post ID.
	 * @return array<string, mixed>|null
	 */
	private function detail( int $entry_id ): ?array {
		$entry = $this->entries->find( $entry_id );

		if ( null === $entry ) {
			return null;
		}

		return array(
			'id'             => (int) $entry['id'],
			'category_id'    => (int) $entry['category_id'],
			'category'       => (string) $entry['category'],
			'status'         => self::status_label_name( (string) $entry['status'] ),
			'status_reason'  => (string) get_post_meta( $entry_id, EntryStatusService::REASON_META, true ),
			'statement'      => (string) $entry['statement'],
			'nominee'        => array(
				'name'    => (string) $entry['nominee_name'],
				'company' => (string) $entry['nominee_company'],
				'role'    => (string) $entry['nominee_role'],
				'email'   => (string) $entry['nominee_email'],
			),
			'nominator'      => array(
				'name'         => (string) $entry['nominator_name'],
				'email'        => (string) $entry['nominator_email'],
				'relationship' => (string) $entry['nominator_relationship'],
			),
			'supporting_url' => (string) $entry['supporting_url'],
			'submitted_at'   => self::date( (string) $entry['submitted_at'] ),
			'consent_at'     => self::date( null !== $entry['consent_at'] ? (string) $entry['consent_at'] : null ),
		);
	}

	/**
	 * The short name for a stored status.
	 *
	 * @param string $value Stored post status.
	 */
	private static function status_label_name( string $value ): string {
		$status = EntryStatus::tryFrom( $value );

		return null !== $status ? self::status_name( $status ) : $value;
	}

	/**
	 * The 404 for a missing entry.
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'awardflow_entry_not_found', __( 'Entry not found.', 'awardflow' ), array( 'status' => 404 ) );
	}
}
