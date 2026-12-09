<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\Labs;
use OCA\HealthCheck\Tests\TestCase;

class LabsTest extends TestCase {
	private function near(float $e, float $a, float $eps, string $m = ''): void {
		$this->assertTrue(abs($e - $a) <= $eps, $m . ' expected ' . $e . ' got ' . $a);
	}

	private function bad(callable $f): string {
		try {
			$f();
		} catch (\InvalidArgumentException $e) {
			return $e->getMessage();
		}
		return '';
	}

	public function testUnitConversionsKnownValues(): void {
		$this->near(99.09, Labs::toCanonical('glucose', 5.5, 'mmol/L'), 0.01);
		$this->near(5.5, Labs::fromCanonical('glucose', 99.088, 'mmol/L'), 0.001);
		$this->near(193.35, Labs::toCanonical('chol_total', 5.0, 'mmol/l'), 0.01);
		$this->near(150.6, Labs::toCanonical('triglycerides', 1.7, 'mmol/L'), 0.1);
		$this->near(30.05, Labs::toCanonical('vit_d', 75, 'nmol/L'), 0.01);
		$this->near(1.0, Labs::toCanonical('creatinine', 88.4, 'µmol/L'), 0.001);
		$this->near(1.0, Labs::toCanonical('creatinine', 88.4, 'umol/l'), 0.001, 'ascii micro');
		$this->near(6.999, Labs::toCanonical('hba1c', 53, 'mmol/mol'), 0.01);
		$this->near(53.0, Labs::fromCanonical('hba1c', 7.0, 'mmol/mol'), 0.1);
		$this->near(14.0, Labs::toCanonical('hemoglobin', 140, 'g/L'), 0.001);
		$this->near(5.0, Labs::toCanonical('crp', 0.5, 'mg/dL'), 0.001);
		$this->assertSame(1.0, round(Labs::toCanonical('ferritin', 1.0, 'µg/L'), 6));
	}

	public function testRoundTripAllUnits(): void {
		foreach (Labs::catalogue() as $k => $a) {
			foreach (array_keys($a['units']) as $u) {
				$c = Labs::toCanonical($k, 12.34, $u);
				$this->near(12.34, Labs::fromCanonical($k, $c, $u), 1e-9, $k . ' ' . $u);
			}
		}
	}

	public function testUnitErrorsAndSynonyms(): void {
		$this->assertSame('unit:glucose', $this->bad(fn () => Labs::toCanonical('glucose', 5, 'g/L')));
		$this->assertSame('mIU/L', Labs::matchUnit('tsh', 'µIU/mL'));
		$this->assertSame('U/L', Labs::matchUnit('alt', 'IU/L'));
		$this->assertSame('10⁹/L', Labs::matchUnit('wbc', 'x10^9/L'));
		$this->assertSame('10⁹/L', Labs::matchUnit('platelets', '10^9/l'));
		$this->assertSame('mmol/L', Labs::matchUnit('glucose', ' MMOL / L '));
	}

	public function testStatusBoundaries(): void {
		$this->assertSame('in', Labs::status(70, 70, 99)['state'], 'low limit inside');
		$this->assertSame('in', Labs::status(99, 70, 99)['state'], 'high limit inside');
		$s = Labs::status(102, 70, 99); // width 29, 3 over = 10.3 %
		$this->assertSame('out', $s['state']);
		$this->assertSame('high', $s['dir']);
		$s = Labs::status(101.9, 70, 99); // 2.9 = 10.0 %
		$this->assertSame('slight', $s['state']);
		$this->assertSame(10.0, $s['distancePct']);
		$this->assertSame('slight', Labs::status(67.5, 70, 99)['state']);
		$this->assertSame('low', Labs::status(60, 70, 99)['dir']);
		$this->assertSame('out', Labs::status(60, 70, 99)['state']);
		// one-sided: width is the limit itself
		$this->assertSame('in', Labs::status(190, null, 200)['state']);
		$this->assertSame('slight', Labs::status(215, null, 200)['state']);
		$this->assertSame('out', Labs::status(221, null, 200)['state']);
		$this->assertSame('low', Labs::status(36, 40, null)['dir']);
		$this->assertSame('unknown', Labs::status(5, null, null)['state']);
	}

