<?php
/**
 * Admin glue: the coin-group builder assets and the AJAX endpoints that back it
 * (the coin catalogue from GET /api/v1/chains and a live connection test).
 */

if (!defined('ABSPATH')) {
	exit;
}

class NoHoldPay_Admin {

	public static function init() {
		add_action('wp_ajax_noholdpay_coins', array(__CLASS__, 'ajax_coins'));
		add_action('wp_ajax_noholdpay_test', array(__CLASS__, 'ajax_test'));
		add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
	}

	/**
	 * Enqueue the group builder only on the NoHoldPay gateway settings screen.
	 *
	 * @param string $hook
	 * @return void
	 */
	public static function enqueue($hook) {
		// Read-only screen check to decide whether to enqueue the builder assets;
		// no form data is processed here, so no nonce is required. Inputs are still
		// unslashed + sanitized before comparison.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$page    = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
		$tab     = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : '';
		$section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ($page !== 'wc-settings' || $tab !== 'checkout' || $section !== NOHOLDPAY_GATEWAY_ID) {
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

		wp_send_json(array('tokens' => $tokens));
	}

	/**
	 * AJAX: live connection test.
	 *
	 * @return void
	 */
	public static function ajax_test() {
		check_ajax_referer('noholdpay_admin', 'nonce');
		if (!current_user_can('manage_woocommerce')) {
			wp_send_json(array('error' => __('You do not have permission.', 'noholdpay-non-custodial-crypto-payments')));
		}

		$key = isset($_POST['api_key']) ? sanitize_text_field(wp_unslash($_POST['api_key'])) : '';
		$url = isset($_POST['api_url']) ? esc_url_raw(wp_unslash($_POST['api_url'])) : '';
		if ($key === '') {
			wp_send_json(array('error' => __('An API key is required.', 'noholdpay-non-custodial-crypto-payments')));
		}
		NoHoldPay_API::set_override($key, $url);

		$result = NoHoldPay_API::test_connection();
		$mode = NoHoldPay_API::get_mode();

		if ($result['ok']) {
			wp_send_json(array(
				'success' => sprintf(
					/* translators: %s: mode */
					__('Connection OK. Key is valid for %s.', 'noholdpay-non-custodial-crypto-payments'),
					$mode
				),
				'mode' => $mode,
			));
		}

		wp_send_json(array('error' => sprintf('(%s) %s', $result['code'], $result['message'])));
	}
}
