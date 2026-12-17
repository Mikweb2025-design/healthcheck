<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/** Texts of the public emergency page and of the "your pass was opened" notification, in en/de/it. */
final class EmergencyMessages {
	public const SUBJECT = 'emergency_opened';

	private const T = [
		'title' => ['en' => 'Emergency information', 'de' => 'Notfallinformation', 'it' => 'Informazioni di emergenza'],
		'blood' => ['en' => 'Blood group', 'de' => 'Blutgruppe', 'it' => 'Gruppo sanguigno'],
		'age' => ['en' => 'Age', 'de' => 'Alter', 'it' => 'Età'],
		'years' => ['en' => 'years', 'de' => 'Jahre', 'it' => 'anni'],
		'allergies' => ['en' => 'ALLERGIES', 'de' => 'ALLERGIEN', 'it' => 'ALLERGIE'],
		'allergies_none' => ['en' => 'No known allergies', 'de' => 'Keine bekannten Allergien', 'it' => 'Nessuna allergia nota'],
		'conditions' => ['en' => 'Conditions', 'de' => 'Erkrankungen', 'it' => 'Patologie'],
		'conditions_none' => ['en' => 'No known conditions', 'de' => 'Keine bekannten Erkrankungen', 'it' => 'Nessuna patologia nota'],
		'implants' => ['en' => 'Implants and devices', 'de' => 'Implantate und Geräte', 'it' => 'Impianti e dispositivi'],
		'donor' => ['en' => 'Organ donor', 'de' => 'Organspender', 'it' => 'Donatore di organi'],
		'donor_yes' => ['en' => 'Yes', 'de' => 'Ja', 'it' => 'Sì'],
		'donor_no' => ['en' => 'No', 'de' => 'Nein', 'it' => 'No'],
		'meds' => ['en' => 'Medications', 'de' => 'Medikamente', 'it' => 'Farmaci'],
		'meds_none' => ['en' => 'No regular medication', 'de' => 'Keine regelmäßigen Medikamente', 'it' => 'Nessun farmaco regolare'],
		'contacts' => ['en' => 'Emergency contacts', 'de' => 'Notfallkontakte', 'it' => 'Contatti di emergenza'],
		'doctor' => ['en' => 'Family doctor', 'de' => 'Hausarzt', 'it' => 'Medico di famiglia'],
		'call' => ['en' => 'Call', 'de' => 'Anrufen', 'it' => 'Chiama'],
		'note' => ['en' => 'Note', 'de' => 'Hinweis', 'it' => 'Nota'],
		'updated' => ['en' => 'Last updated', 'de' => 'Zuletzt aktualisiert', 'it' => 'Ultimo aggiornamento'],
		'disclaimer' => [
			'en' => 'Written by the person themselves and not checked by anyone. Not a medical device. Check with the patient or the documents when possible.',
			'de' => 'Von der Person selbst angegeben und von niemandem geprüft. Kein Medizinprodukt. Wenn möglich mit Patient oder Unterlagen abgleichen.',
			'it' => 'Scritto dalla persona stessa e non verificato da nessuno. Non è un dispositivo medico. Se possibile, controllare con il paziente o i documenti.',
		],
		'empty' => ['en' => 'This pass has no details yet.', 'de' => 'Dieser Pass enthält noch keine Angaben.', 'it' => 'Questo pass non contiene ancora dati.'],
		'notfound_title' => ['en' => 'Not found', 'de' => 'Nicht gefunden', 'it' => 'Non trovato'],
		'unit_tablet' => ['en' => 'tablet', 'de' => 'Tablette', 'it' => 'compressa'],
		'unit_capsule' => ['en' => 'capsule', 'de' => 'Kapsel', 'it' => 'capsula'],
		'unit_drop' => ['en' => 'drop', 'de' => 'Tropfen', 'it' => 'goccia'],
		'unit_puff' => ['en' => 'puff', 'de' => 'Hub', 'it' => 'puff'],
		'unit_patch' => ['en' => 'patch', 'de' => 'Pflaster', 'it' => 'cerotto'],
		'unit_unit' => ['en' => 'unit', 'de' => 'Einheit', 'it' => 'unità'],
		'notif_t' => ['en' => 'Your emergency pass was opened', 'de' => 'Dein Notfallpass wurde geöffnet', 'it' => 'Il tuo pass di emergenza è stato aperto'],
		'notif_m' => [
			'en' => 'Someone opened the link or QR code of your emergency pass. If this was not expected, regenerate or revoke the pass in Health Check.',
			'de' => 'Jemand hat den Link oder QR-Code deines Notfallpasses geöffnet. Falls das unerwartet war, erzeuge den Pass neu oder widerrufe ihn in Health Check.',
			'it' => 'Qualcuno ha aperto il link o il codice QR del tuo pass di emergenza. Se non te lo aspettavi, rigenera o revoca il pass in Health Check.',
		],
	];

	public static function t(string $key, string $lang): string {
		return self::T[$key][$lang] ?? self::T[$key]['en'] ?? $key;
	}

	/** @return list<string> */
	public static function keys(): array {
		return array_keys(self::T);
	}

	public static function languages(string $key): array {
		return array_keys(self::T[$key] ?? []);
	}

	/** @return array{0:string,1:string}|null title and message, null for a subject that is not ours */
	public static function notification(string $subject, string $lang): ?array {
		if ($subject !== self::SUBJECT) {
			return null;
		}
		$lang = in_array($lang, Emergency::LANGS, true) ? $lang : 'en';
		return [self::t('notif_t', $lang), self::t('notif_m', $lang)];
	}

	/** "10 mg", "1 tablet", "0.5 g" */
	public static function dose(?float $dose, string $unit, string $lang): string {
		if ($dose === null) {
			return '';
		}
		$n = rtrim(rtrim(number_format($dose, 3, $lang === 'en' ? '.' : ',', ''), '0'), $lang === 'en' ? '.' : ',');
		$u = match ($unit) {
			'iu' => 'IU', 'mg', 'mcg', 'g', 'ml' => $unit,
			'' => '',
			default => self::T['unit_' . $unit][$lang] ?? $unit,
		};
		return trim($n . ' ' . $u);
	}
}
