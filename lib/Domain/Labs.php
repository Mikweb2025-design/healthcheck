<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Lab results (blood work): catalogue of common analytes, unit conversion, general reference ranges (sex and age aware),
 * status of a value against a range, change against the previous test, in-range share per panel, "next test due",
 * the link to wearable data around a test date, and the CSV format.
 *
 * Everything here is pure. Values are stored in the canonical unit of the analyte (the first unit of `units`) and shown in the
 * unit system the person chose (conventional or SI). Reference ranges are general adult ranges for orientation only: a range
 * the person types from their own lab always wins. Nothing here is a diagnosis.
 */
final class Labs {
	public const PANELS = ['lipids', 'glucose', 'thyroid', 'liver', 'kidney', 'blood', 'iron', 'vitamins', 'inflammation', 'electrolytes', 'hormones', 'other'];
	/** a value up to this share of the range width outside the range is "slightly" outside */
	public const SLIGHT_PCT = 10.0;
	public const MAX_RESULTS = 80;
	public const DUE_SOON_DAYS = 30;
	public const INTERVALS = [0, 3, 6, 12, 24];
	public const DEFAULT_INTERVAL = 12;
	public const CSV_HEADER = ['date', 'lab', 'analyte', 'value', 'unit', 'ref_low', 'ref_high', 'note'];
	public const MAX_CSV_BYTES = 1048576;

