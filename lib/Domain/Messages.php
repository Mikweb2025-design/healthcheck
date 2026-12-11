<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/** Server side texts (notifications, dashboard widget, calendar). The app UI has its own dictionary in js/hc-i18n.js. */
final class Messages {
	public const LANGS = ['de', 'en', 'it', 'es'];

	public static function lang(?string $l): string {
		$l = strtolower(substr((string)$l, 0, 2));
		return in_array($l, self::LANGS, true) ? $l : 'en';
	}

	private const T = [
		'app' => ['de' => 'Gesundheits-Check', 'en' => 'Health Check', 'it' => 'Health Check', 'es' => 'Health Check'],
		'calendar' => ['de' => 'Sport & Gesundheit', 'en' => 'Sport & Gesundheit', 'it' => 'Sport & Salute', 'es' => 'Deporte y salud'],
		'n_stale_t' => ['de' => 'Bitte neuen Export hochladen', 'en' => 'Please upload a new export', 'it' => 'Carica una nuova esportazione', 'es' => 'Sube una nueva exportación'],
		'n_stale_m' => ['de' => 'Die letzten Gesundheitsdaten sind vom {day} ({days} Tage alt). Export aus der Health-App in den Ordner /Health/Import legen.',
			'en' => 'The latest health data is from {day} ({days} days old). Put an export from the Health app into the folder /Health/Import.',
			'it' => 'Gli ultimi dati sono del {day} ({days} giorni fa). Metti un’esportazione dell’app Salute nella cartella /Health/Import.', 'es' => 'Los últimos datos de salud son del {day} ({days} días de antigüedad). Coloca una exportación de la app Salud en la carpeta /Health/Import.'],
		'n_report_t' => ['de' => 'Neuer Wochenbericht', 'en' => 'New weekly report', 'it' => 'Nuovo report settimanale', 'es' => 'Nuevo informe semanal'],
		'n_report_m' => ['de' => 'Der KI-Wochenbericht bis {day} ist da.', 'en' => 'The AI weekly report up to {day} is ready.', 'it' => 'Il report settimanale IA fino al {day} è pronto.', 'es' => 'El informe semanal de IA hasta el {day} está listo.'],
		'n_import_t' => ['de' => 'Gesundheitsdaten importiert', 'en' => 'Health data imported', 'it' => 'Dati sanitari importati', 'es' => 'Datos de salud importados'],
		'n_import_m' => ['de' => '{days} Tage und {workouts} Trainings, letzter Tag {day}.', 'en' => '{days} days and {workouts} workouts, last day {day}.', 'it' => '{days} giorni e {workouts} allenamenti, ultimo giorno {day}.', 'es' => '{days} días y {workouts} entrenamientos, último día {day}.'],
		'n_error_t' => ['de' => 'Import fehlgeschlagen', 'en' => 'Import failed', 'it' => 'Importazione non riuscita', 'es' => 'Error al importar'],
		'n_error_m' => ['de' => 'Die Datei {file} konnte nicht gelesen werden ({error}).', 'en' => 'The file {file} could not be read ({error}).', 'it' => 'Impossibile leggere il file {file} ({error}).', 'es' => 'No se pudo leer el archivo {file} ({error}).'],
		'n_rest_day_t' => ['de' => 'Heute eher Ruhetag', 'en' => 'Consider a rest day', 'it' => 'Oggi meglio un giorno di riposo', 'es' => 'Hoy quizá toque descansar'],
		'n_rest_day_m' => ['de' => 'Dein Ruhepuls liegt über deinem üblichen Wert bzw. die Erholung ist niedrig. Locker bleiben, gut schlafen. Kein medizinischer Rat.',
			'en' => 'Your resting heart rate is above your usual level or recovery is low. Take it easy and sleep well. Not medical advice.',
			'it' => 'La frequenza a riposo è sopra il tuo valore abituale o il recupero è basso. Vai piano e dormi bene. Non è un consiglio medico.', 'es' => 'Tu frecuencia cardíaca en reposo está por encima de lo habitual o tu recuperación es baja. Tómatelo con calma y duerme bien. No es un consejo médico.'],
		'n_streak_steps_t' => ['de' => '{days} Tage in Folge Schrittziel erreicht', 'en' => 'Step goal reached {days} days in a row', 'it' => 'Obiettivo passi raggiunto {days} giorni di fila', 'es' => 'Objetivo de pasos cumplido {days} días seguidos'],
		'n_streak_steps_m' => ['de' => 'Starke Serie – weiter so!', 'en' => 'Great streak – keep going!', 'it' => 'Ottima serie – continua così!', 'es' => '¡Gran racha, sigue así!'],
		'n_streak_sleep_t' => ['de' => '{days} Nächte in Folge genug Schlaf', 'en' => 'Enough sleep {days} nights in a row', 'it' => 'Sonno sufficiente {days} notti di fila', 'es' => 'Sueño suficiente {days} noches seguidas'],
		'n_streak_sleep_m' => ['de' => 'Dein Schlafziel hält – gute Routine.', 'en' => 'Your sleep goal holds – good routine.', 'it' => 'Il tuo obiettivo di sonno regge – buona routine.', 'es' => 'Cumples tu objetivo de sueño: buena rutina.'],
		'n_weigh_in_t' => ['de' => 'Zeit fürs Wiegen', 'en' => 'Time to weigh in', 'it' => 'È ora di pesarti', 'es' => 'Hora de pesarte'],
		'n_weigh_in_m' => ['de' => 'Letzte Messung vor {days} Tagen ({last} kg). Gewicht in der App eintragen oder die Waage synchronisieren.',
			'en' => 'Last weigh-in {days} days ago ({last} kg). Enter it in the app or sync the scale.',
			'it' => 'Ultima pesata {days} giorni fa ({last} kg). Inseriscila nell’app o sincronizza la bilancia.', 'es' => 'Último peso registrado hace {days} días ({last} kg). Anótalo en la app o sincroniza la báscula.'],
		'n_labs_due_t' => ['de' => 'Blutwerte: nächste Kontrolle fällig', 'en' => 'Lab results: next test due', 'it' => 'Esami del sangue: controllo in scadenza', 'es' => 'Análisis de sangre: toca el próximo control'],
		'n_labs_due_m' => ['de' => 'Laut deinem Intervall ist eine Kontrolle fällig: {panels}. Nur eine Erinnerung, kein medizinischer Rat.', 'en' => 'According to your interval a new test is due: {panels}. A reminder only, not medical advice.', 'it' => 'Secondo il tuo intervallo è in scadenza un controllo: {panels}. Solo un promemoria, non un consiglio medico.', 'es' => 'Según tu intervalo, toca un nuevo control: {panels}. Es solo un recordatorio, no un consejo médico.'],
		'n_bedtime_t' => ['de' => 'Zeit zum Runterfahren', 'en' => 'Time to wind down', 'it' => 'È ora di rilassarsi', 'es' => 'Hora de relajarse'],
		'n_bedtime_m' => ['de' => 'Dein Schlafcoach empfiehlt heute Nacht Bettzeit zwischen {from} und {to}. Bildschirme weg, Licht dimmen. In der App kannst du die Erinnerung pausieren oder ausschalten.', 'en' => 'Your Sleep Coach suggests going to bed between {from} and {to} tonight. Screens off, lights down. You can pause or turn off this reminder in the app.', 'it' => 'Il coach del sonno consiglia di andare a letto tra le {from} e le {to}. Spegni gli schermi e abbassa le luci. Nell’app puoi sospendere o disattivare il promemoria.', 'es' => 'Tu entrenador del sueño te recomienda acostarte esta noche entre las {from} y las {to}. Apaga las pantallas y baja las luces. En la app puedes pausar o desactivar este recordatorio.'],
		'lp_lipids' => ['de' => 'Blutfette', 'en' => 'Blood lipids', 'it' => 'Lipidi', 'es' => 'Lípidos'],
		'lp_glucose' => ['de' => 'Zuckerstoffwechsel', 'en' => 'Blood sugar', 'it' => 'Glicemia', 'es' => 'Glucosa'],
		'lp_thyroid' => ['de' => 'Schilddrüse', 'en' => 'Thyroid', 'it' => 'Tiroide', 'es' => 'Tiroides'],
		'lp_liver' => ['de' => 'Leber', 'en' => 'Liver', 'it' => 'Fegato', 'es' => 'Hígado'],
		'lp_kidney' => ['de' => 'Niere und Harnsäure', 'en' => 'Kidney and uric acid', 'it' => 'Reni e acido urico', 'es' => 'Riñón y ácido úrico'],
		'lp_blood' => ['de' => 'Blutbild', 'en' => 'Blood count', 'it' => 'Emocromo', 'es' => 'Hemograma'],
		'lp_iron' => ['de' => 'Eisen', 'en' => 'Iron', 'it' => 'Ferro', 'es' => 'Hierro'],
		'lp_vitamins' => ['de' => 'Vitamine', 'en' => 'Vitamins', 'it' => 'Vitamine', 'es' => 'Vitaminas'],
		'lp_inflammation' => ['de' => 'Entzündung', 'en' => 'Inflammation', 'it' => 'Infiammazione', 'es' => 'Inflamación'],
		'lp_electrolytes' => ['de' => 'Elektrolyte', 'en' => 'Electrolytes', 'it' => 'Elettroliti', 'es' => 'Electrolitos'],
		'lp_hormones' => ['de' => 'Hormone', 'en' => 'Hormones', 'it' => 'Ormoni', 'es' => 'Hormonas'],
		'lp_other' => ['de' => 'Weitere Werte', 'en' => 'Other values', 'it' => 'Altri valori', 'es' => 'Otros valores'],
		'n_android_stale_t' => ['de' => 'Android sendet keine Daten mehr', 'en' => 'Android is no longer sending data', 'it' => 'Android non invia più dati', 'es' => 'Android ya no envía datos'],
		'n_android_stale_m' => ['de' => 'Seit {hours} Stunden sind keine Daten vom Handy angekommen (Grenze: {limit} Stunden). Health Check Sync auf dem Handy öffnen und prüfen.',
			'en' => 'No data has arrived from the phone for {hours} hours (limit: {limit} hours). Open Health Check Sync on the phone and check it.',
			'it' => 'Da {hours} ore non arrivano dati dal telefono (limite: {limit} ore). Apri Health Check Sync sul telefono e controlla.', 'es' => 'Llevan {hours} horas sin llegar datos del teléfono (límite: {limit} horas). Abre Health Check Sync en el teléfono y revísalo.'],
		'w_empty' => ['de' => 'Noch keine Daten. Export.zip in /Health/Import legen.', 'en' => 'No data yet. Put Export.zip into /Health/Import.', 'it' => 'Ancora nessun dato. Metti Export.zip in /Health/Import.', 'es' => 'Aún no hay datos. Coloca Export.zip en /Health/Import.'],
		'w_sleep' => ['de' => 'Schlaf', 'en' => 'Sleep', 'it' => 'Sonno', 'es' => 'Sueño'],
		'w_recovery' => ['de' => 'Erholung', 'en' => 'Recovery', 'it' => 'Recupero', 'es' => 'Recuperación'],
		'w_movement' => ['de' => 'Bewegung', 'en' => 'Movement', 'it' => 'Movimento', 'es' => 'Movimiento'],
		'w_import' => ['de' => 'Letzter Import: {day}', 'en' => 'Last import: {day}', 'it' => 'Ultima importazione: {day}', 'es' => 'Última importación: {day}'],
		'w_stale' => ['de' => 'Daten {days} Tage alt – bitte neuen Export hochladen', 'en' => 'Data {days} days old – please upload a new export', 'it' => 'Dati vecchi di {days} giorni – carica una nuova esportazione', 'es' => 'Datos de hace {days} días: sube una nueva exportación'],
		'w_open' => ['de' => 'Gesundheits-Check öffnen', 'en' => 'Open Health Check', 'it' => 'Apri Health Check', 'es' => 'Abrir Health Check'],
		'w_hint' => ['de' => '{n} Hinweis(e) – im Gesundheits-Check ansehen', 'en' => '{n} hint(s) – see Health Check', 'it' => '{n} avviso/i – vedi Health Check', 'es' => '{n} aviso(s): ver en Health Check'],
		'c_duration' => ['de' => 'Dauer', 'en' => 'Duration', 'it' => 'Durata', 'es' => 'Duración'],
		'c_distance' => ['de' => 'Strecke', 'en' => 'Distance', 'it' => 'Distanza', 'es' => 'Distancia'],
		'c_energy' => ['de' => 'Aktive Energie', 'en' => 'Active energy', 'it' => 'Energia attiva', 'es' => 'Energía activa'],
		'c_hr' => ['de' => 'Ø Puls', 'en' => 'Avg heart rate', 'it' => 'FC media', 'es' => 'FC media'],
		'c_source' => ['de' => 'Quelle', 'en' => 'Source', 'it' => 'Fonte', 'es' => 'Fuente'],
		'c_auto' => ['de' => 'Automatisch aus dem Gesundheits-Check importiert.', 'en' => 'Imported automatically by Health Check.', 'it' => 'Importato automaticamente da Health Check.', 'es' => 'Importado automáticamente por Health Check.'],
	];

