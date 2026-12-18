<?php
/**
 * Category settings meta box.
 *
 * @package AwardFlow
 */

declare( strict_types=1 );

namespace AwardFlow\Admin;

use AwardFlow\Domain\CategorySettings;
use AwardFlow\PostTypes\CategorySettingsStore;
use AwardFlow\PostTypes\PostType;
use DateTimeImmutable;
use WP_Post;

/**
 * Edits a category's dates and judging settings, and explains invalid input.
 *
 * If anything is invalid, no setting is saved. The submitted values and the
 * problems are kept for one page load, so the form can show them again.
 */
final class CategorySettingsBox {

	public const NONCE_ACTION = 'awardflow_save_category';
	public const NONCE_FIELD  = 'awardflow_category_nonce';
	public const FIELD        = 'awardflow_category';

	private const TIME_FIELDS = array( 'nomination_opens', 'nomination_closes', 'judging_opens', 'judging_closes' );
	private const DATE_FIELDS = array( 'eligibility_from', 'eligibility_to' );
	private const INT_FIELDS  = array( 'judges_per_entry', 'min_judges', 'shortlist_size' );
	private const BOOL_FIELDS = array( 'blind_judging', 'allow_self_nomination', 'normalise_scores' );

	/**
	 * Sets the settings store.
	 *
	 * @param CategorySettingsStore $store Reads and writes settings.
	 */
	public function __construct( private readonly CategorySettingsStore $store ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'add_meta_boxes_' . PostType::Category->value, array( $this, 'add' ) );
		add_action( 'save_post_' . PostType::Category->value, array( $this, 'save' ) );
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
	}

	/**
	 * Adds the box to the category screen.
	 */
	public function add(): void {
		add_meta_box( 'awardflow-category-settings', __( 'Dates and judging', 'awardflow' ), array( $this, 'render' ), PostType::Category->value, 'normal', 'high' );
	}

	/**
	 * Prints the form.
	 *
	 * @param WP_Post $post Category being edited.
	 */
	public function render( WP_Post $post ): void {
		$feedback = $this->feedback( $post->ID, false );
		$values   = null !== $feedback ? $feedback['input'] : $this->form_values( $this->store->get( $post->ID ) );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		echo '<p>';
		/* translators: %s: time zone name, such as Europe/London. */
		echo esc_html( sprintf( __( 'Times are in the site time zone (%s).', 'awardflow' ), wp_timezone_string() ) );
		echo '</p><table class="form-table" role="presentation"><tbody>';

		$this->row( 'nomination_opens', __( 'Nominations open', 'awardflow' ), 'datetime-local', $values );
		$this->row( 'nomination_closes', __( 'Nominations close', 'awardflow' ), 'datetime-local', $values );
		$this->row( 'judging_opens', __( 'Judging opens', 'awardflow' ), 'datetime-local', $values );
		$this->row( 'judging_closes', __( 'Judging closes', 'awardflow' ), 'datetime-local', $values );
		$this->row( 'eligibility_from', __( 'Eligible work from', 'awardflow' ), 'date', $values );
		$this->row( 'eligibility_to', __( 'Eligible work to', 'awardflow' ), 'date', $values );
		$this->row( 'judges_per_entry', __( 'Judges per entry', 'awardflow' ), 'number', $values );
		$this->row( 'min_judges', __( 'Judges needed to rank an entry', 'awardflow' ), 'number', $values );
		$this->row( 'shortlist_size', __( 'Shortlist size', 'awardflow' ), 'number', $values );
		$this->row( 'blind_judging', __( 'Blind judging: hide nominee details from judges', 'awardflow' ), 'checkbox', $values );
		$this->row( 'allow_self_nomination', __( 'Allow self-nomination', 'awardflow' ), 'checkbox', $values );
		$this->row( 'normalise_scores', __( 'Adjust for harsh and lenient judges', 'awardflow' ), 'checkbox', $values );

		echo '</tbody></table>';
	}

	/**
	 * Validates and saves the form. Hooked to `save_post_awardflow_category`.
	 *
	 * @param int $post_id Category post ID.
	 */
	public function save( int $post_id ): void {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
			return;
		}

		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Each field is sanitized in parse().
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$input = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : array();

		$result = $this->parse( $input );

		if ( array() !== $result['errors'] ) {
			set_transient(
				$this->feedback_key( $post_id ),
				array(
					'errors' => $result['errors'],
					'input'  => $result['input'],
				),
				MINUTE_IN_SECONDS
			);
			return;
		}

		delete_transient( $this->feedback_key( $post_id ) );
		$this->store->save( $post_id, $result['settings'] );
	}

	/**
	 * Lists the problems with the last save, then forgets them.
	 */
	public function render_notice(): void {
		$screen = get_current_screen();
		$post   = get_post();

		if ( null === $screen || PostType::Category->value !== $screen->id || null === $post ) {
			return;
		}

		$feedback = $this->feedback( $post->ID, true );

		if ( null === $feedback ) {
			return;
		}

		echo '<div class="notice notice-error"><p>' . esc_html__( 'The dates and judging settings were not saved:', 'awardflow' ) . '</p><ul class="ul-disc">';

		foreach ( $feedback['errors'] as $error ) {
			echo '<li>' . esc_html( self::message( $error ) ) . '</li>';
		}

		echo '</ul></div>';
	}

	/**
	 * Turns submitted form values into settings, and lists every problem.
	 *
	 * @param array<mixed> $input Unslashed form values.
	 * @return array{settings: CategorySettings, errors: list<string>, input: array<string, string>}
	 */
	public function parse( array $input ): array {
		$clean = array();

		foreach ( array_merge( self::TIME_FIELDS, self::DATE_FIELDS, self::INT_FIELDS, self::BOOL_FIELDS ) as $field ) {
			$clean[ $field ] = isset( $input[ $field ] ) && is_scalar( $input[ $field ] ) ? trim( sanitize_text_field( (string) $input[ $field ] ) ) : '';
		}

		foreach ( self::BOOL_FIELDS as $field ) {
			$clean[ $field ] = '' !== $clean[ $field ] ? '1' : '';
		}

		$errors = array();
		$times  = array();
		$dates  = array();

		foreach ( self::TIME_FIELDS as $field ) {
			$times[ $field ] = self::to_timestamp( $clean[ $field ] );

			if ( false === $times[ $field ] ) {
				$errors[]        = 'invalid_' . $field;
				$times[ $field ] = null;
			}
		}

		foreach ( self::DATE_FIELDS as $field ) {
			$dates[ $field ] = self::to_date( $clean[ $field ] );

			if ( false === $dates[ $field ] ) {
				$errors[]        = 'invalid_' . $field;
				$dates[ $field ] = null;
			}
		}

		$settings = new CategorySettings(
			nomination_opens: $times['nomination_opens'],
			nomination_closes: $times['nomination_closes'],
			judging_opens: $times['judging_opens'],
			judging_closes: $times['judging_closes'],
			eligibility_from: $dates['eligibility_from'],
			eligibility_to: $dates['eligibility_to'],
			blind_judging: '1' === $clean['blind_judging'],
			judges_per_entry: (int) $clean['judges_per_entry'],
			min_judges: (int) $clean['min_judges'],
			shortlist_size: (int) $clean['shortlist_size'],
			allow_self_nomination: '1' === $clean['allow_self_nomination'],
			normalise_scores: '1' === $clean['normalise_scores'],
		);

		return array(
			'settings' => $settings,
			'errors'   => array_merge( $errors, $settings->validate() ),
			'input'    => $clean,
		);
	}

	/**
	 * Explains a problem code.
	 *
	 * @param string $code Code from parse().
	 */
	public static function message( string $code ): string {
		return match ( $code ) {
			'nomination_window_order'          => __( 'Nominations must close after they open.', 'awardflow' ),
			'judging_window_order'             => __( 'Judging must close after it opens.', 'awardflow' ),
			'judging_before_nominations_close' => __( 'Judging can only open once nominations have closed.', 'awardflow' ),
			'eligibility_order'                => __( 'The eligibility period must end on or after the day it starts.', 'awardflow' ),
			'judges_per_entry_range'           => sprintf(
				/* translators: %d: maximum number of judges. */
				__( 'Judges per entry must be between 1 and %d.', 'awardflow' ),
				CategorySettings::MAX_JUDGES_PER_ENTRY
			),
			'min_judges_range'                 => __( 'The judges needed to rank an entry must be at least 1, and no more than the judges per entry.', 'awardflow' ),
			'shortlist_size_range'             => sprintf(
				/* translators: %d: maximum shortlist size. */
				__( 'The shortlist size must be between 1 and %d.', 'awardflow' ),
				CategorySettings::MAX_SHORTLIST_SIZE
			),
			'invalid_eligibility_from', 'invalid_eligibility_to' => __( 'An eligibility date is not a valid date.', 'awardflow' ),
			default                            => __( 'A date and time is not valid.', 'awardflow' ),
		};
	}

	/**
	 * Prints one form row.
	 *
	 * @param string                $field  Field name.
	 * @param string                $label  Visible label.
	 * @param string                $type   Input type.
	 * @param array<string, string> $values Current values.
	 */
	private function row( string $field, string $label, string $type, array $values ): void {
		$id    = 'awardflow-' . str_replace( '_', '-', $field );
		$name  = self::FIELD . '[' . $field . ']';
		$value = $values[ $field ] ?? '';

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';

		if ( 'checkbox' === $type ) {
			printf( '<input type="checkbox" id="%s" name="%s" value="1"%s>', esc_attr( $id ), esc_attr( $name ), checked( '1', $value, false ) );
		} elseif ( 'number' === $type ) {
			printf( '<input type="number" id="%s" name="%s" value="%s" min="1" step="1" class="small-text">', esc_attr( $id ), esc_attr( $name ), esc_attr( $value ) );
		} else {
			printf( '<input type="%s" id="%s" name="%s" value="%s">', esc_attr( $type ), esc_attr( $id ), esc_attr( $name ), esc_attr( $value ) );
		}

		echo '</td></tr>';
	}

	/**
	 * Formats stored settings for the form, in the site time zone.
	 *
	 * @param CategorySettings $settings Stored settings.
	 * @return array<string, string>
	 */
	private function form_values( CategorySettings $settings ): array {
		$time = static fn ( ?int $timestamp ): string => null === $timestamp ? '' : (string) wp_date( 'Y-m-d\TH:i', $timestamp );

		return array(
			'nomination_opens'      => $time( $settings->nomination_opens ),
			'nomination_closes'     => $time( $settings->nomination_closes ),
			'judging_opens'         => $time( $settings->judging_opens ),
			'judging_closes'        => $time( $settings->judging_closes ),
			'eligibility_from'      => $settings->eligibility_from ?? '',
			'eligibility_to'        => $settings->eligibility_to ?? '',
			'judges_per_entry'      => (string) $settings->judges_per_entry,
			'min_judges'            => (string) $settings->min_judges,
			'shortlist_size'        => (string) $settings->shortlist_size,
			'blind_judging'         => $settings->blind_judging ? '1' : '',
			'allow_self_nomination' => $settings->allow_self_nomination ? '1' : '',
			'normalise_scores'      => $settings->normalise_scores ? '1' : '',
		);
	}

	/**
	 * Reads the problems and input kept from the last failed save.
	 *
	 * @param int  $post_id Category post ID.
	 * @param bool $forget  Delete them after reading.
	 * @return array{errors: list<string>, input: array<string, string>}|null
	 */
	private function feedback( int $post_id, bool $forget ): ?array {
		$feedback = get_transient( $this->feedback_key( $post_id ) );

		if ( $forget ) {
			delete_transient( $this->feedback_key( $post_id ) );
		}

		if ( ! is_array( $feedback ) || ! isset( $feedback['errors'], $feedback['input'] ) || ! is_array( $feedback['errors'] ) || ! is_array( $feedback['input'] ) ) {
			return null;
		}

		return array(
			'errors' => array_values( array_map( 'strval', $feedback['errors'] ) ),
			'input'  => array_map( 'strval', $feedback['input'] ),
		);
	}

	/**
	 * Transient name, per user and category, so editors never see each other's input.
	 *
	 * @param int $post_id Category post ID.
	 */
	private function feedback_key( int $post_id ): string {
		return 'awardflow_category_feedback_' . get_current_user_id() . '_' . $post_id;
	}

	/**
	 * Converts a datetime-local value in the site time zone to a timestamp.
	 *
	 * @param string $value Form value, such as 2027-03-01T09:00.
	 * @return int|false|null Null for an empty value, false if it is not valid.
	 */
	private static function to_timestamp( string $value ): int|false|null {
		if ( '' === $value ) {
			return null;
		}

		foreach ( array( 'Y-m-d\TH:i', 'Y-m-d\TH:i:s' ) as $format ) {
			$date = DateTimeImmutable::createFromFormat( '!' . $format, $value, wp_timezone() );

			if ( false !== $date && $date->format( $format ) === $value ) {
				return $date->getTimestamp();
			}
		}

		return false;
	}

	/**
	 * Checks a date value.
	 *
	 * @param string $value Form value, such as 2026-01-31.
	 * @return string|false|null Null for an empty value, false if it is not a real date.
	 */
	private static function to_date( string $value ): string|false|null {
		if ( '' === $value ) {
			return null;
		}

		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value );

		return false !== $date && $date->format( 'Y-m-d' ) === $value ? $value : false;
	}
}