	/**
	 * key => panel, names (en, de, it, es), units (unit => [factor, offset, decimals]; canonical = value * factor + offset), si (SI unit shown
	 * with the "SI" setting), ref (variants: low, high, sex m|f, age [min,max]; both null = no general reference), aliases (extra spellings).
	 * Reference values are general adult ranges in the canonical unit.
	 */
	private const A = [
		'chol_total' => ['lipids', ['Total cholesterol', 'Gesamtcholesterin', 'Colesterolo totale', 'Colesterol total'], ['mg/dL' => [1, 0, 0], 'mmol/L' => [38.67, 0, 2]], 'mmol/L', [[null, 200]], ['cholesterol', 'cholesterin', 'colesterolo', 'colesterolemia', 'colesterol', 'colesterol total']],
		'ldl' => ['lipids', ['LDL cholesterol', 'LDL-Cholesterin', 'Colesterolo LDL', 'Colesterol LDL'], ['mg/dL' => [1, 0, 0], 'mmol/L' => [38.67, 0, 2]], 'mmol/L', [[null, 130]], ['ldl', 'ldl-c', 'ldl cholesterin', 'colesterol ldl', 'ldl colesterol']],
		'hdl' => ['lipids', ['HDL cholesterol', 'HDL-Cholesterin', 'Colesterolo HDL', 'Colesterol HDL'], ['mg/dL' => [1, 0, 0], 'mmol/L' => [38.67, 0, 2]], 'mmol/L', [[40, null, 'm'], [50, null, 'f']], ['hdl', 'hdl-c', 'hdl cholesterin', 'colesterol hdl', 'hdl colesterol']],
		'triglycerides' => ['lipids', ['Triglycerides', 'Triglyceride', 'Trigliceridi', 'Triglicéridos'], ['mg/dL' => [1, 0, 0], 'mmol/L' => [88.57, 0, 2]], 'mmol/L', [[null, 150]], ['triglyceriden', 'trigliceridemia', 'tg', 'trigliceridos']],
		'glucose' => ['glucose', ['Fasting glucose', 'Nüchternglukose', 'Glicemia a digiuno', 'Glucosa en ayunas'], ['mg/dL' => [1, 0, 0], 'mmol/L' => [18.016, 0, 1]], 'mmol/L', [[70, 99]], ['glucose', 'glukose', 'blutzucker', 'glicemia', 'glucosio', 'nuchternblutzucker', 'fasting blood glucose', 'glucosa', 'glucemia', 'glucemia en ayunas', 'glucosa basal', 'glucosa en sangre']],
		'hba1c' => ['glucose', ['HbA1c', 'HbA1c', 'Emoglobina glicata (HbA1c)', 'Hemoglobina glicosilada (HbA1c)'], ['%' => [1, 0, 1], 'mmol/mol' => [1 / 10.929, 2.15, 0]], 'mmol/mol', [[4.0, 5.6]], ['hba1c', 'a1c', 'glykohamoglobin', 'emoglobina glicata', 'emoglobina glicosilata', 'hemoglobin a1c', 'hemoglobina glicosilada', 'hemoglobina glucosilada', 'hemoglobina glicada']],
		'tsh' => ['thyroid', ['TSH', 'TSH', 'TSH', 'TSH'], ['mIU/L' => [1, 0, 2]], null, [[0.4, 4.0], [0.4, 5.5, null, [70, 120]]], ['thyrotropin', 'tireotropina', 'tirotropina', 'hormona estimulante de la tiroides']],
		'ft3' => ['thyroid', ['Free T3 (fT3)', 'Freies T3 (fT3)', 'T3 libero (fT3)', 'T3 libre (fT3)'], ['pg/mL' => [1, 0, 1], 'pmol/L' => [0.651, 0, 1]], 'pmol/L', [[2.3, 4.2]], ['ft3', 'free t3', 'freies t3', 't3 libero', 'triiodthyronin', 't3 libre', 'triyodotironina libre']],
		'ft4' => ['thyroid', ['Free T4 (fT4)', 'Freies T4 (fT4)', 'T4 libero (fT4)', 'T4 libre (fT4)'], ['ng/dL' => [1, 0, 2], 'pmol/L' => [0.0777, 0, 1]], 'pmol/L', [[0.8, 1.8]], ['ft4', 'free t4', 'freies t4', 't4 libero', 'thyroxin', 't4 libre', 'tiroxina libre']],
		'alt' => ['liver', ['ALT (GPT)', 'ALT (GPT)', 'ALT (GPT)', 'ALT (GPT)'], ['U/L' => [1, 0, 0]], null, [[null, 50, 'm'], [null, 35, 'f']], ['alt', 'gpt', 'alat', 'sgpt', 'alanine aminotransferase', 'alanin aminotransferase', 'alanina aminotransferasi', 'alanina aminotransferasa', 'tgp']],
		'ast' => ['liver', ['AST (GOT)', 'AST (GOT)', 'AST (GOT)', 'AST (GOT)'], ['U/L' => [1, 0, 0]], null, [[null, 40, 'm'], [null, 35, 'f']], ['ast', 'got', 'asat', 'sgot', 'aspartate aminotransferase', 'aspartat aminotransferase', 'aspartato aminotransferasi', 'aspartato aminotransferasa', 'tgo']],
		'ggt' => ['liver', ['GGT', 'GGT (γ-GT)', 'GGT (gamma-GT)', 'GGT (gamma-GT)'], ['U/L' => [1, 0, 0]], null, [[null, 60, 'm'], [null, 40, 'f']], ['ggt', 'gamma gt', 'gamma-gt', 'gammagt', 'gamma glutamyl transferase', 'gamma-glutamyltransferase', 'gamma glutamil transferasa', 'gamma-glutamil transferasa', 'gamma glutamiltransferasa']],
		'alp' => ['liver', ['Alkaline phosphatase', 'Alkalische Phosphatase', 'Fosfatasi alcalina', 'Fosfatasa alcalina'], ['U/L' => [1, 0, 0]], null, [[40, 130]], ['alp', 'ap', 'alkalische phosphatase', 'fosfatasi alcalina', 'fosfatasa alcalina']],
		'bilirubin' => ['liver', ['Bilirubin (total)', 'Bilirubin gesamt', 'Bilirubina totale', 'Bilirrubina total'], ['mg/dL' => [1, 0, 2], 'µmol/L' => [1 / 17.1, 0, 0]], 'µmol/L', [[0.2, 1.2]], ['bilirubin', 'bilirubin gesamt', 'bilirubina', 'bilirrubina', 'bilirrubina total']],
		'creatinine' => ['kidney', ['Creatinine', 'Kreatinin', 'Creatinina', 'Creatinina'], ['mg/dL' => [1, 0, 2], 'µmol/L' => [1 / 88.4, 0, 0]], 'µmol/L', [[0.7, 1.3, 'm'], [0.5, 1.1, 'f']], ['creatinin', 'creatinina', 'kreatinin serum']],
		'egfr' => ['kidney', ['eGFR', 'eGFR', 'eGFR (filtrato glomerulare stimato)', 'eGFR (filtrado glomerular estimado)'], ['mL/min/1.73m²' => [1, 0, 0]], null, [[60, null]], ['egfr', 'gfr', 'glomeruläre filtrationsrate', 'filtrato glomerulare', 'filtrado glomerular', 'filtrado glomerular estimado', 'tfg']],
		'urea' => ['kidney', ['Urea', 'Harnstoff', 'Urea (azotemia)', 'Urea'], ['mg/dL' => [1, 0, 0], 'mmol/L' => [6.006, 0, 1]], 'mmol/L', [[15, 50]], ['urea', 'harnstoff', 'azotemia', 'bun']],
		'uric_acid' => ['kidney', ['Uric acid', 'Harnsäure', 'Acido urico', 'Ácido úrico'], ['mg/dL' => [1, 0, 1], 'µmol/L' => [1 / 59.48, 0, 0]], 'µmol/L', [[3.4, 7.0, 'm'], [2.4, 6.0, 'f']], ['harnsaure', 'acido urico', 'uricemia', 'urate']],
		'hemoglobin' => ['blood', ['Hemoglobin', 'Hämoglobin', 'Emoglobina', 'Hemoglobina'], ['g/dL' => [1, 0, 1], 'g/L' => [0.1, 0, 0]], 'g/L', [[13.5, 17.5, 'm'], [12.0, 15.5, 'f']], ['hemoglobin', 'haemoglobin', 'hamoglobin', 'hb', 'hgb', 'emoglobina', 'hemoglobina']],
		'hematocrit' => ['blood', ['Hematocrit', 'Hämatokrit', 'Ematocrito', 'Hematocrito'], ['%' => [1, 0, 1]], null, [[41, 53, 'm'], [36, 46, 'f']], ['hct', 'hamatokrit', 'haematokrit', 'ematocrito', 'hematocrito']],
		'rbc' => ['blood', ['Red blood cells', 'Erythrozyten', 'Globuli rossi', 'Hematíes (glóbulos rojos)'], ['10¹²/L' => [1, 0, 2]], null, [[4.5, 5.9, 'm'], [4.1, 5.1, 'f']], ['rbc', 'erythrozyten', 'globuli rossi', 'eritrociti', 'red cells', 'hematies', 'globulos rojos', 'eritrocitos']],
		'wbc' => ['blood', ['White blood cells', 'Leukozyten', 'Globuli bianchi', 'Leucocitos (glóbulos blancos)'], ['10⁹/L' => [1, 0, 1]], null, [[4.0, 10.0]], ['wbc', 'leukozyten', 'globuli bianchi', 'leucociti', 'white cells', 'leucocitos', 'globulos blancos']],
		'platelets' => ['blood', ['Platelets', 'Thrombozyten', 'Piastrine', 'Plaquetas'], ['10⁹/L' => [1, 0, 0]], null, [[150, 400]], ['plt', 'thrombozyten', 'piastrine', 'plättchen', 'plaquetas']],
		'mcv' => ['blood', ['MCV', 'MCV', 'MCV', 'VCM (MCV)'], ['fL' => [1, 0, 0]], null, [[80, 100]], ['mean corpuscular volume', 'vcm', 'volumen corpuscular medio']],
		'ferritin' => ['iron', ['Ferritin', 'Ferritin', 'Ferritina', 'Ferritina'], ['ng/mL' => [1, 0, 0], 'µg/L' => [1, 0, 0]], null, [[30, 300, 'm'], [15, 150, 'f'], [20, 250, 'f', [50, 120]]], ['ferritin', 'ferritina']],
		'iron' => ['iron', ['Iron', 'Eisen', 'Sideremia (ferro)', 'Hierro'], ['µg/dL' => [1, 0, 0], 'µmol/L' => [5.585, 0, 1]], 'µmol/L', [[60, 170]], ['eisen', 'ferro', 'sideremia', 'serum iron', 'hierro', 'hierro serico']],
		'transferrin_sat' => ['iron', ['Transferrin saturation', 'Transferrinsättigung', 'Saturazione della transferrina', 'Saturación de transferrina'], ['%' => [1, 0, 0]], null, [[20, 45]], ['transferrinsattigung', 'saturazione transferrina', 'tsat', 'tfs', 'saturacion de transferrina', 'indice de saturacion de transferrina']],
		'transferrin' => ['iron', ['Transferrin', 'Transferrin', 'Transferrina', 'Transferrina'], ['mg/dL' => [1, 0, 0], 'g/L' => [100, 0, 2]], 'g/L', [[200, 360]], ['transferrina']],
		'vit_d' => ['vitamins', ['Vitamin D (25-OH)', 'Vitamin D (25-OH)', 'Vitamina D (25-OH)', 'Vitamina D (25-OH)'], ['ng/mL' => [1, 0, 0], 'nmol/L' => [1 / 2.496, 0, 0]], 'nmol/L', [[30, 100]], ['vitamin d', 'vitamin d3', '25 oh vitamin d', '25-oh-vitamin d', '25-oh vitamin d', '25(oh)d', 'vitamina d', '25 idrossivitamina d', '25-oh vitamina d', '25 oh d', 'vitamina d3', '25 hidroxivitamina d', '25-hidroxivitamina d']],
		'b12' => ['vitamins', ['Vitamin B12', 'Vitamin B12', 'Vitamina B12', 'Vitamina B12'], ['pg/mL' => [1, 0, 0], 'pmol/L' => [1.355, 0, 0]], 'pmol/L', [[200, 900]], ['vitamin b12', 'b12', 'cobalamin', 'cobalamina', 'vitamina b12']],
		'folate' => ['vitamins', ['Folate', 'Folsäure', 'Folati (acido folico)', 'Folato (ácido fólico)'], ['ng/mL' => [1, 0, 1], 'nmol/L' => [0.4413, 0, 1]], 'nmol/L', [[4.0, 20.0]], ['folsaure', 'acido folico', 'folati', 'folic acid', 'folato', 'folatos']],
		'crp' => ['inflammation', ['CRP', 'CRP', 'PCR (proteina C reattiva)', 'PCR (proteína C reactiva)'], ['mg/L' => [1, 0, 1], 'mg/dL' => [10, 0, 2]], null, [[null, 5.0]], ['crp', 'c reactive protein', 'c-reaktives protein', 'pcr', 'proteina c reattiva', 'hs-crp', 'hscrp', 'proteina c reactiva']],
		'sodium' => ['electrolytes', ['Sodium', 'Natrium', 'Sodio', 'Sodio'], ['mmol/L' => [1, 0, 0]], null, [[136, 145]], ['natrium', 'sodio', 'na']],
		'potassium' => ['electrolytes', ['Potassium', 'Kalium', 'Potassio', 'Potasio'], ['mmol/L' => [1, 0, 1]], null, [[3.5, 5.1]], ['kalium', 'potassio', 'k', 'potasio']],
		'calcium' => ['electrolytes', ['Calcium', 'Calcium', 'Calcio', 'Calcio'], ['mg/dL' => [1, 0, 1], 'mmol/L' => [4.008, 0, 2]], 'mmol/L', [[8.6, 10.2]], ['calcium', 'kalzium', 'calcio', 'ca']],
		'magnesium' => ['electrolytes', ['Magnesium', 'Magnesium', 'Magnesio', 'Magnesio'], ['mg/dL' => [1, 0, 1], 'mmol/L' => [2.431, 0, 2]], 'mmol/L', [[1.7, 2.2]], ['magnesium', 'magnesio', 'mg']],
		'testosterone' => ['hormones', ['Testosterone (total)', 'Testosteron (gesamt)', 'Testosterone totale', 'Testosterona total'], ['ng/dL' => [1, 0, 0], 'nmol/L' => [28.84, 0, 1], 'ng/mL' => [100, 0, 2]], 'nmol/L', [[300, 1000, 'm'], [15, 70, 'f']], ['testosteron', 'testosterone', 'testosterone total', 'testosterone totale', 'testosterona', 'testosterona total']],
		'estradiol' => ['hormones', ['Estradiol', 'Östradiol', 'Estradiolo', 'Estradiol'], ['pg/mL' => [1, 0, 0], 'pmol/L' => [0.2724, 0, 0]], 'pmol/L', [[10, 40, 'm'], [null, null, 'f']], ['oestradiol', 'ostradiol', 'estradiol', 'estradiolo', 'e2']],
	];

