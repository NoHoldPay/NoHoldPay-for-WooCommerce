<?php
/**
 * Discount or fee for choosing a NoHoldPay payment method.
 *
 * Lives entirely inside WooCommerce: the adjustment is an ordinary cart fee
 * (negative for a discount), so it flows into the order total, and the gateway
 * charges the order total as it always has. NoHoldPay itself never knows an
 * adjustment was made.
 *
 * The base method uses the store-wide default. Each coin group either follows
 * that default, sets its own, or opts out.
 */

if (!defined('ABSPATH')) {
	exit;
}

class NoHoldPay_Adjustment {

	/** Cart fee id. One adjustment at most, so a fixed id is enough. */
	const FEE_ID = 'noholdpay_adjustment';

	/** Order fee-line meta holding the gateway id the adjustment was made for. */
	const ITEM_META = '_noholdpay_adjustment';

	/** Namespace for the block checkout's cart data and update callback. */
	const BLOCKS_NAMESPACE = 'noholdpay';

	/** Highest percentage accepted in the settings. */
	const MAX_PERCENT = 100;

	/** @var string Gateway id the cart's current adjustment belongs to. */
	private static $applied_gateway = '';

	/**
	 * @return void
	 */
	public static function init() {
		// Late, so a percentage of the total includes the fees other plugins add.
		add_action('woocommerce_cart_calculate_fees', array(__CLASS__, 'apply_to_cart'), 9999);
		add_action('woocommerce_checkout_create_order_fee_item', array(__CLASS__, 'tag_order_item'), 10, 3);
		add_action('woocommerce_store_api_checkout_update_order_from_request', array(__CLASS__, 'verify_block_order'), 9999, 2);
		add_action('woocommerce_before_pay_action', array(__CLASS__, 'verify_pay_action'), 9999);
		add_action('wp_enqueue_scripts', array(__CLASS__, 'enqueue_checkout_script'), 20);
		add_filter('woocommerce_update_order_review_fragments', array(__CLASS__, 'report_synced_method'));
		// After the icon is sized (priority 10), so the tag follows it.
		add_filter('woocommerce_gateway_icon', array(__CLASS__, 'append_tag'), 20, 2);
	}

	// ---------------------------------------------------------------------
	// Rules
	// ---------------------------------------------------------------------

	/**
	 * Normalise one configured adjustment. Null when it amounts to nothing.
	 *
	 * @param mixed  $type    discount|fee (anything else means none).
	 * @param mixed  $percent
	 * @param mixed  $fixed
	 * @param string $label   Custom checkout label, '' for the automatic one.
	 * @return array|null
	 */
	public static function make_rule($type, $percent, $fixed, $label = '') {
		if ($type !== 'discount' && $type !== 'fee') {
			return null;
		}
		$percent = self::clean_percent($percent);
		$fixed   = self::clean_amount($fixed);
		if ($percent <= 0 && $fixed <= 0) {
			return null;
		}
		return array(
			'type'    => $type,
			'percent' => $percent,
			'fixed'   => $fixed,
			'label'   => trim((string) $label),
		);
	}

	/**
	 * @param mixed $value
	 * @return float 0 to MAX_PERCENT, two decimals.
	 */
	public static function clean_percent($value) {
		return min((float) self::MAX_PERCENT, self::clean_amount($value));
	}

	/**
	 * @param mixed $value
	 * @return float Never negative; the direction comes from the type alone.
	 */
	public static function clean_amount($value) {
		if (!is_scalar($value)) {
			return 0.0;
		}
		$number = (float) wc_format_decimal((string) $value);
		if (!is_finite($number) || $number <= 0) {
			return 0.0;
		}
		return round($number, max(2, wc_get_price_decimals()));
	}

	/**
	 * The store-wide default.
	 *
	 * @return array|null
	 */
	public static function default_rule() {
		return self::make_rule(
			NoHoldPay_API::get_setting('adjust_type', 'none'),
			NoHoldPay_API::get_setting('adjust_percent', 0),
			NoHoldPay_API::get_setting('adjust_fixed', 0),
			NoHoldPay_API::get_setting('adjust_label', '')
		);
	}

