<?php
/**
 * The scoring form for one entry.
 *
 * Copy this file to {your-theme}/awardflow/judge-scoring.php to change it.
 * Keep the field names, the nonce and the hidden fields.
 *
 * Available in $args:
 * - data:        assignment_id, status, category, open, judging_closes, blind, criteria (list of Criterion),
 *                scores (keyed by criterion ID) and entry (id, reference, statement, and only when blind judging
 *                is off: nominee_name, nominee_company, nominee_role, supporting_url)
 * - error:       WP_Error|null; for invalid scores, get_error_data()['errors'] holds codes keyed by criterion ID
 * - submitted:   values typed before an error, or null
 * - notice:      string, "saved" after a draft was saved
 * - back:        string, address of the dashboard
 * - action_url:  string, where the form posts
 * - nonce:       string
 * - actions:     array{scores: string, conflict: string}, values for the awardflow_action field
 * - date_format: string
 *
 * @package AwardFlow
 */

defined( 'ABSPATH' ) || exit;

$awardflow_data      = $args['data'];
$awardflow_entry     = $awardflow_data['entry'];
$awardflow_error     = $args['error'];
$awardflow_codes     = $awardflow_error instanceof WP_Error ? (array) ( $awardflow_error->get_error_data()['errors'] ?? array() ) : array();
$awardflow_locked    = 'submitted' === $awardflow_data['status'];
$awardflow_editable  = ! $awardflow_locked && $awardflow_data['open'];
$awardflow_submitted = $args['submitted'];

$awardflow_score_value = static function ( int $criterion_id ) use ( $awardflow_submitted, $awardflow_data ): string {
	if ( is_array( $awardflow_submitted ) ) {
		$value = $awardflow_submitted['scores'][ $criterion_id ] ?? '';
		return is_scalar( $value ) ? (string) $value : '';
	}
	return isset( $awardflow_data['scores'][ $criterion_id ] ) ? (string) $awardflow_data['scores'][ $criterion_id ]['score'] : '';
};

$awardflow_comment_value = static function ( int $criterion_id ) use ( $awardflow_submitted, $awardflow_data ): string {
	if ( is_array( $awardflow_submitted ) ) {
		$value = $awardflow_submitted['comments'][ $criterion_id ] ?? '';
		return is_scalar( $value ) ? (string) $value : '';
	}
	return $awardflow_data['scores'][ $criterion_id ]['comment'] ?? '';
};