	/** @return array<string,array{key:string,panel:string,names:array{0:string,1:string,2:string,3:string},units:array<string,array{0:float,1:float,2:int}>,canonical:string,si:string,ref:list<array>,aliases:list<string>}> */
	public static function catalogue(): array {
		static $c = null;
		if ($c !== null) {
			return $c;
		}
		$c = [];
		foreach (self::A as $key => [$panel, $names, $units, $si, $refs, $aliases]) {
			$canon = (string)array_key_first($units);
			$ref = [];
			foreach ($refs as $r) {
				$ref[] = ['low' => $r[0], 'high' => $r[1], 'sex' => $r[2] ?? null, 'age' => $r[3] ?? null];
			}
			$c[$key] = ['key' => $key, 'panel' => $panel, 'names' => $names, 'units' => $units, 'canonical' => $canon, 'si' => $si ?? $canon, 'ref' => $ref, 'aliases' => $aliases];
		}
		return $c;
	}

	public static function isCustom(string $key): bool {
		return str_starts_with($key, 'c:');
	}

	public static function name(string $key, string $lang): string {
		$a = self::catalogue()[$key] ?? null;
		if ($a === null) {
			return self::isCustom($key) ? substr($key, 2) : $key;
		}
		return $a['names'][['en' => 0, 'de' => 1, 'it' => 2, 'es' => 3][Messages::lang($lang)]];
	}

	/** the catalogue as the entry form needs it (no reference values: they come with the evaluated results) */
	public static function catalogueView(string $lang = 'en'): array {
		$out = [];
		foreach (self::catalogue() as $k => $a) {
			$out[] = ['key' => $k, 'panel' => $a['panel'], 'name' => self::name($k, $lang), 'names' => $a['names'], 'canonical' => $a['canonical'], 'si' => $a['si'], 'units' => array_keys($a['units'])];
		}
		return $out;
	}

	// ---- units --------------------------------------------------------------------------------------------------------

	/** lower case, no spaces, µ = u, "l" for litre: "mmol/L" and "mmol/l" and "MMOL / L" are the same */
	public static function normUnit(string $u): string {
		return strtr(mb_strtolower(trim($u)), ['¹²' => '12', '⁹' => '9', '²' => '2', 'µ' => 'u', 'μ' => 'u', ' ' => '', '^' => '']);
	}

	private const UNIT_SYNONYMS = ['iu/l' => 'U/L', 'u/l' => 'U/L', 'uiu/ml' => 'mIU/L', 'miu/l' => 'mIU/L', 'x10^9/l' => '10⁹/L', 'x109/l' => '10⁹/L', 'g/l' => 'g/L',
		'ml/min' => 'mL/min/1.73m²', 'ml/min/1.73m2' => 'mL/min/1.73m²', '/nl' => '10⁹/L', 'x10^12/l' => '10¹²/L', 'x1012/l' => '10¹²/L', 't/l' => '10¹²/L', 'g/nl' => '10⁹/L'];

	/** the unit key of an analyte that matches a typed unit, or null */
	public static function matchUnit(string $key, string $typed): ?string {
		$a = self::catalogue()[$key] ?? null;
		if ($a === null) {
			return null;
		}
		$n = self::normUnit($typed);
		foreach (array_keys($a['units']) as $u) {
			if (self::normUnit($u) === $n) {
				return $u;
			}
		}
		$syn = self::UNIT_SYNONYMS[$n] ?? null;
		return $syn !== null && isset($a['units'][$syn]) ? $syn : null;
	}

	/** @throws \InvalidArgumentException unit */
	public static function toCanonical(string $key, float $value, string $unit): float {
		$a = self::catalogue()[$key] ?? null;
		if ($a === null) {
			return $value;
		}
		$u = self::matchUnit($key, $unit);
		if ($u === null) {
			throw new \InvalidArgumentException('unit:' . $key);
		}
		[$f, $o] = $a['units'][$u];
		return $value * $f + $o;
	}

	public static function fromCanonical(string $key, float $canon, string $unit): float {
		$a = self::catalogue()[$key] ?? null;
		$u = $a === null ? null : self::matchUnit($key, $unit);
		if ($u === null) {
			return $canon;
		}
		[$f, $o] = $a['units'][$u];
		return ($canon - $o) / $f;
	}

	/** display unit of an analyte for a unit system (conv | si); custom analytes keep their own unit */
	public static function displayUnit(string $key, string $system, ?string $own = null): string {
		$a = self::catalogue()[$key] ?? null;
		if ($a === null) {
			return $own ?? '';
		}
		return $system === 'si' ? $a['si'] : $a['canonical'];
	}

	public static function decimals(string $key, string $unit): int {
		$a = self::catalogue()[$key] ?? null;
		$u = $a === null ? null : self::matchUnit($key, $unit);
		return $u === null ? 2 : (int)$a['units'][$u][2];
	}

	/** value in canonical unit -> display unit, rounded for display */
	public static function show(string $key, float $canon, string $unit): float {
		return round(self::fromCanonical($key, $canon, $unit), self::decimals($key, $unit));
	}

	// ---- reference ranges ---------------------------------------------------------------------------------------------

