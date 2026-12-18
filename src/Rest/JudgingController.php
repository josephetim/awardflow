<?php
/**
 * Assignment and scoring routes.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Rest;

use AwardFlow\Capabilities;
use AwardFlow\Domain\Criterion;
use AwardFlow\Service\AssignmentService;
use AwardFlow\Service\JudgingView;
use AwardFlow\Service\ScoringService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * POST /categories/{id}/assignments/auto-balance, and the judge's own routes under /judge/assignments.
 *
 * Judges only ever receive data built by JudgingView, so blind judging
 * applies here exactly as it does on the dashboard.
 */
final class JudgingController extends Controller {

	/**
	 * Sets the dependencies.
	 *
	 * @param AssignmentService $assignments Assignments.
	 * @param ScoringService    $scoring     Scoring.
	 * @param JudgingView       $view        What judges may see.
	 */
	public function __construct(
		private readonly AssignmentService $assignments,
		private readonly ScoringService $scoring,
		private readonly JudgingView $view,
	) {}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/categories/(?P<id>\d+)/assignments/auto-balance',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'auto_balance' ),
					'permission_callback' => self::requires( Capabilities::ASSIGN_JUDGES ),
					'args'                => self::id_arg( __( 'Category ID.', 'awardflow' ) ) + array(
						'entry_ids' => self::arg(
							array(
								'description' => __( 'Only these entries. Leave out for every eligible entry in the category.', 'awardflow' ),
								'type'        => 'array',
								'items'       => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'maxItems'    => 1000,
							)
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/judge/assignments',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list' ),
					'permission_callback' => self::requires( Capabilities::JUDGE_ENTRIES ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/judge/assignments/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => self::requires( Capabilities::JUDGE_ENTRIES ),
					'args'                => self::id_arg( __( 'Assignment ID.', 'awardflow' ) ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/judge/assignments/(?P<id>\d+)/conflict',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'conflict' ),
					'permission_callback' => self::requires( Capabilities::JUDGE_ENTRIES ),
					'args'                => self::id_arg( __( 'Assignment ID.', 'awardflow' ) ) + array(
						'reason' => self::arg(
							array(
								'description' => __( 'Why you have a conflict. Only the awards team sees it.', 'awardflow' ),
								'type'        => 'string',
								'required'    => true,
								'maxLength'   => ScoringService::MAX_REASON_LENGTH,
							)
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/judge/assignments/(?P<id>\d+)/scores',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'scores' ),
					'permission_callback' => self::requires( Capabilities::JUDGE_ENTRIES ),
					'args'                => self::id_arg( __( 'Assignment ID.', 'awardflow' ) ) + array(
						'scores'   => self::arg(
							array(
								'description'          => __( 'Scores keyed by criterion ID. A draft may leave criteria out.', 'awardflow' ),
								'type'                 => 'object',
								'additionalProperties' => array( 'type' => array( 'integer', 'string' ) ),
								'default'              => array(),
							)
						),
						'comments' => self::arg(
							array(
								'description'          => __( 'Optional comments keyed by criterion ID.', 'awardflow' ),
								'type'                 => 'object',
								'additionalProperties' => array( 'type' => 'string' ),
								'default'              => array(),
							)
						),
						'submit'   => self::arg(
							array(
								'description' => __( 'True to submit and lock the scores, false to save a draft.', 'awardflow' ),
								'type'        => 'boolean',
								'default'     => false,
							)
						),
					),
				),
			)
		);
	}

	/**
	 * Gives a category's eligible entries their judges.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function auto_balance( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$entry_ids = $request->get_param( 'entry_ids' );
		$result    = $this->assignments->auto_assign(
			(int) $request->get_param( 'id' ),
			is_array( $entry_ids ) ? array_values( array_map( 'intval', $entry_ids ) ) : null
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$short = array();
		foreach ( $result['short'] as $entry_id => $needed ) {
			$short[] = array(
				'entry_id'      => $entry_id,
				'judges_needed' => $needed,
			);
		}

		return new WP_REST_Response(
			array(
				'assigned' => $result['assigned'],
				'short'    => $short,
			)
		);
	}

	/**
	 * The current judge's assignments.
	 */
	public function list(): WP_REST_Response {
		$items = array();

		foreach ( $this->view->dashboard( get_current_user_id() ) as $group ) {
			foreach ( $group['items'] as $item ) {
				$items[] = array(
					'id'             => $item['assignment_id'],
					'entry'          => $item['label'],
					'status'         => $item['status'],
					'category_id'    => $group['category_id'],
					'category'       => $group['category'],
					'judging_open'   => $group['open'],
					'judging_closes' => self::time( $group['judging_closes'] ),
				);
			}
		}

		return self::collection( $items, count( $items ), max( 1, count( $items ) ) );
	}

	/**
	 * One assignment: the entry as the judge may see it, the criteria and saved scores.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->assignment( (int) $request->get_param( 'id' ) );
	}

	/**
	 * Declares a conflict of interest.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function conflict( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id     = (int) $request->get_param( 'id' );
		$result = $this->scoring->declare_conflict( $id, (string) $request->get_param( 'reason' ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response(
			array(
				'id'     => $id,
				'status' => 'conflicted',
			)
		);
	}

	/**
	 * Saves or submits scores.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function scores( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id       = (int) $request->get_param( 'id' );
		$scores   = $request->get_param( 'scores' );
		$comments = $request->get_param( 'comments' );
		$result   = $this->scoring->save(
			$id,
			is_array( $scores ) ? $scores : array(),
			is_array( $comments ) ? $comments : array(),
			(bool) $request->get_param( 'submit' )
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->assignment( $id );
	}

	/**
	 * An assignment formatted for the API.
	 *
	 * @param int $assignment_id Assignment ID.
	 * @return WP_REST_Response|WP_Error
	 */
	private function assignment( int $assignment_id ): WP_REST_Response|WP_Error {
		$data = $this->view->scoring( $assignment_id, get_current_user_id() );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$scores = array();
		foreach ( $data['scores'] as $criterion_id => $score ) {
			$scores[ (string) $criterion_id ] = $score;
		}

		return new WP_REST_Response(
			array(
				'id'             => $data['assignment_id'],
				'status'         => $data['status'],
				'category_id'    => $data['category_id'],
				'category'       => $data['category'],
				'judging_open'   => $data['open'],
				'judging_closes' => self::time( $data['judging_closes'] ),
				'blind'          => $data['blind'],
				'entry'          => $data['entry'],
				'criteria'       => array_map(
					static fn ( Criterion $criterion ): array => array(
						'id'          => $criterion->id,
						'label'       => $criterion->label,
						'description' => $criterion->description,
						'weight'      => $criterion->weight,
						'max_score'   => $criterion->max_score,
					),
					$data['criteria']
				),
				'scores'         => (object) $scores,
			)
		);
	}
}