	public function testSexAndAgeVariants(): void {
		$this->assertSame(['low' => 13.5, 'high' => 17.5], Labs::reference('hemoglobin', 'm'));
		$this->assertSame(['low' => 12.0, 'high' => 15.5], Labs::reference('hemoglobin', 'f'));
		$this->assertSame(['low' => 12.0, 'high' => 17.5], Labs::reference('hemoglobin', ''), 'unknown sex: widest');
		$this->assertSame(['low' => 40.0, 'high' => null], Labs::reference('hdl', 'm') === null ? null : array_map('floatval', ['low' => Labs::reference('hdl', 'm')['low']]) + ['high' => null]);
		$this->assertSame(40, Labs::reference('hdl', '')['low'], 'HDL unknown sex: the lower limit of both');
		$this->assertSame(50, Labs::reference('hdl', 'f')['low']);
		$this->assertSame(4.0, Labs::reference('tsh', 'f', 40)['high']);
		$this->assertSame(5.5, Labs::reference('tsh', 'f', 75)['high'], 'age variant');
		$this->assertSame(4.0, Labs::reference('tsh', '', null)['high'], 'age unknown: general');
		$this->assertSame(150, Labs::reference('ferritin', 'f', 30)['high']);
		$this->assertSame(250, Labs::reference('ferritin', 'f', 60)['high']);
		$this->assertSame(300, Labs::reference('ferritin', 'm', 60)['high']);
		$this->assertNull(Labs::reference('estradiol', 'f'), 'no general range in women');
		$this->assertNull(Labs::reference('estradiol', ''), 'unknown sex with a missing variant: none');
		$this->assertSame(40, Labs::reference('estradiol', 'm')['high']);
		$this->assertNull(Labs::reference('c:Something', 'm'));
		$this->assertNull(Labs::reference('ldl', 'm')['low']);
	}

	private function res(string $day, string $key, float $v, ?float $lo = null, ?float $hi = null, int $id = 0): array {
		$u = Labs::catalogue()[$key]['canonical'];
		return ['day' => $day, 'analyte' => $key, 'value' => $v, 'unit' => $u, 'refLow' => $lo, 'refHigh' => $hi, 'reportId' => 1, 'id' => $id];
	}

	public function testDeltaAndDirection(): void {
		$d = Labs::delta(110, 100, 70, 99);
		$this->assertSame('up', $d['dir']);
		$this->assertSame(10.0, $d['pct']);
		$this->assertSame('away', $d['toward']);
		$this->assertSame('toward', Labs::delta(105, 120, 70, 99)['toward']);
		$this->assertSame('toward', Labs::delta(95, 120, 70, 99)['toward'], 'back into range');
		$this->assertSame('within', Labs::delta(90, 85, 70, 99)['toward']);
		$this->assertSame('flat', Labs::delta(100, 100.2, null, null)['dir']);
		$this->assertNull(Labs::delta(1, null));
		$this->assertNull(Labs::delta(5, 4, null, null)['toward']);
		$this->assertNull(Labs::delta(5, 0)['pct'], 'no percent against zero');
	}