	/**
	 * General adult reference for an analyte (canonical unit). The most specific variant wins (sex and age); without a known sex the
	 * widest of the sex variants is used. Null when there is no general reference (custom analyte, or e.g. oestradiol in women).
	 *
	 * @return array{low:?float,high:?float}|null
	 */
	public static function reference(string $key, string $sex = '', ?int $age = null): ?array {
		$a = self::catalogue()[$key] ?? null;
		if ($a === null) {
			return null;
		}
		$fit = array_values(array_filter($a['ref'], fn ($r) => ($r['age'] === null || ($age !== null && $age >= $r['age'][0] && $age <= $r['age'][1]))));
		// an age variant replaces the general one for the same sex
		$best = [];
		foreach ($fit as $r) {
			$s = $r['sex'] ?? '';
			if (!isset($best[$s]) || ($r['age'] !== null && $best[$s]['age'] === null)) {
				$best[$s] = $r;
			}
		}
		if ($sex === 'm' || $sex === 'f') {
			$r = $best[$sex] ?? $best[''] ?? null;
			return $r === null || ($r['low'] === null && $r['high'] === null) ? null : ['low' => $r['low'], 'high' => $r['high']];
		}
		if (isset($best[''])) {
			$r = $best[''];
			return ['low' => $r['low'], 'high' => $r['high']];
		}
		// sex unknown: the widest of the variants; none if one of them has no reference
		$lows = [];
		$highs = [];
		$open = [false, false];
		foreach (['m', 'f'] as $s) {
			$r = $best[$s] ?? null;
			if ($r === null || ($r['low'] === null && $r['high'] === null)) {
				return null;
			}
			$r['low'] === null ? $open[0] = true : $lows[] = $r['low'];
			$r['high'] === null ? $open[1] = true : $highs[] = $r['high'];
		}
		return ['low' => $open[0] || $lows === [] ? null : min($lows), 'high' => $open[1] || $highs === [] ? null : max($highs)];
	}

	/**
	 * Status of one value against a range (same unit). In range includes both limits. Outside: "slight" up to SLIGHT_PCT of the range
	 * width, "out" beyond. The width is high - low; with one limit only it is that limit.
	 *
	 * @return array{state:string,dir:?string,distancePct:float,scale:?array{0:float,1:float}}
	 */
	public static function status(float $v, ?float $low, ?float $high): array {
		if ($low === null && $high === null) {
			return ['state' => 'unknown', 'dir' => null, 'distancePct' => 0.0, 'scale' => null];
		}
		$w = $low !== null && $high !== null ? $high - $low : abs($low ?? $high ?? 1.0);
		$w = $w > 0 ? $w : 1.0;
		$dir = null;
		$dist = 0.0;
		if ($low !== null && $v < $low) {
			$dir = 'low';
			$dist = $low - $v;
		} elseif ($high !== null && $v > $high) {
			$dir = 'high';
			$dist = $v - $high;
		}
		$pct = round($dist / $w * 100, 1);
		$state = $dir === null ? 'in' : ($pct <= self::SLIGHT_PCT ? 'slight' : 'out');
		return ['state' => $state, 'dir' => $dir, 'distancePct' => $pct, 'scale' => self::scale($low, $high)];
	}

	/** visible axis of the range bar: the range sits in the middle, half a width on each side (one-sided: 0 .. 1.5 x, 0 .. 2 x) */
	public static function scale(?float $low, ?float $high): ?array {
		if ($low !== null && $high !== null) {
			$w = max($high - $low, 1e-9);
			return [max(0.0, $low - $w / 2), $high + $w / 2];
		}
		if ($high !== null) {
			return [0.0, $high * 1.5];
		}
		if ($low !== null) {
			return [0.0, $low * 2];
		}
		return null;
	}

	/**
	 * Change against the previous value (both in the same unit). toward / away refers to the distance from the range.
	 *
	 * @return array{abs:float,pct:?float,dir:string,toward:?string}
	 */
	public static function delta(float $cur, ?float $prev, ?float $low = null, ?float $high = null): ?array {
		if ($prev === null) {
			return null;
		}
		$abs = $cur - $prev;
		$pct = abs($prev) > 1e-12 ? round($abs / abs($prev) * 100, 1) : null;
		$flat = $pct !== null ? abs($pct) < 0.5 : abs($abs) < 1e-9;
		$toward = null;
		if ($low !== null || $high !== null) {
			$a = self::status($prev, $low, $high);
			$b = self::status($cur, $low, $high);
			if ($a['state'] === 'in' && $b['state'] === 'in') {
				$toward = 'within';
			} elseif ($b['distancePct'] < $a['distancePct']) {
				$toward = 'toward';
			} elseif ($b['distancePct'] > $a['distancePct']) {
				$toward = 'away';
			} else {
				$toward = $flat ? 'within' : null;
			}
			if ($flat && $a['state'] !== 'in') {
				$toward = null;
			}
		}
		return ['abs' => round($abs, 4), 'pct' => $pct, 'dir' => $flat ? 'flat' : ($abs > 0 ? 'up' : 'down'), 'toward' => $toward];
	}

	// ---- evaluation of the stored results ------------------------------------------------------------------------------

	/**
	 * @param list<array{day:string,analyte:string,value:float,unit:string,refLow:?float,refHigh:?float,reportId?:int,id?:int}> $results all results (canonical units)
	 * @param string $sex m | f | ''   @param ?int $birthYear
	 * @param string $system conv | si
	 * @return array{analytes:list<array>,panels:list<array>,changes:array,lastDay:?string}
	 */
	public static function evaluate(array $results, string $sex, ?int $birthYear, string $system = 'conv', string $lang = 'en'): array {
		$by = [];
		foreach ($results as $r) {
			$by[$r['analyte']][] = $r;
		}
		$analytes = [];
		$lastDay = null;
		foreach ($by as $key => $list) {
			usort($list, fn ($a, $b) => [$a['day'], $a['id'] ?? 0] <=> [$b['day'], $b['id'] ?? 0]);
			$custom = self::isCustom($key);
			$canonUnit = $custom ? (string)end($list)['unit'] : self::catalogue()[$key]['canonical'];
			$unit = self::displayUnit($key, $system, $canonUnit);
			$pts = [];
			foreach ($list as $r) {
				$age = $birthYear !== null ? (int)substr($r['day'], 0, 4) - $birthYear : null;
				$own = $r['refLow'] !== null || $r['refHigh'] !== null;
				$ref = $own ? ['low' => $r['refLow'], 'high' => $r['refHigh']] : self::reference($key, $sex, $age);
				$low = $ref['low'] ?? null;
				$high = $ref['high'] ?? null;
				$st = self::status((float)$r['value'], $low, $high);
				$pts[] = ['day' => $r['day'], 'value' => $custom ? round((float)$r['value'], 4) : self::show($key, (float)$r['value'], $unit), 'canon' => (float)$r['value'],
					'low' => $low === null ? null : ($custom ? $low : self::show($key, $low, $unit)), 'high' => $high === null ? null : ($custom ? $high : self::show($key, $high, $unit)),
					'refSource' => $ref === null ? 'none' : ($own ? 'lab' : 'general'), 'state' => $st['state'], 'dir' => $st['dir'], 'distancePct' => $st['distancePct'],
					'reportId' => $r['reportId'] ?? null, 'id' => $r['id'] ?? null, '_low' => $low, '_high' => $high];
			}
			$n = count($pts);
			$cur = $pts[$n - 1];
			$prev = $n > 1 ? $pts[$n - 2] : null;
			$delta = $prev === null ? null : self::delta($cur['canon'], $prev['canon'], $cur['_low'], $cur['_high']);
			if ($delta !== null) {
				$delta['abs'] = $custom ? round($cur['canon'] - $prev['canon'], 4) : round($cur['value'] - $prev['value'], 4);
				$delta['prevDay'] = $prev['day'];
				$delta['prevState'] = $prev['state'];
			}
			$scale = self::scale($cur['_low'], $cur['_high']);
			if ($scale !== null && !$custom) {
				$scale = [self::show($key, $scale[0], $unit), self::show($key, $scale[1], $unit)];
			}
			foreach ($pts as &$p) {
				unset($p['canon'], $p['_low'], $p['_high']);
			}
			unset($p);
			$cat = self::catalogue()[$key] ?? null;
			$analytes[] = ['key' => $key, 'custom' => $custom, 'panel' => $cat['panel'] ?? 'other', 'name' => self::name($key, $lang), 'unit' => $unit, 'decimals' => $custom ? self::customDecimals($pts) : self::decimals($key, $unit),
				'points' => $pts, 'latest' => $pts[$n - 1], 'delta' => $delta, 'scale' => $scale, 'count' => $n];
			$lastDay = $lastDay === null || $cur['day'] > $lastDay ? $cur['day'] : $lastDay;
		}
		usort($analytes, fn ($a, $b) => [array_search($a['panel'], self::PANELS), $a['name']] <=> [array_search($b['panel'], self::PANELS), $b['name']]);
		return ['analytes' => $analytes, 'panels' => self::panels($analytes), 'changes' => self::changes($analytes), 'lastDay' => $lastDay];
	}

