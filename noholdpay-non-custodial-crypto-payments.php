<?php
/**
 * Plugin Name: NoHoldPay - Non-custodial crypto payments
 * Plugin URI:  https://docs.noholdpay.com
 * Description: Accept Bitcoin, Ethereum, USDC, USDT and other cryptocurrencies with NoHoldPay, a non-custodial crypto payment processor. Funds settle directly to your own wallet. Optionally group coins (for example Stablecoins) so each group appears as its own payment method.
 * Version:     1.4.0
 * Author:      NoHoldPay
 * Author URI:  https://noholdpay.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: noholdpay-non-custodial-crypto-payments
 * Requires at least: 5.6
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 5.0
 * WC tested up to: 11.3
 *
 * Integration model: the buyer chooses a NoHoldPay method (or a coin group) at
 * checkout, the store creates a payment through the Merchant API and redirects
 * the buyer to the hosted checkout, and signed webhooks advance the order.
 */

if (!defined('ABSPATH')) {
	exit;
}

define('NOHOLDPAY_VERSION', '1.4.0');
define('NOHOLDPAY_PLUGIN_FILE', __FILE__);
define('NOHOLDPAY_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('NOHOLDPAY_PLUGIN_URL', plugin_dir_url(__FILE__));

// The base gateway id. Its settings hold the shared configuration (API key,
// webhook secret, coin groups, ...); the per-group gateways read the same set.
define('NOHOLDPAY_GATEWAY_ID', 'noholdpay');

// Where an order waits while the buyer pays. Pending payment is WooCommerce's
// status for an order whose payment has not been made yet, which is both what a
// buyer should see and the status WooCommerce will let them return to and pay.
define('NOHOLDPAY_DEFAULT_PENDING_STATUS', 'pending');

// How long after a quote stops being payable a payment for it can still arrive
// and be credited. The API keeps crediting a late transaction for a grace window
// past the quote's expiry, so an order is not abandoned until that window closes.
// Filterable via noholdpay_payment_grace_seconds.
define('NOHOLDPAY_PAYMENT_GRACE_SECONDS', 12 * HOUR_IN_SECONDS);

// Bundled official NoHoldPay branding (wordmark for the settings header, square
// mark for the checkout method icon). Documentation entry points shown on the
// settings screen.
define('NOHOLDPAY_LOGO_URL', NOHOLDPAY_PLUGIN_URL . 'assets/images/noholdpay-logo.svg');
define('NOHOLDPAY_MARK_URL', NOHOLDPAY_PLUGIN_URL . 'assets/images/noholdpay-mark.svg');
define('NOHOLDPAY_DOCS_URL', 'https://docs.noholdpay.com');
// Where a merchant creates an API key.
define('NOHOLDPAY_API_KEYS_URL', 'https://app.noholdpay.com/api-keys');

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
			echo '<div class="notice notice-error"><p>' . esc_html__('NoHoldPay needs WooCommerce. Please install and activate it.', 'noholdpay-non-custodial-crypto-payments') . '</p></div>';
		});
		return;
	}

	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-api.php';
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-groups.php';
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-icons.php';
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-adjustment.php';
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-webhook.php';
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-admin.php';
	// The gateways too, although nothing needs them yet. While WordPress updates
	// this plugin, the request doing it keeps running the old code after the files
	// have been replaced. A class first loaded at that point would come from the
	// new version and call things the old classes do not have.
	if (class_exists('WC_Payment_Gateway')) {
		require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-gateway.php';
		require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-group-gateway.php';
	}

	NoHoldPay_Admin::init();
	NoHoldPay_Webhook::init();
	NoHoldPay_Adjustment::init();
	// Create the de-duplication table after an in-place update that skipped the
	// activation hook. No-op once the stored schema version matches.
	NoHoldPay_Webhook::maybe_install();
});

/**
 * Is this one of our orders?
 *
 * Matches the base gateway and every per-group gateway, whose ids are the base id
 * plus a group suffix.
 *
 * @param mixed $order
 * @return bool
 */
function noholdpay_is_our_order($order) {
	return ($order instanceof WC_Order)
		&& strpos((string) $order->get_payment_method(), NOHOLDPAY_GATEWAY_ID) === 0;
}

/**
 * The status an order waits in while the buyer pays, as this store configured it.
 *
 * Read straight from the stored gateway settings so it is available on request
 * paths (cron, emails) that never load the gateway class.
 *
 * @return string
 */
function noholdpay_awaiting_status() {
	if (class_exists('NoHoldPay_API')) {
		$configured = (string) NoHoldPay_API::get_setting('status_pending', NOHOLDPAY_DEFAULT_PENDING_STATUS);
		if ($configured !== '') {
			return $configured;
		}
	}
	return NOHOLDPAY_DEFAULT_PENDING_STATUS;
}

/**
 * Can a payment for this order still arrive and be credited?
 *
 * The quote's own expiry is recorded on the order when the checkout is created,
 * so this does not guess a window per chain. Late transactions keep being
 * credited for a grace period past that expiry, so the order is only treated as
 * abandoned once the grace has run out too. Orders from before that meta existed
 * fall back to their creation date.
 *
 * @param WC_Order $order
 * @return bool
 */
function noholdpay_order_may_still_be_paid($order) {
	if (!$order instanceof WC_Order) {
		return false;
	}

	$deadline = (int) $order->get_meta('_noholdpay_expires_at');
	if ($deadline <= 0) {
		$created = $order->get_date_created();
		if (!$created) {
			return false;
		}
		$deadline = $created->getTimestamp();
	}

	/**
	 * Filter how long past a quote's expiry a payment for it may still land.
	 *
	 * @param int      $seconds
	 * @param WC_Order $order
	 */
	$grace = (int) apply_filters('noholdpay_payment_grace_seconds', NOHOLDPAY_PAYMENT_GRACE_SECONDS, $order);

	return time() < ($deadline + max(0, $grace));
}

