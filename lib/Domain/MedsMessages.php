<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Texts of the reminders for medications and supplements (Nextcloud notifications), in the reader's language. The notification
 * only carries the names of the items when the person switched that on; otherwise it just says how many doses are due.
 */
final class MedsMessages {
	public const SUBJECTS = ['meds_due', 'meds_refill'];

	private const T = [
		'meds_due_t' => ['de' => 'Einnahme fällig', 'en' => 'Time for a dose', 'it' => 'È ora di una dose', 'es' => 'Toca una toma'],
		'meds_due_m' => [
			'de' => '{n} Einnahme(n) fällig. In Health Check als genommen, übersprungen oder später markieren.',
			'en' => '{n} dose(s) due. Open Health Check to mark them as taken, skipped or later.',
			'it' => '{n} assunzione/i in programma. Apri Health Check per segnarle come prese, saltate o rimandate.',
			'es' => '{n} toma(s) pendiente(s). Abre Health Check para marcarlas como tomadas, omitidas o para más tarde.',
		],
		'meds_due_names_m' => [
			'de' => 'Fällig: {names}. In Health Check als genommen, übersprungen oder später markieren.',
			'en' => 'Due now: {names}. Open Health Check to mark them as taken, skipped or later.',
			'it' => 'In programma: {names}. Apri Health Check per segnarle come prese, saltate o rimandate.',
			'es' => 'Pendiente ahora: {names}. Abre Health Check para marcarlas como tomadas, omitidas o para más tarde.',
		],
		'meds_refill_t' => ['de' => 'Bald nachkaufen', 'en' => 'Time to refill', 'it' => 'Da riordinare presto', 'es' => 'Hora de reponer'],
		'meds_refill_m' => [
			'de' => 'Der Vorrat reicht noch etwa {days} Tag(e), bis ca. {day}. Nur eine Erinnerung, kein medizinischer Rat.',
			'en' => 'Your stock lasts about {days} more day(s), until around {day}. A reminder only, not medical advice.',
			'it' => 'La scorta basta ancora per circa {days} giorno/i, fino a circa il {day}. Solo un promemoria, non un consiglio medico.',
			'es' => 'Tu reserva dura unos {days} día(s) más, hasta aproximadamente el {day}. Es solo un recordatorio, no un consejo médico.',
		],
		'meds_refill_names_m' => [
			'de' => '{name}: Der Vorrat reicht noch etwa {days} Tag(e), bis ca. {day}. Nur eine Erinnerung, kein medizinischer Rat.',
			'en' => '{name}: the stock lasts about {days} more day(s), until around {day}. A reminder only, not medical advice.',
			'it' => '{name}: la scorta basta ancora per circa {days} giorno/i, fino a circa il {day}. Solo un promemoria, non un consiglio medico.',
			'es' => '{name}: la reserva dura unos {days} día(s) más, hasta aproximadamente el {day}. Es solo un recordatorio, no un consejo médico.',
		],
	];

	/** @return array{0:string,1:string}|null title and message, null for a subject that is not ours */
	public static function notification(string $subject, array $p, string $lang): ?array {
		if (!in_array($subject, self::SUBJECTS, true)) {
			return null;
		}
		$lang = Messages::lang($lang);
		if (isset($p['day'])) {
			$p['day'] = Messages::day((string)$p['day'], $lang);
		}
		$named = trim((string)($p['names'] ?? $p['name'] ?? '')) !== '';
		$base = $subject === 'meds_due' ? 'meds_due' : 'meds_refill';
		$msg = $base . ($named ? '_names' : '') . '_m';
		return [self::t($base . '_t', $lang, $p), self::t($msg, $lang, $p)];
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
