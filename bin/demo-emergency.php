<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Usage: php bin/demo-emergency.php
 * Writes tests/frontend/emergency-demo.json: the answer of GET /api/emergency for a made-up person (synthetic data only, fixed date), computed with the
 * same domain code as the endpoint, without a database. It also prints the public page for that person to docs/EMERGENCY-demo-page.html when
 * called with "--page" (self-contained HTML, no external request).
 */

require __DIR__ . '/../tests/bootstrap.php';

use OCA\HealthCheck\Domain\Emergency;
use OCA\HealthCheck\Domain\EmergencyMessages;
use OCA\HealthCheck\Domain\EmergencyPage;

const YEAR = 2026;
const UPDATED = 1797465600; // 2026-12-17 00:00 UTC

$data = Emergency::clean([
	'name' => 'Anna', 'birthYear' => 1980, 'blood' => 'A+', 'allergies' => ['Penicillin', 'Peanuts'], 'conditions' => ['Asthma', 'Diabetes type 1'],
	'implants' => ['Insulin pump'], 'donor' => 'yes', 'medsLive' => true, 'medsExtra' => ['Glucagon emergency kit'], 'none' => ['meds' => false],
	'contacts' => [['name' => 'Marco', 'relation' => 'Husband', 'phone' => '+39 333 123 4567'], ['name' => 'Giulia', 'relation' => 'Sister', 'phone' => '+39 06 1234567']],
	'doctor' => ['name' => 'Dr. Rossi', 'phone' => '0039 06 123456'], 'lang' => 'auto', 'note' => 'Carries insulin in the left jacket pocket.', 'show' => ['meds' => true],
], YEAR);
$meds = [['name' => 'Ramipril', 'dose' => 5.0, 'unit' => 'mg']];
$state = [
	'data' => $data, 'status' => 'active', 'link' => ['createdAt' => UPDATED, 'expiresAt' => null, 'revokedAt' => null], 'notify' => true,
	'opens' => ['count' => 2, 'last' => UPDATED + 3600, 'log' => [['at' => UPDATED + 3600, 'device' => 'phone'], ['at' => UPDATED + 60, 'device' => 'desktop']]],
	'completeness' => Emergency::completeness($data, count($meds)),
	'activeMeds' => array_map(fn ($m) => $m + ['text' => EmergencyMessages::dose($m['dose'], $m['unit'], 'en')], $meds),
	'view' => Emergency::view($data, $meds, YEAR, UPDATED), 'previewLang' => 'en', 'updatedAt' => UPDATED,
];
file_put_contents(__DIR__ . '/../tests/frontend/emergency-demo.json', json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
echo "tests/frontend/emergency-demo.json written\n";
if (in_array('--page', $argv, true)) {
	file_put_contents(__DIR__ . '/../docs/EMERGENCY-demo-page.html', EmergencyPage::html($state['view'], 'en', '2026-12-17'));
	echo "docs/EMERGENCY-demo-page.html written\n";
}
