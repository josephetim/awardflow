<?php
/**
 * Shown after a nomination is sent.
 *
 * Copy this file to {your-theme}/awardflow/nomination-success.php to change it.
 *
 * @package AwardFlow
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="awardflow-nomination awardflow-notice awardflow-notice--success" id="awardflow-nomination" role="status" tabindex="-1">
	<h2 class="awardflow-notice__title"><?php esc_html_e( 'Nomination sent', 'awardflow' ); ?></h2>
	<p><?php esc_html_e( 'Thank you. We have received your nomination and sent a confirmation to your email address.', 'awardflow' ); ?></p>
</div>
