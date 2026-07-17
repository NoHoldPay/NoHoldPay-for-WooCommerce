<?php
/**
 * Coin icons for the admin group builder.
 *
 * Common coins ship as SVGs under assets/icons/ and are served with a direct
 * plugin URL (no admin-ajax, no outbound fetch). Unknown symbols get an empty
 * icon URL so the builder shows its letter monogram.
 */

if (!defined('ABSPATH')) {
	exit;
}

class NoHoldPay_Icons {

	/** Symbols whose bundled filename differs from the coin symbol. */
	private static $alias = array(
		'pol'  => 'matic',
		'gram' => 'ton',
	);

	/**
	 * Direct plugin-asset URL for a coin symbol's bundled SVG, or empty when the
	 * symbol has no bundled icon (the builder then shows its letter monogram).
	 *
	 * @param string $symbol
	 * @return string Empty when no bundled icon is available.
	 */
	public static function icon_url($symbol) {
		$s = self::slug($symbol);
		if ($s === '') {
			return '';
		}
		return self::bundled_url($s);
	}

	/**
	 * Absolute filesystem path to a bundled SVG, if present.
	 *
	 * @param string $s slug
	 * @return string Empty when not bundled.
	 */
	private static function bundled_path($s) {
		$names = array($s);
		if (isset(self::$alias[$s])) {
			$names[] = self::$alias[$s];
		}
		foreach ($names as $name) {
			// Only allow the sanitized slug characters into the path.
			if ($name === '' || !preg_match('/^[a-z0-9]+$/', $name)) {
				continue;
			}
			$path = NOHOLDPAY_PLUGIN_DIR . 'assets/icons/' . $name . '.svg';
			if (is_readable($path)) {
				return $path;
			}
		}
		return '';
	}

	/**
	 * Public URL for a bundled SVG, if present.
	 *
	 * @param string $s slug
	 * @return string
	 */
	private static function bundled_url($s) {
		$path = self::bundled_path($s);
		if ($path === '') {
			return '';
		}
		$url = NOHOLDPAY_PLUGIN_URL . 'assets/icons/' . basename($path);
		if (defined('NOHOLDPAY_VERSION') && NOHOLDPAY_VERSION) {
			$url = add_query_arg('ver', NOHOLDPAY_VERSION, $url);
		}
		return $url;
	}

	private static function slug($symbol) {
		$s = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) $symbol));
		return substr($s, 0, 32);
	}
}