	public function testEvaluateOwnRangeWinsAndDelta(): void {
		$ev = Labs::evaluate([
			$this->res('2025-03-01', 'ldl', 150, null, null, 1),
			$this->res('2026-03-01', 'ldl', 120, null, null, 2),
			$this->res('2026-03-01', 'glucose', 105, 70, 110, 3), // lab range: in range although the general one ends at 99
			$this->res('2026-03-01', 'hdl', 38, null, null, 4),
		], 'm', 1980);
		$by = array_column($ev['analytes'], null, 'key');
		$this->assertSame('in', $by['glucose']['latest']['state']);
		$this->assertSame('lab', $by['glucose']['latest']['refSource']);
		$this->assertSame('general', $by['ldl']['latest']['refSource']);
		$this->assertSame('out', $by['ldl']['points'][0]['state']);
		$this->assertSame('in', $by['ldl']['latest']['state']);
		$this->assertSame('toward', $by['ldl']['delta']['toward']);
		$this->assertSame('2025-03-01', $by['ldl']['delta']['prevDay']);
		$this->assertSame(-30.0, $by['ldl']['delta']['abs']);
		$this->assertSame('slight', $by['hdl']['latest']['state']);
		$this->assertSame('low', $by['hdl']['latest']['dir']);
		$this->assertSame(['ldl'], $ev['changes']['back']);
		$this->assertContains('glucose', $ev['changes']['new']);
		$this->assertSame('2026-03-01', $ev['lastDay']);
		$p = array_column($ev['panels'], null, 'panel');
		$this->assertSame(2, $p['lipids']['counted']);
		$this->assertSame(1, $p['lipids']['inRange']);
		$this->assertSame(0.5, $p['lipids']['share']);
	}

	public function testEvaluateUsesAgeAtTestDate(): void {
		$rs = [$this->res('2020-01-01', 'tsh', 5.0), $this->res('2026-01-01', 'tsh', 5.0)];
		$ev = Labs::evaluate($rs, 'f', 1952); // 68 then 74
		$pts = $ev['analytes'][0]['points'];
		$this->assertSame('out', $pts[0]['state'], 'age 68: upper limit 4.0'); // 5.0 vs 4.0 over width 3.6 = 27 %
		$this->assertSame('in', $pts[1]['state'], 'age 74: upper limit 5.5');
	}

	public function testSiDisplayAndCustom(): void {
		$ev = Labs::evaluate([$this->res('2026-01-01', 'glucose', 99.09), ['day' => '2026-01-01', 'analyte' => 'c:Cystatin', 'value' => 0.9, 'unit' => 'mg/L', 'refLow' => 0.5, 'refHigh' => 1.0, 'id' => 9]], 'f', null, 'si');
		$by = array_column($ev['analytes'], null, 'key');
		$this->assertSame('mmol/L', $by['glucose']['unit']);
		$this->assertSame(5.5, $by['glucose']['latest']['value']);
		$this->assertSame(3.9, $by['glucose']['latest']['low']);
		$this->assertSame('mg/L', $by['c:Cystatin']['unit']);
		$this->assertSame('in', $by['c:Cystatin']['latest']['state']);
		$this->assertSame('Cystatin', $by['c:Cystatin']['name']);
		$this->assertSame('other', $by['c:Cystatin']['panel']);
	}

	public function testDueDates(): void {
		$this->assertSame('2027-03-01', Labs::addMonths('2026-03-01', 12));
		$this->assertSame('2026-02-28', Labs::addMonths('2025-11-30', 3), 'month end clamps');
		$this->assertSame('2028-02-29', Labs::addMonths('2028-01-31', 1));
		$d = Labs::due('2026-01-15', 12, '2026-12-20');
		$this->assertSame('2027-01-15', $d['dueDay']);
		$this->assertSame(26, $d['daysLeft']);
		$this->assertSame('soon', $d['state']);
		$this->assertSame('ok', Labs::due('2026-01-15', 12, '2026-06-01')['state']);
		$this->assertSame('overdue', Labs::due('2025-01-15', 12, '2026-01-16')['state']);
		$this->assertSame('soon', Labs::due('2025-01-15', 12, '2026-01-15')['state'], 'due today is not overdue');
		$this->assertSame(30, Labs::due('2026-01-15', 12, '2026-12-16')['daysLeft']);
		$this->assertNull(Labs::due('2026-01-15', 0, '2026-12-20'), 'off');
		$this->assertNull(Labs::due(null, 12, '2026-12-20'));
		$this->assertSame(['lipids' => 3, 'ldl' => 6], Labs::cleanIntervals(['lipids' => '3', 'ldl' => 6, 'zzz' => 3, 'liver' => 7, 'blood' => 'x']));
		$this->assertSame(6, Labs::intervalFor(['ldl' => 6, 'lipids' => 3], 'ldl', 'lipids'));
		$this->assertSame(3, Labs::intervalFor(['lipids' => 3], 'hdl', 'lipids'));
		$this->assertSame(12, Labs::intervalFor([], 'hdl', 'lipids'));
		$ev = Labs::evaluate([$this->res('2025-12-01', 'ldl', 100), $this->res('2026-06-01', 'tsh', 2.0), $this->res('2026-06-01', 'alt', 20)], 'm', null);
		$dp = array_column(Labs::duePanels($ev['analytes'], ['thyroid' => 6], '2026-12-05'), null, 'panel');
		$this->assertSame('overdue', $dp['thyroid']['state']);
		$this->assertSame('2026-12-01', $dp['thyroid']['dueDay']);
		$this->assertSame(-4, $dp['thyroid']['daysLeft']);
		$this->assertSame('overdue', $dp['lipids']['state']);
		$this->assertSame('ok', $dp['liver']['state']);
	}