	/**
	 * The adjustment for one payment method, or null.
	 *
	 * @param string $gateway_id
	 * @return array|null
	 */
	public static function rule_for($gateway_id) {
		$gateway_id = (string) $gateway_id;
		$rule = null;

		if (NoHoldPay_API::get_setting('enabled', 'no') === 'yes' && NoHoldPay_API::get_api_key() !== '') {
			if ($gateway_id === NOHOLDPAY_GATEWAY_ID) {
				$rule = self::default_rule();
			} elseif (strpos($gateway_id, 'noholdpay_grp_') === 0) {
				$group = self::find_group(substr($gateway_id, strlen('noholdpay_grp_')));
				$rule  = $group ? self::group_rule($group) : null;
			} else {
				return null;
			}
		}

		/**
		 * Filter the discount or fee applied to a NoHoldPay payment method.
		 *
		 * @param array|null $rule       type (discount|fee), percent, fixed, label; null for none.
		 * @param string     $gateway_id
		 */
		$rule = apply_filters('noholdpay_adjustment_rule', $rule, $gateway_id);

		return is_array($rule)
			? self::make_rule(
				isset($rule['type']) ? $rule['type'] : '',
				isset($rule['percent']) ? $rule['percent'] : 0,
				isset($rule['fixed']) ? $rule['fixed'] : 0,
				isset($rule['label']) ? $rule['label'] : ''
			)
			: null;
	}

	/**
	 * A group's own setting replaces the default, it is never added to it. The
	 * custom label belongs to the default, so a group with its own amounts gets
	 * the automatic label and can never advertise the wrong figure.
	 *
	 * @param array $group
	 * @return array|null
	 */
	private static function group_rule($group) {
		$mode = isset($group['adjust']) ? (string) $group['adjust'] : 'default';
		if ($mode === 'default') {
			return self::default_rule();
		}
		return self::make_rule(
			$mode,
			isset($group['adjust_percent']) ? $group['adjust_percent'] : 0,
			isset($group['adjust_fixed']) ? $group['adjust_fixed'] : 0
		);
	}

	/**
	 * @param string $group_id
	 * @return array|null
	 */
	private static function find_group($group_id) {
		foreach (NoHoldPay_Groups::load() as $group) {
			if ((string) $group['id'] === $group_id) {
				return $group;
			}
		}
		return null;
	}

	/**
	 * Every payment method that currently has an adjustment.
	 *
	 * @return array gateway id => rule
	 */
	public static function active_rules() {
		$ids = array(NOHOLDPAY_GATEWAY_ID);
		foreach (NoHoldPay_Groups::load() as $group) {
			$ids[] = 'noholdpay_grp_' . $group['id'];
		}
		$rules = array();
		foreach ($ids as $id) {
			$rule = self::rule_for($id);
			if ($rule) {
				$rules[$id] = $rule;
			}
		}
		return $rules;
	}

	// ---------------------------------------------------------------------
	// Wording
	// ---------------------------------------------------------------------

	/**
	 * "5%", "€1.00" or "5% + €1.00". Plain text.
	 *
	 * @param array  $rule
	 * @param string $gateway_id
	 * @return string
	 */
	private static function amounts_text($rule, $gateway_id) {
		$parts = array();
		if ($rule['percent'] > 0) {
			$percent = number_format($rule['percent'], 2, wc_get_price_decimal_separator(), '');
			$parts[] = rtrim(rtrim($percent, '0'), wc_get_price_decimal_separator()) . '%';
		}
		if ($rule['fixed'] > 0) {
			$parts[] = self::plain_price(self::fixed_amount($rule, $gateway_id));
		}
		return implode(' + ', $parts);
	}

	/**
	 * @param float $amount
	 * @return string
	 */
	private static function plain_price($amount) {
		return trim(html_entity_decode(wp_strip_all_tags(wc_price($amount)), ENT_QUOTES, 'UTF-8'));
	}

	/**
	 * The line shown in the totals.
	 *
	 * @param array  $rule
	 * @param string $gateway_id
	 * @return string
	 */
	public static function label($rule, $gateway_id) {
		if ($rule['label'] !== '') {
			return $rule['label'];
		}
		$amounts = self::amounts_text($rule, $gateway_id);
		if ($rule['type'] === 'fee') {
			/* translators: %s: amounts, for example 5% or 5% + €1.00 */
			return sprintf(__('Crypto fee (%s)', 'noholdpay-non-custodial-crypto-payments'), $amounts);
		}
		/* translators: %s: amounts, for example 5% or 5% + €1.00 */
		return sprintf(__('Crypto discount (%s)', 'noholdpay-non-custodial-crypto-payments'), $amounts);
	}

	/**
	 * The short tag beside the payment method.
	 *
	 * @param array  $rule
	 * @param string $gateway_id
	 * @return string
	 */
	public static function tag($rule, $gateway_id) {
		$amounts = self::amounts_text($rule, $gateway_id);
		if ($rule['type'] === 'fee') {
			/* translators: %s: amounts, for example 5% or 5% + €1.00 */
			return sprintf(__('%s fee', 'noholdpay-non-custodial-crypto-payments'), $amounts);
		}
		/* translators: %s: amounts, for example 5% or 5% + €1.00 */
		return sprintf(__('%s off', 'noholdpay-non-custodial-crypto-payments'), $amounts);
	}

