<?php
/**
 * Nomination form.
 *
 * Copy this file to {your-theme}/awardflow/nomination-form.php to change it.
 * Keep the field names, the nonce and the hidden awardflow_action field.
 *
 * Available in $args:
 * - fields:      array<string, array{label: string, type: string, required: bool, hint?: string, autocomplete?: string}>
 * - categories:  list<WP_Post>, the categories open for nominations
 * - locked:      WP_Post|null, the category when the form is locked to one
 * - values:      array<string, string>, values to show, already submitted once
 * - errors:      array<string, string>, messages keyed by field name, or "form"
 * - action:      string, value of the awardflow_action field
 * - nonce_field: string, name of the nonce field
 *
 * @package AwardFlow
 */

defined( 'ABSPATH' ) || exit;

$awardflow_fields     = $args['fields'];
$awardflow_values     = $args['values'];
$awardflow_errors     = $args['errors'];
$awardflow_locked     = $args['locked'];
$awardflow_categories = $args['categories'];

$awardflow_value = static function ( string $name ) use ( $awardflow_values ): string {
	return isset( $awardflow_values[ $name ] ) ? (string) $awardflow_values[ $name ] : '';
};

$awardflow_describedby = static function ( string $name, bool $has_hint ) use ( $awardflow_errors ): string {
	$ids = array();
	if ( $has_hint ) {
		$ids[] = 'awardflow-' . $name . '-hint';
	}
	if ( isset( $awardflow_errors[ $name ] ) ) {
		$ids[] = 'awardflow-' . $name . '-error';
	}
	return implode( ' ', $ids );
};
?>
<div class="awardflow-nomination" id="awardflow-nomination">
	<?php if ( array() !== $awardflow_errors ) : ?>
		<div class="awardflow-error-summary" role="alert" tabindex="-1" aria-labelledby="awardflow-error-summary-title">
			<h2 id="awardflow-error-summary-title" class="awardflow-error-summary__title"><?php esc_html_e( 'There is a problem', 'awardflow' ); ?></h2>
			<ul class="awardflow-error-summary__list">
				<?php foreach ( $awardflow_errors as $awardflow_name => $awardflow_message ) : ?>
					<li>
						<?php if ( 'form' === $awardflow_name ) : ?>
							<?php echo esc_html( $awardflow_message ); ?>
						<?php else : ?>
							<a href="#awardflow-<?php echo esc_attr( $awardflow_name ); ?>"><?php echo esc_html( $awardflow_message ); ?></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php endif; ?>

	<form class="awardflow-form" method="post" action="#awardflow-nomination" novalidate>
		<?php wp_nonce_field( $args['action'], $args['nonce_field'], false ); ?>
		<input type="hidden" name="awardflow_action" value="<?php echo esc_attr( $args['action'] ); ?>">

		<?php if ( $awardflow_locked instanceof WP_Post ) : ?>
			<input type="hidden" name="category_id" value="<?php echo esc_attr( (string) $awardflow_locked->ID ); ?>">
			<p class="awardflow-form__category">
				<?php
				/* translators: %s: award category name. */
				echo esc_html( sprintf( __( 'Category: %s', 'awardflow' ), get_the_title( $awardflow_locked ) ) );
				?>
			</p>
			<?php if ( isset( $awardflow_errors['category_id'] ) ) : ?>
				<p class="awardflow-field__error" id="awardflow-category_id"><?php echo esc_html( $awardflow_errors['category_id'] ); ?></p>
			<?php endif; ?>
		<?php else : ?>
			<div class="awardflow-field<?php echo isset( $awardflow_errors['category_id'] ) ? ' awardflow-field--error' : ''; ?>">
				<label class="awardflow-field__label" for="awardflow-category_id"><?php esc_html_e( 'Award category', 'awardflow' ); ?></label>
				<?php if ( isset( $awardflow_errors['category_id'] ) ) : ?>
					<p class="awardflow-field__error" id="awardflow-category_id-error"><span class="screen-reader-text"><?php esc_html_e( 'Error:', 'awardflow' ); ?></span> <?php echo esc_html( $awardflow_errors['category_id'] ); ?></p>
				<?php endif; ?>
				<select id="awardflow-category_id" name="category_id"
					<?php if ( isset( $awardflow_errors['category_id'] ) ) : ?>
						aria-invalid="true" aria-describedby="awardflow-category_id-error"
					<?php endif; ?>
				>
					<option value=""><?php esc_html_e( 'Choose a category', 'awardflow' ); ?></option>
					<?php foreach ( $awardflow_categories as $awardflow_category ) : ?>
						<option value="<?php echo esc_attr( (string) $awardflow_category->ID ); ?>" <?php selected( $awardflow_value( 'category_id' ), (string) $awardflow_category->ID ); ?>><?php echo esc_html( get_the_title( $awardflow_category ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
		<?php endif; ?>

		<?php foreach ( $awardflow_fields as $awardflow_name => $awardflow_field ) : ?>
			<?php
			$awardflow_id       = 'awardflow-' . $awardflow_name;
			$awardflow_hint     = $awardflow_field['hint'] ?? '';
			$awardflow_error    = $awardflow_errors[ $awardflow_name ] ?? '';
			$awardflow_describe = $awardflow_describedby( $awardflow_name, '' !== $awardflow_hint );
			?>
			<div class="awardflow-field awardflow-field--<?php echo esc_attr( $awardflow_field['type'] ); ?><?php echo '' !== $awardflow_error ? ' awardflow-field--error' : ''; ?>">
				<?php if ( 'checkbox' === $awardflow_field['type'] ) : ?>
					<?php if ( '' !== $awardflow_error ) : ?>
						<p class="awardflow-field__error" id="<?php echo esc_attr( $awardflow_id ); ?>-error"><span class="screen-reader-text"><?php esc_html_e( 'Error:', 'awardflow' ); ?></span> <?php echo esc_html( $awardflow_error ); ?></p>
					<?php endif; ?>
					<input type="checkbox" id="<?php echo esc_attr( $awardflow_id ); ?>" name="<?php echo esc_attr( $awardflow_name ); ?>" value="1"
						<?php checked( '' !== $awardflow_value( $awardflow_name ) ); ?>
						<?php echo '' !== $awardflow_describe ? 'aria-describedby="' . esc_attr( $awardflow_describe ) . '"' : ''; ?>
						<?php echo '' !== $awardflow_error ? 'aria-invalid="true"' : ''; ?>
					>
					<label class="awardflow-field__label" for="<?php echo esc_attr( $awardflow_id ); ?>"><?php echo esc_html( $awardflow_field['label'] ); ?></label>
				<?php else : ?>
					<label class="awardflow-field__label" for="<?php echo esc_attr( $awardflow_id ); ?>">
						<?php echo esc_html( $awardflow_field['label'] ); ?>
						<?php if ( ! $awardflow_field['required'] ) : ?>
							<span class="awardflow-field__optional"><?php esc_html_e( '(optional)', 'awardflow' ); ?></span>
						<?php endif; ?>
					</label>
					<?php if ( '' !== $awardflow_hint ) : ?>
						<p class="awardflow-field__hint" id="<?php echo esc_attr( $awardflow_id ); ?>-hint"><?php echo esc_html( $awardflow_hint ); ?></p>
					<?php endif; ?>
					<?php if ( '' !== $awardflow_error ) : ?>
						<p class="awardflow-field__error" id="<?php echo esc_attr( $awardflow_id ); ?>-error"><span class="screen-reader-text"><?php esc_html_e( 'Error:', 'awardflow' ); ?></span> <?php echo esc_html( $awardflow_error ); ?></p>
					<?php endif; ?>
					<?php if ( 'textarea' === $awardflow_field['type'] ) : ?>
						<textarea id="<?php echo esc_attr( $awardflow_id ); ?>" name="<?php echo esc_attr( $awardflow_name ); ?>" rows="10"
							<?php echo isset( $awardflow_field['max_words'] ) ? 'data-awardflow-max-words="' . esc_attr( (string) $awardflow_field['max_words'] ) . '"' : ''; ?>
							<?php echo '' !== $awardflow_describe ? 'aria-describedby="' . esc_attr( $awardflow_describe ) . '"' : ''; ?>
							<?php echo '' !== $awardflow_error ? 'aria-invalid="true"' : ''; ?>
						><?php echo esc_textarea( $awardflow_value( $awardflow_name ) ); ?></textarea>
					<?php else : ?>
						<input type="<?php echo esc_attr( $awardflow_field['type'] ); ?>" id="<?php echo esc_attr( $awardflow_id ); ?>" name="<?php echo esc_attr( $awardflow_name ); ?>"
							value="<?php echo esc_attr( $awardflow_value( $awardflow_name ) ); ?>"
							<?php echo isset( $awardflow_field['autocomplete'] ) ? 'autocomplete="' . esc_attr( $awardflow_field['autocomplete'] ) . '"' : ''; ?>
							<?php echo isset( $awardflow_field['max_length'] ) ? 'maxlength="' . esc_attr( (string) $awardflow_field['max_length'] ) . '"' : ''; ?>
							<?php echo '' !== $awardflow_describe ? 'aria-describedby="' . esc_attr( $awardflow_describe ) . '"' : ''; ?>
							<?php echo '' !== $awardflow_error ? 'aria-invalid="true"' : ''; ?>
						>
					<?php endif; ?>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>

		<div class="awardflow-form__extra" aria-hidden="true">
			<label for="awardflow-website"><?php esc_html_e( 'Leave this field empty', 'awardflow' ); ?></label>
			<input type="text" id="awardflow-website" name="website" value="" tabindex="-1" autocomplete="off">
		</div>

		<button type="submit" class="awardflow-button"><?php esc_html_e( 'Send nomination', 'awardflow' ); ?></button>
	</form>
</div>
