<?php
/**
 * A judge's assignments, grouped by category.
 *
 * Copy this file to {your-theme}/awardflow/judge-dashboard.php to change it.
 *
 * Available in $args:
 * - groups:         list of categories, each with category, judging_opens, judging_closes, open, total, scored and items
 *                   (assignment_id, entry_id, label, status). With blind judging on, label is a neutral reference.
 * - notice:         string, the result of the last action: saved, submitted or conflict
 * - error:          WP_Error|null
 * - base:           string, address of the dashboard
 * - assignment_arg: string, query argument that opens an assignment
 * - date_format:    string
 *
 * @package AwardFlow
 */

defined( 'ABSPATH' ) || exit;

$awardflow_status_labels = array(
	'assigned'  => __( 'To score', 'awardflow' ),
	'reopened'  => __( 'Reopened: please submit again', 'awardflow' ),
	'submitted' => __( 'Submitted', 'awardflow' ),
);
?>
<div class="awardflow-judging" id="awardflow-judging">
	<?php if ( 'submitted' === $args['notice'] ) : ?>
		<div class="awardflow-notice awardflow-notice--success" role="status" tabindex="-1"><p><?php esc_html_e( 'Scores submitted. Thank you.', 'awardflow' ); ?></p></div>
	<?php elseif ( 'conflict' === $args['notice'] ) : ?>
		<div class="awardflow-notice awardflow-notice--success" role="status" tabindex="-1"><p><?php esc_html_e( 'Conflict of interest recorded. The awards team will assign the entry to another judge.', 'awardflow' ); ?></p></div>
	<?php endif; ?>

	<?php if ( $args['error'] instanceof WP_Error ) : ?>
		<div class="awardflow-error-summary" role="alert" tabindex="-1"><p><?php echo esc_html( $args['error']->get_error_message() ); ?></p></div>
	<?php endif; ?>

	<?php if ( array() === $args['groups'] ) : ?>
		<p><?php esc_html_e( 'No entries are assigned to you at the moment.', 'awardflow' ); ?></p>
	<?php endif; ?>

	<?php foreach ( $args['groups'] as $awardflow_group ) : ?>
		<section class="awardflow-judging__category" aria-labelledby="awardflow-category-<?php echo esc_attr( (string) $awardflow_group['category_id'] ); ?>">
			<h2 id="awardflow-category-<?php echo esc_attr( (string) $awardflow_group['category_id'] ); ?>"><?php echo esc_html( $awardflow_group['category'] ); ?></h2>
			<p class="awardflow-judging__progress">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: entries scored, 2: entries assigned. */
						__( '%1$d of %2$d scored', 'awardflow' ),
						$awardflow_group['scored'],
						$awardflow_group['total']
					)
				);
				?>
				<progress max="<?php echo esc_attr( (string) max( 1, $awardflow_group['total'] ) ); ?>" value="<?php echo esc_attr( (string) $awardflow_group['scored'] ); ?>" aria-hidden="true"></progress>
			</p>
			<p class="awardflow-judging__deadline">
				<?php if ( $awardflow_group['open'] && null !== $awardflow_group['judging_closes'] ) : ?>
					<?php
					/* translators: %s: closing date and time. */
					echo esc_html( sprintf( __( 'Judging closes %s.', 'awardflow' ), wp_date( $args['date_format'], $awardflow_group['judging_closes'] ) ) );
					?>
				<?php elseif ( ! $awardflow_group['open'] && null !== $awardflow_group['judging_opens'] && $awardflow_group['judging_opens'] > time() ) : ?>
					<?php
					/* translators: %s: opening date and time. */
					echo esc_html( sprintf( __( 'Judging opens %s.', 'awardflow' ), wp_date( $args['date_format'], $awardflow_group['judging_opens'] ) ) );
					?>
				<?php elseif ( ! $awardflow_group['open'] ) : ?>
					<?php esc_html_e( 'Judging is closed.', 'awardflow' ); ?>
				<?php endif; ?>
			</p>
			<table class="awardflow-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Entry', 'awardflow' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'awardflow' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $awardflow_group['items'] as $awardflow_item ) : ?>
						<tr>
							<td><a href="<?php echo esc_url( add_query_arg( $args['assignment_arg'], $awardflow_item['assignment_id'], $args['base'] ) ); ?>"><?php echo esc_html( $awardflow_item['label'] ); ?></a></td>
							<td><?php echo esc_html( $awardflow_status_labels[ $awardflow_item['status'] ] ?? $awardflow_item['status'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</section>
	<?php endforeach; ?>
</div>
