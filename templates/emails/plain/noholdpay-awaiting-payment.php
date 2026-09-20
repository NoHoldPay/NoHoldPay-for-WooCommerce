<?php
/**
 * Awaiting-payment customer email (plain text).
 *
 * Override by copying to yourtheme/woocommerce/emails/plain/noholdpay-awaiting-payment.php
 *
 * @package NoHoldPay
 */

if (!defined('ABSPATH')) {
	exit;
}

echo "= " . esc_html(wp_strip_all_tags($email_heading)) . " =\n\n";

/* translators: %s: customer first name */
echo sprintf(esc_html__('Hi %s,', 'noholdpay-non-custodial-crypto-payments'), esc_html($order->get_billing_first_name())) . "\n\n";

echo esc_html__('Your order is placed, but we have not received the crypto payment yet. You can finish paying whenever you are ready.', 'noholdpay-non-custodial-crypto-payments') . "\n\n";

if (!empty($pay_url)) {
	echo esc_html__('Pay for this order:', 'noholdpay-non-custodial-crypto-payments') . "\n";
	echo esc_url_raw($pay_url) . "\n\n";
	echo esc_html__('That takes you back to the payment page for this order, at the amount you were quoted.', 'noholdpay-non-custodial-crypto-payments') . "\n\n";
} else {
	echo esc_html__('This order can no longer be paid online. Please contact us if you would still like to complete it.', 'noholdpay-non-custodial-crypto-payments') . "\n\n";
}

echo "----------------------------------------\n\n";

do_action('woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email);

echo "\n----------------------------------------\n\n";

do_action('woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email);
do_action('woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email);

echo "\n\n----------------------------------------\n\n";

if ($additional_content) {
	echo esc_html(wp_strip_all_tags(wptexturize($additional_content)));
	echo "\n\n----------------------------------------\n\n";
}

echo wp_kses_post(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text')));
