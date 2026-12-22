<?php
/**
 * Admin glue: the coin-group builder assets, the AJAX endpoint that feeds it the
 * coin catalogue, and the periodic refresh of the payable-coin snapshot that
 * decides whether the payment methods can appear at checkout.
 */

if (!defined('ABSPATH')) {
	exit;
}

class NoHoldPay_Admin {

	/** User meta: the problem whose notice this admin dismissed. */
	const DISMISSED_META = 'noholdpay_dismissed_notice';

	public static function init() {
		add_action('wp_ajax_noholdpay_coins', array(__CLASS__, 'ajax_coins'));
		add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
		add_action('admin_init', array(__CLASS__, 'maybe_refresh_payable_snapshot'));
		add_action('admin_notices', array(__CLASS__, 'config_problem_notice'));
		add_action('wp_ajax_noholdpay_dismiss_notice', array(__CLASS__, 'ajax_dismiss_notice'));
	}

	/**
	 * Warn across the admin while the gateway is enabled but cannot take a
	 * payment, or cannot learn that one arrived. Each admin can dismiss it.
	 * That covers only the problem it was showing: a different one, or the same
	 * one returning after a fix, is shown again. The settings screen always
	 * lists the problem.
	 *
	 * @return void
	 */
	public static function config_problem_notice() {
		if (!current_user_can('manage_woocommerce')) {
			return;
		}
		// The gateway has to be switched on for this to cost anyone an order.
		if (NoHoldPay_API::get_setting('enabled', 'no') !== 'yes') {
			return;
		}
		$code      = NoHoldPay_API::config_problem_code();
		$dismissed = (string) get_user_meta(get_current_user_id(), self::DISMISSED_META, true);
		if ($code === '') {
			// Fixed, so if it ever comes back it is news again.
			if ($dismissed !== '') {
				delete_user_meta(get_current_user_id(), self::DISMISSED_META);
			}
			return;
		}
		if ($dismissed === $code) {
			return;
		}
		// The settings screen shows this in its own status bar.
		if (self::is_gateway_settings_screen()) {
			return;
		}

		$settings_url = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . NOHOLDPAY_GATEWAY_ID);

		echo '<div class="notice notice-error is-dismissible" id="noholdpay-notice"><p><strong>NoHoldPay:</strong> ' . esc_html(NoHoldPay_API::config_problem());
		echo ' <a href="' . esc_url($settings_url) . '">' . esc_html__('Open settings', 'noholdpay-non-custodial-crypto-payments') . '</a></p></div>';

