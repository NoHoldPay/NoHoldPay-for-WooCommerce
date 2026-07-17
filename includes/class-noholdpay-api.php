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

	// ---------------------------------------------------------------------
	// API calls
	// ---------------------------------------------------------------------

	public static function create_payment(array $payload) {
		return self::request('POST', '/api/v1/payments', $payload);
	}

	public static function get_payment($id) {
		return self::request('GET', '/api/v1/payments/' . rawurlencode($id));
	}

	public static function get_chains() {
		return self::request('GET', '/api/v1/chains');
	}

	public static function test_connection() {
		return self::request('GET', '/api/v1/payments?per_page=1');
	}

	/**
	 * Perform an HTTP request against the Merchant API with the Bearer key.
	 * Returns a normalised envelope: ok, status, data, meta, code, message, raw.
	 *
	 * @param string     $method
	 * @param string     $path
	 * @param array|null $body
	 * @return array
	 */
	public static function request($method, $path, $body = null) {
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
			'timeout' => self::HTTP_TIMEOUT,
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
