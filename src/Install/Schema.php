<?php
/**
 * Table definitions.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Install;

use wpdb;

/**
 * The current shape of every custom table, written for `dbDelta()`.
 *
 * WordPress's dbDelta() compares these statements with the live tables and adds what is
 * missing. It is strict about format: one column per line, two spaces after
 * PRIMARY KEY, and `KEY name (columns)` for indexes. It never drops columns.
 *
 * Times are stored in UTC.
 */
final class Schema {

	/**
	 * Increase this whenever a statement below changes, and add a migration if
	 * existing data needs to change too.
	 */
	public const VERSION = 1;

	/**
	 * Sets the connection and table names.
	 *
	 * @param wpdb   $wpdb   Database connection.
	 * @param Tables $tables Table names.
	 */
	public function __construct( private readonly wpdb $wpdb, private readonly Tables $tables ) {}

	/**
	 * CREATE TABLE statements for every table.
	 *
	 * @return list<string>
	 */
	public function statements(): array {
		$charset = $this->wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$this->tables->entries()} (
  entry_id bigint unsigned NOT NULL,
  nominee_name varchar(191) NOT NULL DEFAULT '',
  nominee_company varchar(191) NOT NULL DEFAULT '',
  nominee_email varchar(191) NOT NULL DEFAULT '',
  nominee_role varchar(191) NOT NULL DEFAULT '',
  nominator_name varchar(191) NOT NULL DEFAULT '',
  nominator_email varchar(191) NOT NULL DEFAULT '',
  nominator_relationship varchar(191) NOT NULL DEFAULT '',
  supporting_url varchar(2048) NOT NULL DEFAULT '',
  consent_at datetime NOT NULL,
  created_at datetime NOT NULL,
  anonymised_at datetime DEFAULT NULL,
  PRIMARY KEY  (entry_id),
  KEY nominee_email (nominee_email),
  KEY nominator_email (nominator_email)
) {$charset};",

			"CREATE TABLE {$this->tables->criteria()} (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  category_id bigint unsigned NOT NULL,
  label varchar(191) NOT NULL,
  description text NOT NULL,
  weight decimal(5,2) NOT NULL DEFAULT '1.00',
  max_score tinyint unsigned NOT NULL DEFAULT '10',
  sort_order smallint NOT NULL DEFAULT '0',
  PRIMARY KEY  (id),
  KEY category_sort (category_id,sort_order)
) {$charset};",

			"CREATE TABLE {$this->tables->assignments()} (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  entry_id bigint unsigned NOT NULL,
  judge_id bigint unsigned NOT NULL,
  category_id bigint unsigned NOT NULL,
  status enum('assigned','conflicted','submitted','reopened') NOT NULL DEFAULT 'assigned',
  conflict_reason varchar(255) DEFAULT NULL,
  assigned_by bigint unsigned NOT NULL DEFAULT '0',
  assigned_at datetime NOT NULL,
  submitted_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY entry_judge (entry_id,judge_id),
  KEY judge_status (judge_id,status),
  KEY category_status (category_id,status)
) {$charset};",

			"CREATE TABLE {$this->tables->scores()} (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  assignment_id bigint unsigned NOT NULL,
  entry_id bigint unsigned NOT NULL,
  judge_id bigint unsigned NOT NULL,
  criterion_id bigint unsigned NOT NULL,
  score tinyint unsigned NOT NULL,
  comment text,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY assignment_criterion (assignment_id,criterion_id),
  KEY entry (entry_id),
  KEY judge (judge_id)
) {$charset};",

			"CREATE TABLE {$this->tables->audit_log()} (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  actor_id bigint unsigned DEFAULT NULL,
  action varchar(64) NOT NULL,
  object_type varchar(32) NOT NULL,
  object_id bigint unsigned NOT NULL DEFAULT '0',
  context longtext,
  ip_hash char(64) DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY object (object_type,object_id),
  KEY created (created_at)
) {$charset};",
		);
	}
}
