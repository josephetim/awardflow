<?php
/**
 * Nominations.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Service;

use AwardFlow\Audit\AuditLogger;
use AwardFlow\Domain\NominationRules;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\PostTypes\EntryStatus;
use AwardFlow\PostTypes\PostType;
use AwardFlow\Repository\EntryRepository;
use AwardFlow\Support\ClientIp;
use WP_Post;

/**
 * Accepts a nomination from any source: the form, the REST API or WP-CLI.
 *
 * Every rule lives here, so the sources can't drift apart. Checks run in this
 * order: honeypot, category, nomination window, field rules, rate limit,
 * duplicates.
 *
 * Only submissions that pass the field rules count towards the rate limit,
 * so a visitor correcting mistakes is never locked out. The limit still comes
 * before the duplicate check, so it slows down anyone probing whether a
 * person has been nominated.
 */
final class NominationService {

	public const DEFAULT_RATE_LIMIT = 5;

	/**
	 * Sets the dependencies.
	 *
	 * @param EntryRepository       $entries  Entry storage.
	 * @param CategorySettingsStore $settings Category settings.
	 * @param RateLimiter           $limiter  Rate limiter.
	 * @param AuditLogger           $audit    Audit log.
	 */
	public function __construct(
		private readonly EntryRepository $entries,
		private readonly CategorySettingsStore $settings,
		private readonly RateLimiter $limiter,
		private readonly AuditLogger $audit,
	) {}

	/**
	 * Validates and stores a nomination.
	 *
	 * @param array<string, mixed> $input Raw values, keyed by field name, plus category_id and the honeypot field "website".
	 * @param int|null             $now   Current time, for tests.
	 */
	public function submit( array $input, ?int $now = null ): NominationResult {
		$now = $now ?? time();

		if ( '' !== trim( self::text( $input, 'website' ) ) ) {
			return NominationResult::refused( NominationResult::SPAM );
		}

		$category = $this->open_category( (int) self::text( $input, 'category_id' ) );

		if ( null === $category ) {
			return NominationResult::refused( NominationResult::INVALID, array( 'category_id' => NominationFields::message( 'unknown_category' ) ) );
		}

		$settings = $this->settings->get( $category->ID );

		if ( ! $settings->nominations_open_at( $now ) ) {
			return NominationResult::refused( NominationResult::CLOSED, array( 'category_id' => NominationFields::message( 'closed' ) ) );
		}

		$fields = NominationFields::all();
		$values = self::sanitise( $input, $fields );
		$codes  = NominationRules::validate( $values, $fields, $settings->allow_self_nomination );
		$errors = array();

		foreach ( $codes as $name => $code ) {
			$errors[ $name ] = NominationFields::message( $code, $fields[ $name ] ?? null );
		}

		/**
		 * Filters the validation errors, for example to add a site-specific rule.
		 *
		 * @param array<string, string> $errors Messages, keyed by field name.
		 * @param array<string, string> $values Sanitised values.
		 * @param int                   $category_id Category post ID.
		 */
		$errors = (array) apply_filters( 'awardflow_nomination_validation_errors', $errors, $values, $category->ID );

		if ( array() !== $errors ) {
			return NominationResult::refused( NominationResult::INVALID, array_map( 'strval', $errors ) );
		}

		/**
		 * Filters how many nominations one visitor can send per hour.
		 *
		 * @param int $limit Nominations per hour. Default 5.
		 */
		$limit = (int) apply_filters( 'awardflow_nomination_rate_limit', self::DEFAULT_RATE_LIMIT );

		if ( ! $this->limiter->attempt( 'nomination', ClientIp::hash() ?? 'unknown', max( 1, $limit ), HOUR_IN_SECONDS ) ) {
			return NominationResult::refused( NominationResult::RATE_LIMITED, array( 'form' => NominationFields::message( 'rate_limited' ) ) );
		}

		if ( $this->entries->nominee_exists_in_category( $values['nominee_email'], $category->ID ) ) {
			return NominationResult::refused(
				NominationResult::DUPLICATE,
				array( 'nominee_email' => NominationFields::message( 'duplicate', null, array( 'category' => get_the_title( $category ) ) ) )
			);
		}

		return $this->store( $category->ID, $values, $now );
	}