	/** decimals a custom value needs (0 to 3) */
	private static function customDecimals(array $pts): int {
		$d = 0;
		foreach ($pts as $p) {
			for ($i = 0; $i <= 3; $i++) {
				if (abs(round((float)$p['value'], $i) - (float)$p['value']) < 1e-9) {
					break;
				}
			}
			$d = max($d, min($i, 3));
		}
		return $d;
	}

	/** in-range share of the latest values per panel (values without a reference are not counted) */
	public static function panels(array $analytes): array {
		$p = [];
		foreach ($analytes as $a) {
			$k = $a['panel'];
			$p[$k] ??= ['panel' => $k, 'total' => 0, 'inRange' => 0, 'counted' => 0, 'lastDay' => null, 'keys' => []];
			$p[$k]['total']++;
			$p[$k]['keys'][] = $a['key'];
			$p[$k]['lastDay'] = max((string)$p[$k]['lastDay'], $a['latest']['day']);
			if ($a['latest']['state'] !== 'unknown') {
				$p[$k]['counted']++;
				$p[$k]['inRange'] += $a['latest']['state'] === 'in' ? 1 : 0;
			}
		}
		$out = [];
		foreach (self::PANELS as $k) {
			if (isset($p[$k])) {
				$p[$k]['share'] = $p[$k]['counted'] > 0 ? round($p[$k]['inRange'] / $p[$k]['counted'], 3) : null;
				$out[] = $p[$k];
			}
		}
		return $out;
	}

	/** what changed since the last test: values that left or came back into range, and the largest movements (latest vs previous point of each analyte) */
	public static function changes(array $analytes): array {
		$out = ['left' => [], 'back' => [], 'better' => [], 'worse' => [], 'stable' => 0, 'new' => []];
		foreach ($analytes as $a) {
			$d = $a['delta'];
			if ($d === null) {
				$out['new'][] = $a['key'];
				continue;
			}
			$now = $a['latest']['state'];
			$was = $d['prevState'];
			if ($was === 'in' && in_array($now, ['slight', 'out'], true)) {
				$out['left'][] = $a['key'];
			} elseif (in_array($was, ['slight', 'out'], true) && $now === 'in') {
				$out['back'][] = $a['key'];
			} elseif ($d['toward'] === 'toward') {
				$out['better'][] = $a['key'];
			} elseif ($d['toward'] === 'away') {
				$out['worse'][] = $a['key'];
			} else {
				$out['stable']++;
			}
		}
		return $out;
	}

	// ---- reminders ----------------------------------------------------------------------------------------------------

	/** months per panel (or per analyte key); unknown keys and values dropped, valid values: 0 (off), 3, 6, 12, 24 */
	public static function cleanIntervals(mixed $in): array {
		$out = [];
		foreach (is_array($in) ? $in : [] as $k => $v) {
			$k = (string)$k;
			if ((in_array($k, self::PANELS, true) || isset(self::catalogue()[$k])) && is_numeric($v) && in_array((int)$v, self::INTERVALS, true)) {
				$out[$k] = (int)$v;
			}
		}
		return $out;
	}

	/** an analyte's own interval wins over its panel's, then the default (12 months); 0 = no reminder */
	public static function intervalFor(array $intervals, string $key, string $panel): int {
		return $intervals[$key] ?? $intervals[$panel] ?? self::DEFAULT_INTERVAL;
	}

