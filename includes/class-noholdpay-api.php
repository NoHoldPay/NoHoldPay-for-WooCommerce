<?php
/**
 * NoHoldPay Merchant API client + webhook verification.
 *
 * Thin, never-throwing client that returns a normalised envelope so callers
 * branch on `ok` and a stable `code`, never on message text. Reads the shared
 * configuration from the base gateway's WooCommerce settings.
 */

if (!defined('ABSPATH')) {
	exit;
}

class NoHoldPay_API {

	const DEFAULT_API_URL   = 'https://api.noholdpay.com';
	const WEBHOOK_TOLERANCE = 300;
	const HTTP_TIMEOUT      = 30;

	/**
	 * Optional per-request credential override, used by the admin test/coins AJAX
	 * so the merchant can verify a typed (unsaved) key. @var array|null
	 */
	private static $override = null;

	/**
	 * @param string $key
	 * @param string $url
	 * @return void
	 */
	public static function set_override($key, $url) {
		self::$override = array('key' => trim((string) $key), 'url' => trim((string) $url));
	}

	/**
	 * The base gateway settings array (holds every shared option).
	 *
	 * @return array
	 */
	public static function settings() {
		$settings = get_option('woocommerce_' . NOHOLDPAY_GATEWAY_ID . '_settings', array());
		return is_array($settings) ? $settings : array();
	}

	/**
	 * @param string $key
	 * @param mixed  $fallback
	 * @return mixed
	 */
	public static function get_setting($key, $fallback = '') {
		$s = self::settings();
		return isset($s[$key]) ? $s[$key] : $fallback;
	}

	public static function get_api_url() {
		if (self::$override !== null && self::$override['url'] !== '') {
			return rtrim(self::$override['url'], '/');
		}
		$url = trim((string) self::get_setting('api_url', ''));
		if ($url === '') {
			$url = self::DEFAULT_API_URL;
		}
		return rtrim($url, '/');
	}

	public static function get_api_key() {
		if (self::$override !== null && self::$override['key'] !== '') {
			return self::$override['key'];
		}
		return trim((string) self::get_setting('api_key', ''));
	}

	public static function get_webhook_secret() {
		return trim((string) self::get_setting('webhook_secret', ''));
	}

	/**
	 * The key prefix fixes the mode: pk_test_ -> test, pk_live_ -> live.
	 *
	 * @return string test|live|unknown
	 */
	public static function get_mode() {
		$key = self::get_api_key();
		if (strpos($key, 'pk_test_') === 0) {
			return 'test';
		}
		if (strpos($key, 'pk_live_') === 0) {
			return 'live';
		}
		return 'unknown';
	}

	/**
	 * Webhook timestamp tolerance in seconds (default 300, floor 60). Widening it
	 * reduces replay protection; syncing the server clock (NTP) is preferred.
	 *
	 * @return int
	 */
	public static function get_webhook_tolerance() {
		$configured = (int) self::get_setting('webhook_tolerance', self::WEBHOOK_TOLERANCE);
		if ($configured < 60) {
			return self::WEBHOOK_TOLERANCE;
		}
		return $configured;
	}

	/**
	 * Is $url a public http(s) URL the hosted checkout can redirect back to?
	 *
	 * The Merchant API rejects success_url / cancel_url whose host is localhost,
	 * a *.local / reserved-TLD name, or a private/loopback IP (it would 422 the
	 * whole create-payment call). A store on a local or private host (e.g. a
	 * LocalWP site at http://localhost:PORT or mystore.local) must therefore omit
	 * these optional URLs rather than send a value the API refuses. Mirrors the
	 * backend's public-host policy client-side; the backend stays authoritative.
	 *
	 * @param string $url
	 * @return bool
	 */
	public static function is_public_url($url) {
		$url = trim((string) $url);
		if ($url === '') {
			return false;
		}
		$parts = wp_parse_url($url);
		if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
			return false;
		}
		$scheme = strtolower($parts['scheme']);
		if ($scheme !== 'http' && $scheme !== 'https') {
			return false;
		}
		// parse_url keeps the brackets on an IPv6 literal host; strip them.
		$host = trim(strtolower($parts['host']), '[]');
		if ($host === 'localhost') {
			return false;
		}
		foreach (array('.local', '.localhost', '.test', '.example', '.invalid') as $suffix) {
			if (substr($host, -strlen($suffix)) === $suffix) {
				return false;
			}
		}
		if (filter_var($host, FILTER_VALIDATE_IP)) {
			// Public only when NOT in a private or reserved (loopback/link-local) range.
			return (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
		}
		// A public callback host is a dotted FQDN; a bare hostname (a Docker
		// service name, an intranet box) is treated as non-public.
		return strpos($host, '.') !== false;
	}