	// ---------------------------------------------------------------------
	// Calculation
	// ---------------------------------------------------------------------

	/**
	 * @param array  $rule
	 * @param string $gateway_id
	 * @return float
	 */
	private static function fixed_amount($rule, $gateway_id) {
		/**
		 * Filter the fixed part of the adjustment, for stores that sell in more
		 * than one currency. The configured amount is in the store currency.
		 *
		 * @param float  $fixed
		 * @param string $currency   The currency the buyer is paying in.
		 * @param string $gateway_id
		 */
		return self::clean_amount(apply_filters('noholdpay_adjustment_fixed_amount', $rule['fixed'], get_woocommerce_currency(), $gateway_id));
	}

	/**
	 * The signed adjustment, before tax. Zero means nothing is applied.
	 *
	 * Always returned before tax, because WooCommerce adds the tax on a fee (or
	 * takes it off for a discount) by itself.
	 *
	 * Based on the subtotal, the percentage is taken from the product prices
	 * before coupons, shipping and tax, and the tax on it follows. Based on the
	 * total, it is taken from what the buyer would otherwise pay, and the tax is
	 * worked back out so that the final price moves by exactly that amount.
	 *
	 * @param array  $rule
	 * @param string $gateway_id
	 * @param array  $figures {
	 *     All before tax, except taxes.
	 *
	 *     @type float $subtotal Products before coupons.
	 *     @type float $products Products after coupons.
	 *     @type float $extras   Shipping plus other fees.
	 *     @type float $taxes    Every tax on the order.
	 * }
	 * @param array  $rates Taxes on the adjustment itself: rate id => fraction, for example 0.2.
	 * @return float
	 */
	private static function amount($rule, $gateway_id, $figures, $rates) {
		$payable = $figures['products'] + $figures['extras'];
		if ($payable <= 0) {
			return 0.0;
		}

		$fixed    = self::fixed_amount($rule, $gateway_id);
		$decimals = wc_get_price_decimals();

		if (NoHoldPay_API::get_setting('adjust_base', 'subtotal') === 'total') {
			$limit = $payable;
			$gross = round(($payable + $figures['taxes']) * $rule['percent'] / 100 + $fixed, $decimals);
			$net   = self::without_tax($gross, $rates);
		} else {
			$limit = $figures['products'];
			$net   = $figures['subtotal'] * $rule['percent'] / 100;
			if (wc_prices_include_tax() && array_sum($rates) > 0) {
				// Prices are entered with tax, so the fixed amount is too.
				$gross = round($net * (1 + array_sum($rates)) + $fixed, $decimals);
				$net   = self::without_tax($gross, $rates);
			} else {
				$net = round($net + $fixed, $decimals);
			}
		}

		if ($rule['type'] === 'fee') {
			return $net;
		}

		// A discount that eats the whole amount would leave an order that needs
		// no payment, which WooCommerce completes for free. Skip it instead.
		// Measured after coupons: they may already have taken most of the price.
		return ($net >= $limit) ? 0.0 : -$net;
	}

	/**
	 * The fee's tax class, or false for an untaxed fee.
	 *
	 * @return string|false
	 */
	private static function fee_tax_class() {
		/**
		 * Filter the tax class of a crypto fee. Return false to leave it
		 * untaxed. Has no effect on a discount, whose tax WooCommerce always
		 * splits across the items it discounts.
		 *
		 * @param string|false $tax_class '' is the standard rate.
		 */
		$class = apply_filters('noholdpay_adjustment_fee_tax_class', '');
		return ($class === false) ? false : (string) $class;
	}

	/**
	 * The pre-tax amount that comes to $gross once WooCommerce has taxed it.
	 *
	 * WooCommerce rounds each tax on a line by itself, so simply dividing can end
	 * a cent away. Settle on an amount whose rounded taxes add up.
	 *
	 * @param float $gross
	 * @param array $rates rate id => fraction
	 * @return float
	 */
	private static function without_tax($gross, $rates) {
		$net = round($gross / (1 + array_sum($rates)), 6);
		if (get_option('woocommerce_tax_round_at_subtotal') === 'yes') {
			return $net;
		}
		$try = $net;
		for ($i = 0; $i < 3; $i++) {
			$tax = 0.0;
			foreach ($rates as $rate) {
				$tax += (float) wc_round_tax_total($try * $rate);
			}
			$next = round($gross - $tax, wc_get_price_decimals());
			if (abs($next - $try) < 0.000001) {
				return $next;
			}
			$try = $next;
		}
		return $net;
	}