	public function testWearableAround(): void {
		$rows = [];
		for ($i = 0; $i < 30; $i++) {
			$d = gmdate('Y-m-d', strtotime('2026-06-01 +' . $i . ' days'));
			$rows[] = ['day' => $d, 'resting_hr' => 50 + ($i % 2), 'hrv' => null, 'sleep_total' => 420, 'weight' => $i < 5 ? 80.0 : null];
		}
		$w = Labs::wearable($rows, '2026-06-15', '2026-12-01');
		$this->assertSame('2026-06-08', $w['from']);
		$this->assertSame('2026-06-21', $w['to']);
		$this->assertSame(14, $w['metrics']['resting_hr']['n']);
		$this->assertSame(420.0, $w['metrics']['sleep_total']['avg']);
		$this->assertTrue(!isset($w['metrics']['hrv']), 'no data');
		$this->assertTrue(!isset($w['metrics']['weight']), 'too few days');
		$this->assertNull(Labs::wearable($rows, '2025-01-01', '2026-12-01'));
		$t = Labs::wearable($rows, '2026-06-28', '2026-06-30'); // window clipped to today
		$this->assertSame('2026-06-30', $t['to']);
	}

	public function testCleanReport(): void {
		$c = Labs::cleanReport(['day' => '2026-11-05', 'lab' => ' Lab <b>X</b> ', 'note' => 'fasting', 'results' => [
			['analyte' => 'glucose', 'value' => '5,5', 'unit' => 'mmol/L', 'refLow' => '3,9', 'refHigh' => '5,6'],
			['analyte' => 'ldl', 'value' => '', 'unit' => ''],
			['analyte' => 'Cholesterin', 'value' => 190],
			['analyte' => 'c:Cystatin C', 'value' => 0.9, 'unit' => 'mg/L'],
			['analyte' => 'Vitamin D (25-OH)', 'value' => 75, 'unit' => 'nmol/L'],
		]], '2026-12-09');
		$this->assertSame('Lab X', $c['lab']);
		$by = array_column($c['results'], null, 'analyte');
		$this->assertCount(4, $by);
		$this->near(99.09, $by['glucose']['value'], 0.01);
		$this->assertSame('mg/dL', $by['glucose']['unit']);
		$this->near(70.26, $by['glucose']['refLow'], 0.01);
		$this->assertSame(190.0, $by['chol_total']['value'], 'found by German name');
		$this->assertSame('c:Cystatin C', array_keys($by)[2] ?? 'c:Cystatin C');
		$this->near(30.05, $by['vit_d']['value'], 0.01);
		$this->assertSame('mg/L', $by['c:Cystatin C']['unit']);
	}

