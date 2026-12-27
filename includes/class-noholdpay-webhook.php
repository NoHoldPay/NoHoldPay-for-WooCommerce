<?php
/**
 * Signed webhook (IPN) endpoint that advances WooCommerce orders.
 *
 * REST: POST /wp-json/noholdpay/v1/webhook. Public but HMAC-verified. Mirrors the
 * OpenCart plugin's hardening: verify-with-reason, delivery de-duplication, an
 * independent amount/currency/order re-verification before marking paid, a
 * per-order lock, and a settled-order demotion guard.
 */

if (!defined('ABSPATH')) {
	exit;
}

class NoHoldPay_Webhook {

	/**
	 * Create the webhook de-duplication table. Idempotent (dbDelta), safe to call
	 * on activation and on version upgrades.
	 *
	 * @return void
	 */
	public static function install_table() {
		global $wpdb;
		$table = $wpdb->prefix . 'noholdpay_webhook_delivery';
		$charset_collate = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta("CREATE TABLE $table (
			delivery_id VARCHAR(191) NOT NULL,
			event VARCHAR(64) NOT NULL DEFAULT '',
			order_id BIGINT(20) NOT NULL DEFAULT 0,
			date_added DATETIME NOT NULL,
			PRIMARY KEY  (delivery_id)
		) $charset_collate;");
	}

	/**
	 * Ensure the de-duplication table exists after a plugin update that did not
	 * re-run the activation hook (for example an in-place upload over an active
	 * plugin). A no-op once the stored schema version matches the plugin version.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if (get_option('noholdpay_db_version') === NOHOLDPAY_VERSION) {
			return;
		}
		self::install_table();
		update_option('noholdpay_db_version', NOHOLDPAY_VERSION);
	}

	/** Option holding the last signed webhook that was turned away. */
	const REJECTED_OPTION = 'noholdpay_webhook_rejected';

	/** At most one write a minute: the endpoint is public. */
	const REJECTED_INTERVAL = 60;

	/**
	 * When the last webhook was accepted, for the settings screen.
	 *
	 * @return int Unix time, 0 when there has been none.
	 */
	public static function last_accepted() {
		global $wpdb;
		$table = esc_sql($wpdb->prefix . 'noholdpay_webhook_delivery');
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier from $wpdb->prefix + fixed suffix; no values. Settings screen only.
		$date = $wpdb->get_var("SELECT MAX(date_added) FROM `{$table}`");
		return $date ? (int) strtotime($date . ' UTC') : 0;
	}

	/**
	 * The last webhook that was turned away, for the settings screen.
	 *
	 * @return array{time: int, reason: string}
	 */
	public static function last_rejected() {
		$saved = get_option(self::REJECTED_OPTION);
		return array(
			'time'   => (is_array($saved) && isset($saved['time'])) ? (int) $saved['time'] : 0,
			'reason' => (is_array($saved) && isset($saved['reason'])) ? (string) $saved['reason'] : '',
		);
	}

	/**
	 * Only the kind of failure is kept, never anything from the request.
	 *
	 * @param string $reason
	 * @return void
	 */
	private static function record_rejected($reason) {
		$last = self::last_rejected();
		if (time() - $last['time'] < self::REJECTED_INTERVAL) {
			return;
		}
		$kind = strtok($reason, ':');
		update_option(self::REJECTED_OPTION, array('time' => time(), 'reason' => (string) $kind), false);
	}

	public static function init() {
		add_action('rest_api_init', function () {
			register_rest_route('noholdpay/v1', '/webhook', array(
				'methods'             => 'POST',
				'callback'            => array(__CLASS__, 'handle'),
				'permission_callback' => '__return_true',
			));
			// A plain GET is a health/build check.
			register_rest_route('noholdpay/v1', '/webhook', array(
				'methods'             => 'GET',
				'callback'            => function () {
					return new WP_REST_Response('NoHoldPay webhook endpoint alive (build: reason-in-body).', 200);
				},
				'permission_callback' => '__return_true',
			));
		});
	}

	/**
	 * Read one string off the decoded webhook body.
	 *
	 * Values from the wire are concatenated into log lines and bound into
	 * queries. A JSON null or array reaching a string cast raises a conversion
	 * notice on PHP 8 instead of simply reading as absent, so anything that is
	 * not a scalar is treated as missing.
	 *
	 * @param array  $arr
	 * @param string $key
	 * @return string
	 */
	private static function wire_string($arr, $key) {
		if (!isset($arr[$key]) || !is_scalar($arr[$key])) {
			return '';
		}
		return (string) $arr[$key];
	}