		// WordPress adds the dismiss button but only hides the notice until the
		// next page, so remember it as well.
		wp_add_inline_script('common', sprintf(
			'jQuery(function($){$("#noholdpay-notice").on("click",".notice-dismiss",function(){$.post(%1$s,%2$s);});});',
			wp_json_encode(admin_url('admin-ajax.php')),
			wp_json_encode(array(
				'action' => 'noholdpay_dismiss_notice',
				'nonce'  => wp_create_nonce('noholdpay_dismiss_notice'),
				'code'   => $code,
			))
		));
	}

	/**
	 * AJAX: hide the current problem's notice for this admin.
	 *
	 * @return void
	 */
	public static function ajax_dismiss_notice() {
		check_ajax_referer('noholdpay_dismiss_notice', 'nonce');
		$code = isset($_POST['code']) ? sanitize_key(wp_unslash($_POST['code'])) : '';
		if (!current_user_can('manage_woocommerce') || !in_array($code, array('no_key', 'no_wallet', 'no_secret'), true)) {
			wp_send_json_error(null, 403);
		}
		update_user_meta(get_current_user_id(), self::DISMISSED_META, $code);
		wp_send_json_success();
	}

	/**
	 * Is the current request the NoHoldPay gateway settings screen?
	 *
	 * @return bool
	 */
	private static function is_gateway_settings_screen() {
		// Read-only screen check, no form data is processed here.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$page    = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
		$tab     = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : '';
		$section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return ($page === 'wc-settings' && $tab === 'checkout' && $section === NOHOLDPAY_GATEWAY_ID);
	}

	/**
	 * Keep the payable-coin snapshot that gates checkout availability fresh.
	 * Runs on admin page loads only (never on a buyer's request) and does
	 * nothing until the snapshot is stale, so it costs at most one API call
	 * every few hours.
	 *
	 * @return void
	 */
	public static function maybe_refresh_payable_snapshot() {
		// admin_init also runs for any logged-in customer who lands on a
		// wp-admin page, and for admin-ajax; neither should trigger an
		// outbound API call.
		if (wp_doing_ajax() || wp_doing_cron() || !current_user_can('manage_woocommerce')) {
			return;
		}
		NoHoldPay_API::maybe_refresh_payable_snapshot();
	}

	/**
	 * Enqueue the settings screen's assets, only on that screen.
	 *
	 * @param string $hook
	 * @return void
	 */
	public static function enqueue($hook) {
		if (!self::is_gateway_settings_screen()) {
			return;
		}

		// The media library, for choosing a group logo.
		wp_enqueue_media();

		wp_enqueue_style(
			'noholdpay-settings',
			NOHOLDPAY_PLUGIN_URL . 'assets/css/noholdpay-settings.css',
			array(),
			NOHOLDPAY_VERSION
		);
		wp_enqueue_style(
			'noholdpay-group-builder',
			NOHOLDPAY_PLUGIN_URL . 'assets/css/noholdpay-group-builder.css',
			array('noholdpay-settings'),
			NOHOLDPAY_VERSION
		);

		wp_enqueue_script(
			'noholdpay-settings',
			NOHOLDPAY_PLUGIN_URL . 'assets/js/noholdpay-settings.js',
			array('jquery'),
			NOHOLDPAY_VERSION,
			true
		);
		wp_localize_script('noholdpay-settings', 'noholdpaySettings', array(
			'price' => array(
				'symbol'    => html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8'),
				'format'    => html_entity_decode(get_woocommerce_price_format(), ENT_QUOTES, 'UTF-8'),
				'decimals'  => wc_get_price_decimals(),
				'separator' => wc_get_price_decimal_separator(),
			),
			'i18n'  => array(
				'copied'      => __('Copied', 'noholdpay-non-custodial-crypto-payments'),
				'copy'        => __('Copy', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: %s: amounts, for example 5% or 5% + €1.00 */
				'off'         => __('%s off', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: %s: amounts, for example 5% or 5% + €1.00 */
				'fee'         => __('%s fee', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: 1: example subtotal, 2: discount amount */
				'subtotalOff' => __('Example: for a subtotal of %1$s, the discount is %2$s', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: 1: example subtotal, 2: fee amount */
				'subtotalFee' => __('Example: for a subtotal of %1$s, the fee is %2$s', 'noholdpay-non-custodial-crypto-payments'),
				// Finishes the two sentences above to match how prices are entered.
				'subtotalTax' => !wc_tax_enabled() ? '.' : (wc_prices_include_tax()
					? __(', including tax.', 'noholdpay-non-custodial-crypto-payments')
					: __(', before tax.', 'noholdpay-non-custodial-crypto-payments')),
				/* translators: 1: example total, 2: amount the buyer pays instead */
				'total'       => __('Example: for a total of %1$s, the buyer pays %2$s.', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: %s: amount the discount is calculated on */
				'exampleSkip' => __('This discount is too large for %s, so it would not be used.', 'noholdpay-non-custodial-crypto-payments'),
				'exampleNone' => __('Enter a percentage, a fixed amount, or both.', 'noholdpay-non-custodial-crypto-payments'),
				'feeNote'     => __('Check your local rules before charging a payment fee.', 'noholdpay-non-custodial-crypto-payments'),
			),
		));

		wp_enqueue_script(
			'noholdpay-group-builder',
			NOHOLDPAY_PLUGIN_URL . 'assets/js/noholdpay-group-builder.js',
			array('jquery', 'noholdpay-settings'),
			NOHOLDPAY_VERSION,
			true
		);

		wp_localize_script('noholdpay-group-builder', 'noholdpayBuilder', array(
			'ajaxUrl' => admin_url('admin-ajax.php'),
			'nonce'   => wp_create_nonce('noholdpay_admin'),
			'markUrl' => NOHOLDPAY_MARK_URL,
			'coinsFirst' => NoHoldPay_Coins::FIRST,
			'coinsNamed' => NoHoldPay_Coins::NAMED,
			'i18n'    => array(
				'loading'       => __('Loading coins...', 'noholdpay-non-custodial-crypto-payments'),
				'coinsError'    => __('Could not load coins. Check your API key on the Setup tab.', 'noholdpay-non-custodial-crypto-payments'),
				'search'        => __('Search coins', 'noholdpay-non-custodial-crypto-payments'),
				'name'          => __('Name', 'noholdpay-non-custodial-crypto-payments'),
				'nameHint'      => __('For example, Stablecoins', 'noholdpay-non-custodial-crypto-payments'),
				'desc' => __('Description', 'noholdpay-non-custodial-crypto-payments'),
				'descHint' => __('{coins} lists the coins in this group.', 'noholdpay-non-custodial-crypto-payments'),
				'descDefault' => __('Pay with {coins}.', 'noholdpay-non-custodial-crypto-payments'),
				'image' => __('Logo', 'noholdpay-non-custodial-crypto-payments'),
				'imageChoose' => __('Choose image', 'noholdpay-non-custodial-crypto-payments'),
				'imageUrl' => __('Use a link', 'noholdpay-non-custodial-crypto-payments'),
				'imageReset' => __('Use the NoHoldPay logo', 'noholdpay-non-custodial-crypto-payments'),
				'imageBad' => __('This image could not be loaded.', 'noholdpay-non-custodial-crypto-payments'),
				'imageTitle' => __('Choose a group logo', 'noholdpay-non-custodial-crypto-payments'),
				'imageUse' => __('Use this image', 'noholdpay-non-custodial-crypto-payments'),
				'def' => __('Default coin', 'noholdpay-non-custodial-crypto-payments'),
				'defHint' => __('Selected when the NoHoldPay page opens.', 'noholdpay-non-custodial-crypto-payments'),
				'defaultNone' => __('Automatic', 'noholdpay-non-custodial-crypto-payments'),
				'enabled'       => __('Enabled', 'noholdpay-non-custodial-crypto-payments'),
				'switching' => __('Let buyers switch to other coins on the NoHoldPay page', 'noholdpay-non-custodial-crypto-payments'),
				'preview' => __('Buyers see this at checkout', 'noholdpay-non-custodial-crypto-payments'),
				'previewOff' => __('Hidden from buyers. Tick Enabled to show it:', 'noholdpay-non-custodial-crypto-payments'),
				'pickStable' => __('Select stablecoins', 'noholdpay-non-custodial-crypto-payments'),
				'clear' => __('Clear', 'noholdpay-non-custodial-crypto-payments'),
				'missing' => __('Not available', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: 1: coin symbol, 2: network name */
				'coinOn' => __('%1$s (%2$s)', 'noholdpay-non-custodial-crypto-payments'),
				'crypto' => __('crypto', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: 1: coin symbols, for example BTC, ETH, 2: the last coin symbol */
				'coinsOr' => __('%1$s or %2$s', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: 1: coin symbols, 2: always 1 */
				'coinsMoreOne' => __('%1$s and %2$s other coin', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: 1: coin symbols, for example BTC, ETH, LTC, 2: how many more, for example 4 or 30+ */
				'coinsMore' => __('%1$s and %2$s other coins', 'noholdpay-non-custodial-crypto-payments'),
				'savedCoins'    => __('Saved coins', 'noholdpay-non-custodial-crypto-payments'),
				'coinsHeading'  => __('Coins', 'noholdpay-non-custodial-crypto-payments'),
				'selected'      => __('selected', 'noholdpay-non-custodial-crypto-payments'),
				'coinOne'       => __('1 coin', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: %d: number of coins */
				'coinMany'      => __('%d coins', 'noholdpay-non-custodial-crypto-payments'),
				'coinNone'      => __('No coins yet', 'noholdpay-non-custodial-crypto-payments'),
				'noMatch'       => __('No coins match your search.', 'noholdpay-non-custodial-crypto-payments'),
				'untitled'      => __('Untitled group', 'noholdpay-non-custodial-crypto-payments'),
				'noGroups'      => __('No groups yet.', 'noholdpay-non-custodial-crypto-payments'),
				'edit'          => __('Edit', 'noholdpay-non-custodial-crypto-payments'),
				'close'         => __('Close', 'noholdpay-non-custodial-crypto-payments'),
				'remove'        => __('Remove group', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: %s: group name */
				'removeConfirm' => __('Remove "%s"? This takes effect when you save.', 'noholdpay-non-custodial-crypto-payments'),
				'moveUp'        => __('Move up', 'noholdpay-non-custodial-crypto-payments'),
				'moveDown'      => __('Move down', 'noholdpay-non-custodial-crypto-payments'),
				'adjust'        => __('Discount or fee', 'noholdpay-non-custodial-crypto-payments'),
				'adjustDefault' => __('Same as the default payment method', 'noholdpay-non-custodial-crypto-payments'),
				'adjustNone'    => __('None', 'noholdpay-non-custodial-crypto-payments'),
				'adjustOff'     => __('Own discount', 'noholdpay-non-custodial-crypto-payments'),
				'adjustFee'     => __('Own fee', 'noholdpay-non-custodial-crypto-payments'),
				'percent'       => __('Percentage (%)', 'noholdpay-non-custodial-crypto-payments'),
				'fixed'         => __('Fixed amount', 'noholdpay-non-custodial-crypto-payments'),
				'adjustSwitch'  => __('Buyers can switch to another coin and keep this price.', 'noholdpay-non-custodial-crypto-payments'),
				'adjustLock' => __('Only allow these coins', 'noholdpay-non-custodial-crypto-payments'),
				'testing'       => __('Testing...', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: %d: number of coins */
				'testOk'        => __('Connected. Coins ready: %d.', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: %d: number of coins */
				'testOkUnsaved' => __('This key works. Coins ready: %d. Save to use it.', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: %s: comma-separated group names */
				'noCoins'       => __('These groups have no coins and will not be saved: %s. Continue?', 'noholdpay-non-custodial-crypto-payments'),
			),
		));
	}

	/**
	 * The short summary in the status bar, '' until the connection is checked.
	 *
	 * @return string
	 */
	public static function status_summary() {
		$snap = (NoHoldPay_API::get_api_key() !== '') ? NoHoldPay_API::get_payable_snapshot() : null;
		if ($snap === null || (int) $snap['coins'] <= 0) {
			return '';
		}
		return sprintf(
			/* translators: %d: number of coins */
			_n('%d coin ready', '%d coins ready', (int) $snap['coins'], 'noholdpay-non-custodial-crypto-payments'),
			(int) $snap['coins']
		);
	}

	/**
	 * Only what needs attention. Empty when everything is in order, so a working
	 * store sees no list at all.
	 *
	 * @return array[] text, state (bad|warn), fix (field id to go to, or '')
	 */
	public static function status_issues() {
		$issues = array();
		$code   = NoHoldPay_API::config_problem_code();
		$fields = array(
			'no_key'    => 'woocommerce_noholdpay_api_key',
			'no_secret' => 'woocommerce_noholdpay_webhook_secret',
		);

		if ($code !== '') {
			$issues[] = array(
				'text'  => NoHoldPay_API::config_problem(),
				'state' => 'bad',
				'fix'   => isset($fields[$code]) ? $fields[$code] : '',
			);
		}
		if ($code !== 'no_key' && NoHoldPay_API::get_payable_snapshot() === null) {
			$issues[] = array(
				'text'  => __('The API key is not checked yet.', 'noholdpay-non-custodial-crypto-payments'),
				'state' => 'warn',
				'fix'   => 'noholdpay-test',
			);
		}
		// Without a secret every update is refused, and that is already said.
		if ($code === '') {
			$issues = array_merge($issues, self::webhook_issues());
		}

		$failure = NoHoldPay_API::last_failure();
		if ($failure) {
			$issues[] = array(
				'text'  => sprintf(
					/* translators: 1: time span, for example 5 minutes, 2: reason */
					__('A payment could not start %1$s ago. Reason: %2$s', 'noholdpay-non-custodial-crypto-payments'),
					human_time_diff((int) $failure['time']),
					$failure['reason']
				),
				'state' => 'warn',
				'fix'   => '',
			);
		}

		return $issues;
	}

	/**
	 * @return array[]
	 */
	private static function webhook_issues() {
		$rejected = NoHoldPay_Webhook::last_rejected();
		if ($rejected['time'] > NoHoldPay_Webhook::last_accepted()) {
			$is_clock = ($rejected['reason'] === 'timestamp_skew');
			return array(array(
				'text'  => $is_clock
					? __('The last order update was rejected. Check your server clock.', 'noholdpay-non-custodial-crypto-payments')
					: __('The last order update was rejected. Check the signing secret.', 'noholdpay-non-custodial-crypto-payments'),
				'state' => 'bad',
				'fix'   => $is_clock ? '' : 'woocommerce_noholdpay_webhook_secret',
			));
		}
		if (!NoHoldPay_API::is_public_url(NoHoldPay_Gateway::get_webhook_url())) {
			return array(array(
				'text'  => __('This site is not public, so payment status will not update automatically.', 'noholdpay-non-custodial-crypto-payments'),
				'state' => 'warn',
				'fix'   => '',
			));
		}
		return array();
	}

	/**
	 * The issues as list items, shared by the page and Test connection.
	 *
	 * @return string Escaped HTML.
	 */
	public static function status_issues_html() {
		$html = '';
		foreach (self::status_issues() as $issue) {
			$html .= '<li class="is-' . esc_attr($issue['state']) . '"><span>' . esc_html($issue['text']) . '</span>';
			if ($issue['fix'] !== '') {
				$html .= ' <button type="button" class="button-link" data-fix="' . esc_attr($issue['fix']) . '">' . esc_html__('Fix', 'noholdpay-non-custodial-crypto-payments') . '</button>';
			}
			$html .= '</li>';
		}
		return $html;
	}

	/**
	 * AJAX: the flattened CHAIN:SYMBOL coin catalogue for the builder.
	 *
	 * @return void
	 */
	public static function ajax_coins() {
		check_ajax_referer('noholdpay_admin', 'nonce');
		if (!current_user_can('manage_woocommerce')) {
			wp_send_json(array('error' => __('You do not have permission.', 'noholdpay-non-custodial-crypto-payments')));
		}

		$key = isset($_POST['api_key']) ? sanitize_text_field(wp_unslash($_POST['api_key'])) : '';
		$url = isset($_POST['api_url']) ? esc_url_raw(wp_unslash($_POST['api_url'])) : '';
		// The status panel describes the saved settings, so only refresh it when
		// those are what is being tested.
		$is_saved = (($key === '' || $key === NoHoldPay_API::get_api_key()) && untrailingslashit($url) === NoHoldPay_API::get_api_url());
		NoHoldPay_API::set_override($key, $url);

		$result = NoHoldPay_API::get_chains();
		if (!$result['ok'] || !is_array($result['data'])) {
			wp_send_json(array('error' => sprintf('(%s) %s', $result['code'], $result['message'])));
		}

		// A successful read with no coins is not a failed read: the key is
		// valid and the account simply has no wallet on it yet. Saying "enter a
		// valid API key" here sends the merchant to debug the wrong thing.
		$tokens = array();
		foreach ($result['data'] as $chain) {
			if (empty($chain['id']) || empty($chain['coins']) || !is_array($chain['coins'])) {
				continue;
			}
			foreach ($chain['coins'] as $coin) {
				if (empty($coin['symbol'])) {
					continue;
				}
				$tokens[] = array(
					'value'      => $chain['id'] . ':' . $coin['symbol'],
					'chain'      => $chain['id'],
					'chain_name' => isset($chain['name']) ? $chain['name'] : $chain['id'],
					'symbol'     => $coin['symbol'],
					'name'       => isset($coin['name']) ? $coin['name'] : $coin['symbol'],
					'stable'     => !empty($coin['is_stablecoin']),
					'icon'       => NoHoldPay_Icons::icon_url($coin['symbol']),
				);
			}
		}

		$status = null;
		if ($is_saved) {
			NoHoldPay_API::remember_payable_coins(count($tokens), array_column($tokens, 'symbol'));
			$status = array('summary' => self::status_summary(), 'issues' => self::status_issues_html());
		}

		if (!$tokens) {
			wp_send_json(array(
				'status'  => $status,
				'tokens'  => array(),
				'noCoins' => self::no_wallets_message(),
			));
		}

		wp_send_json(array('status' => $status, 'tokens' => $tokens));
	}

	/**
	 * The message shown when the API answers successfully but the key has no
	 * coin behind it.
	 *
	 * @return string
	 */
	private static function no_wallets_message() {
		if (NoHoldPay_API::get_mode() === 'test') {
			return __('No test wallet found. Add one under Wallets in NoHoldPay, then use Test connection.', 'noholdpay-non-custodial-crypto-payments');
		}
		return __('No wallet found. Add one under Wallets in NoHoldPay, then use Test connection.', 'noholdpay-non-custodial-crypto-payments');
	}

}