	/**
	 * Categories open for nominations right now, by title.
	 *
	 * @param int|null $now Current time, for tests.
	 * @return list<WP_Post>
	 */
	public function open_categories( ?int $now = null ): array {
		$now        = $now ?? time();
		$categories = get_posts(
			array(
				'post_type'      => PostType::Category->value,
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);

		return array_values(
			array_filter(
				$categories,
				fn ( WP_Post $category ): bool => $this->settings->get( $category->ID )->nominations_open_at( $now )
			)
		);
	}

	/**
	 * Creates the entry post and its details row, logs it, and fires the hook.
	 *
	 * @param int                   $category_id Category post ID.
	 * @param array<string, string> $values      Valid, sanitised values.
	 * @param int                   $now         Current time.
	 */
	private function store( int $category_id, array $values, int $now ): NominationResult {
		$entry_id = wp_insert_post(
			array(
				'post_type'    => PostType::Entry->value,
				'post_status'  => EntryStatus::Submitted->value,
				'post_parent'  => $category_id,
				'post_content' => $values['statement'],
				'post_author'  => get_current_user_id(),
			),
			true
		);

		if ( is_wp_error( $entry_id ) ) {
			return NominationResult::refused( NominationResult::FAILED, array( 'form' => NominationFields::message( 'failed' ) ) );
		}

		if ( ! $this->entries->insert_details( $entry_id, $values, gmdate( 'Y-m-d H:i:s', $now ) ) ) {
			// Don't leave an entry without its details.
			wp_delete_post( $entry_id, true );
			return NominationResult::refused( NominationResult::FAILED, array( 'form' => NominationFields::message( 'failed' ) ) );
		}

		$this->audit->log( AuditLogger::ENTRY_CREATED, 'entry', $entry_id, array( 'category_id' => $category_id ) );

		/**
		 * Fires after a nomination is stored.
		 *
		 * @param int $entry_id    New entry ID.
		 * @param int $category_id Category post ID.
		 */
		do_action( 'awardflow_nomination_created', $entry_id, $category_id );

		return NominationResult::created( $entry_id );
	}

	/**
	 * A published category with nominations open, or null.
	 *
	 * @param int $category_id Category post ID.
	 */
	private function open_category( int $category_id ): ?WP_Post {
		$category = $category_id > 0 ? get_post( $category_id ) : null;

		if ( ! $category instanceof WP_Post || PostType::Category->value !== $category->post_type || 'publish' !== $category->post_status ) {
			return null;
		}

		return $category;
	}

	/**
	 * Sanitises every field according to its type.
	 *
	 * @param array<string, mixed>               $input  Raw values.
	 * @param array<string, array{type: string}> $fields Field definitions.
	 * @return array<string, string>
	 */
	private static function sanitise( array $input, array $fields ): array {
		$values = array();

		foreach ( $fields as $name => $field ) {
			$raw = self::text( $input, $name );

			$values[ $name ] = match ( $field['type'] ) {
				'email'    => sanitize_email( $raw ) === trim( $raw ) ? trim( $raw ) : trim( sanitize_text_field( $raw ) ),
				'url'      => trim( sanitize_text_field( $raw ) ),
				'textarea' => trim( sanitize_textarea_field( $raw ) ),
				'checkbox' => '' !== trim( $raw ) && '0' !== trim( $raw ) ? '1' : '',
				default    => trim( sanitize_text_field( $raw ) ),
			};
		}

		$values['nominee_email']   = strtolower( $values['nominee_email'] ?? '' );
		$values['nominator_email'] = strtolower( $values['nominator_email'] ?? '' );

		return $values;
	}

	/**
	 * Reads a scalar input value as a string.
	 *
	 * @param array<string, mixed> $input Raw values.
	 * @param string               $name  Field name.
	 */
	private static function text( array $input, string $name ): string {
		return isset( $input[ $name ] ) && is_scalar( $input[ $name ] ) ? (string) $input[ $name ] : '';
	}
}