	/**
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response
	 */
	public static function handle($request) {
		$raw = $request->get_body();

		if (strlen($raw) > 262144) {
			return new WP_REST_Response('payload too large', 400);
		}

		$signature = (string) $request->get_header('x-webhook-signature');
		$secret = NoHoldPay_API::get_webhook_secret();

		if ($secret === '') {
			NoHoldPay_API::log('error', 'Webhook received but no signing secret is configured.');
			return new WP_REST_Response('webhook secret not configured', 500);
		}

		$reason = NoHoldPay_API::webhook_failure_reason($raw, $signature, $secret);
		if ($reason !== '') {
			$detail = 'signature header ' . ($signature === '' ? 'MISSING' : 'present') . ', body ' . strlen($raw) . ' bytes';
			NoHoldPay_API::log('warn', 'Webhook rejected (' . $reason . '); ' . $detail . '.');
			// Without a signature header it is a stray visitor, not a webhook.
			if ($signature !== '') {
				self::record_rejected($reason);
			}
			// Reason first so it survives snippet truncation in the dashboard.
			return new WP_REST_Response($reason . ' (invalid signature)', 401);
		}

		$body = json_decode($raw, true);
		if (!is_array($body)) {
			return new WP_REST_Response('invalid body', 400);
		}

		$event       = self::wire_string($body, 'event');
		$delivery_id = self::wire_string($body, 'id');
		$data        = (isset($body['data']) && is_array($body['data'])) ? $body['data'] : array();
		$order_ref   = self::wire_string($data, 'order_id');
		$status      = self::wire_string($data, 'status');

		if ($order_ref === '') {
			NoHoldPay_API::log('info', 'Webhook ' . $event . ' (' . $delivery_id . ') has no order_id; ignoring.');
			return new WP_REST_Response('ignored', 200);
		}

		$order_id = (int) $order_ref; // WC order id is the leading integer of order_ref.

		// Fast path: retried deliveries are handled once.
		if (self::delivery_processed($delivery_id)) {
			NoHoldPay_API::log('info', 'Duplicate webhook delivery ' . $delivery_id . ' for order ' . $order_id . '; already processed.');
			return new WP_REST_Response('duplicate', 200);
		}

		// The event must concern a payment this store created for this order,
		// whatever its status. The order reference alone is not enough: it is
		// matched on its leading integer, so a payment belonging to another
		// store sharing the same API key, or to another gateway's order with
		// the same number, would otherwise drive this order - marking it paid,
		// or cancelling it. Checked before the re-verification below so a
		// foreign event never costs a network call either.
		//
		// This reads the order outside the per-order lock, which the checkout
		// request that writes the id does not hold either. The only event that
		// can lose that race is the awaiting one for a replacement payment,
		// which carries no information this plugin acts on; by the time a
		// buyer can pay, the id is long written. Do not "fix" it by trusting
		// an unknown payment id.
		$payment_ref = self::wire_string($data, 'payment_id');
		$probe = wc_get_order($order_id);
		if ($probe && !self::payment_belongs_to_order($probe, $payment_ref)) {
			NoHoldPay_API::log('error', 'Webhook ' . $event . ' names payment ' . $payment_ref . ' which was not created for order ' . $order_id . '; ignoring.');
			// A foreign payment reporting itself confirmed is the one worth
			// recording on the order: it is the event that would have
			// fulfilled it. The rest are logged only, so a misconfiguration
			// cannot bury the order in notes.
			if ($status === 'confirmed') {
				$probe->add_order_note(sprintf(
					/* translators: %s: payment id */
					__('Ignored a payment that does not belong to this order. Check if another store uses the same API key. Payment ID: %s', 'noholdpay-non-custodial-crypto-payments'),
					$payment_ref
				));
			}
			self::record_delivery($delivery_id, $event, $order_id);
			return new WP_REST_Response('payment not for this order', 200);
		}

		// Run the independent re-verification (a network call) OUTSIDE the lock.
		$verdict = '';
		if ($status === 'confirmed') {
			if (!$probe) {
				NoHoldPay_API::log('warn', 'Webhook ' . $event . ' for unknown order ' . $order_id . ' (ref ' . $order_ref . ').');
				return new WP_REST_Response('unknown order', 200);
			}
			$verdict = self::verify_confirmed_payment($probe, $data);
		}

		// Serialize per-order processing so concurrent/duplicate deliveries cannot
		// race the dedup check and double-fulfil.
		if (!self::acquire_lock($order_id)) {
			NoHoldPay_API::log('warn', 'Order ' . $order_id . ' webhook lock busy; asking for retry.');
			return new WP_REST_Response('busy, retry', 503);
		}

		$http = 200;
		$msg  = 'ok';

		$order = wc_get_order($order_id);

		if (!$order) {
			NoHoldPay_API::log('warn', 'Webhook ' . $event . ' for unknown order ' . $order_id . ' (ref ' . $order_ref . ').');
			$msg = 'unknown order';
		} elseif (self::delivery_processed($delivery_id)) {
			NoHoldPay_API::log('info', 'Duplicate webhook delivery ' . $delivery_id . ' for order ' . $order_id . '; already processed.');
			$msg = 'duplicate';
		} else {
			if (self::apply_status($order, $event, $status, $data, $verdict)) {
				self::record_delivery($delivery_id, $event, $order_id);
			} else {
				$http = 503;
				$msg  = 'verification pending, retry';
			}
		}

		self::release_lock($order_id);
		return new WP_REST_Response($msg, $http);
	}

