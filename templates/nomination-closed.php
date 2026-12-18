<?php
/**
 * Shown when no category is open for nominations.
 *
 * Copy this file to {your-theme}/awardflow/nomination-closed.php to change it.
 *
 * @package AwardFlow
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="awardflow-nomination awardflow-notice" id="awardflow-nomination">
	<p><?php esc_html_e( 'Nominations are closed at the moment.', 'awardflow' ); ?></p>
</div>
