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

	public static function init() {
		add_action('wp_ajax_noholdpay_coins', array(__CLASS__, 'ajax_coins'));
		add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
		add_action('admin_init', array(__CLASS__, 'maybe_refresh_payable_snapshot'));
		add_action('admin_notices', array(__CLASS__, 'config_problem_notice'));
	}

	/**
	 * Warn across the admin while the gateway is enabled but cannot take a
	 * payment. Deliberately not dismissible: every crypto order placed in this
	 * state fails, and the notice clears itself the moment the cause is fixed.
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
		$problem = NoHoldPay_API::config_problem();
		if ($problem === '') {
			return;
		}
		// The settings screen renders its own inline copy of this.
		if (self::is_gateway_settings_screen()) {
			return;
		}

		$settings_url = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . NOHOLDPAY_GATEWAY_ID);

		echo '<div class="notice notice-error"><p><strong>';
		echo esc_html__('NoHoldPay: crypto payments cannot be taken yet.', 'noholdpay-non-custodial-crypto-payments');
		echo '</strong><br />';
		echo esc_html($problem . ' ' . NoHoldPay_API::config_problem_fix());
		echo '<br />';
		echo esc_html__('The payment methods still appear at checkout, and every order placed with them will fail until this is fixed.', 'noholdpay-non-custodial-crypto-payments');
		echo ' <a href="' . esc_url($settings_url) . '">';
		echo esc_html__('Open NoHoldPay settings', 'noholdpay-non-custodial-crypto-payments');
		echo '</a></p></div>';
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
	 * Enqueue the group builder only on the NoHoldPay gateway settings screen.
	 *
	 * @param string $hook
	 * @return void
	 */
	public static function enqueue($hook) {
		if (!self::is_gateway_settings_screen()) {
			return;
		}

		wp_enqueue_style(
			'noholdpay-group-builder',
			NOHOLDPAY_PLUGIN_URL . 'assets/css/noholdpay-group-builder.css',
			array(),
			NOHOLDPAY_VERSION
		);

		wp_enqueue_script(
			'noholdpay-group-builder',
			NOHOLDPAY_PLUGIN_URL . 'assets/js/noholdpay-group-builder.js',
			array('jquery'),
			NOHOLDPAY_VERSION,
			true
		);

		wp_localize_script('noholdpay-group-builder', 'noholdpayBuilder', array(
			'ajaxUrl' => admin_url('admin-ajax.php'),
			'nonce'   => wp_create_nonce('noholdpay_admin'),
			'i18n'    => array(
				'loading'     => __('Loading coins...', 'noholdpay-non-custodial-crypto-payments'),
				'coinsError'  => __('Could not load coins. Enter a valid API key and Save, then reload this page.', 'noholdpay-non-custodial-crypto-payments'),
				'search'      => __('Search coins by name, symbol, or network', 'noholdpay-non-custodial-crypto-payments'),
				'name'        => __('Group name', 'noholdpay-non-custodial-crypto-payments'),
				'desc'        => __('Description (optional)', 'noholdpay-non-custodial-crypto-payments'),
				'image'       => __('Group logo URL (optional)', 'noholdpay-non-custodial-crypto-payments'),
				'imageHint'   => __('Use a full URL or a store path starting with a slash, for example /wp-content/uploads/monero.svg', 'noholdpay-non-custodial-crypto-payments'),
				'def'         => __('Default coin', 'noholdpay-non-custodial-crypto-payments'),
				'defRestricted' => __('Restricted groups open on the first coin NoHoldPay lists, not this one.', 'noholdpay-non-custodial-crypto-payments'),
				'defaultNone' => __('First selected coin', 'noholdpay-non-custodial-crypto-payments'),
				'enabled'     => __('Enabled', 'noholdpay-non-custodial-crypto-payments'),
				'restrict'    => __('Restrict to these coins', 'noholdpay-non-custodial-crypto-payments'),
				'savedCoins'  => __('Saved coins', 'noholdpay-non-custodial-crypto-payments'),
				'coinsHeading' => __('Coins in this group', 'noholdpay-non-custodial-crypto-payments'),
				'selected'    => __('selected', 'noholdpay-non-custodial-crypto-payments'),
				'noMatch'     => __('No coins match your search.', 'noholdpay-non-custodial-crypto-payments'),
				'group'       => __('Group', 'noholdpay-non-custodial-crypto-payments'),
				'untitled'    => __('Untitled group', 'noholdpay-non-custodial-crypto-payments'),
				'addGroup'    => __('Add coin group', 'noholdpay-non-custodial-crypto-payments'),
				'noGroups'    => __('No coin groups yet. Add one to show it as its own payment method at checkout.', 'noholdpay-non-custodial-crypto-payments'),
				'remove'      => __('Remove', 'noholdpay-non-custodial-crypto-payments'),
				'moveUp'      => __('Move up', 'noholdpay-non-custodial-crypto-payments'),
				'moveDown'    => __('Move down', 'noholdpay-non-custodial-crypto-payments'),
				'stable'      => __('stable', 'noholdpay-non-custodial-crypto-payments'),
				/* translators: %s: comma-separated group names */
				'noCoins'     => __('These coin groups have no coins and will not be saved: %s. Save anyway?', 'noholdpay-non-custodial-crypto-payments'),
			),
		));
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

		if (!$tokens) {
			wp_send_json(array(
				'tokens'  => array(),
				'noCoins' => self::no_wallets_message(),
			));
		}

		wp_send_json(array('tokens' => $tokens));
	}

	/**
	 * The message shown when the API answers successfully but the key has no
	 * coin behind it.
	 *
	 * @return string
	 */
	private static function no_wallets_message() {
		if (NoHoldPay_API::get_mode() === 'test') {
			return __('This API key is valid but has no test wallet behind it, so there are no coins to choose from. Add a wallet on a testnet chain under Crypto Wallets in the NoHoldPay dashboard, then reload this page.', 'noholdpay-non-custodial-crypto-payments');
		}
		return __('This API key is valid but has no wallet behind it, so there are no coins to choose from. Add a wallet under Crypto Wallets in the NoHoldPay dashboard, then reload this page.', 'noholdpay-non-custodial-crypto-payments');
	}

}