	public function testCleanReportHostile(): void {
		$ok = ['analyte' => 'glucose', 'value' => 90];
		$this->assertSame('day', $this->bad(fn () => Labs::cleanReport(['day' => '2026-13-40', 'results' => [$ok]], '2026-12-09')));
		$this->assertSame('day', $this->bad(fn () => Labs::cleanReport(['day' => '2027-01-09', 'results' => [$ok]], '2026-12-09')), 'future');
		$this->assertSame('day', $this->bad(fn () => Labs::cleanReport(['day' => '1900-01-01', 'results' => [$ok]], '2026-12-09')));
		$this->assertSame('results', $this->bad(fn () => Labs::cleanReport(['day' => '2026-12-01', 'results' => []], '2026-12-09')));
		$this->assertSame('results', $this->bad(fn () => Labs::cleanReport(['day' => '2026-12-01', 'results' => 'x'], '2026-12-09')));
		$this->assertSame('value:glucose', $this->bad(fn () => Labs::cleanReport(['day' => '2026-12-01', 'results' => [['analyte' => 'glucose', 'value' => 'abc']]], '2026-12-09')));
		$this->assertSame('value:glucose', $this->bad(fn () => Labs::cleanReport(['day' => '2026-12-01', 'results' => [['analyte' => 'glucose', 'value' => -4]]], '2026-12-09')));
		$this->assertSame('value:glucose', $this->bad(fn () => Labs::cleanReport(['day' => '2026-12-01', 'results' => [['analyte' => 'glucose', 'value' => '<5']]], '2026-12-09')));
		$this->assertSame('value:glucose', $this->bad(fn () => Labs::cleanReport(['day' => '2026-12-01', 'results' => [['analyte' => 'glucose', 'value' => '1e400']]], '2026-12-09')));
		$this->assertSame('unit:glucose', $this->bad(fn () => Labs::cleanReport(['day' => '2026-12-01', 'results' => [['analyte' => 'glucose', 'value' => 5, 'unit' => 'kg']]], '2026-12-09')));
		$this->assertSame('range:glucose', $this->bad(fn () => Labs::cleanReport(['day' => '2026-12-01', 'results' => [['analyte' => 'glucose', 'value' => 90, 'refLow' => 100, 'refHigh' => 70]]], '2026-12-09')));
		$this->assertSame('analyte', $this->bad(fn () => Labs::cleanReport(['day' => '2026-12-01', 'results' => [['analyte' => 'c:', 'value' => 1]]], '2026-12-09')));
		$many = [];
		for ($i = 0; $i < 90; $i++) {
			$many[] = ['analyte' => 'c:X' . $i, 'value' => 1];
		}
		$this->assertSame('results', $this->bad(fn () => Labs::cleanReport(['day' => '2026-12-01', 'results' => $many], '2026-12-09')));
		$c = Labs::cleanReport(['day' => '2026-12-01', 'results' => [['analyte' => "c:<script>\x01x</script>", 'value' => 1, 'unit' => '<b>u</b>']], 'note' => str_repeat('n', 900)], '2026-12-09');
		$this->assertTrue(!str_contains($c['results'][0]['analyte'], "\x01"));
		$this->assertSame(500, mb_strlen($c['note']));
		$this->assertSame('u', $c['results'][0]['unit']);
	}

	public function testNumberAndDate(): void {
		$this->assertSame(5.5, Labs::number('5,5'));
		$this->assertSame(1234.5, Labs::number('1.234,5'));
		$this->assertSame(1234.5, Labs::number('1,234.5'));
		$this->assertSame(1234567.0, Labs::number('1.234.567'));
		$this->assertSame(7.1, Labs::number(' 7.1 '));
		$this->assertNull(Labs::number('<0.5'));
		$this->assertNull(Labs::number('n/a'));
		$this->assertNull(Labs::number('NaN'));
		$this->assertNull(Labs::number(INF));
		$this->assertSame('2026-03-07', Labs::date('07.03.2026'));
		$this->assertSame('2026-03-07', Labs::date('7/3/2026'));
		$this->assertSame('2026-03-07', Labs::date('2026-03-07'));
		$this->assertNull(Labs::date('31.02.2026'));
		$this->assertNull(Labs::date('yesterday'));
	}

