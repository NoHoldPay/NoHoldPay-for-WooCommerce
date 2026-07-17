<?php
/**
 * Plugin Name: NoHoldPay - Non-custodial crypto payments
 * Plugin URI:  https://docs.noholdpay.com
 * Description: Accept Bitcoin, Ethereum, USDC, USDT and other cryptocurrencies with NoHoldPay, a non-custodial crypto payment processor. Funds settle directly to your own wallet. Optionally group coins (for example Stablecoins) so each group appears as its own payment method.
 * Version:     1.1.0
 * Author:      NoHoldPay
 * Author URI:  https://noholdpay.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: noholdpay-non-custodial-crypto-payments
 * Requires at least: 5.6
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 5.0
 * WC tested up to: 9.9
 *
 * Integration model: the buyer chooses a NoHoldPay method (or a coin group) at
 * checkout, the store creates a payment through the Merchant API and redirects
 * the buyer to the hosted checkout, and signed webhooks advance the order.
 */

if (!defined('ABSPATH')) {
	exit;
}

define('NHP_VERSION', '1.1.0');
define('NHP_PLUGIN_FILE', __FILE__);
define('NHP_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('NHP_PLUGIN_URL', plugin_dir_url(__FILE__));

// The base gateway id. Its settings hold the shared configuration (API key,
// webhook secret, coin groups, ...); the per-group gateways read the same set.
define('NHP_GATEWAY_ID', 'noholdpay');

// Bundled official NoHoldPay branding (wordmark for the settings header, square
// mark for the checkout method icon). Documentation entry points shown on the
// settings screen.
define('NHP_LOGO_URL', NHP_PLUGIN_URL . 'assets/images/noholdpay-logo.svg');
define('NHP_MARK_URL', NHP_PLUGIN_URL . 'assets/images/noholdpay-mark.svg');
define('NHP_DOCS_URL', 'https://docs.noholdpay.com');

/**
 * Declare High-Performance Order Storage (HPOS) + Cart/Checkout Blocks
 * compatibility. Must run before WooCommerce initialises.
 */
add_action('before_woocommerce_init', function () {
	if (class_exists('\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', NHP_PLUGIN_FILE, true);
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', NHP_PLUGIN_FILE, true);
	}
});

/**
 * Boot the plugin once WooCommerce is available.
 */
add_action('plugins_loaded', function () {
	if (!class_exists('WooCommerce')) {
		add_action('admin_notices', function () {
			echo '<div class="notice notice-error"><p>' . esc_html__('NoHoldPay requires WooCommerce to be installed and active.', 'noholdpay-non-custodial-crypto-payments') . '</p></div>';
		});
		return;
	}

	require_once NHP_PLUGIN_DIR . 'includes/class-nhp-api.php';
	require_once NHP_PLUGIN_DIR . 'includes/class-nhp-groups.php';
	require_once NHP_PLUGIN_DIR . 'includes/class-nhp-icons.php';
	require_once NHP_PLUGIN_DIR . 'includes/class-nhp-webhook.php';
	require_once NHP_PLUGIN_DIR . 'includes/class-nhp-admin.php';

	NHP_Admin::init();
	NHP_Webhook::init();
});

/**
 * Register the payment gateways: the base NoHoldPay method plus one gateway per
 * enabled coin group. WooCommerce accepts gateway instances from this filter, so
 * the group gateways can be created dynamically. This is why WooCommerce needs no
 * core modification to list groups as their own methods.
 *
 * @param array $gateways
 * @return array
 */
add_filter('woocommerce_payment_gateways', function ($gateways) {
	if (!class_exists('WC_Payment_Gateway')) {
		return $gateways;
	}

	require_once NHP_PLUGIN_DIR . 'includes/class-nhp-api.php';
	require_once NHP_PLUGIN_DIR . 'includes/class-nhp-groups.php';
	require_once NHP_PLUGIN_DIR . 'includes/class-nhp-gateway.php';
	require_once NHP_PLUGIN_DIR . 'includes/class-nhp-group-gateway.php';

	// The base gateway carries all the settings (and appears as "any coin").
	$base = new NHP_Gateway();
	$groups = NHP_Groups::load();

	if (!$groups) {
		// No groups configured: just the single NoHoldPay method.
		$gateways[] = $base;
		return $gateways;
	}

	// One selectable gateway per enabled group.
	foreach ($groups as $group) {
		$gateways[] = new NHP_Group_Gateway($group);
	}

	// Optionally also offer the base "pay with any coin" method.
	if ($base->get_option('show_all_coins', 'yes') !== 'no') {
		$gateways[] = $base;
	}

	return $gateways;
}, 20);

/**
 * Register the Cart/Checkout Blocks payment-method integration so the base
 * gateway and every group gateway also appear in the block-based checkout.
 */
add_action('woocommerce_blocks_loaded', function () {
	if (!class_exists('\\Automattic\\WooCommerce\\Blocks\\Payments\\Integrations\\AbstractPaymentMethodType')) {
		return;
	}

	require_once NHP_PLUGIN_DIR . 'includes/class-nhp-blocks.php';

	add_action('woocommerce_blocks_payment_method_type_registration', function ($registry) {
		NHP_Blocks_Support::register_all($registry);
	});
});

/**
 * Settings link on the Plugins page.
 */
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
	$url = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . NHP_GATEWAY_ID);
	array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'noholdpay-non-custodial-crypto-payments') . '</a>');
	return $links;
});

/**
 * Create the webhook de-duplication table on activation.
 */
register_activation_hook(__FILE__, function () {
	global $wpdb;
	$table = $wpdb->prefix . 'nhp_webhook_delivery';
	$charset_collate = $wpdb->get_charset_collate();

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta("CREATE TABLE $table (
		delivery_id VARCHAR(191) NOT NULL,
		event VARCHAR(64) NOT NULL DEFAULT '',
		order_id BIGINT(20) NOT NULL DEFAULT 0,
		date_added DATETIME NOT NULL,
		PRIMARY KEY  (delivery_id)
	) $charset_collate;");
});