	/**
	 * @param array $rates WC_Tax rates.
	 * @return array rate id => fraction
	 */
	private static function fractions($rates) {
		$fractions = array();
		// Taxing 1000 rather than 1 keeps the decimals of a rate like 8.875%.
		foreach (($rates ? WC_Tax::calc_tax(1000, $rates, false) : array()) as $rate_id => $tax) {
			$fractions[$rate_id] = (float) $tax / 1000;
		}
		return $fractions;
	}

	/**
	 * How WooCommerce taxes a discount: spread over everything with a price, in
	 * proportion to it, each part at the rates of its own tax class.
	 *
	 * @param array    $lines     Lists of array(total, taxable, tax class), products first.
	 * @param callable $rates_for Tax class => WC_Tax rates.
	 * @return array rate id => fraction
	 */
	private static function discount_fractions($lines, $rates_for) {
		$costs = array();
		$all   = 0.0;
		$first = $lines ? $lines[0][2] : '';
		foreach ($lines as $line) {
			list($total, $taxable, $class) = $line;
			if ($total <= 0) {
				continue;
			}
			$all += $total;
			if ($taxable) {
				$class = ($class === 'inherit') ? $first : $class;
				$costs[$class] = (isset($costs[$class]) ? $costs[$class] : 0.0) + $total;
			}
		}

		$fractions = array();
		foreach ($costs as $class => $cost) {
			foreach (self::fractions(call_user_func($rates_for, (string) $class)) as $rate_id => $fraction) {
				$fractions[$rate_id] = (isset($fractions[$rate_id]) ? $fractions[$rate_id] : 0.0) + $fraction * $cost / $all;
			}
		}
		return $fractions;
	}

	/**
	 * The adjustment this cart would get with a payment method.
	 *
	 * @param WC_Cart $cart
	 * @param string  $gateway_id
	 * @param array   $rule
	 * @return float
	 */
	public static function cart_amount($cart, $gateway_id, $rule) {
		$customer  = $cart->get_customer();
		$taxed     = (wc_tax_enabled() && !$customer->get_is_vat_exempt());
		$rates_for = function ($class) use ($customer, $taxed) {
			return $taxed ? WC_Tax::get_rates($class, $customer) : array();
		};

		$products = (float) $cart->get_cart_contents_total();
		$shipping = (float) $cart->get_shipping_total();
		$extras   = $shipping;
		$taxes    = $taxed ? (float) $cart->get_cart_contents_tax() + (float) $cart->get_shipping_tax() : 0.0;
		$credits  = 0.0;

		$lines = array();
		foreach ($cart->get_cart() as $item) {
			$lines[] = array(isset($item['line_total']) ? (float) $item['line_total'] : 0.0, $item['data']->get_tax_status() === 'taxable', $item['data']->get_tax_class());
		}
		$lines[] = array($shipping, true, get_option('woocommerce_shipping_tax_class', 'inherit'));

		// The tax on other plugins' fees is not worked out yet at this point.
		foreach ($cart->get_fees() as $fee) {
			if ($fee->id === self::FEE_ID) {
				continue;
			}
			$amount  = (float) $fee->amount;
			$extras += $amount;
			if ($amount < 0) {
				$credits += $amount;
				continue;
			}
			$lines[] = array($amount, (bool) $fee->taxable, $fee->tax_class);
			if ($fee->taxable) {
				$taxes += $amount * array_sum(self::fractions($rates_for($fee->tax_class)));
			}
		}
		$discount_rates = self::discount_fractions($lines, $rates_for);
		$taxes += $credits * array_sum($discount_rates);

		$rates = $discount_rates;
		if ($rule['type'] === 'fee') {
			$class = self::fee_tax_class();
			$rates = ($class === false) ? array() : self::fractions($rates_for($class));
		}

		return self::amount($rule, $gateway_id, array(
			'subtotal' => (float) $cart->get_subtotal(),
			'products' => $products,
			'extras'   => $extras,
			'taxes'    => $taxes,
		), $rates);
	}

	// ---------------------------------------------------------------------
	// Cart
	// ---------------------------------------------------------------------

	/**
	 * @param WC_Cart $cart
	 * @return void
	 */
	public static function apply_to_cart($cart) {
		self::$applied_gateway = '';

		if (!$cart instanceof WC_Cart || !WC()->session) {
			return;
		}
		// Deliberately no is_checkout() guard: the block checkout recalculates
		// over the REST API, where is_checkout() is always false.
		$gateway_id = (string) WC()->session->get('chosen_payment_method');
		$rule = self::rule_for($gateway_id);
		if (!$rule) {
			return;
		}
		$amount = self::cart_amount($cart, $gateway_id, $rule);
		if ($amount == 0) {
			return;
		}

		$class = self::fee_tax_class();
		$cart->fees_api()->add_fee(array(
			'id'        => self::FEE_ID,
			'name'      => self::label($rule, $gateway_id),
			'amount'    => $amount,
			'taxable'   => ($rule['type'] === 'fee') ? ($class !== false) : true,
			'tax_class' => ($rule['type'] === 'fee' && $class !== false) ? $class : '',
		));
		self::$applied_gateway = $gateway_id;
	}