	public function testFindByNameInThreeLanguages(): void {
		$this->assertSame('ldl', Labs::find('LDL-Cholesterin'));
		$this->assertSame('ldl', Labs::find('colesterolo ldl'));
		$this->assertSame('glucose', Labs::find('Nüchternglukose'));
		$this->assertSame('glucose', Labs::find('Glicemia a digiuno'));
		$this->assertSame('crp', Labs::find('PCR'));
		$this->assertSame('vit_d', Labs::find('25-OH-Vitamin D'));
		$this->assertSame('ggt', Labs::find('γ-GT'));
		$this->assertSame('uric_acid', Labs::find('Harnsäure'));
		$this->assertNull(Labs::find('Something else'));
	}

	public function testParsePaste(): void {
		$p = Labs::parsePaste("Glucose\t5,4\tmmol/L\t3.9 - 5.6\nLDL-Cholesterin  118 mg/dL\nVitamin D (25-OH) 31 ng/mL\nTSH: 2,1 mIU/L (0.4-4.0)\nUnknown thing 7 U/L\nnoise without numbers\nFerritina 45");
		$this->assertCount(6, $p);
		$this->assertSame('glucose', $p[0]['analyte']);
		$this->assertSame(5.4, $p[0]['value']);
		$this->assertSame('mmol/L', $p[0]['unit']);
		$this->assertSame(3.9, $p[0]['refLow']);
		$this->assertSame(5.6, $p[0]['refHigh']);
		$this->assertSame('ldl', $p[1]['analyte']);
		$this->assertSame(118.0, $p[1]['value']);
		$this->assertSame('vit_d', $p[2]['analyte']);
		$this->assertSame(31.0, $p[2]['value']);
		$this->assertSame('ng/mL', $p[2]['unit']);
		$this->assertSame('tsh', $p[3]['analyte']);
		$this->assertSame(2.1, $p[3]['value']);
		$this->assertSame(4.0, $p[3]['refHigh']);
		$this->assertNull($p[4]['analyte']);
		$this->assertSame('Unknown thing', $p[4]['name']);
		$this->assertSame('ferritin', $p[5]['analyte']);
		$this->assertSame(45.0, $p[5]['value']);
	}

	public function testCsvRoundTripAndLocales(): void {
		$rep = [['day' => '2026-03-01', 'lab' => 'Lab, "Nord"', 'note' => 'fasting', 'results' => [
			['analyte' => 'glucose', 'value' => 99.09, 'unit' => 'mg/dL', 'refLow' => 70.0, 'refHigh' => 99.0],
			['analyte' => 'c:Cystatin C', 'value' => 0.9, 'unit' => 'mg/L', 'refLow' => null, 'refHigh' => null]]]];
		$csv = Labs::csvExport($rep);
		$this->assertStringContainsString('date,lab,analyte,value,unit,ref_low,ref_high,note', $csv);
		$r = Labs::parseCsv($csv, '2026-12-09');
		$this->assertSame([], $r['errors']);
		$this->assertCount(1, $r['reports']);
		$this->assertSame('Lab, "Nord"', $r['reports'][0]['lab']);
		$this->assertSame('fasting', $r['reports'][0]['note']);
		$this->assertCount(2, $r['reports'][0]['results']);
		$this->near(99.09, $r['reports'][0]['results'][0]['value'], 1e-9);
		$this->assertSame('c:Cystatin C', $r['reports'][0]['results'][1]['analyte']);
		// semicolon + decimal comma + German headers and names + BOM
		$de = "\xEF\xBB\xBFDatum;Labor;Parameter;Wert;Einheit;von;bis\n07.03.2026;Praxis;Nüchternglukose;5,4;mmol/L;3,9;5,6\n07.03.2026;Praxis;LDL-Cholesterin;118;mg/dL;;\n";
		$r = Labs::parseCsv($de, '2026-12-09');
		$this->assertSame([], $r['errors']);
		$this->assertCount(1, $r['reports']);
		$this->assertSame('2026-03-07', $r['reports'][0]['day']);
		$this->assertSame('glucose', $r['reports'][0]['results'][0]['analyte']);
		$this->near(97.3, $r['reports'][0]['results'][0]['value'], 0.1);
		$this->near(70.26, $r['reports'][0]['results'][0]['refLow'], 0.01);
		// tab separated, two labs on one day become two reports
		$tab = "date\tlab\tanalyte\tvalue\n2026-03-07\tA\tTSH\t2.1\n2026-03-07\tB\tTSH\t2.5\n";
		$this->assertCount(2, Labs::parseCsv($tab, '2026-12-09')['reports']);
	}

