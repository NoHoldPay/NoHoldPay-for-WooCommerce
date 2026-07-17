<?php
/**
 * Coin-group helpers, shared by the gateways, the group builder, and the
 * webhook. Groups are stored as a JSON string in the base gateway settings.
 */

if (!defined('ABSPATH')) {
	exit;
}

class NoHoldPay_Groups {

	/**
	 * Decode the configured coin groups, keeping only enabled, well-formed ones,
	 * sorted by sort order. Reads the saved setting (already clean JSON).
	 *
	 * @return array
	 */
	public static function load() {
		$groups = json_decode((string) NoHoldPay_API::get_setting('token_groups', '[]'), true);
		if (!is_array($groups)) {
			return array();
		}

		$out = array();
		foreach ($groups as $g) {
			if (!is_array($g) || empty($g['name']) || empty($g['tokens']) || !is_array($g['tokens'])) {
				continue;
			}
			if (isset($g['enabled']) && !$g['enabled']) {
				continue;
			}
			if (empty($g['id'])) {
				$g['id'] = md5($g['name']);
			}
			$out[] = $g;
		}

		usort($out, function ($a, $b) {
			$sa = isset($a['sort_order']) ? (int) $a['sort_order'] : 0;
			$sb = isset($b['sort_order']) ? (int) $b['sort_order'] : 0;
			return $sa - $sb;
		});

		return $out;
	}

	/**
	 * The group's CHAIN:SYMBOL tokens, with its default coin first so the hosted
	 * checkout opens on it.
	 *
	 * @param array $group
	 * @return array
	 */
	public static function order_tokens(array $group) {
		$tokens = array_values($group['tokens']);
		if (!empty($group['default_token']) && in_array($group['default_token'], $tokens, true)) {
			$rest = array_values(array_diff($tokens, array($group['default_token'])));
			$tokens = array_merge(array($group['default_token']), $rest);
		}
		return $tokens;
	}

	/**
	 * The union of every enabled group's coins. Used to keep a merchant's
	 * coin restriction in force when no single group is resolvable.
	 *
	 * @return array
	 */
	public static function union_tokens() {
		$union = array();
		foreach (self::load() as $g) {
			foreach ($g['tokens'] as $t) {
				$union[$t] = true;
			}
		}
		return array_keys($union);
	}

	/**
	 * Validate and normalise posted coin-group JSON: drop incomplete groups (no
	 * name or no coins), strip any HTML from the name/description (they surface at
	 * checkout), cap lengths, sanitise ids, and re-index sort order. Returns a
	 * JSON string safe to store. The caller must pass an unslashed string.
	 *
	 * @param string $json
	 * @return string
	 */
	public static function sanitize($json) {
		$groups = json_decode((string) $json, true);
		if (!is_array($groups)) {
			return '[]';
		}

		$clean = array();
		$index = 0;

		foreach ($groups as $g) {
			if (!is_array($g)) {
				continue;
			}

			$name = isset($g['name']) ? trim(wp_strip_all_tags((string) $g['name'])) : '';

			$tokens = array();
			if (isset($g['tokens']) && is_array($g['tokens'])) {
				foreach ($g['tokens'] as $t) {
					$t = trim((string) $t);
					if ($t !== '' && strpos($t, ':') !== false) {
						$tokens[] = $t;
					}
				}
				$tokens = array_values(array_unique($tokens));
			}

			if ($name === '' || empty($tokens)) {
				continue;
			}

			$default = isset($g['default_token']) ? trim((string) $g['default_token']) : '';
			if ($default !== '' && !in_array($default, $tokens, true)) {
				$default = '';
			}

			$id = (isset($g['id']) && $g['id'] !== '') ? preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $g['id']) : '';
			if ($id === '') {
				$id = substr(md5($name . $index . uniqid('', true)), 0, 12);
			}

			$clean[] = array(
				'id'            => $id,
				'name'          => self::cap($name, 50),
				'description'   => isset($g['description']) ? self::cap(trim(wp_strip_all_tags((string) $g['description'])), 200) : '',
				'image'         => isset($g['image']) ? substr(trim((string) $g['image']), 0, 500) : '',
				'tokens'        => $tokens,
				'default_token' => $default,
				'enabled'       => !isset($g['enabled']) || !empty($g['enabled']),
				'restrict'      => !isset($g['restrict']) || !empty($g['restrict']),
				'sort_order'    => $index,
			);
			$index++;
		}

		return wp_json_encode($clean);
	}

	/**
	 * Cap a string to $len characters (multibyte-safe when available).
	 *
	 * @param string $s
	 * @param int    $len
	 * @return string
	 */
	private static function cap($s, $len) {
		return function_exists('mb_substr') ? mb_substr($s, 0, $len) : substr($s, 0, $len);
	}
}
