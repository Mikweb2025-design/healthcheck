<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Usage: php bin/demo-prevent.php
 * Writes tests/frontend/prevent-demo.json: the answer of GET /api/prevent for made-up entries (synthetic data only, fixed date 2026-12-17), computed with the
 * same domain code as the endpoint, without a database. The browser harness (tests/frontend/harness-prevent.html) serves it.
 */

require __DIR__ . '/../tests/bootstrap.php';

use OCA\HealthCheck\Domain\Prevention;

const TODAY = '2026-12-17';

$data = Prevention::emptyData();
$add = function (array $in, array $done = []) use (&$data): void {
	[$data] = Prevention::create($data, $in + ['done' => array_map(fn ($d) => is_array($d) ? $d : ['date' => $d], $done)], TODAY);
};
$add(['preset' => 'flu'], ['2025-10-05']);                                   // overdue
$add(['preset' => 'dentist'], ['2026-06-03']);                               // overdue
$add(['preset' => 'tbe'], ['2022-02-10', '2021-03-08', '2020-05-02']);       // soon
$add(['preset' => 'eyes'], ['2024-12-30']);                                  // soon
$add(['preset' => 'covid']);                                                 // never done
$add(['preset' => 'skin', 'next' => '2027-01-12']);                          // never done, appointment booked
$add(['preset' => 'tdap'], ['2019-04-12', '2009-03-20']);                    // ok
$add(['preset' => 'gp'], ['2025-05-20']);                                    // ok
$add(['kind' => 'vaccine', 'name' => 'Rabies booster', 'interval' => 36, 'note' => 'Before the next trip'], [['date' => '2024-08-20', 'note' => 'travel clinic']]); // ok, free text
$add(['preset' => 'mmr'], ['1996-05-14', '1996-09-20']);                     // one-time, done
$add(['preset' => 'hepb'], ['2011-02-01', '2011-03-01', '2011-08-01']);      // one-time, done

$state = Prevention::state($data['items'], TODAY, ['remind' => true, 'lead' => 30]);
file_put_contents(__DIR__ . '/../tests/frontend/prevent-demo.json', json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
echo "tests/frontend/prevent-demo.json written (" . count($state['items']) . " entries, " . $state['summary']['percent'] . " % up to date)\n";
