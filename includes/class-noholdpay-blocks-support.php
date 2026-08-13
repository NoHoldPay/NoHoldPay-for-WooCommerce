<?php
/**
 * Cart/Checkout Blocks payment-method integration.
 *
 * One block payment method is registered per gateway (the base method plus every
 * enabled coin group). NoHoldPay is a redirect gateway, so the client side only
 * renders the label + description; the actual redirect is returned by the
 * server-side process_payment() through the Store API.
 */

if (!defined('ABSPATH')) {
	exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

class NoHoldPay_Blocks_Support extends AbstractPaymentMethodType {

	/** @var string */
	protected $name;

	/** @var bool */
	private $active;

	/** @var bool */
	private static $script_registered = false;

	public function __construct($name = NOHOLDPAY_GATEWAY_ID, $active = true) {
		$this->name   = $name;
		$this->active = $active;
	}

	public function initialize() {
		// Settings are read on demand via NoHoldPay_API; nothing to cache here.
	}

	public function is_active() {
		if (!$this->active) {
			return false;
		}
		// Mirror the classic gateway's availability (minimum order total) so the
		// block method is hidden below the minimum instead of dead-ending at the
		// Store API.
		if (!class_exists('NoHoldPay_Gateway') && class_exists('WC_Payment_Gateway')) {
			require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-gateway.php';
		}
		return class_exists('NoHoldPay_Gateway') ? NoHoldPay_Gateway::availability_ok() : true;
	}

	public function get_payment_method_script_handles() {
		self::register_script();
		return array('noholdpay-blocks');
	}

	public function get_payment_method_data() {
		return array('name' => $this->name);
	}

	private static function register_script() {
		if (self::$script_registered) {
			return;
		}
		self::$script_registered = true;
		wp_register_script(
			'noholdpay-blocks',
			NOHOLDPAY_PLUGIN_URL . 'assets/js/noholdpay-blocks.js',
			array('wc-blocks-registry', 'wp-element', 'wp-html-entities'),
			NOHOLDPAY_VERSION,
			true
		);
	}

	private static function method_data($name, $title, $description, $icon) {
		$description = wp_strip_all_tags((string) $description);

		// The block checkout renders this string itself and never calls
		// WC_Payment_Gateway::get_description(), so the shop-manager warning
		// that the classic checkout picks up from the woocommerce_gateway_
		// description filter has to be appended here too. Empty for buyers.
		if (class_exists('NoHoldPay_Gateway')) {
			$warning = NoHoldPay_Gateway::checkout_warning();
			if ($warning !== '') {
				$description = ($description === '') ? $warning : $description . ' ' . $warning;
			}
		}

		return array(
			'name'        => $name,
			'title'       => wp_strip_all_tags((string) $title),
			'description' => $description,
			'icon'        => $icon ? esc_url($icon) : '',
		);
	}

	/**
	 * Register one block payment method per NoHoldPay gateway and hand the client
	 * the list to draw.
	 *
	 * @param object $registry PaymentMethodRegistry
	 * @return void
	 */
	public static function register_all($registry) {
		if (!class_exists('NoHoldPay_API')) {
			require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-api.php';
		}
		if (!class_exists('NoHoldPay_Groups')) {
			require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-groups.php';
		}
		// method_data() reads the shop-manager warning off the gateway class,
		// which is not otherwise guaranteed to be loaded by the time block
		// registration runs.
		if (!class_exists('NoHoldPay_Gateway') && class_exists('WC_Payment_Gateway')) {
			require_once NOHOLDPAY_PLUGIN_DIR . 'includes/class-noholdpay-gateway.php';
		}

		$active = (NoHoldPay_API::get_setting('enabled', 'no') === 'yes') && (NoHoldPay_API::get_api_key() !== '');
		$title  = NoHoldPay_API::get_setting('title', __('Pay with crypto', 'noholdpay-non-custodial-crypto-payments'));
		$desc   = NoHoldPay_API::get_setting('description', '');
		$groups = NoHoldPay_Groups::load();

		$methods = array();
		if (!$groups) {
			$methods[] = self::method_data(NOHOLDPAY_GATEWAY_ID, $title, $desc, NOHOLDPAY_MARK_URL);
		} else {
			foreach ($groups as $g) {
				// Honour the per-group gateway's own WooCommerce enable toggle so a
				// group switched off in WooCommerce > Payments does not still appear
				// in the block checkout (parity with NoHoldPay_Group_Gateway::is_available).
				$opt = get_option('woocommerce_noholdpay_grp_' . $g['id'] . '_settings');
				if (is_array($opt) && isset($opt['enabled']) && 'yes' !== $opt['enabled']) {
					continue;
				}
				$methods[] = self::method_data(
					'noholdpay_grp_' . $g['id'],
					$g['name'],
					isset($g['description']) ? $g['description'] : '',
					// The group's own logo if set, else the official NoHoldPay mark.
					!empty($g['image']) ? $g['image'] : NOHOLDPAY_MARK_URL
				);
			}
			if (NoHoldPay_API::get_setting('show_all_coins', 'yes') !== 'no') {
				$methods[] = self::method_data(NOHOLDPAY_GATEWAY_ID, $title, $desc, NOHOLDPAY_MARK_URL);
			}
		}

		self::register_script();
		wp_localize_script('noholdpay-blocks', 'noholdpayBlocksData', array('methods' => $methods));

		foreach ($methods as $m) {
			$registry->register(new self($m['name'], $active));
		}
	}
}
