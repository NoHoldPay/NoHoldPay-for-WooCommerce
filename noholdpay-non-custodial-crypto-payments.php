<?php
/**
 * Plugin Name: NoHoldPay - Non-custodial crypto payments
 * Plugin URI:  https://docs.noholdpay.com
 * Description: Accept Bitcoin, Ethereum, USDC, USDT and other cryptocurrencies with NoHoldPay, a non-custodial crypto payment processor. Funds settle directly to your own wallet. Optionally group coins (for example Stablecoins) so each group appears as its own payment method.
 * Version:     1.2.1
 * Author:      NoHoldPay
 * Author URI:  https://noholdpay.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: noholdpay-non-custodial-crypto-payments
 * Requires at least: 5.6
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 5.0
 * WC tested up to: 10.9
 *
 * Integration model: the buyer chooses a NoHoldPay method (or a coin group) at
 * checkout, the store creates a payment through the Merchant API and redirects
 * the buyer to the hosted checkout, and signed webhooks advance the order.
 */

if (!defined('ABSPATH')) {
	exit;
}

define('NOHOLDPAY_VERSION', '1.2.1');
define('NOHOLDPAY_PLUGIN_FILE', __FILE__);
define('NOHOLDPAY_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('NOHOLDPAY_PLUGIN_URL', plugin_dir_url(__FILE__));

// The base gateway id. Its settings hold the shared configuration (API key,
// webhook secret, coin groups, ...); the per-group gateways read the same set.
define('NOHOLDPAY_GATEWAY_ID', 'noholdpay');

// Bundled official NoHoldPay branding (wordmark for the settings header, square
// mark for the checkout method icon). Documentation entry points shown on the
// settings screen.
define('NOHOLDPAY_LOGO_URL', NOHOLDPAY_PLUGIN_URL . 'assets/images/noholdpay-logo.svg');
define('NOHOLDPAY_MARK_URL', NOHOLDPAY_PLUGIN_URL . 'assets/images/noholdpay-mark.svg');
define('NOHOLDPAY_DOCS_URL', 'https://docs.noholdpay.com');

/**
 * Declare High-Performance Order Storage (HPOS) + Cart/Checkout Blocks
 * compatibility. Must run before WooCommerce initialises.
 */
add_action('before_woocommerce_init', function () {
	if (class_exists('\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', NOHOLDPAY_PLUGIN_FILE, true);
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', NOHOLDPAY_PLUGIN_FILE, true);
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

	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-api.php';
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-groups.php';
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-icons.php';
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-webhook.php';
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-admin.php';

	NoHoldPay_Admin::init();
	NoHoldPay_Webhook::init();
	// Create the de-duplication table after an in-place update that skipped the
	// activation hook. No-op once the stored schema version matches.
	NoHoldPay_Webhook::maybe_install();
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

	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-api.php';
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-groups.php';
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-gateway.php';
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-group-gateway.php';

	// Registered here, where the class is certainly loaded, rather than at
	// bootstrap: WooCommerce resolves the callback only when a description is
	// rendered, but a string callable for a class that was never required
	// would be fatal at that point.
	if (!has_filter('woocommerce_gateway_description', array('NoHoldPay_Gateway', 'append_checkout_warning'))) {
		add_filter('woocommerce_gateway_description', array('NoHoldPay_Gateway', 'append_checkout_warning'), 10, 2);
	}

	// The base gateway carries all the settings (and appears as "any coin").
	$base = new NoHoldPay_Gateway();
	$groups = NoHoldPay_Groups::load();

	if (!$groups) {
		// No groups configured: just the single NoHoldPay method.
		$gateways[] = $base;
		return $gateways;
	}

	// One selectable gateway per enabled group.
	foreach ($groups as $group) {
		$gateways[] = new NoHoldPay_Group_Gateway($group);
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

	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-blocks-support.php';

	add_action('woocommerce_blocks_payment_method_type_registration', function ($registry) {
		NoHoldPay_Blocks_Support::register_all($registry);
	});
});

/**
 * Settings link on the Plugins page.
 */
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
	$url = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . NOHOLDPAY_GATEWAY_ID);
	array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'noholdpay-non-custodial-crypto-payments') . '</a>');
	return $links;
});

/**
 * Create the webhook de-duplication table on activation.
 */
register_activation_hook(__FILE__, function () {
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-webhook.php';
	NoHoldPay_Webhook::install_table();
	update_option('noholdpay_db_version', NOHOLDPAY_VERSION);
});
