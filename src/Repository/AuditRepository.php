<?php
/**
 * Audit log storage.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Repository;

use AwardFlow\Install\Tables;
use wpdb;

/**
 * All SQL for the audit log table.
 */
final class AuditRepository {

	/**
	 * Sets the connection and table names.
	 *
	 * @param wpdb   $wpdb   Database connection.
	 * @param Tables $tables Table names.
	 */
	public function __construct( private readonly wpdb $wpdb, private readonly Tables $tables ) {}

	/**
	 * Stores one record.
	 *
	 * @param int|null    $actor_id    User who acted, or null for a visitor or the system.
	 * @param string      $action      What happened, such as entry.created.
	 * @param string      $object_type Kind of object, such as entry.
	 * @param int         $object_id   ID of the object.
	 * @param string      $context     JSON with IDs and codes only.
	 * @param string|null $ip_hash     Salted hash of the IP address.
	 */
	public function insert( ?int $actor_id, string $action, string $object_type, int $object_id, string $context, ?string $ip_hash ): void {
		$this->wpdb->insert(
			$this->tables->audit_log(),
			array(
				'actor_id'    => $actor_id,
				'action'      => $action,
				'object_type' => $object_type,
				'object_id'   => $object_id,
				'context'     => $context,
				'ip_hash'     => $ip_hash,
				'created_at'  => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * The history of one object, newest first. Served by the (object_type, object_id) index.
	 *
	 * @param string $object_type Kind of object.
	 * @param int    $object_id   ID of the object.
	 * @param int    $limit       Most records to return.
	 * @return list<array{id: int, actor_id: int|null, action: string, context: array<string, mixed>, created_at: string}>
	 */
	public function for_object( string $object_type, int $object_id, int $limit = 50 ): array {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, actor_id, action, context, created_at FROM %i WHERE object_type = %s AND object_id = %d ORDER BY id DESC LIMIT %d',
				$this->tables->audit_log(),
				$object_type,
				$object_id,
				$limit
			),
			ARRAY_A
		);

		return array_map( array( self::class, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * One page of the whole log, newest first. Served by the primary key.
	 *
	 * @param int $per_page Records per page.
	 * @param int $page     Page number, from 1.
	 * @return list<array{id: int, actor_id: int|null, action: string, object_type: string, object_id: int, context: array<string, mixed>, created_at: string}>
	 */
	public function page( int $per_page, int $page ): array {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, actor_id, action, object_type, object_id, context, created_at FROM %i ORDER BY id DESC LIMIT %d OFFSET %d',
				$this->tables->audit_log(),
				$per_page,
				max( 0, ( $page - 1 ) * $per_page )
			),
			ARRAY_A
		);

		$records = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$records[] = self::hydrate( $row ) + array(
				'object_type' => (string) $row['object_type'],
				'object_id'   => (int) $row['object_id'],
			);
		}

		return $records;
	}

	/**
	 * Number of records.
	 */
	public function count(): int {
		$wpdb = $this->wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->tables->audit_log() ) );
	}

	/**
	 * Converts a database row.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return array{id: int, actor_id: int|null, action: string, context: array<string, mixed>, created_at: string}
	 */
	private static function hydrate( array $row ): array {
		$context = json_decode( (string) $row['context'], true );

		return array(
			'id'         => (int) $row['id'],
			'actor_id'   => null === $row['actor_id'] ? null : (int) $row['actor_id'],
			'action'     => (string) $row['action'],
			'context'    => is_array( $context ) ? $context : array(),
			'created_at' => (string) $row['created_at'],
		);
	}
}