	public const ACTIVITY = [
		'Running' => ['🏃', 'Laufen', 'Running', 'Corsa', 'Carrera'],
		'Walking' => ['🚶', 'Gehen', 'Walking', 'Camminata', 'Caminata'],
		'Hiking' => ['🥾', 'Wandern', 'Hiking', 'Escursione', 'Senderismo'],
		'Cycling' => ['🚴', 'Radfahren', 'Cycling', 'Ciclismo', 'Ciclismo'],
		'Swimming' => ['🏊', 'Schwimmen', 'Swimming', 'Nuoto', 'Natación'],
		'TraditionalStrengthTraining' => ['🏋️', 'Krafttraining', 'Strength training', 'Allenamento forza', 'Entrenamiento de fuerza'],
		'FunctionalStrengthTraining' => ['🏋️', 'Funktionelles Training', 'Functional training', 'Allenamento funzionale', 'Entrenamiento funcional'],
		'HighIntensityIntervalTraining' => ['🔥', 'HIIT', 'HIIT', 'HIIT', 'HIIT'],
		'Yoga' => ['🧘', 'Yoga', 'Yoga', 'Yoga', 'Yoga'],
		'Elliptical' => ['🏃', 'Crosstrainer', 'Elliptical', 'Ellittica', 'Elíptica'],
		'Rowing' => ['🚣', 'Rudern', 'Rowing', 'Canottaggio', 'Remo'],
		'Skiing' => ['⛷️', 'Skifahren', 'Skiing', 'Sci', 'Esquí'],
		'DownhillSkiing' => ['⛷️', 'Skifahren', 'Skiing', 'Sci', 'Esquí'],
		'CrossCountrySkiing' => ['⛷️', 'Langlauf', 'Cross-country skiing', 'Sci di fondo', 'Esquí de fondo'],
		'Soccer' => ['⚽', 'Fußball', 'Football', 'Calcio', 'Fútbol'],
		'Tennis' => ['🎾', 'Tennis', 'Tennis', 'Tennis', 'Tenis'],
		'Dance' => ['💃', 'Tanzen', 'Dance', 'Danza', 'Baile'],
		'Other' => ['🏅', 'Training', 'Workout', 'Allenamento', 'Entrenamiento'],
	];