	/**
	 * Cap a string to $max BYTES without splitting a multibyte character.
	 *
	 * The Merchant API measures the payment description in bytes, so a
	 * character cap is the wrong tool: a store name written in a multibyte
	 * script (Japanese, Cyrillic, Greek) is 2-3 bytes per character and can
	 * pass a character cap while still being rejected. An over-long
	 * description fails the whole create-payment call, so cap before sending.
	 *
	 * @param string $s
	 * @param int    $max
	 * @return string
	 */
	public static function cap_bytes($s, $max) {
		$s = (string) $s;
		if (strlen($s) <= $max) {
			return $s;
		}
		if (function_exists('mb_strcut')) {
			return trim(mb_strcut($s, 0, $max, 'UTF-8'));
		}
		$cut = substr($s, 0, $max);
		// Drop any trailing continuation bytes (10xxxxxx), then the lead byte
		// (11xxxxxx) they belonged to, so the tail is never half a character.
		while ($cut !== '' && (ord($cut[strlen($cut) - 1]) & 0xC0) === 0x80) {
			$cut = substr($cut, 0, -1);
		}
		if ($cut !== '' && (ord($cut[strlen($cut) - 1]) & 0xC0) === 0xC0) {
			$cut = substr($cut, 0, -1);
		}
		return trim($cut);
	}

	/**
	 * The buyer's public IP address, or '' when there is no usable one.
	 *
	 * The store creates the payment from its own server, so without this the
	 * API records the STORE's IP as the payer IP for every order.
	 *
	 * Only a public, routable address is sent. A LAN or loopback address
	 * identifies nobody and the API discards it on read anyway, so there is no
	 * reason to transmit it. Carrier-grade NAT ranges, which real mobile
	 * buyers arrive on, are deliberately still sent.
	 *
	 * NOTE ON TRUST: WooCommerce derives this from X-Real-IP / X-Forwarded-For
	 * before falling back to the connection address, and does not check that
	 * the request actually came through a proxy. On a store that is not behind
	 * one, a buyer can therefore choose the value reported here. It is
	 * attribution data, the same value WooCommerce already stores on the order,
	 * and must never be treated as an authenticated fact. Use the
	 * noholdpay_buyer_ip filter to override the source on an unusual setup, or
	 * return an empty string to send nothing.
	 *
	 * @return string
	 */
	public static function buyer_ip() {
		$ip = '';
		if (class_exists('WC_Geolocation')) {
			// Honours the store's own proxy configuration.
			$ip = (string) WC_Geolocation::get_ip_address();
		}
		if ($ip === '' && isset($_SERVER['REMOTE_ADDR'])) {
			$ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']));
		}

		/**
		 * Filter the buyer IP reported with the payment.
		 *
		 * @param string $ip The address WooCommerce resolved, possibly empty.
		 */
		$ip = (string) apply_filters('noholdpay_buyer_ip', $ip);

		// Validate AFTER the filter: the API rejects a customer_ip that does
		// not parse, which would fail the whole create-payment call.
		if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
			return '';
		}