	/**
	 * Map a payment status to a WooCommerce order status and apply it, guarding
	 * against stale/out-of-order events that arrive after the order has settled.
	 *
	 * @return bool True when handled; false on a transient re-verification failure
	 *              (do not record; answer non-2xx so NoHoldPay retries).
	 */
	private static function apply_status($order, $event, $status, $data, $verdict) {
		$order_id = $order->get_id();

		$paid      = NoHoldPay_API::get_setting('status_confirmed', 'processing');
		// Fallback must stay identical to the one the gateway uses when it creates
		// the checkout, or a store that never saved its settings would have its
		// orders opened in one status and advanced into another.
		$pending   = NoHoldPay_API::get_setting('status_pending', 'pending');
		$failed    = NoHoldPay_API::get_setting('status_failed', 'cancelled');
		$refunded  = NoHoldPay_API::get_setting('status_refunded', 'refunded');

		$target = '';
		switch ($status) {
			case 'confirmed':
				$target = $paid;
				break;
			case 'underpaid':
				$target = $pending;
				break;
			case 'expired_underpaid':
				$target = $failed;
				break;
			case 'refunded':
				$target = $refunded;
				break;
			case 'refund_requested':
				$target = $order->get_status(); // note only
				break;
			case 'cancelled':
			case 'expired':
			case 'expired_reorged':
			case 'failed':
				$target = $failed;
				break;
			case 'pending':
			case 'awaiting_payment':
			case 'payment_detected':
			case 'confirming':
				$target = $pending;
				break;
			default:
				NoHoldPay_API::log('info', 'Webhook ' . $event . ' status "' . $status . '" for order ' . $order_id . ' has no mapping; ignoring.');
				return true;
		}

		$current = $order->get_status();

		// A settled order (paid or refunded) must never be silently demoted by a
		// negative or stale event. Only confirmed -> refunded is a legal onward
		// move; anything else is recorded as a note at the current status.
		//
		// The configured Refunded status alone does not prove a refund: a store may
		// use one status for refunded and for expired or waiting orders, and a late
		// payment for such an order must still mark it paid. The paid date tells the
		// two apart. It also covers a paid order that has since moved on to a status
		// WooCommerce does not count as paid, such as a custom "shipped" one.
		$unpaid   = in_array($current, array('pending', 'on-hold', 'failed', 'cancelled', 'checkout-draft', $pending, $failed), true);
		$was_paid = (bool) $order->get_date_paid();
		$settled  = ($order->is_paid() || $current === $paid || $current === 'refunded'
			|| ($current === $refunded ? ($was_paid || !$unpaid) : ($was_paid && !$unpaid)));
		if ($settled) {
			$is_refund_onward = ($status === 'refunded' && $current !== $refunded);
			if (!$is_refund_onward) {
				$order->add_order_note(self::build_comment($status, $data));
				NoHoldPay_API::log('warn', 'Settled order ' . $order_id . ' received "' . $status . '"; status kept at ' . $current . ', recorded a note.');
				return true;
			}
		}

		// Commit inventory as soon as the payment is visible on-chain, BEFORE the
		// idempotency return below: detected, confirming and underpaid all map to
		// the awaiting status the order is already in, so they leave through it.
		//
		// Under the default Pending payment status WooCommerce protects stock only
		// with the temporary checkout reservation, which expires after the store's
		// Hold stock window (60 minutes by default) and is never renewed. A crypto
		// payment routinely outlives that: the buyer has the whole checkout window
		// to send, and confirmations add more time on top - six Bitcoin blocks is
		// about an hour by itself. Once the reservation lapses the item can be sold
		// to someone else, and the eventual payment_complete reduces stock below
		// zero. Reducing here is what the On hold status does at checkout time,
		// deferred to the point where there is real evidence of payment.
		//
		// Safe to run repeatedly: wc_maybe_reduce_stock_levels checks the order's
		// own stock-reduced flag, so the later payment_complete does not reduce a
		// second time, a store configured to use On hold has already reduced and
		// this no-ops, and a cancellation restores it through the matching
		// wc_maybe_increase_stock_levels guard.
		//
		// A confirmation counts only once it is verified. One that is refused below
		// leaves the order cancelled, and nothing would give the stock back.
		if (function_exists('wc_maybe_reduce_stock_levels')
			&& (in_array($status, array('payment_detected', 'confirming', 'underpaid'), true)
				|| ($status === 'confirmed' && $verdict === 'ok'))) {
			wc_maybe_reduce_stock_levels($order_id);
		}

		// Idempotency: repeated deliveries that map to the current status make no
		// status change. They are still worth recording, though: detected,
		// confirming and underpaid all map to the same pending status the order
		// is already in, so returning silently would hide the entire
		// pre-confirmation trail - including an underpayment - from the
		// merchant. Only the two events that merely restate the note written
		// when the checkout was created are skipped.
		if ($target === $current && $status !== 'refund_requested') {
			if ($status !== 'pending' && $status !== 'awaiting_payment') {
				$order->add_order_note(self::build_comment($status, $data));
			}
			NoHoldPay_API::log('info', 'Order ' . $order_id . ' already at status ' . $current . ' for "' . $status . '"; recorded a note, no status change.');
			return true;
		}

		// Second, independent verification before fulfilment.
		if ($status === 'confirmed' && $target === $paid) {
			// Only ever rendered into a note, so keep a placeholder rather than
			// an empty tail when the event carried no id.
			$payment_ref = self::wire_string($data, 'payment_id');
			if ($payment_ref === '') {
				$payment_ref = '?';
			}

			if ($verdict === 'transient') {
				NoHoldPay_API::log('warn', 'Order ' . $order_id . ': confirmed webhook could not be re-verified yet; will retry.');
				return false;
			}
			if ($verdict === 'config') {
				$order->add_order_note(sprintf(
					/* translators: %s: payment id */
					__('This order was not marked paid, because the payment could not be verified. Check your API key. Payment ID: %s', 'noholdpay-non-custodial-crypto-payments'),
					$payment_ref
				));
				NoHoldPay_API::log('error', 'Order ' . $order_id . ': confirmed webhook could not be re-verified; NOT fulfilled, manual review required.');
				return true;
			}
			if ($verdict !== 'ok') {
				$order->add_order_note(sprintf(
					/* translators: %s: payment id */
					__('This order was not marked paid, because the payment details do not match it. Payment ID: %s', 'noholdpay-non-custodial-crypto-payments'),
					$payment_ref
				));
				NoHoldPay_API::log('error', 'Order ' . $order_id . ': confirmed webhook FAILED re-verification (' . $verdict . '); NOT fulfilled.');
				return true;
			}

			// Verified: mark paid via payment_complete so WooCommerce runs its
			// paid-order side effects. Use the on-chain hash as the transaction id
			// (falls back to the payment id) so it is not overwritten; the payment
			// id is already stored in order meta. payment_complete() sets
			// processing/completed by cart type, so honour an explicit paid-status
			// choice that differs.
			$txid = !empty($data['tx_hash']) ? $data['tx_hash'] : (isset($data['payment_id']) ? $data['payment_id'] : '');
			$order->payment_complete($txid);
			$order->add_order_note(self::build_comment($status, $data));
			if ($order->get_status() !== $paid) {
				$order->update_status($paid, self::build_comment($status, $data));
			}
			// WooCommerce sets the paid date only for its own statuses. With custom
			// ones it can stay empty, and the check above relies on it.
			if (!$order->get_date_paid()) {
				$order->set_date_paid(time());
				$order->save();
			}
			NoHoldPay_API::log('info', 'Order ' . $order_id . ' marked paid from event ' . $event . '.');
			return true;
		}

		if ($status === 'refund_requested') {
			$order->add_order_note(self::build_comment($status, $data));
			return true;
		}

		$order->update_status($target, self::build_comment($status, $data));
		NoHoldPay_API::log('info', 'Order ' . $order_id . ' -> status ' . $target . ' from event ' . $event . ' (' . $status . ').');
		return true;
	}

