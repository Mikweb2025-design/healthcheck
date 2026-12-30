<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Why does the daily push not bring data? The phone reaches the server (the shortcut runs, the token is fine) but every
 * list it reads from Apple Health is empty: iOS gives the shortcut no data (access to a Health category was never granted or was
 * revoked, or the phone was locked). The app says so, and the shortcut shows the outcome as a notification at the end of a run.
 */
final class PushDiag {
	/** the phone reaches us but no run brought a sample for this long */
	public const SILENT_AFTER_S = 36 * 3600;
	/** a phone that has not pushed for this long is simply "not pushing", not "pushing empty" */
	public const PUSHING_WITHIN_S = 3 * 86400;

	/** heart rate or sleep this recent are arriving, whatever the last run of the shortcut brought */
	public const VITALS_WITHIN_DAYS = 2;

	private const SHORT = [
		'steps' => ['de' => 'Schritte', 'en' => 'steps', 'it' => 'passi', 'es' => 'pasos'],
		'active_energy' => ['de' => 'Energie', 'en' => 'energy', 'it' => 'energia', 'es' => 'energía'],
		'distance' => ['de' => 'Strecke', 'en' => 'distance', 'it' => 'distanza', 'es' => 'distancia'],
		'flights' => ['de' => 'Etagen', 'en' => 'floors', 'it' => 'piani', 'es' => 'pisos'],
		'sleep' => ['de' => 'Schlaf', 'en' => 'sleep', 'it' => 'sonno', 'es' => 'sueño'],
		'resting_hr' => ['de' => 'Ruhepuls', 'en' => 'resting HR', 'it' => 'battito a riposo', 'es' => 'FC en reposo'],
		'heart_rate' => ['de' => 'Puls', 'en' => 'heart rate', 'it' => 'battito', 'es' => 'pulso'],
		'spo2' => ['de' => 'Blutsauerstoff', 'en' => 'blood oxygen', 'it' => 'ossigeno', 'es' => 'oxígeno'],
	];

	/** version of the shortcut that ships with the app ("client": "shortcut-4"); raise it together with shortcuts/build_shortcut.py */
	public const SHORTCUT_VERSION = 4;

	/**
	 * Silent phone: pushes keep arriving after the last one that carried samples.
	 *
	 * @param int|null $lastAt time of the last push of any kind
	 * @param int|null $dataAt time of the last push that carried at least one sample (or a stand-in: the end of the newest pushed day)
	 * @return array{hours:int}|null hours without data, null when all is as it should be
	 */
	public static function silent(?int $lastAt, ?int $dataAt, int $now): ?array {
		if ($lastAt === null || $dataAt === null) {
			return null;
		}
		if ($lastAt < $now - self::PUSHING_WITHIN_S || $lastAt <= $dataAt) {
			return null;
		}
		$age = $now - $dataAt;
		return $age > self::SILENT_AFTER_S ? ['hours' => intdiv($age, 3600)] : null;
	}

	/**
	 * Cut-off run: the shortcut brought steps but no heart rate, resting heart rate or sleep. Only worth a warning when those values are really
	 * missing: not when another channel (Export.zip, Android) has them, and not for a run that is long over.
	 *
	 * @param array<string,int> $types samples per type in the last run of the shortcut
	 * @param string|null $vitalDay newest stored day with heart rate, resting heart rate or sleep, from any channel
	 * @param string|null $exportDay newest day of the last Export.zip import
	 * @param int $exportDays an export this recent counts as the user's way to deliver these values
	 */
	public static function cut(array $types, ?int $lastAt, int $now, ?string $vitalDay, ?string $exportDay, string $today, int $exportDays): bool {
		if (($types['steps'] ?? 0) <= 0 || ($types['heart_rate'] ?? 0) > 0 || ($types['resting_hr'] ?? 0) > 0 || ($types['sleep'] ?? 0) > 0) {
			return false;
		}
		if ($lastAt === null || $lastAt < $now - self::PUSHING_WITHIN_S) {
			return false;
		}
		if ($vitalDay === null) {
			return true;
		}
		$window = $exportDay !== null && $exportDay >= Insights::addDays($today, -$exportDays) ? $exportDays : self::VITALS_WITHIN_DAYS;
		return $vitalDay < Insights::addDays($today, -$window);
	}

	/** a shortcut from an earlier app version; hand-built ones without a version are left alone */
	public static function outdated(string $client): bool {
		return preg_match('/^shortcut-(\d+)$/', trim($client), $m) === 1 && (int)$m[1] < self::SHORTCUT_VERSION;
	}

	/** stand-in for a missing "last data" time: the day after the newest pushed day (the push of that day may be the last one) */
	public static function standIn(?string $lastDay, \DateTimeZone $tz): ?int {
		if ($lastDay === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $lastDay)) {
			return null;
		}
		$d = \DateTimeImmutable::createFromFormat('!Y-m-d', $lastDay, $tz);
		return $d === false ? null : $d->modify('+1 day')->getTimestamp();
	}

	/**
	 * The text the shortcut shows when a run is over.
	 *
	 * @param array<string,int> $types samples per type in this run
	 * @param string $client "client" of the payload: an installed shortcut never updates itself, so an old one is told to be replaced
	 */
	public static function notice(string $lang, int $samples, array $types, string $client = ''): string {
		$lang = isset(self::SHORT['steps'][$lang]) ? $lang : 'en';
		if ($samples > 0) {
			$parts = [];
			foreach (self::SHORT as $k => $names) {
				if (($types[$k] ?? 0) > 0) {
					$parts[] = $names[$lang] . ' ' . $types[$k];
				}
			}
			$head = [
				'de' => '✓ %d Messwerte gesendet', 'en' => '✓ %d samples sent',
				'it' => '✓ %d misure inviate', 'es' => '✓ %d mediciones enviadas',
			][$lang];
			return sprintf($head, $samples) . ($parts === [] ? '' : ': ' . implode(', ', $parts)) . (self::outdated($client) ? [
				'de' => ' · Alter Kurzbefehl: bitte in Health Check neu installieren (Daten → Automatische Übertragung).',
				'en' => ' · Old shortcut: please install it again from Health Check (Data → Automatic push).',
				'it' => ' · Comando vecchio: reinstallalo da Health Check (Dati → Invio automatico).',
				'es' => ' · Atajo antiguo: vuelve a instalarlo desde Health Check (Datos → Envío automático).',
			][$lang] : '');
		}
		return [
			'de' => 'Keine Daten aus Health gelesen. Einstellungen → Health → Datenzugriff & Geräte → Kurzbefehle: alle Kategorien einschalten, iPhone entsperren, Kurzbefehl einmal von Hand starten.',
			'en' => 'No data read from Health. Settings → Health → Data Access & Devices → Shortcuts: turn on every category, unlock the iPhone, run the shortcut once by hand.',
			'it' => 'Nessun dato letto da Salute. Impostazioni → Salute → Accesso ai dati e dispositivi → Comandi rapidi: attiva tutte le categorie, sblocca l’iPhone e lancia il comando una volta a mano.',
			'es' => 'No se han leído datos de Salud. Ajustes → Salud → Acceso a datos y dispositivos → Atajos: activa todas las categorías, desbloquea el iPhone y ejecuta el atajo una vez a mano.',
		][$lang];
	}
}
