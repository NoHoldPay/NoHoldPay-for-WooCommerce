<?php
/**
 * Runs on plugin deletion (Plugins > Delete). Removes the webhook de-duplication
 * table and the stored gateway settings (which hold the API key and webhook
 * secret), plus any per-group gateway option rows. Mirrors the OpenCart plugin's
 * uninstall cleanup.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
	exit;
}

// Wrapped in a closure so the working variables stay function-scoped and never
// enter the global namespace during uninstall.
(function () {
	global $wpdb;

	// Drop the webhook de-duplication table (current name and the legacy short-prefix
	// name used by early 1.1.0 builds, so an uninstall leaves nothing behind).
	foreach (array('noholdpay_webhook_delivery', 'nhp_webhook_delivery') as $suffix) {
		$table = esc_sql($wpdb->prefix . $suffix);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- DROP of the plugin's own table on uninstall; identifier from $wpdb->prefix + fixed suffix.
		$wpdb->query("DROP TABLE IF EXISTS `{$table}`");
	}

	// Delete the base gateway settings and any per-group gateway option rows.
	delete_option('woocommerce_noholdpay_settings');
	delete_option('noholdpay_db_version');
	delete_option('noholdpay_webhook_rejected');
	delete_option('noholdpay_payable_snapshot');
	delete_option('noholdpay_last_failure');
	delete_metadata('user', 0, 'noholdpay_dismissed_notice', '', true);

	$like = $wpdb->esc_like('woocommerce_noholdpay_grp_') . '%' . $wpdb->esc_like('_settings');
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time uninstall cleanup of the plugin's own option rows; value is prepared.
	$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like));
})();
