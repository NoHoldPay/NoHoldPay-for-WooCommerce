<?php
/**
 * NoHoldPay base payment gateway.
 *
 * Holds every shared setting (API key, webhook secret, coin groups, order-status
 * mapping) and, when offered, is the "pay with any coin" method. The per-group
 * gateways (NoHoldPay_Group_Gateway) reuse this gateway's settings and its shared
 * payment-creation helper.
 */

if (!defined('ABSPATH')) {
	exit;
}

class NoHoldPay_Gateway extends WC_Payment_Gateway {

	/** Mirrors the Merchant API's byte cap on the payment description. */
	const DESCRIPTION_MAX_BYTES = 200;

	/** How many payment ids an order remembers for webhook ownership checks. */
	const MAX_TRACKED_PAYMENT_IDS = 20;

	public function __construct() {
		$this->id                 = NOHOLDPAY_GATEWAY_ID;
		$this->method_title       = __('NoHoldPay - Non-custodial crypto payments', 'noholdpay-non-custodial-crypto-payments');
		$this->method_description = __('Accept cryptocurrencies with NoHoldPay. Funds settle directly to your own wallet. Group coins so each group appears as its own payment method.', 'noholdpay-non-custodial-crypto-payments');
		$this->has_fields         = false;
		// The official NoHoldPay mark shown next to the method name at checkout.
		$this->icon               = NOHOLDPAY_MARK_URL;
		// Non-custodial: refunds are issued on-chain by the merchant, so no
		// automated 'refunds' support (the webhook reflects a refund as a status).
		$this->supports           = array('products');

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option('title', __('Pay with crypto', 'noholdpay-non-custodial-crypto-payments'));
		$this->description = $this->get_option('description', '');
		$this->enabled     = $this->get_option('enabled', 'no');

		add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
	}

	/**
	 * The REST webhook endpoint the merchant registers in the NoHoldPay dashboard.
	 *
	 * @return string
	 */
	public static function get_webhook_url() {
		return get_rest_url(null, 'noholdpay/v1/webhook');
	}

