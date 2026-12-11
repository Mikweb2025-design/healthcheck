<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Tests\Domain;

use OCA\HealthCheck\Domain\AiTasks;
use OCA\HealthCheck\Domain\Ics;
use OCA\HealthCheck\Domain\Ingest;
use OCA\HealthCheck\Domain\Labs;
use OCA\HealthCheck\Domain\Manifest;
use OCA\HealthCheck\Domain\Messages;
use OCA\HealthCheck\Tests\TestCase;

/** Spanish is a full fourth language: every server text table must have it, with the same placeholders as English. */
class SpanishTest extends TestCase {
	public function testLanguageCodes(): void {
		$this->assertSame(['de', 'en', 'it', 'es'], Messages::LANGS);
		foreach (['es', 'es_MX', 'es_AR', 'es_ES', 'ES', 'es-419'] as $c) {
			$this->assertSame('es', Messages::lang($c), $c);
		}
		$this->assertSame('en', Messages::lang('pt_BR'));
	}

	public function testEveryMessageHasSpanishWithSamePlaceholders(): void {
		$ph = fn (string $s) => (function () use ($s) {
			preg_match_all('/\{\w+\}/', $s, $m);
			sort($m[0]);
			return implode(',', $m[0]);
		})();
		foreach ((new \ReflectionClassConstant(Messages::class, 'T'))->getValue() as $key => $row) {
			$this->assertTrue(isset($row['es']) && trim($row['es']) !== '', 'es text for ' . $key);
			$this->assertSame($ph($row['en']), $ph($row['es']), 'placeholders of ' . $key);
		}
		foreach (Messages::ACTIVITY as $key => $row) {
			$this->assertCount(5, $row, 'activity ' . $key);
			$this->assertTrue(trim($row[4]) !== '', 'activity es ' . $key);
		}
		foreach (['NAME', 'SHORT', 'DESCRIPTION'] as $c) {
			$this->assertTrue(trim((string)(constant(Manifest::class . '::' . $c)['es'] ?? '')) !== '', 'manifest ' . $c);
		}
		foreach (AiTasks::STATUS['en'] as $k => $_) {
			$this->assertTrue(trim((string)(AiTasks::STATUS['es'][$k] ?? '')) !== '', 'status ' . $k);
		}
	}

	public function testFormatsAndTexts(): void {
		$this->assertSame('15/03/2026', Messages::day('2026-03-15', 'es'));
		$this->assertSame('9420', Messages::num(9420, 0, 'es'));
		$this->assertSame('12.345', Messages::num(12345, 0, 'es'));
		$this->assertSame('32,5', Messages::num(32.45, 1, 'es'));
		$this->assertSame('9.420', Messages::num(9420, 0, 'de'));
		$this->assertSame(['🚴', 'Ciclismo'], Messages::activity('Cycling', 'es'));
		$this->assertSame(['🏅', 'Paddle Sports'], Messages::activity('PaddleSports', 'es'));
		[$t, $m] = Messages::notification('stale', ['day' => '2026-03-01', 'days' => 9], 'es');
		$this->assertSame('Sube una nueva exportación', $t);
		$this->assertStringContainsString('01/03/2026 (9 días', $m);
		[$t, $m] = Messages::notification('labs_due', ['panels' => 'lipids,thyroid'], 'es_MX');
		$this->assertStringContainsString('Lípidos, Tiroides', $m);
		$this->assertSame('Salud', Manifest::build('/a/', ['192' => 'a', '512' => 'b', 'maskable' => 'c', 'svg' => 'd'], 'es_ES')['short_name']);
		$this->assertStringContainsString('must be written in Spanish', AiTasks::checkupMessages(['goal_check' => []], 'es')[0]['content']);
		$this->assertTrue(str_contains(Ics::workoutTitle(['activity' => 'Cycling', 'distance_m' => 32400, 'duration_min' => 72], 'es'), 'Ciclismo · 32,4 km · 1:12 h'));
	}

	public function testLabNamesInSpanish(): void {
		foreach (Labs::catalogue() as $key => $a) {
			$this->assertCount(4, $a['names'], $key);
			$this->assertTrue(trim($a['names'][3]) !== '', 'es name of ' . $key);
		}
		$this->assertSame('Colesterol LDL', Labs::name('ldl', 'es'));
		$this->assertSame('Triglicéridos', Labs::name('triglycerides', 'es_MX'));
		$this->assertSame('Ácido úrico', Labs::name('uric_acid', 'es'));
		$this->assertSame('ldl', Labs::find('Colesterol LDL'));
		$this->assertSame('triglycerides', Labs::find('Triglicéridos'));
		$this->assertSame('hba1c', Labs::find('Hemoglobina glicosilada'));
		$this->assertSame('glucose', Labs::find('Glucemia'));
		$this->assertSame('vit_d', Labs::find('Vitamina D'));
		$this->assertSame('uric_acid', Labs::find('ácido úrico'));
		$p = Labs::parsePaste("Glucosa 5,4 mmol/L (3,9 - 5,6)\nColesterol LDL 118 mg/dL\nTriglicéridos 150 mg/dL");
		$this->assertSame(['glucose', 'ldl', 'triglycerides'], array_column($p, 'analyte'));
		$this->assertSame(5.4, $p[0]['value']);
	}

	public function testSpanishPushNames(): void {
		$this->assertSame('resting_hr', Ingest::typeKey('Frecuencia cardíaca en reposo'));
		$this->assertSame('steps', Ingest::typeKey('Pasos'));
		$this->assertSame('hrv', Ingest::typeKey('Variabilidad de la frecuencia cardíaca'));
		$this->assertSame('blood_pressure', Ingest::typeKey('Presión arterial'));
		$this->assertSame('HKCategoryValueSleepAnalysisAsleepDeep', Ingest::sleepValue('Sueño profundo'));
		$this->assertSame('HKCategoryValueSleepAnalysisAwake', Ingest::sleepValue('Despierto'));
		$this->assertSame('HKCategoryValueSleepAnalysisAsleepREM', Ingest::sleepValue('REM'));
		$this->assertSame('Running', Ingest::activity('Carrera'));
	}
}
