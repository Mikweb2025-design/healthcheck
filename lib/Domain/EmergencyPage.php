<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * The public emergency page as one self-contained HTML document: no script, no external request (no font, image or CDN), inline
 * style only, big readable type, red and white. Every value is escaped. Pure.
 */
final class EmergencyPage {
	public static function csp(): string {
		return "default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";
	}

	private static function e(string $s): string {
		return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	private const CSS = <<<'CSS'
*{box-sizing:border-box}
html{-webkit-text-size-adjust:100%}
body{margin:0;background:#fff;color:#111;font:20px/1.4 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}
.top{background:#c4161c;color:#fff;padding:14px 16px 12px}
.top .k{font-size:15px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;opacity:.95;display:flex;align-items:center;gap:10px}
.top svg{flex:none;width:64px;height:22px}
.top h1{margin:6px 0 0;font-size:34px;line-height:1.1;font-weight:800;overflow-wrap:anywhere}
.top .sub{margin-top:6px;font-size:22px;font-weight:600}
main{max-width:640px;margin:0 auto;padding:12px 12px 24px}
.blood{display:flex;align-items:center;gap:16px;border:4px solid #c4161c;border-radius:20px;padding:10px 16px;margin:0 0 14px}
.blood .lbl{font-size:18px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#7a0b0f}
.blood .val{margin-left:auto;background:#c4161c;color:#fff;font-size:64px;line-height:1;font-weight:900;padding:10px 20px;border-radius:16px;min-width:120px;text-align:center}
.box{border:2px solid #111;border-radius:16px;padding:10px 14px;margin:0 0 14px}
.box h2{margin:0 0 6px;font-size:16px;letter-spacing:.08em;text-transform:uppercase;color:#444}
.box ul{margin:0;padding-left:1.1em}
.box li{margin:2px 0;font-size:24px;font-weight:700;overflow-wrap:anywhere}
.box p{margin:0;font-size:22px;font-weight:600;overflow-wrap:anywhere}
.al{background:#fff1f0;border:4px solid #c4161c}
.al h2{color:#7a0b0f;font-size:20px}
.al li{font-size:30px;font-weight:900;color:#7a0b0f}
.dose{font-weight:600;color:#333;font-size:20px}
.call{display:block;margin:8px 0 0;padding:14px 16px;background:#111;color:#fff;text-decoration:none;border-radius:14px;font-size:24px;font-weight:800;overflow-wrap:anywhere}
.call small{display:block;font-size:16px;font-weight:600;opacity:.85}
.who{font-size:22px;font-weight:700;overflow-wrap:anywhere}
.who span{font-weight:500;color:#444}
.note{white-space:pre-line}
.foot{font-size:15px;color:#333;margin:18px 0 0}
.foot b{display:block;margin-bottom:6px}
.lang{margin:14px 0 0;font-size:16px}
.lang a{display:inline-block;padding:8px 14px;border:2px solid #111;border-radius:10px;margin-right:6px;color:#111;text-decoration:none;font-weight:700}
.lang a[aria-current]{background:#111;color:#fff}
@media (max-width:360px){.top h1{font-size:28px}.blood .val{font-size:52px;min-width:96px}.box li{font-size:21px}.al li{font-size:26px}}
@media print{.call{background:#fff;color:#111;border:2px solid #111}.lang{display:none}}
CSS;

	private const HEART = '<svg viewBox="0 0 64 22" aria-hidden="true" focusable="false"><path d="M1 12h16l4-9 7 17 5-11 3 3h27" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg>';

	private static function shell(string $lang, string $title, string $body): string {
		return "<!DOCTYPE html>\n<html lang=\"" . self::e($lang) . "\">\n<head>\n<meta charset=\"utf-8\">\n<title>" . self::e($title) . "</title>\n"
			. "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n<meta name=\"robots\" content=\"noindex, nofollow, noarchive\">\n"
			. "<meta name=\"referrer\" content=\"no-referrer\">\n<meta name=\"color-scheme\" content=\"light\">\n<meta name=\"format-detection\" content=\"telephone=no\">\n"
			. '<style>' . self::CSS . "</style>\n</head>\n<body>\n" . $body . "\n</body>\n</html>\n";
	}

	/** the same answer for an unknown, revoked or expired token (and for every language) */
	public static function notFound(): string {
		$t = 'Not found · Nicht gefunden · Non trovato';
		return self::shell('en', $t, '<div class="top"><div class="k">' . self::HEART . '</div><h1>' . self::e($t) . '</h1></div>');
	}

	private static function box(string $cls, string $title, string $inner): string {
		return '<section class="box ' . $cls . '"><h2>' . self::e($title) . '</h2>' . $inner . '</section>';
	}

	private static function ul(array $items): string {
		return '<ul>' . implode('', array_map(fn ($x) => '<li>' . self::e((string)$x) . '</li>', $items)) . '</ul>';
	}

	private static function call(string $label, string $tel, string $display, string $lang): string {
		if ($tel === '') {
			return '<p>' . self::e($display) . '</p>';
		}
		return '<a class="call" href="tel:' . self::e($tel) . '"><small>' . self::e(EmergencyMessages::t('call', $lang) . ($label !== '' ? ' · ' . $label : '')) . '</small>' . self::e($display) . '</a>';
	}

	/**
	 * @param array $v result of Emergency::view()
	 * @param string $dateText "last updated" already formatted for the reader
	 */
	public static function html(array $v, string $lang, string $dateText): string {
		$t = fn (string $k) => EmergencyMessages::t($k, $lang);
		$h = [];
		$sub = [];
		if (isset($v['age'])) {
			$sub[] = $t('age') . ' ' . $v['age'] . ' ' . $t('years');
		}
		$h[] = '<header class="top"><div class="k">' . self::HEART . '<span>' . self::e($t('title')) . '</span></div>'
			. (isset($v['name']) ? '<h1>' . self::e((string)$v['name']) . '</h1>' : '')
			. ($sub !== [] ? '<div class="sub">' . self::e(implode(' · ', $sub)) . '</div>' : '') . '</header>';
		$h[] = '<main>';
		if (isset($v['blood'])) {
			$h[] = '<div class="blood"><span class="lbl">' . self::e($t('blood')) . '</span><span class="val">' . self::e((string)$v['blood']) . '</span></div>';
		}
		if (!empty($v['allergies'])) {
			$h[] = self::box('al', $t('allergies'), self::ul($v['allergies']));
		} elseif (!empty($v['allergiesNone'])) {
			$h[] = self::box('', $t('allergies'), '<p>' . self::e($t('allergies_none')) . '</p>');
		}
		if (!empty($v['conditions'])) {
			$h[] = self::box('', $t('conditions'), self::ul($v['conditions']));
		} elseif (!empty($v['conditionsNone'])) {
			$h[] = self::box('', $t('conditions'), '<p>' . self::e($t('conditions_none')) . '</p>');
		}
		if (!empty($v['implants'])) {
			$h[] = self::box('al', $t('implants'), self::ul($v['implants']));
		}
		if (!empty($v['meds'])) {
			$li = array_map(function ($m) use ($lang) {
				$d = EmergencyMessages::dose($m['dose'], (string)$m['unit'], $lang);
				return '<li>' . self::e((string)$m['name']) . ($d !== '' ? ' <span class="dose">' . self::e($d) . '</span>' : '') . '</li>';
			}, $v['meds']);
			$h[] = self::box('', $t('meds'), '<ul>' . implode('', $li) . '</ul>');
		} elseif (!empty($v['medsNone'])) {
			$h[] = self::box('', $t('meds'), '<p>' . self::e($t('meds_none')) . '</p>');
		}
		if (isset($v['donor'])) {
			$h[] = self::box('', $t('donor'), '<p>' . self::e($t('donor_' . $v['donor'])) . '</p>');
		}
		if (!empty($v['contacts'])) {
			$in = '';
			foreach ($v['contacts'] as $c) {
				$who = trim((string)$c['name']);
				$rel = trim((string)$c['relation']);
				$in .= ($who !== '' || $rel !== '' ? '<div class="who">' . self::e($who) . ($rel !== '' ? ' <span>(' . self::e($rel) . ')</span>' : '') . '</div>' : '')
					. self::call('', (string)$c['tel'], (string)$c['phone'], $lang);
			}
			$h[] = self::box('', $t('contacts'), $in);
		}
		if (!empty($v['doctor'])) {
			$dn = trim((string)$v['doctor']['name']);
			$h[] = self::box('', $t('doctor'), ($dn !== '' ? '<div class="who">' . self::e($dn) . '</div>' : '') . self::call('', (string)$v['doctor']['tel'], (string)$v['doctor']['phone'], $lang));
		}
		if (!empty($v['note'])) {
			$h[] = self::box('', $t('note'), '<p class="note">' . self::e((string)$v['note']) . '</p>');
		}
		if (count($v) <= 1) {
			$h[] = '<p>' . self::e($t('empty')) . '</p>';
		}
		$h[] = '<p class="foot"><b>' . self::e($t('updated')) . ': ' . self::e($dateText) . '</b>' . self::e($t('disclaimer')) . '</p>';
		$links = '';
		foreach (Emergency::LANGS as $l) {
			$links .= '<a href="?lang=' . $l . '" hreflang="' . $l . '"' . ($l === $lang ? ' aria-current="true"' : '') . '>' . strtoupper($l) . '</a>';
		}
		$h[] = '<nav class="lang" aria-label="Language">' . $links . '</nav>';
		$h[] = '</main>';
		return self::shell($lang, $t('title') . (isset($v['name']) ? ' – ' . $v['name'] : ''), implode("\n", $h));
	}
}