	/**
	 * Render the settings screen with a NoHoldPay branding + documentation header
	 * above the standard WooCommerce settings form.
	 *
	 * @return void
	 */
	public function admin_options() {
		echo self::brand_header(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_* below.
		echo self::wallet_notice(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_* below.
		parent::admin_options();
	}

	/**
	 * Re-read the coin catalogue after the settings are saved so a changed API
	 * key is reflected immediately in every warning that depends on it.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		$saved = parent::process_admin_options();
		NoHoldPay_API::refresh_payable_snapshot();
		return $saved;
	}

	/**
	 * The configuration warning shown inline on the gateway settings screen.
	 * Empty when nothing is known to be wrong.
	 *
	 * @return string
	 */
	public static function wallet_notice() {
		$problem = NoHoldPay_API::config_problem();
		if ($problem === '' || NoHoldPay_API::get_api_key() === '') {
			return '';
		}

		$html  = '<div class="notice notice-error inline" style="max-width:900px;margin:0 0 18px;"><p><strong>';
		$html .= esc_html__('Crypto payments cannot be taken yet.', 'noholdpay-non-custodial-crypto-payments');
		$html .= '</strong><br />' . esc_html($problem . ' ' . NoHoldPay_API::config_problem_fix());
		$html .= '<br />' . esc_html__('The payment methods still appear at checkout, and every order placed with them will fail until this is fixed.', 'noholdpay-non-custodial-crypto-payments');
		$html .= '</p></div>';

		return $html;
	}

	/**
	 * The warning appended to the payment method at checkout, for shop
	 * managers only.
	 *
	 * Deliberately never shown to buyers: naming a store's configuration fault
	 * on a public checkout leaks operational detail and reads as a broken
	 * shop. A merchant testing their own checkout while logged in sees exactly
	 * what is wrong; everyone else sees the normal method description and, if
	 * they try to pay, the neutral failure notice.
	 *
	 * @return string Plain text, empty when there is nothing to report.
	 */
	public static function checkout_warning() {
		if (!function_exists('current_user_can') || !current_user_can('manage_woocommerce')) {
			return '';
		}
		$problem = NoHoldPay_API::config_problem();
		if ($problem === '') {
			return '';
		}
		return sprintf(
			/* translators: %s: the configuration problem, one sentence */
			__('Store notice, visible only to you: %s Orders placed with this method will fail until it is fixed.', 'noholdpay-non-custodial-crypto-payments'),
			$problem
		);
	}

	/**
	 * Append the shop-manager warning to this gateway's checkout description.
	 * Registered once for every NoHoldPay method (the base one and each coin
	 * group) rather than per instance.
	 *
	 * @param string $description
	 * @param string $gateway_id
	 * @return string
	 */
	public static function append_checkout_warning($description, $gateway_id) {
		if ($gateway_id !== NOHOLDPAY_GATEWAY_ID && strpos((string) $gateway_id, 'noholdpay_grp_') !== 0) {
			return $description;
		}

		$warning = self::checkout_warning();
		if ($warning === '') {
			return $description;
		}

		$notice = '<strong class="noholdpay-checkout-warning">' . esc_html($warning) . '</strong>';

		return ($description === '') ? $notice : $description . '<br />' . $notice;
	}

	/**
	 * The branded header (official logo + documentation links) shown at the top of
	 * the settings screen. All dynamic parts are escaped; the markup is static.
	 * The light card keeps the dark wordmark readable under any admin colour scheme.
	 *
	 * @return string
	 */
	public static function brand_header() {
		$links = array(
			array(__('Quickstart', 'noholdpay-non-custodial-crypto-payments'), NOHOLDPAY_DOCS_URL . '/docs/quickstart'),
			array(__('API keys', 'noholdpay-non-custodial-crypto-payments'), NOHOLDPAY_DOCS_URL . '/docs/api-keys'),
			array(__('Webhooks', 'noholdpay-non-custodial-crypto-payments'), NOHOLDPAY_DOCS_URL . '/docs/webhooks'),
			array(__('All documentation', 'noholdpay-non-custodial-crypto-payments'), NOHOLDPAY_DOCS_URL),
		);

		$parts = array();
		foreach ($links as $l) {
			$parts[] = '<a href="' . esc_url($l[1]) . '" target="_blank" rel="noopener noreferrer">' . esc_html($l[0]) . '</a>';
		}

		$html  = '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:12px 20px;justify-content:space-between;background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:14px 18px;margin:6px 0 18px;max-width:900px;">';
		$html .= '<img src="' . esc_url(NOHOLDPAY_LOGO_URL) . '" alt="' . esc_attr__('NoHoldPay', 'noholdpay-non-custodial-crypto-payments') . '" style="height:32px;width:auto;" />';
		$html .= '<div style="font-size:13px;line-height:1.6;">';
		$html .= '<span style="color:#646970;margin-right:8px;">' . esc_html__('Documentation', 'noholdpay-non-custodial-crypto-payments') . '</span>';
		$html .= implode(' <span style="color:#c3c4c7;">&middot;</span> ', $parts);
		$html .= '</div></div>';

		return $html;
	}

	public function init_form_fields() {
		$statuses = array();
		if (function_exists('wc_get_order_statuses')) {
			foreach (wc_get_order_statuses() as $slug => $label) {
				// wc_get_order_statuses keys are prefixed with wc-.
				$statuses[preg_replace('/^wc-/', '', $slug)] = $label;
			}
		}

		$this->form_fields = array(
			'enabled' => array(
				'title'   => __('Enable/Disable', 'noholdpay-non-custodial-crypto-payments'),
				'type'    => 'checkbox',
				'label'   => __('Enable NoHoldPay', 'noholdpay-non-custodial-crypto-payments'),
				'default' => 'no',
			),
			'title' => array(
				'title'       => __('Title', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'text',
				'description' => __('Shown to the buyer as the payment method name (used when no coin groups are configured, or for the "Pay with crypto coins" method).', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => __('Pay with crypto', 'noholdpay-non-custodial-crypto-payments'),
				'desc_tip'    => true,
			),
			'description' => array(
				'title'   => __('Description', 'noholdpay-non-custodial-crypto-payments'),
				'type'    => 'textarea',
				'default' => __('Pay with Bitcoin, Ethereum, USDC, USDT and more. You will be redirected to a secure crypto checkout.', 'noholdpay-non-custodial-crypto-payments'),
			),
			'api_key' => array(
				'title'       => __('API Key', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'text',
				'description' => __('Your NoHoldPay API key. A pk_test_ key runs against testnets and a pk_live_ key against mainnet. The key prefix fixes the mode.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => '',
			),
			'api_url' => array(
				'title'       => __('API Base URL', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'text',
				'description' => __('Leave as the default unless you run a self-hosted NoHoldPay instance.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => NoHoldPay_API::DEFAULT_API_URL,
				'desc_tip'    => true,
			),
			'webhook_secret' => array(
				'title'       => __('Webhook Signing Secret', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'text',
				'description' => sprintf(
					/* translators: %s: webhook URL */
					__('Add this URL as the webhook endpoint on your API key in the NoHoldPay dashboard, then paste the signing secret here: %s', 'noholdpay-non-custodial-crypto-payments'),
					'<code>' . esc_html(self::get_webhook_url()) . '</code>'
				),
				'default'     => '',
			),
			'webhook_tolerance' => array(
				'title'       => __('Webhook Time Tolerance (seconds)', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'number',
				'description' => __('How far the webhook timestamp may differ from this server clock before it is rejected (replay protection). Default 300, minimum 60. The right fix for a rejected webhook is to sync the server time (NTP).', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => '300',
				'desc_tip'    => true,
			),
			'min_amount' => array(
				'title'       => __('Minimum Order Total', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'number',
				'description' => __('Only offer NoHoldPay when the order total is at least this amount. Set 0 for no minimum.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => '0',
				'desc_tip'    => true,
			),
			'status_pending' => array(
				'title'   => __('Awaiting Payment Status', 'noholdpay-non-custodial-crypto-payments'),
				'type'    => 'select',
				'options' => $statuses,
				'default' => 'on-hold',
			),
			'status_confirmed' => array(
				'title'       => __('Confirmed (Paid) Status', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'select',
				'options'     => $statuses,
				'description' => __('The order moves here once a crypto payment is fully confirmed. This is the safe-to-fulfil status.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => 'processing',
				'desc_tip'    => true,
			),
			'status_failed' => array(
				'title'   => __('Expired / Cancelled Status', 'noholdpay-non-custodial-crypto-payments'),
				'type'    => 'select',
				'options' => $statuses,
				'default' => 'cancelled',
			),
			'status_refunded' => array(
				'title'   => __('Refunded Status', 'noholdpay-non-custodial-crypto-payments'),
				'type'    => 'select',
				'options' => $statuses,
				'default' => 'refunded',
			),
			'debug' => array(
				'title'       => __('Debug Logging', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'checkbox',
				'label'       => __('Log diagnostics to WooCommerce > Status > Logs (source noholdpay)', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => 'no',
			),
			'groups_title' => array(
				'title'       => __('Coin groups', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'title',
				'description' => __('Coin groups turn your accepted coins into clear choices at checkout. Each enabled group appears as its own payment method (for example Stablecoins or Privacy coins), and choosing it opens the crypto checkout on that group\'s coins. Tick "Restrict to these coins" to stop buyers paying with a coin outside the group, or leave it unticked so the coins are only pre-selected and buyers can still switch.', 'noholdpay-non-custodial-crypto-payments'),
			),
			'show_all_coins' => array(
				'title'       => __('Show "Pay with crypto coins"', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'checkbox',
				'label'       => __('When groups exist, also offer a "Pay with crypto coins" method with all of your accepted coins', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => 'yes',
			),
			'token_groups' => array(
				'title' => __('Groups', 'noholdpay-non-custodial-crypto-payments'),
				'type'  => 'coin_groups',
			),
		);
	}

	/**
	 * Shared availability check for the base and every group gateway: API key set
	 * and (optional) minimum order total met.
	 *
	 * @return bool
	 */
	public static function availability_ok() {
		if (NoHoldPay_API::get_api_key() === '') {
			return false;
		}
		// A missing wallet deliberately does NOT hide the method. A payment
		// option that silently vanishes tells the merchant nothing and looks
		// like a broken store; the problem is reported instead, on the gateway
		// settings screen, as an admin notice, and on the checkout itself for
		// anyone who can manage the store. See NoHoldPay_API::config_problem().
		$min = (float) NoHoldPay_API::get_setting('min_amount', 0);
		if ($min > 0 && function_exists('WC') && WC()->cart) {
			$total = (float) WC()->cart->get_total('edit');
			if ($total > 0 && $total < $min) {
				return false;
			}
		}
		return true;
	}

	public function is_available() {
		if ($this->enabled !== 'yes') {
			return false;
		}
		return self::availability_ok();
	}

	public function process_payment($order_id) {
		return self::start_payment(wc_get_order($order_id), null);
	}

	/**
	 * Create the NoHoldPay payment for an order and return the WooCommerce
	 * redirect result. Shared by the base gateway and every group gateway.
	 *
	 * The charged amount is derived only from the order total (server-side),
	 * never from request input, so the buyer cannot manipulate it.
	 *
	 * @param WC_Order|false $order
	 * @param array|null     $group
	 * @return array
	 */
	public static function start_payment($order, $group) {
		if (!$order) {
			wc_add_notice(__('We could not start the crypto checkout. Please try again or choose another payment method.', 'noholdpay-non-custodial-crypto-payments'), 'error');
			return array('result' => 'failure');
		}

		$order_id = $order->get_id();
		$currency = $order->get_currency();
		$amount   = wc_format_decimal($order->get_total(), wc_get_price_decimals());

		// The API caps the description at 200 BYTES and rejects the whole call
		// past it, so cap here: a long store name, or a short one written in a
		// multibyte script, would otherwise fail every checkout.
		$description = sprintf(
			/* translators: 1: order number, 2: store name */
			__('Order %1$s at %2$s', 'noholdpay-non-custodial-crypto-payments'),
			$order->get_order_number(),
			get_bloginfo('name')
		);

		$payload = array(
			'fiat_amount'   => (string) $amount,
			'fiat_currency' => $currency,
			'order_id'      => (string) $order_id,
			'description'   => NoHoldPay_API::cap_bytes($description, self::DESCRIPTION_MAX_BYTES),
		);

		// The payment is created from this server, so the API would otherwise
		// record the STORE's IP as the payer IP on every order. Send the
		// buyer's own address when there is a valid one.
		$buyer_ip = NoHoldPay_API::buyer_ip();
		if ($buyer_ip !== '') {
			$payload['customer_ip'] = $buyer_ip;
		}

		// The hosted checkout redirects the buyer back to these URLs, and the
		// Merchant API requires them to be public http(s) URLs (it rejects
		// localhost / *.local / private hosts). On a local or private-host store
		// (e.g. LocalWP) sending them would 422 the whole create call, so omit
		// them there: the payment still starts and the webhook still drives the
		// order; only the automatic redirect-back is skipped.
		$success_url = $order->get_checkout_order_received_url();
		$cancel_url  = wc_get_checkout_url();
		if (NoHoldPay_API::is_public_url($success_url)) {
			$payload['success_url'] = $success_url;
		}
		if (NoHoldPay_API::is_public_url($cancel_url)) {
			$payload['cancel_url'] = $cancel_url;
		}
		if (empty($payload['success_url'])) {
			NoHoldPay_API::log('info', 'Order ' . $order_id . ': success_url ' . $success_url . ' is not a public URL; omitting it (local/private host).');
		}

		if ($order->get_billing_email()) {
			$payload['customer_email'] = $order->get_billing_email();
		}

		// Restrict the hosted checkout to the selected group's coins. The coin
		// list comes only from merchant config, never buyer input.
		if ($group && !empty($group['tokens'])) {
			$restrict = (!isset($group['restrict']) || !empty($group['restrict']));
			$payload['accepted_tokens'] = NoHoldPay_Groups::request_tokens($group, $restrict);
			if ($restrict) {
				$payload['restrict_to_accepted'] = true;
			}
		} else {
			// No single group (base method): when "any coin" is disabled but groups
			// exist, keep the coin restriction in force by restricting to the union
			// of all group coins.
			$show_all = (NoHoldPay_API::get_setting('show_all_coins', 'yes') !== 'no');
			if (!$show_all) {
				$union = NoHoldPay_Groups::union_tokens();
				if ($union) {
					$payload['accepted_tokens'] = $union;
					$payload['restrict_to_accepted'] = true;
				}
			}
		}

		$result = NoHoldPay_API::create_payment($payload);

		// Retry once with a unique suffix if this order already spawned a payment.
		if (!$result['ok'] && $result['code'] === 'ORDER_ID_CONFLICT') {
			$payload['order_id'] = $order_id . '-' . substr(md5(uniqid('', true)), 0, 8);
			$result = NoHoldPay_API::create_payment($payload);
		}

		if (!$result['ok'] || empty($result['data']['checkout_url'])) {
			NoHoldPay_API::log('error', 'Create payment failed for order ' . $order_id . ': ' . $result['code'] . ' ' . $result['message']);
			$notice = __('We could not start the crypto checkout. Please try again or choose another payment method.', 'noholdpay-non-custodial-crypto-payments');
			// Surface the exact reason to whoever can act on it: anyone who can
			// manage the store (a merchant testing their own checkout), or any
			// visitor once Debug logging is deliberately switched on. The same
			// line always reaches WooCommerce > Status > Logs, source noholdpay.
			// Ordinary buyers see only the neutral sentence above.
			$show_reason = (NoHoldPay_API::get_setting('debug', 'no') === 'yes')
				|| (function_exists('current_user_can') && current_user_can('manage_woocommerce'));
			if ($show_reason && $result['code'] !== '') {
				$notice .= ' [' . esc_html($result['code']) . ': ' . esc_html($result['message']) . ']';
			}
			wc_add_notice($notice, 'error');
			return array('result' => 'failure');
		}

		$payment = $result['data'];

		$pending_status = NoHoldPay_API::get_setting('status_pending', 'on-hold');
		$order->update_status(
			$pending_status,
			sprintf(
				/* translators: %s: payment id */
				__('NoHoldPay checkout created. Payment ID: %s', 'noholdpay-non-custodial-crypto-payments'),
				$payment['id']
			)
		);
		// Keep every payment id this store created for the order, not just the
		// latest: an order-reference conflict spawns a second payment above,
		// and the buyer may still pay the first. The webhook checks membership
		// in this list before it acts on an event. Bounded because a buyer who
		// keeps returning to checkout keeps appending; the oldest entries are
		// long expired by then, and the worst case of dropping one is a logged
		// refusal, never a silent one.
		$known = $order->get_meta('_noholdpay_payment_ids');
		$known = is_array($known) ? $known : array();
		$known[] = (string) $payment['id'];
		$known = array_values(array_unique($known));
		if (count($known) > self::MAX_TRACKED_PAYMENT_IDS) {
			$known = array_slice($known, -self::MAX_TRACKED_PAYMENT_IDS);
		}
		$order->update_meta_data('_noholdpay_payment_ids', $known);
		$order->update_meta_data('_noholdpay_payment_id', $payment['id']);
		$order->save();

		NoHoldPay_API::log('info', 'Created payment ' . $payment['id'] . ' for order ' . $order_id . ' (' . $amount . ' ' . $currency . ').');

		return array(
			'result'   => 'success',
			'redirect' => $payment['checkout_url'],
		);
	}

	// ---------------------------------------------------------------------
	// Coin-group builder custom field
	// ---------------------------------------------------------------------

	/**
	 * Render the coin-group builder settings field.
	 *
	 * @param string $key
	 * @param array  $data
	 * @return string
	 */
	public function generate_coin_groups_html($key, $data) {
		$field_key = $this->get_field_key($key);
		$value = $this->get_option($key, '[]');
		if ($value === '' || $value === null) {
			$value = '[]';
		}

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html__('Groups', 'noholdpay-non-custodial-crypto-payments'); ?></th>
			<td class="forminp">
				<input type="hidden" id="noholdpay-token-groups" name="<?php echo esc_attr($field_key); ?>" value="<?php echo esc_attr($value); ?>" />
				<div id="noholdpay-groups"></div>
				<p><button type="button" id="noholdpay-add-group" class="button"><?php echo esc_html__('Add group', 'noholdpay-non-custodial-crypto-payments'); ?></button></p>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	/**
	 * Validate/normalise the posted coin-group JSON before saving. WordPress
	 * slashes POST data, so unslash before parsing.
	 *
	 * @param string $key
	 * @param string $value
	 * @return string
	 */
	public function validate_coin_groups_field($key, $value) {
		return NoHoldPay_Groups::sanitize(wp_unslash($value));
	}
}