	/**
	 * Is this payment one this store created for this order?
	 *
	 * Orders placed from version 1.2.0 onwards carry the full list of payment
	 * ids created for them (an order-reference conflict spawns a second
	 * payment, and the buyer may still pay the first, so the latest id alone
	 * is not enough). Orders placed before that carry no list; for those the
	 * gateway the order was gone through is the best available signal, which
	 * still keeps an in-flight payment working across the upgrade while
	 * refusing an order that never went through NoHoldPay at all.
	 *
	 * @param WC_Order $order
	 * @param string   $payment_id
	 * @return bool
	 */
	private static function payment_belongs_to_order($order, $payment_id) {
		if ($payment_id === '') {
			return false;
		}

		$known = $order->get_meta('_noholdpay_payment_ids');
		if (is_array($known) && $known) {
			return in_array($payment_id, $known, true);
		}

		$method = (string) $order->get_payment_method();
		return ($method === NOHOLDPAY_GATEWAY_ID || strpos($method, 'noholdpay_grp_') === 0);
	}

	/**
	 * Independent re-verification of a confirmed webhook before fulfilment.
	 *
	 * @return string ok|mismatch|transient|config
	 */
	private static function verify_confirmed_payment($order, $data) {
		$payment_id = self::wire_string($data, 'payment_id');
		if ($payment_id === '') {
			return 'config';
		}

		$res = NoHoldPay_API::get_payment($payment_id);
		if (!$res['ok'] || !is_array($res['data'])) {
			return self::classify_verify_failure($res);
		}

		$p = $res['data'];

		$p_order_ref = isset($p['order_id']) ? (string) $p['order_id'] : '';
		if ((int) $p_order_ref !== (int) $order->get_id()) {
			return 'mismatch';
		}

		$p_status = isset($p['status']) ? (string) $p['status'] : '';
		if ($p_status !== 'confirmed') {
			$in_progress = array('pending', 'awaiting_payment', 'payment_detected', 'confirming');
			return in_array($p_status, $in_progress, true) ? 'transient' : 'mismatch';
		}

		$p_currency = isset($p['fiat_currency']) ? (string) $p['fiat_currency'] : '';
		if (strcasecmp($p_currency, (string) $order->get_currency()) !== 0) {
			return 'mismatch';
		}

		$expected = wc_format_decimal($order->get_total(), wc_get_price_decimals());
		$p_amount = isset($p['fiat_amount']) ? (string) $p['fiat_amount'] : '0';
		if (self::fiat_cmp($p_amount, (string) $expected) < 0) {
			return 'mismatch';
		}

		return 'ok';
	}

