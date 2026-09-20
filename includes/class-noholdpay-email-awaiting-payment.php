<?php
/**
 * Customer email: a crypto checkout is open and waiting to be paid.
 *
 * WooCommerce ships no customer email for an order that is merely awaiting
 * payment, so a buyer who closes the tab mid-checkout, or loses the link, has
 * nothing to come back to. This is that email, and it carries WooCommerce's own
 * pay-for-order link rather than the original hosted-checkout URL: a crypto quote
 * is rate-locked for a payment window and goes stale, whereas the pay-for-order
 * link asks this plugin for a fresh quote at the moment the buyer clicks it.
 *
 * Only the long-stable WC_Email surface is used (send/is_enabled/template_base,
 * unchanged since WooCommerce 5.0), so this works across the range the plugin
 * declares support for.
 */

if (!defined('ABSPATH')) {
	exit;
}

if (!class_exists('WC_Email')) {
	return;
}

if (!class_exists('NoHoldPay_Email_Awaiting_Payment')) :

	/**
	 * Awaiting-payment customer email.
	 */
	class NoHoldPay_Email_Awaiting_Payment extends WC_Email {

		/**
		 * Constructor.
		 */
		public function __construct() {
			$this->id             = 'noholdpay_awaiting_payment';
			$this->customer_email = true;
			$this->title          = __('Crypto payment waiting', 'noholdpay-non-custodial-crypto-payments');
			$this->description    = __('Sent to the buyer when a crypto checkout opens, with a link they can use to come back and finish paying.', 'noholdpay-non-custodial-crypto-payments');
			$this->template_html  = 'emails/noholdpay-awaiting-payment.php';
			$this->template_plain = 'emails/plain/noholdpay-awaiting-payment.php';
			$this->template_base  = NOHOLDPAY_PLUGIN_DIR . 'templates/';
			$this->placeholders   = array(
				'{order_date}'   => '',
				'{order_number}' => '',
			);

			add_action('noholdpay_awaiting_payment_notification', array($this, 'trigger'), 10, 2);

			parent::__construct();
		}

		/**
		 * @return string
		 */
		public function get_default_subject() {
			return __('Finish paying for your {site_title} order', 'noholdpay-non-custodial-crypto-payments');
		}

		/**
		 * @return string
		 */
		public function get_default_heading() {
			return __('Your order is waiting for payment', 'noholdpay-non-custodial-crypto-payments');
		}

		/**
		 * @return string
		 */
		public function get_default_additional_content() {
			return __('Thanks for shopping with us.', 'noholdpay-non-custodial-crypto-payments');
		}

		/**
		 * Send the email.
		 *
		 * @param int            $order_id
		 * @param WC_Order|false $order
		 */
		public function trigger($order_id, $order = false) {
			$this->setup_locale();

			if ($order_id && !is_a($order, 'WC_Order')) {
				$order = wc_get_order($order_id);
			}

			if (is_a($order, 'WC_Order')) {
				$this->object                         = $order;
				$this->recipient                      = $this->object->get_billing_email();
				$this->placeholders['{order_date}']   = wc_format_datetime($this->object->get_date_created());
				$this->placeholders['{order_number}'] = $this->object->get_order_number();
			}

			if ($this->is_enabled() && $this->get_recipient()) {
				$this->send($this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments());
			}

			$this->restore_locale();
		}

		/**
		 * WooCommerce's pay-for-order URL for this order, or '' when there is none.
		 *
		 * Empty once the order stops being payable, which is what the templates
		 * branch on so a stale email never renders a dead button.
		 *
		 * @return string
		 */
		public function get_pay_url() {
			if (!$this->object instanceof WC_Order) {
				return '';
			}

			// Straight to the payment page the buyer already has. Going back
			// through the store to be re-quoted would open a second checkout for
			// the same order, and the rate is locked on the one they started.
			$checkout = (string) $this->object->get_meta('_noholdpay_checkout_url');
			$expires  = (int) $this->object->get_meta('_noholdpay_expires_at');
			if ($checkout !== '' && $expires > time()) {
				return $checkout;
			}

			// Past its window that link is a dead end, so fall back to the store,
			// which issues a fresh quote on arrival.
			return $this->object->needs_payment() ? $this->object->get_checkout_payment_url() : '';
		}

		/**
		 * @return string
		 */
		public function get_content_html() {
			return wc_get_template_html(
				$this->template_html,
				array(
					'order'              => $this->object,
					'pay_url'            => $this->get_pay_url(),
					'email_heading'      => $this->get_heading(),
					'additional_content' => $this->get_additional_content(),
					'sent_to_admin'      => false,
					'plain_text'         => false,
					'email'              => $this,
				),
				'',
				$this->template_base
			);
		}

		/**
		 * @return string
		 */
		public function get_content_plain() {
			return wc_get_template_html(
				$this->template_plain,
				array(
					'order'              => $this->object,
					'pay_url'            => $this->get_pay_url(),
					'email_heading'      => $this->get_heading(),
					'additional_content' => $this->get_additional_content(),
					'sent_to_admin'      => false,
					'plain_text'         => true,
					'email'              => $this,
				),
				'',
				$this->template_base
			);
		}
	}

endif;