		return $ip;
	}

	// ---------------------------------------------------------------------
	// Payable-coin snapshot
	//
	// An API key with no wallet behind it cannot start a payment: the API
	// answers the create call with a validation error, which the buyer sees
	// only after filling in checkout and clicking Place Order. The coin
	// catalogue (GET /chains) is scoped to the key and comes back empty in
	// exactly that state, so a remembered count lets every surface name the
	// fault instead of leaving the merchant to guess at a generic failure.
	// Refreshed from admin context only, so no checkout request ever waits on
	// this call.
	// ---------------------------------------------------------------------

	const PAYABLE_SNAPSHOT_OPTION  = 'noholdpay_payable_snapshot';
	const PAYABLE_SNAPSHOT_TTL     = 21600;  // 6h: refresh when an admin page loads.
	const PAYABLE_SNAPSHOT_MAX_AGE = 604800; // 7d: past this the count is not trusted.
	const PAYABLE_SNAPSHOT_TIMEOUT = 8;
	const PAYABLE_REFRESH_LOCK     = 'noholdpay_payable_check';
	const PAYABLE_RETRY_BACKOFF    = 900;    // 15m between attempts that answered nothing.

	/**
	 * Credentials the snapshot was taken with. A changed key or base URL
	 * invalidates it: the previous key's coin count says nothing about a new one.
	 *
	 * @return string
	 */
	private static function credentials_fingerprint() {
		return md5(self::get_api_key() . '|' . self::get_api_url());
	}

	/**
	 * @return array|null The snapshot, or null when there is no usable one.
	 */
	public static function get_payable_snapshot() {
		$snap = get_option(self::PAYABLE_SNAPSHOT_OPTION);
		if (!is_array($snap) || !isset($snap['fingerprint'], $snap['coins'], $snap['checked'])) {
			return null;
		}
		if ($snap['fingerprint'] !== self::credentials_fingerprint()) {
			return null;
		}
		return $snap;
	}

	/**
	 * Read the coin catalogue and remember how many coins this key can be paid
	 * in. Admin context only.
	 *
	 * @return int|null The coin count, or null when the catalogue could not be read.
	 */
	public static function refresh_payable_snapshot() {
		// Claim the attempt BEFORE the call. A failed read writes no snapshot,
		// so without this an unreachable API would make every single admin page
		// load wait on another request that is going to fail the same way, and
		// two concurrent page loads would both call out.
		set_transient(self::PAYABLE_REFRESH_LOCK, 1, self::PAYABLE_RETRY_BACKOFF);

		$result = self::get_chains(self::PAYABLE_SNAPSHOT_TIMEOUT);
		if (!$result['ok'] || !is_array($result['data'])) {
			return null;
		}

		$coins   = 0;
		$symbols = array();
		foreach ($result['data'] as $chain) {
			if (!empty($chain['coins']) && is_array($chain['coins'])) {
				$coins  += count($chain['coins']);
				$symbols = array_merge($symbols, array_column($chain['coins'], 'symbol'));
			}
		}

		self::remember_payable_coins($coins, $symbols);

		return (int) $coins;
	}

	/**
	 * Store how many coins the current key can be paid in, and which.
	 *
	 * @param int   $coins
	 * @param array $symbols Repeats are fine: one coin can be on several chains.
	 * @return void
	 */
	public static function remember_payable_coins($coins, $symbols) {
		update_option(self::PAYABLE_SNAPSHOT_OPTION, array(
			'fingerprint' => self::credentials_fingerprint(),
			'coins'       => (int) $coins,
			'symbols'     => array_values(array_unique(array_filter($symbols, 'is_string'))),
			'checked'     => time(),
		), false);
	}

	/**
	 * Refresh the snapshot when it is missing or stale. Called from admin
	 * screens, never from the checkout path.
	 *
	 * @return void
	 */
	public static function maybe_refresh_payable_snapshot() {
		if (self::get_api_key() === '') {
			return;
		}
		// An attempt was made recently, whether or not it produced an answer.
		if (get_transient(self::PAYABLE_REFRESH_LOCK)) {
			return;
		}
		$snap = self::get_payable_snapshot();
		// One from before the symbols were stored is refreshed straight away.
		if (is_array($snap) && isset($snap['symbols']) && (time() - (int) $snap['checked']) < self::PAYABLE_SNAPSHOT_TTL) {
			return;
		}
		self::refresh_payable_snapshot();
	}

	/**
	 * False only when a SUCCESSFUL catalogue read said this key has no coin it
	 * can be paid in. Every uncertain state (never checked, credentials
	 * changed, API unreachable, snapshot too old to trust) returns true, so an
	 * outage or a stale record can never raise a false alarm.
	 *
	 * This does NOT gate whether the payment methods are offered. A method
	 * that quietly disappears tells the merchant nothing; the methods stay on
	 * the checkout and this drives the warnings that name the problem instead.
	 *
	 * @return bool
	 */
	public static function has_payable_coins() {
		$snap = self::get_payable_snapshot();

		if ($snap === null) {
			$payable = true;
		} elseif ((time() - (int) $snap['checked']) > self::PAYABLE_SNAPSHOT_MAX_AGE) {
			$payable = true;
		} else {
			$payable = ((int) $snap['coins']) > 0;
		}

		/**
		 * Filter whether this API key is believed to have a payable coin.
		 *
		 * Drives the "no wallet configured" warnings. Return true to silence
		 * them on a setup where the catalogue reads empty for a reason of your
		 * own.
		 *
		 * @param bool       $payable Whether a payable coin is believed to exist.
		 * @param array|null $snap    The stored catalogue snapshot, or null.
		 */
		return (bool) apply_filters('noholdpay_has_payable_coins', $payable, $snap);
	}

	/**
	 * What is wrong with the setup and what it means, or '' when nothing is known
	 * to be wrong. Plain text.
	 *
	 * For the settings screen and the admin notice only. Never shown at checkout,
	 * where it would tell buyers about the store's setup.
	 *
	 * @return string
	 */
	public static function config_problem() {
		switch (self::config_problem_code()) {
			case 'no_key':
				return __('Add your API key to start accepting crypto payments.', 'noholdpay-non-custodial-crypto-payments');
			case 'no_wallet':
				return (self::get_mode() === 'test')
					? __('Add a test wallet in NoHoldPay to try a payment.', 'noholdpay-non-custodial-crypto-payments')
					: __('Add a wallet in NoHoldPay to start accepting crypto payments.', 'noholdpay-non-custodial-crypto-payments');
			case 'no_secret':
				return __('Add your signing secret. Without it, payment status will not update automatically.', 'noholdpay-non-custodial-crypto-payments');
		}
		return '';
	}

	/** Option holding why the last crypto payment could not start. */
	const FAILURE_OPTION = 'noholdpay_last_failure';

	/**
	 * @param string $reason
	 * @return void
	 */
	public static function record_failure($reason) {
		update_option(self::FAILURE_OPTION, array('time' => time(), 'reason' => (string) $reason), false);
	}

	/**
	 * A payment started, so the last failure no longer needs attention.
	 *
	 * @return void
	 */
	public static function clear_failure() {
		if (get_option(self::FAILURE_OPTION)) {
			delete_option(self::FAILURE_OPTION);
		}
	}

	/**
	 * @return array{time: int, reason: string}|null
	 */
	public static function last_failure() {
		$saved = get_option(self::FAILURE_OPTION);
		return (is_array($saved) && isset($saved['time'], $saved['reason'])) ? $saved : null;
	}

	/**
	 * Which configuration fault there is, worst first.
	 *
	 * no_key and no_wallet stop a payment from being created. no_secret is
	 * quieter and costs more: the buyer can pay, every webhook is rejected, and
	 * the order is never marked paid.
	 *
	 * @return string no_key|no_wallet|no_secret, or '' when nothing is wrong.
	 */
	public static function config_problem_code() {
		if (self::get_api_key() === '') {
			return 'no_key';
		}
		if (!self::has_payable_coins()) {
			return 'no_wallet';
		}
		if (self::get_webhook_secret() === '') {
			return 'no_secret';
		}
		return '';
	}

	// ---------------------------------------------------------------------
	// API calls
	// ---------------------------------------------------------------------

	public static function create_payment(array $payload) {
		return self::request('POST', '/api/v1/payments', $payload);
	}

	public static function get_payment($id) {
		return self::request('GET', '/api/v1/payments/' . rawurlencode($id));
	}

	/**
	 * @param int $timeout Optional override in seconds (0 = the default).
	 * @return array
	 */
	public static function get_chains($timeout = 0) {
		return self::request('GET', '/api/v1/chains', null, $timeout);
	}

	/**
	 * Perform an HTTP request against the Merchant API with the Bearer key.
	 * Returns a normalised envelope: ok, status, data, meta, code, message, raw.
	 *
	 * @param string     $method
	 * @param string     $path
	 * @param array|null $body
	 * @param int        $timeout Seconds; 0 uses HTTP_TIMEOUT.
	 * @return array
	 */
	public static function request($method, $path, $body = null, $timeout = 0) {
		$result = array(
			'ok'      => false,
			'status'  => 0,
			'data'    => null,
			'meta'    => null,
			'code'    => '',
			'message' => '',
			'raw'     => '',
		);

		$key = self::get_api_key();
		if ($key === '') {
			$result['code'] = 'NO_API_KEY';
			$result['message'] = 'NoHoldPay API key is not configured.';
			return $result;
		}

		$args = array(
			'method'  => $method,
			'timeout' => ((int) $timeout > 0) ? (int) $timeout : self::HTTP_TIMEOUT,
			'headers' => array(
				'Authorization' => 'Bearer ' . $key,
				'Accept'        => 'application/json',
				'User-Agent'    => 'noholdpay-non-custodial-crypto-payments/' . NOHOLDPAY_VERSION,
			),
			'sslverify' => true,
		);

		if ($body !== null) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body'] = wp_json_encode($body);
		}

		$response = wp_remote_request(self::get_api_url() . $path, $args);

		if (is_wp_error($response)) {
			$result['code'] = 'TRANSPORT_ERROR';
			$result['message'] = 'Could not reach NoHoldPay: ' . $response->get_error_message();
			self::log('error', $method . ' ' . $path . ' transport error: ' . $response->get_error_message());
			return $result;
		}

		$status = (int) wp_remote_retrieve_response_code($response);
		$raw = (string) wp_remote_retrieve_body($response);
		$result['status'] = $status;
		$result['raw'] = $raw;

		$decoded = json_decode($raw, true);

		if ($status >= 200 && $status < 300) {
			$result['ok'] = true;
			$result['data'] = (is_array($decoded) && isset($decoded['data'])) ? $decoded['data'] : $decoded;
			$result['meta'] = (is_array($decoded) && isset($decoded['meta'])) ? $decoded['meta'] : null;
			return $result;
		}

		if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
			$result['code'] = isset($decoded['error']['code']) ? $decoded['error']['code'] : 'API_ERROR';
			$result['message'] = isset($decoded['error']['message']) ? $decoded['error']['message'] : 'NoHoldPay returned an error.';
		} else {
			$result['code'] = 'API_ERROR';
			$result['message'] = 'NoHoldPay returned HTTP ' . $status . '.';
		}

		self::log('warn', $method . ' ' . $path . ' -> ' . $status . ' ' . $result['code'] . ' ' . $result['message']);
		return $result;
	}

	// ---------------------------------------------------------------------
	// Webhook verification
	// ---------------------------------------------------------------------

	public static function verify_webhook($raw_body, $signature_header, $secret) {
		return self::webhook_failure_reason($raw_body, $signature_header, $secret) === '';
	}

	/**
	 * Return '' when the webhook verifies, else a short machine-readable reason:
	 *   no_secret | no_signature_header | empty_body | malformed_header |
	 *   timestamp_skew:<seconds>s | signature_mismatch:bodylen=<n>
	 *
	 * @return string
	 */
	public static function webhook_failure_reason($raw_body, $signature_header, $secret) {
		if ($secret === '') {
			return 'no_secret';
		}
		if ($signature_header === '') {
			return 'no_signature_header';
		}
		if ($raw_body === '') {
			return 'empty_body';
		}

		$parsed = self::parse_signature_header($signature_header);
		$t = $parsed['t'];
		$signatures = $parsed['v1'];

		if ($t === null || !ctype_digit((string) $t) || !$signatures) {
			return 'malformed_header';
		}

		$skew = abs(time() - (int) $t);
		if ($skew > self::get_webhook_tolerance()) {
			return 'timestamp_skew:' . $skew . 's';
		}

		$expected = hash_hmac('sha256', $t . '.' . $raw_body, $secret);

		foreach ($signatures as $candidate) {
			$candidate = strtolower(trim($candidate));
			if ($candidate !== '' && hash_equals($expected, $candidate)) {
				return '';
			}
		}

		return 'signature_mismatch:bodylen=' . strlen($raw_body);
	}

	/**
	 * Tolerant parser for the signature header. Handles both `t=..,v1=a,v1=b`
	 * and `t=..,v1=a,b` shapes for multi-secret rotation.
	 *
	 * @param string $header
	 * @return array{t: ?string, v1: array}
	 */
	private static function parse_signature_header($header) {
		$t = null;
		$sigs = array();
		$last_key = null;

		foreach (explode(',', $header) as $part) {
			$part = trim($part);
			if ($part === '') {
				continue;
			}
			if (strpos($part, '=') !== false) {
				list($k, $v) = explode('=', $part, 2);
				$k = trim($k);
				$v = trim($v);
				if ($k === 't') {
					$t = $v;
					$last_key = 't';
				} elseif ($k === 'v1') {
					$sigs[] = $v;
					$last_key = 'v1';
				} else {
					$last_key = $k;
				}
			} elseif ($last_key === 'v1') {
				$sigs[] = $part;
			}
		}

		return array('t' => $t, 'v1' => $sigs);
	}

	// ---------------------------------------------------------------------
	// Logging
	// ---------------------------------------------------------------------

	/**
	 * Write to the WooCommerce logs (source "noholdpay"). INFO/DEBUG only when
	 * debug logging is enabled; ERROR/WARN always write.
	 *
	 * @param string $level
	 * @param string $message
	 * @return void
	 */
	public static function log($level, $message) {
		$level = strtolower($level);
		$debug = (self::get_setting('debug', 'no') === 'yes');

		if ($level !== 'error' && $level !== 'warning' && $level !== 'warn' && !$debug) {
			return;
		}
		if (!function_exists('wc_get_logger')) {
			return;
		}

		$logger = wc_get_logger();
		$wc_level = ($level === 'warn') ? 'warning' : $level;
		if (!in_array($wc_level, array('emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'), true)) {
			$wc_level = 'info';
		}
		$logger->log($wc_level, $message, array('source' => 'noholdpay'));
	}
}