	/**
	 * What the current adjustment adds to the cart total, tax included. Lets the
	 * minimum order total be judged on the price before it: a discount would
	 * otherwise push an order under the minimum and make the method vanish the
	 * moment it was chosen.
	 *
	 * @param WC_Cart $cart
	 * @return float
	 */
	public static function in_cart_total($cart) {
		foreach ($cart->get_fees() as $fee) {
			if ($fee->id === self::FEE_ID) {
				return (float) $fee->total + (float) $fee->tax;
			}
		}
		return 0.0;
	}

	/**
	 * Remember on the order line which method the adjustment was made for.
	 *
	 * @param WC_Order_Item_Fee $item
	 * @param string            $fee_key
	 * @param object            $fee
	 * @return void
	 */
	public static function tag_order_item($item, $fee_key, $fee) {
		if (isset($fee->id) && $fee->id === self::FEE_ID) {
			$item->update_meta_data(self::ITEM_META, self::$applied_gateway);
		}
	}

	// ---------------------------------------------------------------------
	// Orders
	// ---------------------------------------------------------------------

	/**
	 * The adjustment lines on an order, keyed by item id.
	 *
	 * @param WC_Order $order
	 * @return array
	 */
	private static function order_lines($order) {
		$lines = array();
		foreach ($order->get_items('fee') as $item_id => $item) {
			if ((string) $item->get_meta(self::ITEM_META) !== '') {
				$lines[$item_id] = $item;
			}
		}
		return $lines;
	}

	/**
	 * The method the order's adjustment was made for, '' when it has none.
	 *
	 * @param WC_Order $order
	 * @return string
	 */
	private static function order_line_gateway($order) {
		$lines = self::order_lines($order);
		$line  = reset($lines);
		return $line ? (string) $line->get_meta(self::ITEM_META) : '';
	}

	/**
	 * The amounts on an order without its own adjustment, and its lines as
	 * discount_fractions() expects them.
	 *
	 * @param WC_Order $order
	 * @return array{0: array, 1: array}
	 */
	private static function order_figures($order) {
		$figures = array('subtotal' => 0.0, 'products' => 0.0, 'extras' => 0.0, 'taxes' => 0.0);
		$lines   = array();
		$own     = self::order_lines($order);

		foreach (array('line_item', 'shipping', 'fee') as $type) {
			foreach ($order->get_items($type) as $item_id => $item) {
				if (isset($own[$item_id])) {
					continue;
				}
				$total = (float) $item->get_total();
				$figures['taxes'] += (float) $item->get_total_tax();
				if ($type === 'line_item') {
					$figures['products'] += $total;
					$figures['subtotal'] += (float) $item->get_subtotal();
				} else {
					$figures['extras'] += $total;
				}
				$lines[] = array($total, $item->get_tax_status() === 'taxable', $item->get_tax_class());
			}
		}

		return array($figures, $lines);
	}

	/**
	 * Tax rates of one tax class where an existing order is taxed.
	 *
	 * @param WC_Order $order
	 * @param string   $class
	 * @return array
	 */
	private static function order_rates($order, $class) {
		if (!wc_tax_enabled() || $order->get_meta('is_vat_exempt') === 'yes') {
			return array();
		}

		if (is_callable(array($order, 'get_taxable_location'))) {
			$location = $order->get_taxable_location();
		} else {
			$use_shipping = (get_option('woocommerce_tax_based_on') === 'shipping' && $order->get_shipping_country());
			$location = array(
				'country'  => $use_shipping ? $order->get_shipping_country() : $order->get_billing_country(),
				'state'    => $use_shipping ? $order->get_shipping_state() : $order->get_billing_state(),
				'postcode' => $use_shipping ? $order->get_shipping_postcode() : $order->get_billing_postcode(),
				'city'     => $use_shipping ? $order->get_shipping_city() : $order->get_billing_city(),
			);
			if (get_option('woocommerce_tax_based_on') === 'base' || !$location['country']) {
				$location = array(
					'country'  => WC()->countries->get_base_country(),
					'state'    => WC()->countries->get_base_state(),
					'postcode' => WC()->countries->get_base_postcode(),
					'city'     => WC()->countries->get_base_city(),
				);
			}
		}

		$location['tax_class'] = $class;
		return WC_Tax::find_rates($location);
	}

