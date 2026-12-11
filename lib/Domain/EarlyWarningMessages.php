<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/** Server side texts of Early Warning (Nextcloud notification). The UI texts are in js/hc-i18n-090.js. Wording: deviation from the own normal, never a diagnosis. */
final class EarlyWarningMessages {
	private const LANGS = ['de', 'en', 'it', 'es'];

	private const T = [
		'title' => ['de' => 'Frühwarnung: dein Körper weicht von deinem Normalwert ab', 'en' => 'Early warning: your body deviates from your normal',
			'it' => 'Allerta precoce: il tuo corpo si discosta dalla tua norma', 'es' => 'Alerta temprana: tu cuerpo se aleja de tu normalidad'],
		'message' => ['de' => 'Seit mindestens zwei Tagen weichen mehrere Werte von deinem eigenen Normalbereich ab: {signals}. Das ist keine Diagnose. Ruh dich aus, trink genug und lass dich bei Beschwerden oder wenn es anhält ärztlich beraten.',
			'en' => 'For at least two days several values have been away from your own normal range: {signals}. This is not a diagnosis. Rest, drink enough, and see a doctor if you have symptoms or if it persists.',
			'it' => 'Da almeno due giorni diversi valori si discostano dal tuo intervallo abituale: {signals}. Non è una diagnosi. Riposati, bevi a sufficienza e rivolgiti a un medico se hai sintomi o se persiste.',
			'es' => 'Desde hace al menos dos días varios valores se alejan de tu rango habitual: {signals}. No es un diagnóstico. Descansa, bebe suficiente agua y consulta a un médico si tienes síntomas o si persiste.'],
		's_rhr' => ['de' => 'Ruhepuls', 'en' => 'resting heart rate', 'it' => 'frequenza a riposo', 'es' => 'frecuencia cardíaca en reposo'],
		's_hrv' => ['de' => 'HRV', 'en' => 'HRV', 'it' => 'HRV', 'es' => 'HRV'],
		's_resp' => ['de' => 'Atemfrequenz', 'en' => 'respiratory rate', 'it' => 'frequenza respiratoria', 'es' => 'frecuencia respiratoria'],
		's_temp' => ['de' => 'Handgelenktemperatur', 'en' => 'wrist temperature', 'it' => 'temperatura al polso', 'es' => 'temperatura de la muñeca'],
		's_spo2' => ['de' => 'Sauerstoffsättigung', 'en' => 'blood oxygen', 'it' => 'ossigenazione', 'es' => 'oxígeno en sangre'],
		's_sleep' => ['de' => 'Schlafdauer', 'en' => 'sleep duration', 'it' => 'durata del sonno', 'es' => 'duración del sueño'],
		's_eff' => ['de' => 'Schlafeffizienz', 'en' => 'sleep efficiency', 'it' => 'efficienza del sonno', 'es' => 'eficiencia del sueño'],
	];

	public static function t(string $key, string $lang, array $p = []): string {
		$l = in_array($lang, self::LANGS, true) ? $lang : 'en';
		$s = self::T[$key][$l] ?? self::T[$key]['en'] ?? $key;
		foreach ($p as $k => $v) {
			$s = str_replace('{' . $k . '}', (string)$v, $s);
		}
		return $s;
	}

	/** @return array{0:string,1:string}|null title and message for the notification subject "early_warning" */
	public static function notification(string $subject, array $p, string $lang): ?array {
		if ($subject !== 'early_warning') {
			return null;
		}
		$names = [];
		foreach (explode(',', (string)($p['signals'] ?? '')) as $k) {
			if (isset(self::T['s_' . $k])) {
				$names[] = self::t('s_' . $k, $lang);
			}
		}
		return [self::t('title', $lang), self::t('message', $lang, ['signals' => $names === [] ? '–' : implode(', ', $names)])];
	}
}