	public static function addMonths(string $day, int $months): string {
		$d = new \DateTimeImmutable($day . ' 12:00:00', new \DateTimeZone('UTC'));
		$y = (int)$d->format('Y');
		$m = (int)$d->format('n') - 1 + $months;
		$y += intdiv($m, 12);
		$m = $m % 12;
		$dim = (int)(new \DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m + 1)))->format('t');
		return sprintf('%04d-%02d-%02d', $y, $m + 1, min((int)$d->format('j'), $dim));
	}

	/** @return array{dueDay:string,daysLeft:int,state:string}|null state: ok | soon (within 30 days) | overdue; null without interval or a test */
	public static function due(?string $lastDay, int $months, string $today): ?array {
		if ($lastDay === null || $months <= 0) {
			return null;
		}
		$due = self::addMonths($lastDay, $months);
		$left = (int)round((strtotime($due . ' 12:00:00 UTC') - strtotime($today . ' 12:00:00 UTC')) / 86400);
		return ['dueDay' => $due, 'daysLeft' => $left, 'state' => $left < 0 ? 'overdue' : ($left <= self::DUE_SOON_DAYS ? 'soon' : 'ok')];
	}

	/**
	 * Due state per panel (newest test of any analyte of the panel + the panel's interval; analyte overrides count for their analyte).
	 *
	 * @return list<array{panel:string,lastDay:string,months:int,dueDay:string,daysLeft:int,state:string}>
	 */
	public static function duePanels(array $analytes, array $intervals, string $today): array {
		$best = [];
		foreach ($analytes as $a) {
			$months = self::intervalFor($intervals, $a['key'], $a['panel']);
			$d = self::due($a['latest']['day'], $months, $today);
			if ($d === null) {
				continue;
			}
			// the earliest due date of the panel decides
			if (!isset($best[$a['panel']]) || $d['dueDay'] < $best[$a['panel']]['dueDay']) {
				$best[$a['panel']] = ['panel' => $a['panel'], 'lastDay' => $a['latest']['day'], 'months' => $months] + $d;
			}
		}
		$out = [];
		foreach (self::PANELS as $p) {
			if (isset($best[$p])) {
				$out[] = $best[$p];
			}
		}
		return $out;
	}

	// ---- wearable data around a test ----------------------------------------------------------------------------------

	/**
	 * Averages of the daily wearable values in the 14 days around a test (7 days before to 6 days after, not beyond today). A metric needs
	 * at least 5 days with data. Observational only: it shows what the wearable measured around that date, nothing about causes.
	 *
	 * @return array{from:string,to:string,metrics:array<string,array{avg:float,n:int}>}|null
	 */
	public static function wearable(array $rows, string $day, string $today): ?array {
		$from = Insights::addDays($day, -7);
		$to = min(Insights::addDays($day, 6), $today);
		$metrics = [];
		foreach (['resting_hr' => 1, 'hrv' => 1, 'sleep_total' => 0, 'weight' => 1] as $col => $dec) {
			$v = [];
			foreach ($rows as $r) {
				if ($r['day'] >= $from && $r['day'] <= $to && ($r[$col] ?? null) !== null && (float)$r[$col] > 0) {
					$v[] = (float)$r[$col];
				}
			}
			if (count($v) >= 5) {
				$metrics[$col] = ['avg' => round(array_sum($v) / count($v), $dec), 'n' => count($v)];
			}
		}
		return $metrics === [] ? null : ['from' => $from, 'to' => $to, 'metrics' => $metrics];
	}

	// ---- input --------------------------------------------------------------------------------------------------------

	/** a custom analyte name: no control characters, at most 30 characters */
	public static function customName(string $s): string {
		return mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s)), 0, 30);
	}

	public static function text(mixed $s, int $max): ?string {
		$t = trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', strip_tags((string)$s)));
		return $t === '' ? null : mb_substr($t, 0, $max);
	}

	/** decimal number from text ("5,5", "1.234,5", " 7.1 "); null if it is not a plain number (no "<5", no "n/a") */
	public static function number(mixed $v): ?float {
		if (is_int($v) || is_float($v)) {
			return is_finite((float)$v) ? (float)$v : null;
		}
		$s = str_replace([' ', "\u{00A0}", "'"], '', trim((string)$v));
		if ($s === '' || !preg_match('/^[+-]?\d+(?:[.,]\d+)*$/', $s)) {
			return null;
		}
		$lc = strrpos($s, ',');
		$ld = strrpos($s, '.');
		if ($lc !== false && $ld !== false) {
			$dec = max($lc, $ld);
			$s = str_replace([',', '.'], '', substr($s, 0, $dec)) . '.' . substr($s, $dec + 1);
		} elseif ($lc !== false) {
			$s = substr_count($s, ',') > 1 ? str_replace(',', '', $s) : str_replace(',', '.', $s);
		} elseif ($ld !== false && substr_count($s, '.') > 1) {
			$s = str_replace('.', '', $s);
		}
		return is_numeric($s) ? (float)$s : null;
	}

	/** YYYY-MM-DD, DD.MM.YYYY or DD/MM/YYYY (day first), also YYYY/MM/DD */
	public static function date(string $s): ?string {
		$s = trim($s);
		if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $s, $m)) {
			[$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
		} elseif (preg_match('/^(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})$/', $s, $m)) {
			[$d, $mo, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]];
		} else {
			return null;
		}
		return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
	}

	/**
	 * Validates one lab report from the form or the API and converts the values to canonical units.
	 *
	 * @param array $in day, lab, note, results[{analyte, value, unit, refLow, refHigh}]; a custom analyte has analyte "c:Name" (or custom: "Name") and a free unit
	 * @return array{day:string,lab:?string,note:?string,results:list<array{analyte:string,value:float,unit:string,refLow:?float,refHigh:?float}>}
	 * @throws \InvalidArgumentException with the invalid field ("day", "results", "value:ldl", "unit:ldl", "range:ldl", "analyte")
	 */
	public static function cleanReport(array $in, string $today): array {
		$day = self::date((string)($in['day'] ?? ''));
		if ($day === null || $day > Insights::addDays($today, 1) || $day < '1950-01-01') {
			throw new \InvalidArgumentException('day');
		}
		$res = [];
		$list = $in['results'] ?? [];
		if (!is_array($list)) {
			throw new \InvalidArgumentException('results');
		}
		foreach ($list as $r) {
			if (!is_array($r)) {
				throw new \InvalidArgumentException('results');
			}
			$raw = trim((string)($r['value'] ?? ''));
			if ($raw === '' && ($r['value'] ?? null) !== 0) {
				continue; // an empty row of the quick entry
			}
			$key = (string)($r['analyte'] ?? '');
			if (!isset(self::catalogue()[$key])) {
				$name = self::customName(self::isCustom($key) ? substr($key, 2) : $key);
				if ($name === '') {
					throw new \InvalidArgumentException('analyte');
				}
				$hit = self::find($name);
				$key = $hit ?? 'c:' . $name;
			}
			$v = self::number($r['value']);
			if ($v === null || $v < 0 || $v > 1e9) {
				throw new \InvalidArgumentException('value:' . $key);
			}
			$lo = ($r['refLow'] ?? '') === '' || ($r['refLow'] ?? null) === null ? null : self::number($r['refLow']);
			$hi = ($r['refHigh'] ?? '') === '' || ($r['refHigh'] ?? null) === null ? null : self::number($r['refHigh']);
			if ((($r['refLow'] ?? '') !== '' && ($r['refLow'] ?? null) !== null && $lo === null) || (($r['refHigh'] ?? '') !== '' && ($r['refHigh'] ?? null) !== null && $hi === null)
				|| ($lo !== null && $hi !== null && $lo >= $hi) || ($lo !== null && $lo < 0)) {
				throw new \InvalidArgumentException('range:' . $key);
			}
			if (self::isCustom($key)) {
				$unit = self::text($r['unit'] ?? '', 20) ?? '';
				$res[$key] = ['analyte' => $key, 'value' => $v, 'unit' => $unit, 'refLow' => $lo, 'refHigh' => $hi];
				continue;
			}
			$cat = self::catalogue()[$key];
			$unit = (string)($r['unit'] ?? '') === '' ? $cat['canonical'] : (string)$r['unit'];
			if (self::matchUnit($key, $unit) === null) {
				throw new \InvalidArgumentException('unit:' . $key);
			}
			$res[$key] = ['analyte' => $key, 'value' => self::toCanonical($key, $v, $unit), 'unit' => $cat['canonical'], 'refLow' => $lo === null ? null : self::toCanonical($key, $lo, $unit),
				'refHigh' => $hi === null ? null : self::toCanonical($key, $hi, $unit)];
		}
		if ($res === []) {
			throw new \InvalidArgumentException('results');
		}
		if (count($res) > self::MAX_RESULTS) {
			throw new \InvalidArgumentException('results');
		}
		return ['day' => $day, 'lab' => self::text($in['lab'] ?? '', 80), 'note' => self::text($in['note'] ?? '', 500), 'results' => array_values($res)];
	}

	// ---- finding analytes by name (CSV import, pasted tables) ----------------------------------------------------------

	/** lower case, no accents, only letters and digits and single spaces */
	public static function norm(string $s): string {
		$s = mb_strtolower(trim($s));
		$s = strtr($s, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'à' => 'a', 'á' => 'a', 'è' => 'e', 'é' => 'e', 'ì' => 'i', 'í' => 'i', 'ò' => 'o', 'ó' => 'o', 'ù' => 'u', 'ú' => 'u', 'ñ' => 'n', 'γ' => 'gamma', 'µ' => 'u', 'ç' => 'c']);
		$s = (string)preg_replace('/[^a-z0-9]+/', ' ', $s);
		return trim($s);
	}

	/** @return array<string,string> normalised name or alias => key */
	private static function index(): array {
		static $idx = null;
		if ($idx !== null) {
			return $idx;
		}
		$idx = [];
		foreach (self::catalogue() as $k => $a) {
			foreach (array_merge([$k, str_replace('_', ' ', $k)], $a['names'], $a['aliases']) as $n) {
				$nn = self::norm((string)$n);
				if ($nn !== '' && !isset($idx[$nn])) {
					$idx[$nn] = $k;
				}
			}
		}
		return $idx;
	}

	/** the catalogue key for a typed name or abbreviation in any of the four languages */
	public static function find(string $name): ?string {
		return self::index()[self::norm($name)] ?? null;
	}

	/**
	 * Reads a pasted lab table: one analyte per line, name and value separated by tab, semicolon, colon or spaces, optional unit and "(low - high)".
	 *
	 * @return list<array{analyte:?string,name:string,value:float,unit:?string,refLow:?float,refHigh:?float}> unknown names have analyte = null
	 */
	public static function parsePaste(string $text): array {
		$out = [];
		$aliases = array_keys(self::index());
		usort($aliases, fn ($a, $b) => strlen($b) <=> strlen($a));
		foreach (preg_split('/\R/u', mb_substr($text, 0, 20000)) ?: [] as $line) {
			$line = trim($line);
			if ($line === '') {
				continue;
			}
			$name = null;
			$rest = null;
			if (preg_match('/^(.*?[A-Za-zÀ-ÿµμ\)].*?)(?:\t+|\s*;\s*|\s*:\s+|\s{2,})(.+)$/u', $line, $m) && self::number(preg_split('/[\s]+/', trim($m[2]))[0] ?? '') !== null) {
				[$name, $rest] = [trim($m[1]), trim($m[2])];
			} elseif (preg_match('/^(.*?[A-Za-zÀ-ÿµμ\)])\s+([<>]?\s*[+-]?\d.*)$/u', $line, $m)) {
				[$name, $rest] = [trim($m[1]), trim($m[2])];
			}
			if ($name === null || $rest === null) {
				continue;
			}
			// the longest known alias at the start of the line wins ("Vitamin D (25-OH) 31" has digits in the name)
			$n = self::norm($line);
			foreach ($aliases as $al) {
				if (strlen($al) >= 2 && str_starts_with($n . ' ', $al . ' ') && ($hitKey = self::index()[$al] ?? null) !== null) {
					$pos = self::afterName($line, $al);
					if ($pos !== null) {
						$name = trim(substr($line, 0, $pos));
						$rest = trim(ltrim(substr($line, $pos), " \t:;"));
					}
					break;
				}
			}
			if (!preg_match('/^([+-]?\d+(?:[.,]\d+)*)\s*(.*)$/u', $rest, $m)) {
				continue;
			}
			$val = self::number($m[1]);
			if ($val === null) {
				continue;
			}
			$tail = trim($m[2]);
			$lo = $hi = null;
			if (preg_match('/[\(\[]?\s*([<>≤≥]?\s*\d+(?:[.,]\d+)?)\s*(?:[-–—]|bis|to|a)\s*(\d+(?:[.,]\d+)?)\s*[\)\]]?\s*$/u', $tail, $rm) && !preg_match('/^[<>≤≥]/', $rm[1])) {
				$lo = self::number($rm[1]);
				$hi = self::number($rm[2]);
				$tail = trim(substr($tail, 0, -strlen($rm[0])));
			} elseif (preg_match('/[\(\[]?\s*([<≤]|bis|max\.?)\s*(\d+(?:[.,]\d+)?)\s*[\)\]]?\s*$/u', $tail, $rm)) {
				$hi = self::number($rm[2]);
				$tail = trim(substr($tail, 0, -strlen($rm[0])));
			}
			$unit = $tail === '' ? null : self::text(preg_split('/\s+/', $tail)[0], 20);
			$key = self::find($name);
			$out[] = ['analyte' => $key, 'name' => self::customName($name), 'value' => $val, 'unit' => $unit, 'refLow' => $lo, 'refHigh' => $hi];
		}
		return $out;
	}

	/** byte offset in $line where the normalised alias $al ends (walks the line; punctuation is ignored like in norm()) */
	private static function afterName(string $line, string $al): ?int {
		$len = strlen($line);
		for ($i = 1; $i <= $len; $i++) {
			if (self::norm(substr($line, 0, $i)) === $al && ($i === $len || !preg_match('/[A-Za-z0-9]/', $line[$i]) || !preg_match('/[A-Za-z0-9]/', $line[$i - 1]))) {
				// extend over closing brackets that belong to the name
				while ($i < $len && in_array($line[$i], [')', ']'], true)) {
					$i++;
				}
				return $i;
			}
		}
		return null;
	}

	// ---- CSV ----------------------------------------------------------------------------------------------------------

	/** a text cell that a spreadsheet could take for a formula gets a leading apostrophe */
	public static function csvCell(string $s): string {
		return $s !== '' && strpbrk($s[0], "=+-@\t\r") !== false ? "'" . $s : $s;
	}

	/** reverse of csvCell for imports (only the apostrophe we added: before = + - @ tab) */
	private static function uncsvCell(string $s): string {
		return preg_match("/^'[=+\\-@\\t\\r]/", $s) ? substr($s, 1) : $s;
	}

	/**
	 * Export of all reports as CSV (long format, one value per row, canonical units): date, lab, analyte, value, unit, ref_low, ref_high, note.
	 *
	 * @param list<array{day:string,lab:?string,note:?string,results:list<array>}> $reports
	 */
	public static function csvExport(array $reports): string {
		$h = fopen('php://temp', 'r+');
		fputcsv($h, self::CSV_HEADER, ',', '"', '\\');
		foreach ($reports as $rep) {
			foreach ($rep['results'] as $r) {
				fputcsv($h, [$rep['day'], self::csvCell((string)($rep['lab'] ?? '')), self::csvCell((string)$r['analyte']), self::fmt((float)$r['value']), self::csvCell((string)$r['unit']),
					$r['refLow'] === null ? '' : self::fmt((float)$r['refLow']), $r['refHigh'] === null ? '' : self::fmt((float)$r['refHigh']), self::csvCell((string)($rep['note'] ?? ''))], ',', '"', '\\');
			}
		}
		rewind($h);
		return (string)stream_get_contents($h);
	}

	private static function fmt(float $v): string {
		return rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.') ?: '0';
	}

	private const HEADER_SYN = [
		'date' => ['date', 'day', 'datum', 'data', 'test date', 'collected'],
		'lab' => ['lab', 'laboratory', 'labor', 'laboratorio'],
		'analyte' => ['analyte', 'test', 'name', 'parameter', 'analita', 'esame', 'analyt', 'marker'],
		'value' => ['value', 'result', 'wert', 'valore', 'risultato', 'ergebnis'],
		'unit' => ['unit', 'einheit', 'unita', 'um', 'units'],
		'ref_low' => ['ref low', 'ref_low', 'reflow', 'low', 'min', 'ref min', 'lower', 'von', 'da'],
		'ref_high' => ['ref high', 'ref_high', 'refhigh', 'high', 'max', 'ref max', 'upper', 'bis', 'a'],
		'note' => ['note', 'notes', 'notiz', 'nota', 'comment', 'kommentar'],
	];

	/**
	 * Reads a CSV (comma, semicolon or tab; decimal point or comma; header row required). Rows with the same date and lab become one report.
	 * Rows that cannot be read are listed in `errors` (line number and field) and skipped; the rest is returned.
	 *
	 * @return array{reports:list<array>,errors:list<array{line:int,error:string}>,rows:int}
	 */
	public static function parseCsv(string $text, string $today): array {
		if (strlen($text) > self::MAX_CSV_BYTES) {
			throw new \InvalidArgumentException('too_big');
		}
		$text = (string)preg_replace('/^\xEF\xBB\xBF/', '', $text);
		$firstLine = strtok($text, "\n") ?: '';
		$delim = ',';
		$best = -1;
		foreach ([',', ';', "\t"] as $d) {
			$n = substr_count($firstLine, $d);
			if ($n > $best) {
				[$best, $delim] = [$n, $d];
			}
		}
		$h = fopen('php://temp', 'r+');
		fwrite($h, $text);
		rewind($h);
		$head = fgetcsv($h, 0, $delim, '"', '\\');
		if (!is_array($head)) {
			throw new \InvalidArgumentException('not_csv');
		}
		$col = [];
		foreach ($head as $i => $name) {
			$n = self::norm(str_replace('_', ' ', (string)$name));
			foreach (self::HEADER_SYN as $field => $syn) {
				if (!isset($col[$field]) && in_array($n, array_map(fn ($x) => self::norm(str_replace('_', ' ', $x)), $syn), true)) {
					$col[$field] = $i;
				}
			}
		}
		foreach (['date', 'analyte', 'value'] as $need) {
			if (!isset($col[$need])) {
				throw new \InvalidArgumentException('header:' . $need);
			}
		}
		$groups = [];
		$errors = [];
		$rows = 0;
		$line = 1;
		while (($r = fgetcsv($h, 0, $delim, '"', '\\')) !== false) {
			$line++;
			if ($r === [null] || implode('', array_map('strval', $r)) === '') {
				continue;
			}
			$get = fn (string $f): string => isset($col[$f]) ? self::uncsvCell(trim((string)($r[$col[$f]] ?? ''))) : '';
			$day = self::date($get('date'));
			if ($day === null) {
				$errors[] = ['line' => $line, 'error' => 'date'];
				continue;
			}
			$name = self::customName($get('analyte'));
			if ($name === '') {
				$errors[] = ['line' => $line, 'error' => 'analyte'];
				continue;
			}
			$gk = $day . '|' . $get('lab');
			$groups[$gk]['day'] = $day;
			$groups[$gk]['lab'] = $get('lab');
			$groups[$gk]['note'] = $groups[$gk]['note'] ?? '';
			$groups[$gk]['rows'][] = ['analyte' => $name, 'value' => $get('value'), 'unit' => $get('unit'), 'refLow' => $get('ref_low'), 'refHigh' => $get('ref_high'), 'line' => $line, 'note' => $get('note')];
			$rows++;
		}
		fclose($h);
		$reports = [];
		foreach ($groups as $g) {
			$ok = [];
			$notes = [];
			foreach ($g['rows'] as $row) {
				try {
					$c = self::cleanReport(['day' => $g['day'], 'results' => [$row]], $today);
					$ok[$c['results'][0]['analyte']] = $c['results'][0];
					if ($row['note'] !== '') {
						$notes[$row['note']] = true;
					}
				} catch (\InvalidArgumentException $e) {
					$errors[] = ['line' => $row['line'], 'error' => explode(':', $e->getMessage())[0]];
				}
			}
			if ($ok !== []) {
				$reports[] = ['day' => $g['day'], 'lab' => self::text($g['lab'], 80), 'note' => self::text(implode(' · ', array_keys($notes)), 500), 'results' => array_values($ok)];
			}
		}
		usort($reports, fn ($a, $b) => $a['day'] <=> $b['day']);
		usort($errors, fn ($a, $b) => $a['line'] <=> $b['line']);
		return ['reports' => $reports, 'errors' => $errors, 'rows' => $rows];
	}

	// ---- summaries for the doctor report, share links and the AI ------------------------------------------------------

	/**
	 * Doctor report part: the newest values outside their range, the panels, and the last values of the pinned analytes. No notes, no lab names.
	 */
	public static function reportView(array $eval, array $pins, int $trendPoints = 6): array {
		$out = [];
		$trends = [];
		foreach ($eval['analytes'] as $a) {
			if (in_array($a['latest']['state'], ['slight', 'out'], true)) {
				$out[] = ['key' => $a['key'], 'name' => $a['name'], 'unit' => $a['unit'], 'decimals' => $a['decimals'], 'value' => $a['latest']['value'], 'day' => $a['latest']['day'], 'low' => $a['latest']['low'], 'high' => $a['latest']['high'],
					'state' => $a['latest']['state'], 'dir' => $a['latest']['dir'], 'distancePct' => $a['latest']['distancePct'], 'refSource' => $a['latest']['refSource']];
			}
			if (in_array($a['key'], $pins, true)) {
				$trends[] = ['key' => $a['key'], 'name' => $a['name'], 'unit' => $a['unit'], 'decimals' => $a['decimals'], 'low' => $a['latest']['low'], 'high' => $a['latest']['high'],
					'points' => array_map(fn ($p) => ['day' => $p['day'], 'value' => $p['value'], 'state' => $p['state']], array_slice($a['points'], -$trendPoints))];
			}
		}
		usort($out, fn ($a, $b) => $b['distancePct'] <=> $a['distancePct']);
		return ['lastDay' => $eval['lastDay'], 'outside' => $out, 'panels' => array_map(fn ($p) => ['panel' => $p['panel'], 'inRange' => $p['inRange'], 'counted' => $p['counted'], 'share' => $p['share']], $eval['panels']), 'trends' => $trends,
			'count' => count($eval['analytes'])];
	}

	/** what the AI may see when both the administrator and the person allowed it: panels and out-of-range statuses, never values, notes, lab names or dates of single tests */
	public static function aiAggregate(array $eval): array {
		$outside = [];
		foreach ($eval['analytes'] as $a) {
			if (in_array($a['latest']['state'], ['slight', 'out'], true)) {
				$outside[] = ['analyte' => $a['key'], 'status' => $a['latest']['state'] === 'slight' ? 'slightly_' . $a['latest']['dir'] : 'clearly_' . $a['latest']['dir'], 'distance_pct_of_range' => $a['latest']['distancePct'],
					'since_previous' => $a['delta']['toward'] ?? null];
			}
		}
		return ['note' => 'general or lab-given reference ranges, orientation only, never a diagnosis', 'last_test_month' => $eval['lastDay'] === null ? null : substr($eval['lastDay'], 0, 7),
			'panels_in_range' => array_map(fn ($p) => ['panel' => $p['panel'], 'in_range' => $p['inRange'], 'of' => $p['counted']], $eval['panels']), 'outside_range' => $outside];
	}
}