	public function testCsvErrorsAndHeader(): void {
		$r = Labs::parseCsv("date,analyte,value,unit\n2026-03-07,glucose,abc,mg/dL\nbad,glucose,90,mg/dL\n2026-03-07,glucose,90,kg\n2026-03-07,,5,\n2026-03-07,ldl,100,mg/dL\n", '2026-12-09');
		$this->assertCount(1, $r['reports']);
		$this->assertCount(1, $r['reports'][0]['results']);
		$errs = array_column($r['errors'], 'error', 'line');
		$this->assertSame(['value', 'date', 'unit', 'analyte'], array_values($errs));
		$this->assertSame('header:value', $this->bad(fn () => Labs::parseCsv("date,analyte\n2026-01-01,x\n", '2026-12-09')));
		$this->assertSame('too_big', $this->bad(fn () => Labs::parseCsv(str_repeat('a', Labs::MAX_CSV_BYTES + 1), '2026-12-09')));
		$this->assertCount(0, Labs::parseCsv("date,analyte,value\n", '2026-12-09')['reports']);
	}

	public function testCsvFormulaInjection(): void {
		foreach (['=cmd|calc', '+1+1', '-2+3', '@SUM(A1)', "\tTAB", "\rCR"] as $evil) {
			$cell = Labs::csvCell($evil);
			$this->assertSame("'" . $evil, $cell);
		}
		$this->assertSame('plain', Labs::csvCell('plain'));
		$this->assertSame('', Labs::csvCell(''));
		$rep = [['day' => '2026-03-01', 'lab' => '=HYPERLINK("http://x")', 'note' => '@evil', 'results' => [['analyte' => 'c:-sneaky', 'value' => 1.0, 'unit' => '+u', 'refLow' => null, 'refHigh' => null]]]];
		$csv = Labs::csvExport($rep);
		foreach (explode("\n", trim($csv)) as $i => $line) {
			if ($i === 0) {
				continue;
			}
			foreach (str_getcsv($line, ',', '"', '\\') as $cell) {
				$this->assertTrue($cell === '' || strpbrk($cell[0], "=+-@\t\r") === false || is_numeric($cell), 'cell starts safe: ' . $cell);
			}
		}
		$back = Labs::parseCsv($csv, '2026-12-09');
		$this->assertSame('=HYPERLINK("http://x")', $back['reports'][0]['lab'], 'round trip restores the text');
		$this->assertSame('@evil', $back['reports'][0]['note']);
		$this->assertSame('c:-sneaky', $back['reports'][0]['results'][0]['analyte']);
	}

	public function testReportViewAndAiAggregateHideDetails(): void {
		$ev = Labs::evaluate([$this->res('2026-03-01', 'ldl', 160, null, null, 1), $this->res('2026-03-01', 'glucose', 90, null, null, 2), $this->res('2025-03-01', 'ldl', 120, null, null, 3)], 'm', null);
		$rv = Labs::reportView($ev, ['glucose', 'ldl']);
		$this->assertCount(1, $rv['outside']);
		$this->assertSame('ldl', $rv['outside'][0]['key']);
		$this->assertCount(2, $rv['trends']);
		$ai = Labs::aiAggregate($ev);
		$json = json_encode($ai);
		$this->assertSame('2026-03', $ai['last_test_month']);
		$this->assertSame('clearly_high', $ai['outside_range'][0]['status']);
		$this->assertTrue(!str_contains($json, '160') && !str_contains($json, '2026-03-01'), 'no raw values or dates');
		$this->assertTrue(!str_contains($json, '"note"') || str_contains($json, 'orientation only'));
	}
}
