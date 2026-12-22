<?php
/**
 * The {coins} placeholder in checkout descriptions.
 *
 * A class of its own, not part of NoHoldPay_API, because the gateways use it while
 * they are being constructed. See the note on loading in the main plugin file.
 */

if (!defined('ABSPATH')) {
	exit;
}

class NoHoldPay_Coins {

	/** Coins named first in a description, when the store accepts them. */
	const FIRST = array('BTC', 'ETH', 'LTC', 'USDT', 'USDC');

	/** How many coins a description names before counting the rest. */
	const NAMED = 5;

	/**
	 * Fill in {coins} in a checkout description.
	 *
	 * Names only coins that can really be paid with, so the text is never a
	 * promise the payment page does not keep. Without a known list it reads
	 * "crypto".
	 *
	 * @param string     $text
	 * @param array|null $tokens A coin group's CHAIN:SYMBOL list; null for every coin.
	 * @return string
	 */
	public static function fill($text, $tokens = null) {
		$text = (string) $text;
		if (strpos($text, '{coins}') === false) {
			return $text;
		}

		if ($tokens === null) {
			$snap    = NoHoldPay_API::get_payable_snapshot();
			$symbols = (is_array($snap) && isset($snap['symbols'])) ? (array) $snap['symbols'] : array();
		} else {
			$symbols = array();
			foreach ((array) $tokens as $token) {
				$symbols[] = substr((string) strrchr((string) $token, ':'), 1);
			}
		}
		$symbols = array_filter(array_unique(array_map(function ($symbol) {
			return preg_replace('/[^A-Za-z0-9.]/', '', (string) $symbol);
		}, $symbols)));

		if (!$symbols) {
			return str_replace('{coins}', __('crypto', 'noholdpay-non-custodial-crypto-payments'), $text);
		}

		$symbols = array_values(array_merge(array_intersect(self::FIRST, $symbols), array_diff($symbols, self::FIRST)));
		if (count($symbols) > self::NAMED) {
			$rest = count($symbols) - self::NAMED;
			// From ten up, a round number: 34 becomes "30+".
			$tens  = $rest - $rest % 10;
			$shown = ($rest > 10 && $rest !== $tens) ? $tens . '+' : (string) $rest;
			$list  = sprintf(
				/* translators: 1: coin symbols, for example BTC, ETH, LTC, 2: how many more, for example 4 or 30+ */
				_n('%1$s and %2$s other coin', '%1$s and %2$s other coins', $rest, 'noholdpay-non-custodial-crypto-payments'),
				implode(', ', array_slice($symbols, 0, self::NAMED)),
				$shown
			);
		} elseif (count($symbols) > 1) {
			$last = array_pop($symbols);
			/* translators: 1: coin symbols, for example BTC, ETH, 2: the last coin symbol */
			$list = sprintf(__('%1$s or %2$s', 'noholdpay-non-custodial-crypto-payments'), implode(', ', $symbols), $last);
		} else {
			$list = $symbols[0];
		}
		return str_replace('{coins}', $list, $text);
	}
}