	/** @return array{0:string,1:string}|null title and message of a notification subject */
	public static function notification(string $subject, array $p, string $lang): ?array {
		if (!isset(self::T['n_' . $subject . '_t'])) {
			return null;
		}
		if (isset($p['panels'])) {
			$p['panels'] = implode(', ', array_map(fn ($k) => self::t('lp_' . $k, $lang), array_filter(explode(',', (string)$p['panels']), fn ($k) => isset(self::T['lp_' . $k]))));
		}
		if (isset($p['day'])) {
			$p['day'] = self::day((string)$p['day'], $lang);
		}
		return [self::t('n_' . $subject . '_t', $lang, $p), self::t('n_' . $subject . '_m', $lang, $p)];
	}

	public static function t(string $key, string $lang, array $p = []): string {
		$s = self::T[$key][self::lang($lang)] ?? self::T[$key]['en'] ?? $key;
		foreach ($p as $k => $v) {
			$s = str_replace('{' . $k . '}', (string)$v, $s);
		}
		return $s;
	}

	/** @return array{0:string,1:string} emoji, localised name */
	public static function activity(string $activity, string $lang): array {
		$a = self::ACTIVITY[$activity] ?? null;
		$i = ['de' => 1, 'en' => 2, 'it' => 3, 'es' => 4][self::lang($lang)];
		if ($a === null) {
			$name = trim((string)preg_replace('/(?<!^)([A-Z])/', ' $1', $activity));
			return ['🏅', $name === '' ? self::ACTIVITY['Other'][$i] : $name];
		}
		return [$a[0], $a[$i]];
	}

	public static function num(float $v, int $dec, string $lang): string {
		if ($lang === 'en') {
			return number_format($v, $dec, '.', ',');
		}
		// Spanish (es-ES) only groups numbers from five digits on: 9420, but 12.345
		return number_format($v, $dec, ',', $lang === 'es' && abs($v) < 10000 ? '' : '.');
	}

	/** 72 min => "1:12 h", 45 => "45 min" */
	public static function dur(float $min): string {
		$m = (int)round($min);
		return $m < 60 ? $m . ' min' : intdiv($m, 60) . ':' . str_pad((string)($m % 60), 2, '0', STR_PAD_LEFT) . ' h';
	}

	public static function day(string $iso, string $lang): string {
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $iso)) {
			return $iso;
		}
		$l = self::lang($lang);
		return $l === 'en' ? $iso : substr($iso, 8, 2) . ($l === 'es' ? '/' : '.') . substr($iso, 5, 2) . ($l === 'es' ? '/' : '.') . substr($iso, 0, 4);
	}
}