	/**
	 * The adjustment an existing order would get with a payment method.
	 *
	 * @param WC_Order $order
	 * @param string   $gateway_id
	 * @return array{amount: float, taxes: array, rule: array|null}
	 */
	private static function order_amount($order, $gateway_id) {
		$rule = self::rule_for($gateway_id);
		$none = array('amount' => 0.0, 'taxes' => array(), 'rule' => $rule);
		if (!$rule) {
			return $none;
		}

		list($figures, $lines) = self::order_figures($order);
		$rates_for = function ($class) use ($order) {
			return self::order_rates($order, $class);
		};
		if ($rule['type'] === 'fee') {
			$class = self::fee_tax_class();
			$rates = ($class === false) ? array() : self::fractions($rates_for($class));
		} else {
			$rates = self::discount_fractions($lines, $rates_for);
		}

		$amount = self::amount($rule, $gateway_id, $figures, $rates);
		if ($amount == 0) {
			return $none;
		}

		$taxes = array();
		foreach ($rates as $rate_id => $rate) {
			$taxes[$rate_id] = $amount * $rate;
		}

		return array('amount' => $amount, 'taxes' => $taxes, 'rule' => $rule);
	}

	/**
	 * Make an order's adjustment match a payment method and save it.
	 *
	 * @param WC_Order $order
	 * @param string   $gateway_id
	 * @return bool True when the order now costs more than it did.
	 */
	private static function sync_order($order, $gateway_id) {
		$before = (float) $order->get_total();
		$target = self::order_amount($order, $gateway_id);

		foreach (array_keys(self::order_lines($order)) as $item_id) {
			$order->remove_item($item_id);
		}

		if ($target['amount'] != 0) {
			$class = self::fee_tax_class();
			$is_fee = ($target['rule']['type'] === 'fee');
			$item = new WC_Order_Item_Fee();
			$item->set_props(array(
				'name'       => self::label($target['rule'], $gateway_id),
				'tax_class'  => ($is_fee && $class !== false) ? $class : '',
				'tax_status' => ($is_fee && $class === false) ? 'none' : 'taxable',
				'amount'     => $target['amount'],
				'total'      => $target['amount'],
				'taxes'      => array('total' => $target['taxes']),
			));
			$item->update_meta_data(self::ITEM_META, $gateway_id);
			$order->add_item($item);
		}

		// The block checkout skips rewriting an order's fees and taxes while
		// these still match the cart. They no longer describe this order.
		$order->delete_meta_data('_fees_hash');
		$order->delete_meta_data('_taxes_hash');

		$order->update_taxes();
		// Totals only: the other lines keep the tax they were sold with.
		$order->calculate_totals(false);
		$order->save();

		NoHoldPay_API::log('info', 'Order ' . $order->get_id() . ': discount or fee corrected for payment method ' . $gateway_id . ', total ' . $before . ' -> ' . $order->get_total() . '.');

		return round((float) $order->get_total() - $before, wc_get_price_decimals()) > 0;
	}

	/**
	 * Does the order carry an adjustment that does not belong to this method?
	 *
	 * @param WC_Order $order
	 * @param string   $gateway_id
	 * @return bool
	 */
	private static function is_mismatched($order, $gateway_id) {
		$line_gateway = self::order_line_gateway($order);
		if ($line_gateway !== '') {
			return $line_gateway !== $gateway_id;
		}
		$target = self::order_amount($order, $gateway_id);
		return $target['amount'] != 0;
	}

	/**
	 * @param WC_Order $order
	 * @return string
	 */
	private static function total_changed_message($order) {
		return sprintf(
			/* translators: %s: new order total */
			__('Your total with this payment method is %s. Please check it and place your order again.', 'noholdpay-non-custodial-crypto-payments'),
			self::plain_price_for($order)
		);
	}

	/**
	 * @param WC_Order $order
	 * @return string
	 */
	private static function plain_price_for($order) {
		return trim(html_entity_decode(wp_strip_all_tags(wc_price($order->get_total(), array('currency' => $order->get_currency()))), ENT_QUOTES, 'UTF-8'));
	}