/**
 * Hold WooCommerce's unpaid-order cleanup off an order that is still payable.
 *
 * With "Hold stock (minutes)" set (60 by default) WooCommerce cancels any order
 * left in Pending payment past that window. A crypto payment routinely outlives
 * it: the buyer has the whole checkout window to send, and confirmations add more
 * time after that. Cancelling mid-flight shows the buyer a cancelled order while
 * their funds are still on the way.
 *
 * Deliberately bounded rather than a blanket exemption. This plugin has no polling
 * fallback - the webhook is the only thing that ever moves an order on - so a store
 * whose webhook is misconfigured or unreachable would otherwise accumulate pending
 * orders with nothing left to clean them up. Once the payment can no longer be
 * credited, the store's own cleanup takes over again.
 *
 * Scoped to this gateway's orders, so every other payment method is untouched.
 */
add_filter('woocommerce_cancel_unpaid_order', function ($should_cancel, $order) {
	if (!noholdpay_is_our_order($order)) {
		return $should_cancel;
	}
	return noholdpay_order_may_still_be_paid($order) ? false : $should_cancel;
}, 10, 2);

/**
 * Let a buyer return to an unfinished crypto checkout and pay.
 *
 * WooCommerce only treats Pending payment and Failed as payable, so on a store
 * that chose another awaiting status its own pay-for-order link, the one the
 * resume email and the My Account order list use, is refused. Adding the store's
 * configured awaiting status makes the link work whatever it picked.
 *
 * Never widens this to a status that already means paid or finished: that would
 * invite a second payment for an order that is settled.
 */
add_filter('woocommerce_valid_order_statuses_for_payment', function ($statuses, $order) {
	if (!noholdpay_is_our_order($order)) {
		return $statuses;
	}

	$awaiting = noholdpay_awaiting_status();
	$never_payable = array_merge(
		function_exists('wc_get_is_paid_statuses') ? (array) wc_get_is_paid_statuses() : array('processing', 'completed'),
		array('completed', 'refunded', 'cancelled')
	);

	if ($awaiting !== '' && !in_array($awaiting, $statuses, true) && !in_array($awaiting, $never_payable, true)) {
		$statuses[] = $awaiting;
	}

	return $statuses;
}, 10, 2);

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
 * Size the payment-method icon at the classic checkout.
 *
 * WC_Payment_Gateway::get_icon() emits a bare <img src alt /> with no dimensions,
 * so the icon renders at its intrinsic size - 256x256 for the bundled NoHoldPay
 * mark. Classic WooCommerce styling caps payment icons, but a block theme does
 * not load it, leaving computed max-height at none and a 256px logo sitting in
 * the payment list. Constraining it here rather than in the two gateway classes:
 * NoHoldPay_Group_Gateway extends WC_Payment_Gateway directly rather than the
 * base gateway, so a get_icon() override would have to be written twice.
 *
 * Height only, never width: a coin group may carry a merchant-supplied logo of
 * any aspect ratio, and forcing a square would distort it. alt is emptied because
 * the icon sits directly beside the method title, and WooCommerce's default of
 * repeating that title makes a screen reader announce the name twice.
 */
add_filter('woocommerce_gateway_icon', function ($icon_html, $gateway_id) {
	if (strpos((string) $gateway_id, NOHOLDPAY_GATEWAY_ID) !== 0) {
		return $icon_html;
	}
	if (!is_string($icon_html) || stripos($icon_html, '<img') === false) {
		return $icon_html;
	}
	// Leave a tag that already carries sizing alone, so a site that filters its
	// own attributes in ahead of this is not fought over.
	if (preg_match('/<img[^>]*\s(?:style|height|width)\s*=/i', $icon_html)) {
		return $icon_html;
	}

	// Drop WooCommerce's alt first, then add ours, so the replacement below
	// cannot strip the attribute it just inserted.
	$stripped = preg_replace('/\salt="[^"]*"/i', '', $icon_html, 1);
	if (!is_string($stripped) || $stripped === '') {
		return $icon_html;
	}

	$attrs = 'alt="" height="24" style="max-height:24px;width:auto;display:inline-block;vertical-align:middle;margin:0 0 0 8px;" ';

	$sized = preg_replace('/<img\s+/i', '<img ' . $attrs, $stripped, 1);

	return is_string($sized) && $sized !== '' ? $sized : $icon_html;
}, 10, 2);

/**
 * Register the awaiting-payment customer email so it appears under
 * WooCommerce > Settings > Emails with the rest, where a merchant can edit its
 * wording or switch it off.
 */
add_filter('woocommerce_email_classes', function ($emails) {
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-email-awaiting-payment.php';

	if (class_exists('NoHoldPay_Email_Awaiting_Payment')) {
		$emails['NoHoldPay_Email_Awaiting_Payment'] = new NoHoldPay_Email_Awaiting_Payment();
	}

	return $emails;
});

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
 * Give the block checkout what it needs to keep a discount or fee in step with
 * the chosen payment method. Loads its own classes because this can fire before
 * the plugin has booted.
 */
add_action('woocommerce_blocks_loaded', function () {
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-api.php';
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-groups.php';
	require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-adjustment.php';
	NoHoldPay_Adjustment::register_blocks_integration();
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
