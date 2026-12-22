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

// Loaded from here as well as from the main file. During an update from a version
// that loaded this class late, the old main file is still the one running, and it
// knows nothing of these two.
require_once __DIR__ . '/class-noholdpay-coins.php';
require_once __DIR__ . '/class-noholdpay-adjustment.php';

class NoHoldPay_Gateway extends WC_Payment_Gateway {

	/** Mirrors the Merchant API's byte cap on the payment description. */
	const DESCRIPTION_MAX_BYTES = 200;

	/** How many payment ids an order remembers for webhook ownership checks. */
	const MAX_TRACKED_PAYMENT_IDS = 20;

	// Do not hand a returning buyer a checkout with less than this left on it.
	// Below the margin the quote is about to lapse mid-payment, so opening a
	// fresh one is kinder than sending them to a page that dies as they read it.
	const REUSE_MIN_REMAINING_SECONDS = 120;

	public function __construct() {
		$this->id                 = NOHOLDPAY_GATEWAY_ID;
		$this->method_title       = __('NoHoldPay - Non-custodial crypto payments', 'noholdpay-non-custodial-crypto-payments');
		$this->method_description = __('Accept crypto payments straight to your own wallet.', 'noholdpay-non-custodial-crypto-payments');
		$this->has_fields         = false;
		// The official NoHoldPay mark shown next to the method name at checkout.
		$this->icon               = NOHOLDPAY_MARK_URL;
		// Non-custodial: refunds are issued on-chain by the merchant, so no
		// automated 'refunds' support (the webhook reflects a refund as a status).
		$this->supports           = array('products');

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option('title', __('Pay with crypto via NoHoldPay', 'noholdpay-non-custodial-crypto-payments'));
		$this->description = NoHoldPay_Coins::fill($this->get_option('description', ''));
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
	 * Which settings sit on which tab.
	 *
	 * Every tab is part of one form and is always submitted: WooCommerce saves
	 * all of the gateway's fields at once, so a tab left out of the page would
	 * have its settings blanked.
	 *
	 * @return array tab id => array(label, field keys)
	 */
	private function settings_tabs() {
		$tabs = array(
			'setup'    => array(__('Setup', 'noholdpay-non-custodial-crypto-payments'), array('api_key', 'webhook_secret')),
			'checkout' => array(__('Checkout', 'noholdpay-non-custodial-crypto-payments'), array('title', 'description', 'min_amount', 'adjust_title', 'adjust_type', 'adjust_percent', 'adjust_fixed', 'adjust_base', 'adjust_label')),
			'groups'   => array(__('Coin groups', 'noholdpay-non-custodial-crypto-payments'), array('token_groups', 'show_all_coins')),
			'orders'   => array(__('Orders', 'noholdpay-non-custodial-crypto-payments'), array('status_pending', 'status_confirmed', 'status_failed', 'status_refunded', 'resume_email')),
		);

		return $tabs;
	}

	/**
	 * Settings most stores never touch, folded away at the end of the Setup tab.
	 *
	 * @param array $tabs
	 * @return array Field keys.
	 */
	private function advanced_fields($tabs) {
		$advanced = array('api_url', 'webhook_tolerance', 'debug');

		// A field another plugin added through WooCommerce's filter still needs a
		// place, or saving this page would blank it.
		$placed = array_merge(array('enabled'), $advanced);
		foreach ($tabs as $tab) {
			$placed = array_merge($placed, $tab[1]);
		}
		return array_merge($advanced, array_diff(array_keys($this->get_form_fields()), $placed));
	}

	/**
	 * One sentence at the top of a tab.
	 *
	 * @param string $tab
	 * @return string
	 */
	private static function tab_intro($tab) {
		switch ($tab) {
			case 'setup':
				return __('Connect your store in three steps.', 'noholdpay-non-custodial-crypto-payments');
			case 'checkout':
				return __('Settings for the default payment method, which accepts all your coins.', 'noholdpay-non-custodial-crypto-payments');
			case 'orders':
				return __('Choose the order status for each stage of a payment.', 'noholdpay-non-custodial-crypto-payments');
		}
		return '';
	}

	/**
	 * What coin groups are and why a store might want them, with the checkout
	 * before and after. The idea is hard to picture from a sentence alone.
	 *
	 * @return void
	 */
	private static function groups_explainer() {
		$main = self::main_method_name();
		$examples = array(
			array(
				__('Without groups, buyers see', 'noholdpay-non-custodial-crypto-payments'),
				array(
					array($main, __('default, all your coins', 'noholdpay-non-custodial-crypto-payments')),
				),
			),
			array(
				__('With two groups, buyers see', 'noholdpay-non-custodial-crypto-payments'),
				array(
					array(__('Stablecoins', 'noholdpay-non-custodial-crypto-payments'), __('USDC and USDT, 5% off', 'noholdpay-non-custodial-crypto-payments')),
					array(__('Bitcoin', 'noholdpay-non-custodial-crypto-payments'), __('BTC only', 'noholdpay-non-custodial-crypto-payments')),
					array($main, __('default, all your coins', 'noholdpay-non-custodial-crypto-payments')),
				),
			),
		);

		// Open while there are no groups, one line once the idea is in use.
		echo '<details class="noholdpay-explain"' . (NoHoldPay_Groups::load() ? '' : ' open') . '>';
		echo '<summary>' . esc_html__('What are coin groups?', 'noholdpay-non-custodial-crypto-payments') . '</summary>';
		echo '<p>' . esc_html__('A group shows the coins you choose as a separate payment method at checkout, with its own discount or fee. The default payment method accepts all your coins. Groups are optional.', 'noholdpay-non-custodial-crypto-payments') . '</p>';
		echo '<div class="noholdpay-explain-examples">';
		foreach ($examples as $example) {
			echo '<div><strong>' . esc_html($example[0]) . '</strong><ul>';
			foreach ($example[1] as $method) {
				echo '<li>' . esc_html($method[0]) . ' <span>' . esc_html($method[1]) . '</span></li>';
			}
			echo '</ul></div>';
		}
		echo '</div>';
		echo '</details>';
	}

	/**
	 * The name buyers see for the method with every coin.
	 *
	 * @return string
	 */
	private static function main_method_name() {
		$name = trim(wp_strip_all_tags((string) NoHoldPay_API::get_setting('title', '')));
		return ($name !== '') ? $name : __('Pay with crypto via NoHoldPay', 'noholdpay-non-custodial-crypto-payments');
	}

	/**
	 * Render the settings screen: status panel, then the settings in tabs.
	 *
	 * Without JavaScript the tabs are simply sections one below the other.
	 *
	 * @return void
	 */
	public function admin_options() {
		echo '<div class="noholdpay-settings">';
		$this->status_panel();

		$tabs = $this->settings_tabs();
		echo '<div class="noholdpay-tabs" role="tablist" aria-label="' . esc_attr__('NoHoldPay settings', 'noholdpay-non-custodial-crypto-payments') . '" hidden>';
		foreach ($tabs as $id => $tab) {
			echo '<button type="button" role="tab" id="noholdpay-tab-' . esc_attr($id) . '" aria-controls="noholdpay-panel-' . esc_attr($id) . '" data-tab="' . esc_attr($id) . '">' . esc_html($tab[0]) . '</button>';
		}
		echo '</div>';

		foreach ($tabs as $id => $tab) {
			echo '<div class="noholdpay-panel" role="tabpanel" id="noholdpay-panel-' . esc_attr($id) . '" aria-labelledby="noholdpay-tab-' . esc_attr($id) . '" data-panel="' . esc_attr($id) . '">';
			echo '<h2 class="noholdpay-panel-title">' . esc_html($tab[0]) . '</h2>';
			$intro = self::tab_intro($id);
			if ($intro !== '') {
				echo '<p class="noholdpay-intro">' . esc_html($intro) . '</p>';
			}
			if ($id === 'groups') {
				self::groups_explainer();
			}
			$this->fields_table($tab[1]);
			if ($id === 'setup') {
				echo '<details class="noholdpay-advanced"><summary>' . esc_html__('Advanced', 'noholdpay-non-custodial-crypto-payments') . '</summary>';
				echo '<p class="noholdpay-intro">' . esc_html__('Leave these as they are if everything works.', 'noholdpay-non-custodial-crypto-payments') . '</p>';
				$this->fields_table($this->advanced_fields($tabs));
				echo '</details>';
			}
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * @param array $keys Fields to show, in this order.
	 * @return void
	 */
	private function fields_table($keys) {
		$fields = array_intersect_key(array_merge(array_flip($keys), $this->get_form_fields()), array_flip($keys));
		echo '<table class="form-table">';
		$this->generate_settings_html($fields);
		echo '</table>';
	}

	/**
	 * One slim bar: logo, mode, coins, guide and the on/off switch, followed by
	 * whatever needs attention.
	 *
	 * @return void
	 */
	private function status_panel() {
		$mode = NoHoldPay_API::get_mode();

		echo '<div class="noholdpay-status"><div class="noholdpay-status-head">';
		echo '<img src="' . esc_url(NOHOLDPAY_LOGO_URL) . '" alt="' . esc_attr__('NoHoldPay', 'noholdpay-non-custodial-crypto-payments') . '" />';
		if ($mode === 'live') {
			echo '<span class="noholdpay-badge is-ok">' . esc_html__('Live', 'noholdpay-non-custodial-crypto-payments') . '</span>';
		} elseif ($mode === 'test') {
			echo '<span class="noholdpay-badge is-warn">' . esc_html__('Test mode', 'noholdpay-non-custodial-crypto-payments') . '</span>';
		}
		$summary = NoHoldPay_Admin::status_summary();
		echo '<span class="noholdpay-summary">' . esc_html($summary) . '</span>';
		echo '<a class="noholdpay-guide" href="' . esc_url(NOHOLDPAY_DOCS_URL . '/docs/plugins#woocommerce') . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Setup guide', 'noholdpay-non-custodial-crypto-payments') . '</a>';
		echo '<label class="noholdpay-enable"><input type="checkbox" name="' . esc_attr($this->get_field_key('enabled')) . '" id="' . esc_attr($this->get_field_key('enabled')) . '" value="1" ' . checked($this->get_option('enabled'), 'yes', false) . ' /> ' . esc_html__('Accept crypto payments', 'noholdpay-non-custodial-crypto-payments') . '</label>';
		echo '</div><ul class="noholdpay-issues">';
		echo NoHoldPay_Admin::status_issues_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built.
		echo '</ul></div>';
	}

	/**
	 * A key or secret. The stored value is never printed into the page, only its
	 * last characters, so it cannot be read off a shared screen or the source.
	 *
	 * @param string $key
	 * @param array  $data
	 * @return string
	 */
	public function generate_noholdpay_secret_html($key, $data) {
		$field_key = $this->get_field_key($key);
		$stored    = (string) $this->get_option($key, '');
		$has_value = ($stored !== '');

		ob_start();
		if ($key === 'webhook_secret') {
			?>
			<tr valign="top">
				<th scope="row" class="titledesc"><?php esc_html_e('Webhook URL', 'noholdpay-non-custodial-crypto-payments'); ?></th>
				<td class="forminp">
					<div class="noholdpay-inline">
						<code id="noholdpay-webhook-url"><?php echo esc_html(self::get_webhook_url()); ?></code>
						<button type="button" class="button" id="noholdpay-copy-url"><?php esc_html_e('Copy', 'noholdpay-non-custodial-crypto-payments'); ?></button>
					</div>
					<p class="description"><?php esc_html_e('Add this to your API key in NoHoldPay, so payment status updates automatically.', 'noholdpay-non-custodial-crypto-payments'); ?></p>
				</td>
			</tr>
			<?php
		}
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label for="<?php echo esc_attr($field_key); ?>"><?php echo esc_html($data['title']); ?></label></th>
			<td class="forminp">
				<div class="noholdpay-secret<?php echo $has_value ? ' has-value' : ''; ?>">
					<?php if ($has_value) : ?>
						<div class="noholdpay-inline noholdpay-secret-saved">
							<code><?php echo esc_html(self::mask_secret($stored)); ?></code>
							<button type="button" class="button noholdpay-secret-replace"><?php esc_html_e('Replace', 'noholdpay-non-custodial-crypto-payments'); ?></button>
							<button type="button" class="button-link noholdpay-secret-remove"><?php esc_html_e('Remove', 'noholdpay-non-custodial-crypto-payments'); ?></button>
						</div>
						<p class="noholdpay-secret-removed" hidden><?php esc_html_e('Removed when you save.', 'noholdpay-non-custodial-crypto-payments'); ?></p>
						<input type="hidden" class="noholdpay-secret-clear" name="<?php echo esc_attr($field_key); ?>_clear" value="0" />
					<?php endif; ?>
					<input type="password" class="input-text regular-input noholdpay-secret-input" name="<?php echo esc_attr($field_key); ?>" id="<?php echo esc_attr($field_key); ?>" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo $has_value ? esc_attr__('Leave blank to keep the saved one', 'noholdpay-non-custodial-crypto-payments') : ''; ?>" />
				</div>
				<p class="description">
					<?php if ($key === 'api_key') : ?>
						<a href="<?php echo esc_url(NOHOLDPAY_API_KEYS_URL); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Create an API key in NoHoldPay', 'noholdpay-non-custodial-crypto-payments'); ?></a>.
					<?php endif; ?>
					<?php echo esc_html($data['description']); ?>
				</p>
				<?php $last = ($key === 'webhook_secret') ? NoHoldPay_Webhook::last_accepted() : 0; ?>
				<?php if ($last > 0) : ?>
					<p class="description">
					<?php
					/* translators: %s: time span, for example 2 hours */
					echo esc_html(sprintf(__('Last order update: %s ago.', 'noholdpay-non-custodial-crypto-payments'), human_time_diff($last)));
					?>
					</p>
				<?php endif; ?>
				<?php if ($key === 'api_key') : ?>
					<p class="noholdpay-inline">
						<button type="button" class="button" id="noholdpay-test"><?php esc_html_e('Test connection', 'noholdpay-non-custodial-crypto-payments'); ?></button>
						<span id="noholdpay-test-result" role="status"></span>
					</p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	/**
	 * @param string $value
	 * @return string The prefix that names the mode, dots, and the last four characters.
	 */
	private static function mask_secret($value) {
		$prefix = preg_match('/^(pk_test_|pk_live_|whsec_)/', $value, $m) ? $m[1] : '';
		// Never reveal the end of something too short to hide the rest.
		$tail = (strlen($value) - strlen($prefix) >= 12) ? substr($value, -4) : '';
		return $prefix . str_repeat("\u{2022}", 8) . $tail;
	}

	/**
	 * Keep the saved key or secret when its field is left blank, since the page
	 * never shows the saved value. Removing one is an explicit choice.
	 *
	 * @param string $key
	 * @param string $value
	 * @return string
	 */
	public function validate_noholdpay_secret_field($key, $value) {
		$value = is_string($value) ? trim(sanitize_text_field(wp_unslash($value))) : '';
		if ($value !== '') {
			return $value;
		}
		$post  = $this->get_post_data();
		$clear = $this->get_field_key($key) . '_clear';
		if (isset($post[$clear]) && $post[$clear] === '1') {
			return '';
		}
		return (string) $this->get_option($key, '');
	}

	/**
	 * @param string $key
	 * @param string $value
	 * @return string
	 */
	public function validate_adjust_percent_field($key, $value) {
		return (string) NoHoldPay_Adjustment::clean_percent(is_string($value) ? wp_unslash($value) : 0);
	}

	/**
	 * @param string $key
	 * @param string $value
	 * @return string
	 */
	public function validate_adjust_fixed_field($key, $value) {
		return (string) NoHoldPay_Adjustment::clean_amount(is_string($value) ? wp_unslash($value) : 0);
	}

	/**
	 * Plain text: this becomes a line name on orders and in emails.
	 *
	 * @param string $key
	 * @param string $value
	 * @return string
	 */
	public function validate_adjust_label_field($key, $value) {
		$value = is_string($value) ? sanitize_text_field(wp_unslash($value)) : '';
		return function_exists('mb_substr') ? mb_substr($value, 0, 100) : substr($value, 0, 100);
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

			// Setup.
			'api_key' => array(
				'title'       => __('API key', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'noholdpay_secret',
				'description' => __('Use pk_test_ for testing and pk_live_ for real payments.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => '',
			),
			'webhook_secret' => array(
				'title'       => __('Signing secret', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'noholdpay_secret',
				'description' => __('NoHoldPay shows this once, when you add the webhook URL.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => '',
			),

			// Checkout.
			'title' => array(
				'title'       => __('Name', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'text',
				'description' => __('Shown at checkout.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => __('Pay with crypto via NoHoldPay', 'noholdpay-non-custodial-crypto-payments'),
			),
			'description' => array(
				'title'       => __('Description', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'textarea',
				'description' => __('Shown when a buyer selects this option. {coins} lists the coins you accept.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => __('Pay with {coins}.', 'noholdpay-non-custodial-crypto-payments'),
			),
			'min_amount' => array(
				'title'             => __('Minimum order total', 'noholdpay-non-custodial-crypto-payments'),
				'type'              => 'number',
				'description'       => __('Hide crypto payments below this total. 0 means no minimum.', 'noholdpay-non-custodial-crypto-payments'),
				'default'           => '0',
				'placeholder'       => '0',
				'custom_attributes' => array('min' => '0', 'step' => 'any'),
			),
			'adjust_title' => array(
				'title'       => __('Discount or fee', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'title',
				'description' => __('Change the price for buyers who pay with crypto. Coin groups can have their own.', 'noholdpay-non-custodial-crypto-payments'),
			),
			'adjust_type' => array(
				'title'   => __('Type', 'noholdpay-non-custodial-crypto-payments'),
				'type'    => 'select',
				'options' => array(
					'none'     => __('None', 'noholdpay-non-custodial-crypto-payments'),
					'discount' => __('Discount', 'noholdpay-non-custodial-crypto-payments'),
					'fee'      => __('Fee', 'noholdpay-non-custodial-crypto-payments'),
				),
				'default' => 'none',
			),
			'adjust_percent' => array(
				'title'             => __('Percentage (%)', 'noholdpay-non-custodial-crypto-payments'),
				'type'              => 'number',
				'default'           => '0',
				'placeholder'       => '0',
				'custom_attributes' => array('min' => '0', 'max' => (string) NoHoldPay_Adjustment::MAX_PERCENT, 'step' => '0.01'),
			),
			'adjust_fixed' => array(
				'title'             => sprintf(
					/* translators: %s: currency symbol */
					__('Fixed amount (%s)', 'noholdpay-non-custodial-crypto-payments'),
					html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8')
				),
				'type'              => 'number',
				'description'       => __('Added to the percentage.', 'noholdpay-non-custodial-crypto-payments'),
				'default'           => '0',
				'placeholder'       => '0',
				'custom_attributes' => array('min' => '0', 'step' => 'any'),
			),
			'adjust_base' => array(
				'title'       => __('Calculate on', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'select',
				'options'     => array(
					'subtotal' => __('Subtotal (before coupons, shipping and tax)', 'noholdpay-non-custodial-crypto-payments'),
					'total'    => __('Total (after coupons, shipping and tax)', 'noholdpay-non-custodial-crypto-payments'),
				),
				'description' => __('What the percentage is based on. Also used in coin groups.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => 'subtotal',
			),
			'adjust_label' => array(
				'title'       => __('Label', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'text',
				'description' => __('Shown in the order total. Leave blank for an automatic label. Groups with their own amounts always use the automatic one.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => '',
			),

			// Coin groups.
			'show_all_coins' => array(
				'title'       => __('Default payment method', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'checkbox',
				'label'       => sprintf(
					/* translators: %s: payment method name, for example Pay with crypto */
					__('Show "%s" at checkout', 'noholdpay-non-custodial-crypto-payments'),
					self::main_method_name()
				),
				'description' => __('Accepts all your coins. Untick to show only your groups.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => 'yes',
			),
			'token_groups' => array(
				'title' => __('Groups', 'noholdpay-non-custodial-crypto-payments'),
				'type'  => 'coin_groups',
			),

			// Orders.
			'status_pending' => array(
				'title'       => __('Waiting for payment', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'select',
				'options'     => self::mark_default($statuses, 'pending'),
				'description' => __('While the buyer is paying.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => 'pending',
			),
			'status_confirmed' => array(
				'title'       => __('Paid', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'select',
				'options'     => self::mark_default($statuses, 'processing'),
				'description' => __('When the payment is confirmed.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => 'processing',
			),
			'status_failed' => array(
				'title'       => __('Expired or cancelled', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'select',
				'options'     => self::mark_default($statuses, 'cancelled'),
				'description' => __('When a payment expires, fails or is cancelled.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => 'cancelled',
			),
			'status_refunded' => array(
				'title'       => __('Refunded', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'select',
				'options'     => self::mark_default($statuses, 'refunded'),
				'description' => __('When you mark the payment as refunded in NoHoldPay.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => 'refunded',
			),
			'resume_email' => array(
				'title'       => __('Payment link email', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'checkbox',
				'label'       => __('Email buyers a link to finish paying', 'noholdpay-non-custodial-crypto-payments'),
				'description' => __('Sent once per order. It must also be on under WooCommerce > Settings > Emails.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => 'yes',
			),

			// Advanced, at the end of the Setup tab.
			'api_url' => array(
				'title'       => __('API address', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'text',
				'description' => __('The address of the NoHoldPay API.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => NoHoldPay_API::DEFAULT_API_URL,
			),
			'webhook_tolerance' => array(
				'title'             => __('Webhook time limit (seconds)', 'noholdpay-non-custodial-crypto-payments'),
				'type'              => 'number',
				'description'       => __('Rejects order updates older than this. Minimum 60. If valid updates are rejected, check your server clock.', 'noholdpay-non-custodial-crypto-payments'),
				'default'           => '300',
				'custom_attributes' => array('min' => '60', 'step' => '1'),
			),
			'debug' => array(
				'title'       => __('Debug log', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'checkbox',
				'label'       => __('Enable debug log', 'noholdpay-non-custodial-crypto-payments'),
				'description' => __('For troubleshooting. Logs are under WooCommerce > Status > Logs.', 'noholdpay-non-custodial-crypto-payments'),
				'default'     => 'no',
			),
		);
	}

	/**
	 * Mark the default choice in a list of order statuses.
	 *
	 * @param array  $statuses
	 * @param string $slug
	 * @return array
	 */
	private static function mark_default($statuses, $slug) {
		if (isset($statuses[$slug])) {
			/* translators: %s: order status name */
			$statuses[$slug] = sprintf(__('%s (default)', 'noholdpay-non-custodial-crypto-payments'), $statuses[$slug]);
		}
		return $statuses;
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
		// like a broken store; the problem is reported in the admin instead,
		// never on the checkout. See NoHoldPay_API::config_problem().
		$min = (float) NoHoldPay_API::get_setting('min_amount', 0);
		if ($min > 0 && function_exists('WC') && WC()->cart) {
			// Judged before this plugin's own discount or fee, so choosing the
			// method can never be what makes it unavailable.
			$total = (float) WC()->cart->get_total('edit') - NoHoldPay_Adjustment::in_cart_total(WC()->cart);
			$total = round($total, wc_get_price_decimals());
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
			wc_add_notice(__('We could not start the crypto payment. Please try again or choose another payment method.', 'noholdpay-non-custodial-crypto-payments'), 'error');
			return array('result' => 'failure');
		}

		$order_id = $order->get_id();
		$currency = $order->get_currency();
		$amount   = wc_format_decimal($order->get_total(), wc_get_price_decimals());

		// Return a buyer to the checkout they already have instead of opening
		// another one. Every submission used to create a payment, and a repeat
		// for the same order reference was deliberately retried under a suffixed
		// reference, so a buyer who came back through the resume link, the My
		// Account order list, or simply pressed pay twice left a trail of live
		// quotes for one order. The merchant then had to read past all of them to
		// see which was real. Reuse also preserves the rate lock: the buyer sees
		// the amount they were originally quoted, not a re-quote at a new rate.
		//
		// Only reused while the quote still stands for THIS order as it is now.
		// The key folds in the gateway, so picking a different coin group opens a
		// checkout for that group's coins, and the amount and currency, so an
		// edited order never sends the buyer to a stale total.
		$reuse_key = self::quote_key($order, $amount, $currency);
		$live_url  = (string) $order->get_meta('_noholdpay_checkout_url');
		$live_exp  = (int) $order->get_meta('_noholdpay_expires_at');
		if (
			$live_url !== ''
			&& $reuse_key !== ''
			&& $order->get_meta('_noholdpay_quote_key') === $reuse_key
			// Small margin so a buyer is never handed a checkout about to expire
			// as they arrive.
			&& $live_exp > (time() + self::REUSE_MIN_REMAINING_SECONDS)
		) {
			NoHoldPay_API::log('info', 'Order ' . $order_id . ': reusing live payment ' . $order->get_meta('_noholdpay_payment_id') . ' instead of creating another.');
			return array(
				'result'   => 'success',
				'redirect' => $live_url,
			);
		}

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
			// The buyer gets a neutral message whoever they are and whatever the
			// debug setting says. The reason goes where the store can act on it:
			// the order, the settings screen and the log.
			$reason = trim($result['code'] . ': ' . wp_strip_all_tags((string) $result['message']), ': ');
			$order->add_order_note(sprintf(
				/* translators: %s: reason reported by NoHoldPay */
				__('Crypto payment could not start. Reason: %s', 'noholdpay-non-custodial-crypto-payments'),
				$reason
			));
			NoHoldPay_API::record_failure($reason);
			wc_add_notice(__('We could not start the crypto payment. Please try again or choose another payment method.', 'noholdpay-non-custodial-crypto-payments'), 'error');
			return array('result' => 'failure');
		}

		$payment = $result['data'];
		NoHoldPay_API::clear_failure();

		$pending_status = NoHoldPay_API::get_setting('status_pending', NOHOLDPAY_DEFAULT_PENDING_STATUS);
		// The note is recorded directly rather than handed to update_status(),
		// which keeps it only on a real status TRANSITION and silently drops it
		// otherwise. Two cases land there: the order is already in the configured
		// awaiting status (the normal case, since WooCommerce creates checkout
		// orders as pending), and a configured status WooCommerce no longer knows,
		// which set_status() coerces back to pending AFTER any comparison we could
		// make. Writing the note unconditionally covers both, so the payment id is
		// always traceable from the order.
		$order->add_order_note(sprintf(
			/* translators: %s: payment id */
			__('Crypto payment started. Payment ID: %s', 'noholdpay-non-custodial-crypto-payments'),
			$payment['id']
		));
		if ($order->get_status() !== $pending_status) {
			$order->update_status($pending_status);
		}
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
		// The hosted checkout for this payment, so a later visit can be sent
		// straight back to it rather than opening a second one.
		$order->update_meta_data('_noholdpay_checkout_url', esc_url_raw((string) $payment['checkout_url']));
		$order->update_meta_data('_noholdpay_quote_key', self::quote_key($order, $amount, $currency));
		// The API reports when this quote stops being payable. Stored as a Unix
		// timestamp so the unpaid-order cleanup can tell an order that is still
		// legitimately waiting on a blockchain from one that is simply abandoned,
		// without the plugin guessing a window per chain. Absent or unparseable
		// leaves the meta unset and the cleanup falls back to the order date.
		if (!empty($payment['expires_at'])) {
			$expires_ts = strtotime((string) $payment['expires_at']);
			if ($expires_ts) {
				$order->update_meta_data('_noholdpay_expires_at', (string) $expires_ts);
			}
		}
		$order->save();

		NoHoldPay_API::log('info', 'Created payment ' . $payment['id'] . ' for order ' . $order_id . ' (' . $amount . ' ' . $currency . ').');

		self::maybe_send_resume_email($order);

		return array(
			'result'   => 'success',
			'redirect' => $payment['checkout_url'],
		);
	}

	/**
	 * Identity of the quote a stored checkout URL belongs to.
	 *
	 * Reusing a checkout is only safe while it still represents this order as it
	 * stands, so the key folds in everything a change of which would make the old
	 * checkout wrong: the gateway (each coin group offers its own coins), and the
	 * amount and currency.
	 *
	 * @param WC_Order $order
	 * @param string   $amount
	 * @param string   $currency
	 * @return string
	 */
	protected static function quote_key($order, $amount, $currency) {
		return sha1(implode('|', array(
			(string) $order->get_payment_method(),
			(string) $amount,
			(string) $currency,
		)));
	}

	/**
	 * Email the buyer a link they can use to come back and finish paying.
	 *
	 * Sent at most once per order. The link is WooCommerce's pay-for-order URL,
	 * which asks this gateway for a fresh quote when it is clicked, so a single
	 * email keeps working for as long as the order is payable and re-sending on
	 * every checkout attempt would only be noise. Failure is never allowed to
	 * break the redirect to the checkout: the buyer is mid-payment.
	 *
	 * @param WC_Order $order
	 * @return void
	 */
	protected static function maybe_send_resume_email($order) {
		if (NoHoldPay_API::get_setting('resume_email', 'yes') !== 'yes') {
			return;
		}
		if ($order->get_meta('_noholdpay_resume_email_sent') === 'yes') {
			return;
		}
		if (!$order->get_billing_email()) {
			return;
		}

		// Claim the slot before sending. A send that throws must not leave the
		// order eligible for an email on every later checkout attempt.
		$order->update_meta_data('_noholdpay_resume_email_sent', 'yes');
		$order->save();

		try {
			// Instantiating the mailer is what registers the email class, and
			// therefore the action below.
			if (function_exists('WC')) {
				WC()->mailer();
			}
			do_action('noholdpay_awaiting_payment_notification', $order->get_id(), $order);
		} catch (Exception $e) {
			NoHoldPay_API::log('warn', 'Resume-payment email failed for order ' . $order->get_id() . ': ' . $e->getMessage());
		}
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
			<th scope="row" class="titledesc"><?php echo esc_html__('Your groups', 'noholdpay-non-custodial-crypto-payments'); ?></th>
			<td class="forminp">
				<input type="hidden" id="noholdpay-token-groups" name="<?php echo esc_attr($field_key); ?>" value="<?php echo esc_attr($value); ?>" />
				<div id="noholdpay-groups"></div>
				<p><button type="button" id="noholdpay-add-group" class="button button-secondary"><?php echo esc_html__('Add group', 'noholdpay-non-custodial-crypto-payments'); ?></button></p>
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
