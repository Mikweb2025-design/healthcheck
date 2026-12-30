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
		'workout' => ['de' => 'Trainings', 'en' => 'workouts', 'it' => 'allenamenti', 'es' => 'entrenamientos'],
		'spo2' => ['de' => 'Blutsauerstoff', 'en' => 'blood oxygen', 'it' => 'ossigeno', 'es' => 'oxígeno'],
	];

	/** version of the shortcut that ships with the app ("client": "shortcut-7"); raise it together with shortcuts/build_shortcut.py */
	public const SHORTCUT_VERSION = 7;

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

	/** what is wrong with the token field of the shortcut, judged by its form only: empty | address | readonly | form | unknown */
	public static function tokenProblem(string $raw): string {
		$raw = trim($raw);
		return match (true) {
			$raw === '' => 'empty',
			Ingest::findToken($raw) !== null => 'unknown',
			str_contains($raw, '://') => 'address',
			str_starts_with($raw, 'hcr_') => 'readonly',
			default => 'form',
		};
	}

	/** the text the shortcut shows when the server refuses the token; the user is unknown, so the language comes from the request */
	public static function tokenNotice(string $acceptLanguage, string $raw, string $client = ''): string {
		$lang = strtolower(substr(trim($acceptLanguage), 0, 2));
		$lang = isset(self::SHORT['steps'][$lang]) ? $lang : 'en';
		$n = mb_strlen(trim($raw));
		if (self::outdated($client)) {
			// several copies with the same name are easily left on the phone and the old one is started
			return '✗ ' . [
				'de' => 'Alter Kurzbefehl gestartet: löschen und „Health Check iPhone“ starten.', 'en' => 'Old shortcut started: delete it and run “Health Check iPhone”.',
				'it' => 'È partito il comando vecchio: eliminalo e avvia «Health Check iPhone».', 'es' => 'Se inició el atajo antiguo: bórralo y ejecuta «Health Check iPhone».',
			][$lang];
		}
		return '✗ ' . [
			'empty' => ['de' => 'Token fehlt: Das zweite Textfeld im Kurzbefehl ist leer.', 'en' => 'Token missing: the second text field of the shortcut is empty.',
				'it' => 'Token mancante: il secondo campo di testo del comando è vuoto.', 'es' => 'Falta el token: el segundo campo de texto del atajo está vacío.'],
			'address' => ['de' => 'Nur die Adresse, der Token (hc_…) fehlt: ganze Zeile kopieren.', 'en' => 'Only the address, the token (hc_…) is missing: copy the whole line.',
				'it' => 'C’è solo l’indirizzo, manca il token (hc_…): copia tutta la riga.', 'es' => 'Solo está la dirección, falta el token (hc_…): copia toda la línea.'],
			'readonly' => ['de' => 'Das ist der Home-Assistant-Token (hcr_…). Nötig ist der Token hc_….', 'en' => 'This is the Home Assistant token (hcr_…). The hc_… token is needed.',
				'it' => 'Questo è il token di Home Assistant (hcr_…). Serve il token hc_….', 'es' => 'Este es el token de Home Assistant (hcr_…). Hace falta el token hc_….'],
			'form' => ['de' => "Token unvollständig: $n Zeichen statt 48 (hc_…).", 'en' => "Token incomplete: $n characters instead of 48 (hc_…).",
				'it' => "Token incompleto: $n caratteri invece di 48 (hc_…).", 'es' => "Token incompleto: $n caracteres en vez de 48 (hc_…)."],
			'unknown' => ['de' => 'Token ungültig oder ersetzt: neuen erstellen und einfügen.', 'en' => 'Token invalid or replaced: create a new one and paste it.',
				'it' => 'Token non valido o sostituito: creane uno nuovo e incollalo.', 'es' => 'Token no válido o sustituido: crea uno nuevo y pégalo.'],
		][self::tokenProblem($raw)][$lang];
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