	/**
	 * @return string transient|config
	 */
	private static function classify_verify_failure($res) {
		$code = isset($res['code']) ? $res['code'] : '';
		$status = (int) $res['status'];
		if ($code === 'NO_API_KEY') {
			return 'config';
		}
		if ($status === 0 || $status === 429 || $status >= 500) {
			return 'transient';
		}
		return 'config';
	}

	/**
	 * Decimal-safe compare of two non-negative fiat amount strings. -1|0|1.
	 */
	private static function fiat_cmp($a, $b) {
		if (function_exists('bccomp')) {
			return bccomp($a, $b, 8);
		}
		$a = trim($a);
		$b = trim($b);
		$pa = explode('.', $a, 2);
		$pb = explode('.', $b, 2);
		$ia = ltrim($pa[0], '0');
		$ib = ltrim($pb[0], '0');
		if ($ia === '') { $ia = '0'; }
		if ($ib === '') { $ib = '0'; }
		$fa = isset($pa[1]) ? $pa[1] : '';
		$fb = isset($pb[1]) ? $pb[1] : '';
		$il = max(strlen($ia), strlen($ib));
		$ia = str_pad($ia, $il, '0', STR_PAD_LEFT);
		$ib = str_pad($ib, $il, '0', STR_PAD_LEFT);
		$fl = max(strlen($fa), strlen($fb));
		$fa = str_pad($fa, $fl, '0');
		$fb = str_pad($fb, $fl, '0');
		$c = strcmp($ia . '.' . $fa, $ib . '.' . $fb);
		return ($c < 0) ? -1 : (($c > 0) ? 1 : 0);
	}