$awardflow_message = static function ( string $code, \AwardFlow\Domain\Criterion $criterion ): string {
	switch ( $code ) {
		case 'score_required':
			/* translators: %s: criterion name. */
			return sprintf( __( 'Enter a score for %s.', 'awardflow' ), $criterion->label );
		case 'score_range':
			/* translators: 1: highest score, 2: criterion name. */
			return sprintf( __( 'Enter a whole number from 0 to %1$d for %2$s.', 'awardflow' ), $criterion->max_score, $criterion->label );
		case 'comment_needs_score':
			/* translators: %s: criterion name. */
			return sprintf( __( 'Enter a score for %s to save your comment, or clear the comment.', 'awardflow' ), $criterion->label );
		case 'comment_too_long':
			/* translators: %s: criterion name. */
			return sprintf( __( 'The comment for %s is too long.', 'awardflow' ), $criterion->label );
		default:
			return __( 'Check this score.', 'awardflow' );
	}
};
?>
<div class="awardflow-judging awardflow-scoring" id="awardflow-judging">
	<p><a href="<?php echo esc_url( $args['back'] ); ?>"><?php esc_html_e( 'Back to your entries', 'awardflow' ); ?></a></p>

	<?php if ( $awardflow_error instanceof WP_Error ) : ?>
		<div class="awardflow-error-summary" role="alert" tabindex="-1" aria-labelledby="awardflow-error-summary-title">
			<h2 id="awardflow-error-summary-title" class="awardflow-error-summary__title"><?php esc_html_e( 'There is a problem', 'awardflow' ); ?></h2>
			<ul class="awardflow-error-summary__list">
				<?php if ( array() === $awardflow_codes ) : ?>
					<li><?php echo esc_html( $awardflow_error->get_error_message() ); ?></li>
				<?php endif; ?>
				<?php foreach ( $awardflow_data['criteria'] as $awardflow_criterion ) : ?>
					<?php if ( isset( $awardflow_codes[ $awardflow_criterion->id ] ) ) : ?>
						<li><a href="#awardflow-score-<?php echo esc_attr( (string) $awardflow_criterion->id ); ?>"><?php echo esc_html( $awardflow_message( (string) $awardflow_codes[ $awardflow_criterion->id ], $awardflow_criterion ) ); ?></a></li>
					<?php endif; ?>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php elseif ( 'saved' === $args['notice'] ) : ?>
		<div class="awardflow-notice awardflow-notice--success" role="status" tabindex="-1"><p><?php esc_html_e( 'Draft saved. Your scores are not submitted yet.', 'awardflow' ); ?></p></div>
	<?php endif; ?>

	<h2><?php echo esc_html( $awardflow_data['category'] . ': ' . ( $awardflow_entry['nominee_name'] ?? $awardflow_entry['reference'] ) ); ?></h2>

	<?php if ( $awardflow_data['blind'] ) : ?>
		<p class="awardflow-scoring__blind"><?php esc_html_e( 'Blind judging: the nominee\'s name and company are hidden so that you judge the work alone.', 'awardflow' ); ?></p>
	<?php else : ?>
		<dl class="awardflow-scoring__nominee">
			<dt><?php esc_html_e( 'Company', 'awardflow' ); ?></dt>
			<dd><?php echo esc_html( (string) ( $awardflow_entry['nominee_company'] ?? '' ) ); ?></dd>
			<?php if ( '' !== (string) ( $awardflow_entry['nominee_role'] ?? '' ) ) : ?>
				<dt><?php esc_html_e( 'Job title', 'awardflow' ); ?></dt>
				<dd><?php echo esc_html( (string) $awardflow_entry['nominee_role'] ); ?></dd>
			<?php endif; ?>
			<?php if ( '' !== (string) ( $awardflow_entry['supporting_url'] ?? '' ) ) : ?>
				<dt><?php esc_html_e( 'Supporting link', 'awardflow' ); ?></dt>
				<dd><a href="<?php echo esc_url( (string) $awardflow_entry['supporting_url'] ); ?>" rel="nofollow noopener noreferrer" target="_blank"><?php echo esc_html( (string) $awardflow_entry['supporting_url'] ); ?></a></dd>
			<?php endif; ?>
		</dl>
	<?php endif; ?>

	<h3><?php esc_html_e( 'Supporting statement', 'awardflow' ); ?></h3>
	<div class="awardflow-scoring__statement"><?php echo wp_kses_post( wpautop( esc_html( (string) $awardflow_entry['statement'] ) ) ); ?></div>

	<?php if ( $awardflow_locked ) : ?>
		<p class="awardflow-notice"><?php esc_html_e( 'Your scores are submitted and locked. Ask the awards team to reopen them if you need to make a change.', 'awardflow' ); ?></p>
	<?php elseif ( ! $awardflow_data['open'] ) : ?>
		<p class="awardflow-notice"><?php esc_html_e( 'Judging is not open for this category, so scores can\'t be saved.', 'awardflow' ); ?></p>
	<?php endif; ?>

	<?php if ( array() === $awardflow_data['criteria'] ) : ?>
		<p class="awardflow-notice"><?php esc_html_e( 'This category has no scoring criteria yet. Please contact the awards team.', 'awardflow' ); ?></p>
	<?php else : ?>
		<form class="awardflow-form" method="post" action="<?php echo esc_url( $args['action_url'] ); ?>" novalidate>
			<input type="hidden" name="awardflow_action" value="<?php echo esc_attr( $args['actions']['scores'] ); ?>">
			<input type="hidden" name="assignment_id" value="<?php echo esc_attr( (string) $awardflow_data['assignment_id'] ); ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $args['nonce'] ); ?>">

			<?php foreach ( $awardflow_data['criteria'] as $awardflow_criterion ) : ?>
				<?php
				$awardflow_id       = 'awardflow-score-' . $awardflow_criterion->id;
				$awardflow_code     = isset( $awardflow_codes[ $awardflow_criterion->id ] ) ? (string) $awardflow_codes[ $awardflow_criterion->id ] : '';
				$awardflow_hint     = $awardflow_id . '-hint';
				$awardflow_error_id = $awardflow_id . '-error';
				?>
				<fieldset class="awardflow-field awardflow-criterion<?php echo '' !== $awardflow_code ? ' awardflow-field--error' : ''; ?>">
					<legend class="awardflow-field__label"><?php echo esc_html( $awardflow_criterion->label ); ?></legend>
					<p class="awardflow-field__hint" id="<?php echo esc_attr( $awardflow_hint ); ?>">
						<?php
						/* translators: %d: highest score. */
						echo esc_html( sprintf( __( 'Score from 0 to %d.', 'awardflow' ), $awardflow_criterion->max_score ) );
						echo '' !== $awardflow_criterion->description ? ' ' . esc_html( $awardflow_criterion->description ) : '';
						?>
					</p>
					<?php if ( '' !== $awardflow_code ) : ?>
						<p class="awardflow-field__error" id="<?php echo esc_attr( $awardflow_error_id ); ?>"><span class="screen-reader-text"><?php esc_html_e( 'Error:', 'awardflow' ); ?></span> <?php echo esc_html( $awardflow_message( $awardflow_code, $awardflow_criterion ) ); ?></p>
					<?php endif; ?>
					<label for="<?php echo esc_attr( $awardflow_id ); ?>">
						<?php
						/* translators: %s: criterion name. */
						echo esc_html( sprintf( __( 'Score for %s', 'awardflow' ), $awardflow_criterion->label ) );
						?>
					</label>
					<input type="number" inputmode="numeric" class="awardflow-criterion__score" id="<?php echo esc_attr( $awardflow_id ); ?>"
						name="scores[<?php echo esc_attr( (string) $awardflow_criterion->id ); ?>]"
						value="<?php echo esc_attr( $awardflow_score_value( $awardflow_criterion->id ) ); ?>"
						min="0" max="<?php echo esc_attr( (string) $awardflow_criterion->max_score ); ?>" step="1"
						aria-describedby="<?php echo esc_attr( trim( $awardflow_hint . ( '' !== $awardflow_code ? ' ' . $awardflow_error_id : '' ) ) ); ?>"
						<?php echo '' !== $awardflow_code ? 'aria-invalid="true"' : ''; ?>
						<?php disabled( ! $awardflow_editable ); ?>
					>
					<label for="<?php echo esc_attr( $awardflow_id ); ?>-comment">
						<?php
						/* translators: %s: criterion name. */
						echo esc_html( sprintf( __( 'Comment on %s (optional)', 'awardflow' ), $awardflow_criterion->label ) );
						?>
					</label>
					<textarea id="<?php echo esc_attr( $awardflow_id ); ?>-comment" name="comments[<?php echo esc_attr( (string) $awardflow_criterion->id ); ?>]" rows="3" <?php disabled( ! $awardflow_editable ); ?>><?php echo esc_textarea( $awardflow_comment_value( $awardflow_criterion->id ) ); ?></textarea>
				</fieldset>
			<?php endforeach; ?>

			<?php if ( $awardflow_editable ) : ?>
				<div class="awardflow-scoring__actions">
					<button type="submit" name="awardflow_submit" value="draft" class="awardflow-button awardflow-button--secondary"><?php esc_html_e( 'Save draft', 'awardflow' ); ?></button>
					<button type="submit" name="awardflow_submit" value="submit" class="awardflow-button"><?php esc_html_e( 'Submit scores', 'awardflow' ); ?></button>
				</div>
				<p class="awardflow-field__hint"><?php esc_html_e( 'Once submitted, your scores are locked.', 'awardflow' ); ?></p>
			<?php endif; ?>
		</form>
	<?php endif; ?>

	<?php if ( ! $awardflow_locked ) : ?>
		<details class="awardflow-conflict"<?php echo is_array( $awardflow_submitted ) && '' !== $awardflow_submitted['reason'] ? ' open' : ''; ?>>
			<summary><?php esc_html_e( 'Declare a conflict of interest', 'awardflow' ); ?></summary>
			<form class="awardflow-form" method="post" action="<?php echo esc_url( $args['action_url'] ); ?>" novalidate>
				<input type="hidden" name="awardflow_action" value="<?php echo esc_attr( $args['actions']['conflict'] ); ?>">
				<input type="hidden" name="assignment_id" value="<?php echo esc_attr( (string) $awardflow_data['assignment_id'] ); ?>">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $args['nonce'] ); ?>">
				<div class="awardflow-field">
					<label class="awardflow-field__label" for="awardflow-conflict-reason"><?php esc_html_e( 'Why can\'t you judge this entry fairly?', 'awardflow' ); ?></label>
					<p class="awardflow-field__hint" id="awardflow-conflict-reason-hint"><?php esc_html_e( 'For example: I work with the nominee. Only the awards team sees this. Any draft scores will be deleted.', 'awardflow' ); ?></p>
					<textarea id="awardflow-conflict-reason" name="reason" rows="2" maxlength="255" aria-describedby="awardflow-conflict-reason-hint"><?php echo esc_textarea( is_array( $awardflow_submitted ) ? $awardflow_submitted['reason'] : '' ); ?></textarea>
				</div>
				<button type="submit" class="awardflow-button awardflow-button--secondary"><?php esc_html_e( 'Declare conflict', 'awardflow' ); ?></button>
			</form>
		</details>
	<?php endif; ?>
</div>
