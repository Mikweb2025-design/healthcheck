<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Text of the reminder for check-ups and vaccinations (Nextcloud notification), in the reader's language. The notification never names an
 * entry (it can show on a lock screen): it only says how many are due. A reminder only, no medical advice.
 */
final class PreventMessages {
	public const SUBJECTS = ['prevent_due'];

	private const T = [
		'prevent_due_t' => ['de' => 'Vorsorge & Impfpass', 'en' => 'Check-ups & vaccinations', 'it' => 'Prevenzione e vaccini', 'es' => 'Prevención y vacunas'],
		'prevent_due_m' => [
			'de' => '{n} Impfung(en) oder Vorsorgetermin(e) fällig oder bald fällig. Öffne Health Check, um sie anzusehen. Nur eine Erinnerung, kein medizinischer Rat.',
			'en' => '{n} vaccination(s) or check-up(s) due or coming up. Open Health Check to see them. A reminder only, not medical advice.',
			'it' => '{n} vaccino/i o controllo/i da fare o in scadenza. Apri Health Check per vederli. Solo un promemoria, non un consiglio medico.',
			'es' => '{n} vacuna(s) o revisión(es) pendiente(s) o próximas. Abre Health Check para verlas. Es solo un recordatorio, no un consejo médico.',
		],
	];

	/** @return array{0:string,1:string}|null title and message, null for a subject that is not ours */
	public static function notification(string $subject, array $p, string $lang): ?array {
		if (!in_array($subject, self::SUBJECTS, true)) {
			return null;
		}
		$lang = Messages::lang($lang);
		return [self::t('prevent_due_t', $lang, $p), self::t('prevent_due_m', $lang, $p)];
	}

	public static function t(string $key, string $lang, array $p = []): string {
		$s = self::T[$key][$lang] ?? self::T[$key]['en'] ?? $key;
		foreach ($p as $k => $v) {
			$s = str_replace('{' . $k . '}', (string)$v, $s);
		}
		return $s;
	}

	/** keys of the table, for the tests */
	public static function keys(): array {
		return array_keys(self::T);
	}

	public static function languages(string $key): array {
		return array_keys(self::T[$key] ?? []);
	}
}
