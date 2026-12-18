<?php
/**
 * Shared REST helpers.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Rest;

use AwardFlow\PostTypes\EntryStatus;
use WP_Error;
use WP_REST_Response;

/**
 * Base for the awardflow/v1 controllers: permissions, argument helpers and formatting.
 *
 * Controllers stay thin. Every rule lives in a service, which the admin
 * screens and forms share, so the API can't drift from them.
 */
abstract class Controller {

	public const NAMESPACE = 'awardflow/v1';

	/**
	 * Registers the controller's routes.
	 */
	abstract public function register_routes(): void;

	/**
	 * A permission callback that needs a capability. Visitors get 401, logged-in users without it get 403.
	 *
	 * @param string $capability Capability.
	 * @return callable(): (true|WP_Error)
	 */
	public static function requires( string $capability ): callable {
		return static function () use ( $capability ): bool|WP_Error {
			if ( current_user_can( $capability ) ) {
				return true;
			}

			return new WP_Error(
				'awardflow_rest_forbidden',
				is_user_logged_in() ? __( 'You are not allowed to do that.', 'awardflow' ) : __( 'You need to log in to do that.', 'awardflow' ),
				array( 'status' => rest_authorization_required_code() )
			);
		};
	}

	/**
	 * An argument definition validated and sanitised against its own schema.
	 *
	 * @param array<string, mixed> $schema JSON schema for the argument.
	 * @return array<string, mixed>
	 */
	protected static function arg( array $schema ): array {
		return $schema + array(
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'rest_sanitize_request_arg',
		);
	}

	/**
	 * The path ID argument used by every single-item route.
	 *
	 * @param string $description What the ID identifies.
	 * @param string $name        Parameter name in the route.
	 * @return array<string, array<string, mixed>>
	 */
	protected static function id_arg( string $description, string $name = 'id' ): array {
		return array(
			$name => self::arg(
				array(
					'description' => $description,
					'type'        => 'integer',
					'minimum'     => 1,
					'required'    => true,
				)
			),
		);
	}

	/**
	 * A collection response with the standard paging headers.
	 *
	 * @param array<int, mixed> $items    Items on this page.
	 * @param int               $total    Items across all pages.
	 * @param int               $per_page Items per page.
	 */
	protected static function collection( array $items, int $total, int $per_page ): WP_REST_Response {
		$response = new WP_REST_Response( array_values( $items ) );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $total / max( 1, $per_page ) ) ) );

		return $response;
	}

	/**
	 * A stored UTC date as ISO 8601, or null.
	 *
	 * @param string|null $mysql Date in Y-m-d H:i:s, UTC.
	 */
	protected static function date( ?string $mysql ): ?string {
		if ( null === $mysql || '' === $mysql || str_starts_with( $mysql, '0000' ) ) {
			return null;
		}

		return mysql_to_rfc3339( $mysql ) ?: null; // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- mysql_to_rfc3339() returns false on bad input.
	}

	/**
	 * A Unix timestamp as ISO 8601, or null.
	 *
	 * @param int|null $timestamp Timestamp.
	 */
	protected static function time( ?int $timestamp ): ?string {
		return null === $timestamp ? null : gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}

	/**
	 * The short status name used in the API, such as "eligible".
	 *
	 * @param EntryStatus $status Status.
	 */
	public static function status_name( EntryStatus $status ): string {
		return substr( $status->value, strlen( 'awardflow_' ) );
	}

	/**
	 * The status for a short name, or null.
	 *
	 * @param string $name Short name.
	 */
	public static function status_from_name( string $name ): ?EntryStatus {
		return '' === $name ? null : EntryStatus::tryFrom( 'awardflow_' . $name );
	}

	/**
	 * Every short status name.
	 *
	 * @return list<string>
	 */
	public static function status_names(): array {
		return array_map( array( self::class, 'status_name' ), EntryStatus::cases() );
	}

	/**
	 * A float rounded for output, or null.
	 *
	 * @param float|null $value Number.
	 */
	protected static function number( ?float $value ): ?float {
		return null === $value ? null : round( $value, 4 );
	}
}
