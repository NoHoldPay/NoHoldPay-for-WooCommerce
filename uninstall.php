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

global $wpdb;

// Drop the webhook de-duplication table.
$table = esc_sql($wpdb->prefix . 'nhp_webhook_delivery');
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- DROP of the plugin's own table on uninstall; identifier from $wpdb->prefix + fixed suffix.
$wpdb->query("DROP TABLE IF EXISTS `{$table}`");

// Delete the base gateway settings and any per-group gateway option rows.
delete_option('woocommerce_noholdpay_settings');

$like = $wpdb->esc_like('woocommerce_noholdpay_grp_') . '%' . $wpdb->esc_like('_settings');
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time uninstall cleanup of the plugin's own option rows; value is prepared.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like));
