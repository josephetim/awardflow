<?php
/**
 * Custom table names.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Install;

use wpdb;

/**
 * Builds the full names of the plugin's tables.
 *
 * The prefix is read on every call, because on multisite `switch_to_blog()`
 * changes it while the plugin is running. Tests pass a fixed prefix instead.
 */
final class Tables {

	/**
	 * Sets where the prefix comes from.
	 *
	 * @param wpdb        $wpdb   Database connection.
	 * @param string|null $prefix Fixed prefix, or null to follow the current site.
	 */
	public function __construct( private readonly wpdb $wpdb, private readonly ?string $prefix = null ) {}

	/**
	 * Personal details of nominees and nominators, one row per entry.
	 */
	public function entries(): string {
		return $this->name( 'entries' );
	}

	/**
	 * Scoring criteria per category.
	 */
	public function criteria(): string {
		return $this->name( 'criteria' );
	}

	/**
	 * Which judge scores which entry.
	 */
	public function assignments(): string {
		return $this->name( 'assignments' );
	}

	/**
	 * One score per judge, criterion and entry.
	 */
	public function scores(): string {
		return $this->name( 'scores' );
	}

	/**
	 * Record of important actions.
	 */
	public function audit_log(): string {
		return $this->name( 'audit_log' );
	}

	/**
	 * Every table, in the order they are created.
	 *
	 * @return list<string>
	 */
	public function all(): array {
		return array( $this->entries(), $this->criteria(), $this->assignments(), $this->scores(), $this->audit_log() );
	}

	/**
	 * Adds the prefixes to a short table name.
	 *
	 * @param string $table Short name.
	 */
	private function name( string $table ): string {
		return ( $this->prefix ?? $this->wpdb->prefix ) . 'awardflow_' . $table;
	}
}
