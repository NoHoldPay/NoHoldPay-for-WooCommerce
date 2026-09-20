<?php
/**
 * Awaiting-payment customer email (HTML).
 *
 * Override by copying to yourtheme/woocommerce/emails/noholdpay-awaiting-payment.php
 *
 * @package NoHoldPay
 */

if (!defined('ABSPATH')) {
	exit;
}

do_action('woocommerce_email_header', $email_heading, $email); ?>

<?php /* translators: %s: customer first name */ ?>
<p><?php printf(esc_html__('Hi %s,', 'noholdpay-non-custodial-crypto-payments'), esc_html($order->get_billing_first_name())); ?></p>

<p><?php esc_html_e('Your order is placed, but we have not received the crypto payment yet. You can finish paying whenever you are ready.', 'noholdpay-non-custodial-crypto-payments'); ?></p>

<?php if (!empty($pay_url)) : ?>
	<p style="margin:0 0 16px;">
		<a href="<?php echo esc_url($pay_url); ?>" style="display:inline-block;padding:12px 22px;border-radius:6px;background:#111111;color:#ffffff;font-weight:600;text-decoration:none;"><?php esc_html_e('Pay for this order', 'noholdpay-non-custodial-crypto-payments'); ?></a>
	</p>
	<p style="margin:0 0 24px;font-size:13px;">
		<?php esc_html_e('This takes you back to the payment page for this order, at the amount you were quoted. If the button does not work, copy this address into your browser:', 'noholdpay-non-custodial-crypto-payments'); ?>
		<br /><span style="word-break:break-all;"><?php echo esc_html($pay_url); ?></span>
	</p>
<?php else : ?>
	<p><?php esc_html_e('This order can no longer be paid online. Please contact us if you would still like to complete it.', 'noholdpay-non-custodial-crypto-payments'); ?></p>
<?php endif; ?>

<?php
do_action('woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email);
do_action('woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email);
do_action('woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email);

if ($additional_content) {
	echo wp_kses_post(wpautop(wptexturize($additional_content)));
}

do_action('woocommerce_email_footer', $email);
