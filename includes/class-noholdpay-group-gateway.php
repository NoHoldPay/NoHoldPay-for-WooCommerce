<?php
/**
 * A single coin group presented as its own WooCommerce payment method.
 *
 * Lightweight: it reads the shared configuration from the base NoHoldPay gateway
 * (via NoHoldPay_API) and delegates payment creation to NoHoldPay_Gateway::start_payment().
 */

if (!defined('ABSPATH')) {
	exit;
}

// See the note in class-noholdpay-gateway.php.
require_once __DIR__ . '/class-noholdpay-coins.php';

class NoHoldPay_Group_Gateway extends WC_Payment_Gateway {

	/** @var array */
	protected $group;

	public function __construct($group) {
		$this->group = $group;

		$this->id                 = 'noholdpay_grp_' . $group['id'];
		$this->method_title       = sprintf(
			/* translators: %s: coin group name */
			__('NoHoldPay: %s', 'noholdpay-non-custodial-crypto-payments'),
			$group['name']
		);
		$this->method_description = __('A coin group. Edit it in the NoHoldPay settings.', 'noholdpay-non-custodial-crypto-payments');
		$this->has_fields         = false;
		$this->supports           = array('products');

		// Only an enable toggle of its own so the WooCommerce Payments list toggle
		// can disable just this group without editing the builder.
		$this->form_fields = array(
			'enabled' => array('type' => 'checkbox', 'default' => 'yes'),
		);
		$this->init_settings();

		$this->title       = $group['name'];
		$this->description = isset($group['description']) ? NoHoldPay_Coins::fill($group['description'], $group['tokens']) : '';

		// Available only when the base gateway is enabled AND this group's own
		// toggle is on.
		$base_enabled  = (NoHoldPay_API::get_setting('enabled', 'no') === 'yes');
		$own_enabled   = ($this->get_option('enabled', 'yes') !== 'no');
		$this->enabled = ($base_enabled && $own_enabled) ? 'yes' : 'no';

		// The group's own logo if set, otherwise the official NoHoldPay mark, so
		// every NoHoldPay method carries branding at checkout.
		$this->icon = !empty($group['image']) ? esc_url($group['image']) : NOHOLDPAY_MARK_URL;

		add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
	}

	public function is_available() {
		if ($this->enabled !== 'yes') {
			return false;
		}
		return NoHoldPay_Gateway::availability_ok();
	}

	public function process_payment($order_id) {
		return NoHoldPay_Gateway::start_payment(wc_get_order($order_id), $this->group);
	}

	/**
	 * Point the group gateway's admin screen at the base gateway settings.
	 *
	 * @return void
	 */
	public function admin_options() {
		$url = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . NOHOLDPAY_GATEWAY_ID);
		echo '<p>' . sprintf(
			/* translators: %s: settings link */
			esc_html__('Edit this coin group in the %s.', 'noholdpay-non-custodial-crypto-payments'),
			'<a href="' . esc_url($url) . '">' . esc_html__('NoHoldPay settings', 'noholdpay-non-custodial-crypto-payments') . '</a>'
		) . '</p>';
	}
}