	private static function build_comment($status, $data) {
		$parts = array(sprintf(/* translators: %s: status */ __('NoHoldPay status: %s', 'noholdpay-non-custodial-crypto-payments'), $status));
		if (!empty($data['payment_id']))              { $parts[] = __('Payment:', 'noholdpay-non-custodial-crypto-payments') . ' ' . $data['payment_id']; }
		if (!empty($data['tx_hash']))                 { $parts[] = __('Tx:', 'noholdpay-non-custodial-crypto-payments') . ' ' . $data['tx_hash']; }
		/* translators: 1: coin symbol (for example USDC), 2: chain id (for example ETH) */
		if (!empty($data['coin_symbol']) && !empty($data['chain_id'])) { $parts[] = sprintf(__('%1$s on %2$s', 'noholdpay-non-custodial-crypto-payments'), $data['coin_symbol'], $data['chain_id']); }
		if (!empty($data['display_amount_received'])) { $parts[] = __('Received:', 'noholdpay-non-custodial-crypto-payments') . ' ' . $data['display_amount_received']; }
		// A confirmed payment names its shortfall differently. Shown only when the
		// merchant accepted it by hand, not for one inside the tolerance.
		$shortfall = !empty($data['display_shortfall']) ? $data['display_shortfall'] : '';
		if ($shortfall === '' && isset($data['confirmation_type']) && $data['confirmation_type'] === 'manual' && !empty($data['display_underpaid_amount'])) {
			$shortfall = $data['display_underpaid_amount'];
		}
		if ($shortfall !== '')                        { $parts[] = __('Shortfall:', 'noholdpay-non-custodial-crypto-payments') . ' ' . $shortfall; }
		if (!empty($data['refund_tx_hash']))          { $parts[] = __('Refund tx:', 'noholdpay-non-custodial-crypto-payments') . ' ' . $data['refund_tx_hash']; }
		return implode("\n", $parts);
	}

	// ---------------------------------------------------------------------
	// Per-order lock (MySQL advisory lock via $wpdb) + delivery de-duplication
	// ---------------------------------------------------------------------

	private static function acquire_lock($order_id) {
		global $wpdb;
		$name = 'noholdpay_order_' . (int) $order_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock; not cacheable.
		$got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $name));
		return ((string) $got === '1');
	}

	private static function release_lock($order_id) {
		global $wpdb;
		$name = 'noholdpay_order_' . (int) $order_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock; not cacheable.
		$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
	}

	private static function delivery_processed($delivery_id) {
		if ($delivery_id === '') {
			return false;
		}
		global $wpdb;
		$table = esc_sql($wpdb->prefix . 'noholdpay_webhook_delivery');
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier from $wpdb->prefix + fixed suffix; value is prepared.
		$found = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM `{$table}` WHERE delivery_id = %s LIMIT 1", $delivery_id));
		return (bool) $found;
	}

	private static function record_delivery($delivery_id, $event, $order_id) {
		if ($delivery_id === '') {
			return;
		}
		global $wpdb;
		$table = esc_sql($wpdb->prefix . 'noholdpay_webhook_delivery');
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier from $wpdb->prefix + fixed suffix; values are prepared.
		$wpdb->query($wpdb->prepare("INSERT IGNORE INTO `{$table}` (delivery_id, event, order_id, date_added) VALUES (%s, %s, %d, %s)", $delivery_id, $event, (int) $order_id, current_time('mysql', true)));
	}
}