	/**
	 * Final check on the block checkout and the Store API pay-for-order route.
	 *
	 * The block checkout totals the cart BEFORE it stores the submitted payment
	 * method, so without this a buyer could collect the crypto discount and then
	 * submit another method. A total that goes up is sent back for the buyer to
	 * confirm; one that goes down is applied straight away, which is the policy
	 * WooCommerce itself follows when a total moves during checkout.
	 *
	 * @param WC_Order        $order
	 * @param WP_REST_Request $request
	 * @return void
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the total went up.
	 */
	public static function verify_block_order($order, $request) {
		// Only when the order is being placed. While the buyer is still editing,
		// the cart is recalculated right after this and the order follows it.
		if (!$order instanceof WC_Order || $request->get_method() !== 'POST') {
			return;
		}

		$gateway_id = (string) $order->get_payment_method();
		$paying_existing = ((int) $request['id'] > 0);

		if ($paying_existing && !self::method_changed(wc_get_order($order->get_id()), $gateway_id)) {
			return;
		}
		if (!self::is_mismatched($order, $gateway_id) || !self::sync_order($order, $gateway_id)) {
			return;
		}

		if (!$paying_existing && WC()->cart) {
			// The error carries the cart, so make it show the right total.
			WC()->cart->calculate_totals();
		}
		throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
			'noholdpay_total_changed',
			esc_html(self::total_changed_message($order)),
			409
		);
	}

	/**
	 * Is an existing order being paid with something other than what its price
	 * was agreed for?
	 *
	 * A buyer resuming the same method keeps the price they were shown, even if
	 * the store has changed its discount or fee since.
	 *
	 * @param WC_Order|false $saved      The order as stored, before this request.
	 * @param string         $gateway_id
	 * @return bool
	 */
	private static function method_changed($saved, $gateway_id) {
		if (!$saved) {
			return true;
		}
		$line_gateway = self::order_line_gateway($saved);
		if ($line_gateway !== '') {
			return $line_gateway !== $gateway_id;
		}
		return (string) $saved->get_payment_method() !== $gateway_id;
	}

	/**
	 * Final check on the classic pay-for-order page, which never recalculates
	 * fees. Runs before WooCommerce stores the submitted method.
	 *
	 * @param WC_Order $order
	 * @return void
	 */
	public static function verify_pay_action($order) {
		if (!$order instanceof WC_Order || !$order->needs_payment()) {
			return;
		}
		// WooCommerce verified the woocommerce-pay nonce before firing this.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$gateway_id = isset($_POST['payment_method']) ? sanitize_text_field(wp_unslash($_POST['payment_method'])) : '';
		if ($gateway_id === '') {
			return;
		}
		$available = WC()->payment_gateways()->get_available_payment_gateways();
		if (!isset($available[$gateway_id])) {
			return;
		}

		if (!self::method_changed($order, $gateway_id) || !self::is_mismatched($order, $gateway_id)) {
			return;
		}
		if (!self::sync_order($order, $gateway_id)) {
			return;
		}

		// Keep the buyer's choice selected on the page they are sent back to.
		if (WC()->session) {
			WC()->session->set('chosen_payment_method', $gateway_id);
		}
		wc_add_notice(self::total_changed_message($order), 'notice');
		wp_safe_redirect($order->get_checkout_payment_url());
		exit;
	}

	// ---------------------------------------------------------------------
	// Checkout display
	// ---------------------------------------------------------------------

	/**
	 * The tag for each method as it applies to this cart or order. A method
	 * whose discount would be skipped gets none, so the tag never promises
	 * something the totals do not deliver.
	 *
	 * @return array gateway id => array(text, type)
	 */
	public static function current_tags() {
		$order = null;
		if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-pay')) {
			$order = wc_get_order(absint(get_query_var('order-pay')));
			if (!$order) {
				return array();
			}
		}
		$cart = WC()->cart;
		if (!$order && !$cart) {
			return array();
		}

		$tags = array();
		foreach (self::active_rules() as $gateway_id => $rule) {
			if ($order) {
				// Same method, same price: only offer what choosing it would do.
				$applies = self::method_changed($order, $gateway_id)
					? self::order_amount($order, $gateway_id)['amount'] != 0
					: self::order_line_gateway($order) !== '';
			} else {
				$applies = self::cart_amount($cart, $gateway_id, $rule) != 0;
			}
			if ($applies) {
				$tags[$gateway_id] = array(
					'text' => self::tag($rule, $gateway_id),
					'type' => $rule['type'],
				);
			}
		}
		return $tags;
	}

	/**
	 * Show the tag beside the method on the classic checkout.
	 *
	 * Hooked to the icon because it sits right after the title there. The title
	 * itself is also stored on the order and printed in emails, so the tag must
	 * not go into it.
	 *
	 * @param string $icon_html
	 * @param string $gateway_id
	 * @return string
	 */
	public static function append_tag($icon_html, $gateway_id) {
		if (strpos((string) $gateway_id, NOHOLDPAY_GATEWAY_ID) !== 0) {
			return $icon_html;
		}
		if (!function_exists('is_checkout') || !is_checkout()) {
			return $icon_html;
		}
		$tags = self::current_tags();
		if (!isset($tags[$gateway_id])) {
			return $icon_html;
		}
		return $icon_html . ' <span class="noholdpay-adjust-tag noholdpay-adjust-' . esc_attr($tags[$gateway_id]['type']) . '" style="' . esc_attr(self::tag_style($tags[$gateway_id]['type'])) . '">' . esc_html($tags[$gateway_id]['text']) . '</span>';
	}

	/**
	 * Inline because the tag is the only thing this plugin styles at checkout.
	 *
	 * @param string $type
	 * @return string
	 */
	private static function tag_style($type) {
		$colours = ($type === 'fee') ? 'background:#fcf0d9;color:#6b4300;' : 'background:#e3f3e6;color:#14532d;';
		return $colours . 'display:inline-block;padding:2px 8px;border-radius:4px;font-size:12px;font-weight:600;line-height:1.5;white-space:nowrap;vertical-align:middle;margin-left:6px;';
	}

	/**
	 * The classic checkout does not refresh its totals when the payment method
	 * changes, so do it whenever a method with an adjustment is involved.
	 *
	 * @return void
	 */
	public static function enqueue_checkout_script() {
		if (!function_exists('is_checkout') || !is_checkout() || !wp_script_is('wc-checkout', 'enqueued')) {
			return;
		}
		$rules = self::active_rules();
		if (!$rules) {
			return;
		}
		wp_enqueue_script(
			'noholdpay-checkout',
			NOHOLDPAY_PLUGIN_URL . 'assets/js/noholdpay-checkout.js',
			array('jquery', 'wc-checkout'),
			NOHOLDPAY_VERSION,
			true
		);
		wp_localize_script('noholdpay-checkout', 'noholdpayCheckout', array('methods' => array_keys($rules)));
	}

	/**
	 * Tell the classic checkout which method the totals it just received are
	 * for. The key matches no element, so WooCommerce replaces nothing with it.
	 *
	 * @param array $fragments
	 * @return array
	 */
	public static function report_synced_method($fragments) {
		if (is_array($fragments) && WC()->session) {
			$fragments['noholdpay-synced-method'] = esc_html((string) WC()->session->get('chosen_payment_method'));
		}
		return $fragments;
	}

	// ---------------------------------------------------------------------
	// Block checkout
	// ---------------------------------------------------------------------

	/**
	 * Give the block checkout the tags and the method its totals are for, and a
	 * way to correct that method.
	 *
	 * Recent WooCommerce sends the method to the server as the buyer changes it.
	 * Older versions do not, so the script compares the two and asks for an
	 * update only when they still differ.
	 *
	 * @return void
	 */
	public static function register_blocks_integration() {
		if (!function_exists('woocommerce_store_api_register_endpoint_data') || !function_exists('woocommerce_store_api_register_update_callback')) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(array(
			'endpoint'        => 'cart',
			'namespace'       => self::BLOCKS_NAMESPACE,
			'data_callback'   => array(__CLASS__, 'blocks_cart_data'),
			'schema_callback' => array(__CLASS__, 'blocks_cart_schema'),
			'schema_type'     => ARRAY_A,
		));
		woocommerce_store_api_register_update_callback(array(
			'namespace' => self::BLOCKS_NAMESPACE,
			'callback'  => array(__CLASS__, 'blocks_set_method'),
		));
	}

	/**
	 * @return array
	 */
	public static function blocks_cart_data() {
		$tags = array();
		foreach (self::current_tags() as $gateway_id => $tag) {
			$tags[] = array('method' => $gateway_id, 'text' => $tag['text'], 'type' => $tag['type']);
		}
		return array(
			'method' => WC()->session ? (string) WC()->session->get('chosen_payment_method') : '',
			'tags'   => $tags,
		);
	}

	/**
	 * @return array
	 */
	public static function blocks_cart_schema() {
		return array(
			'method' => array(
				'description' => __('Payment method the totals were calculated for.', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'string',
				'context'     => array('view', 'edit'),
				'readonly'    => true,
			),
			'tags'   => array(
				'description' => __('Discount or fee shown beside each NoHoldPay payment method.', 'noholdpay-non-custodial-crypto-payments'),
				'type'        => 'array',
				'context'     => array('view', 'edit'),
				'readonly'    => true,
				'items'       => array('type' => 'object'),
			),
		);
	}

	/**
	 * @param array $data
	 * @return void
	 */
	public static function blocks_set_method($data) {
		$gateway_id = (is_array($data) && isset($data['payment_method']) && is_string($data['payment_method'])) ? wc_clean($data['payment_method']) : '';
		$available  = WC()->payment_gateways()->get_available_payment_gateways();
		if (!WC()->session || !isset($available[$gateway_id])) {
			return;
		}
		WC()->session->set('chosen_payment_method', $gateway_id);
		WC()->cart->calculate_totals();
	}
}
