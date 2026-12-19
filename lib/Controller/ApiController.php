<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Controller;

use OCA\HealthCheck\AppInfo\Application;
use OCA\HealthCheck\Domain\Vitals;
use OCA\HealthCheck\Domain\AndroidSync;
use OCA\HealthCheck\Service\AndroidStatus;
use OCA\HealthCheck\Service\Calendar;
use OCA\HealthCheck\Service\DataService;
use OCA\HealthCheck\Service\ImportService;
use OCA\HealthCheck\Service\LabResultsService;
use OCA\HealthCheck\Service\LabService;
use OCA\HealthCheck\Domain\BedtimeReminder;
use OCA\HealthCheck\Domain\Labs;
use OCA\HealthCheck\Service\IngestService;
use OCA\HealthCheck\Service\Outbound;
use OCA\HealthCheck\Service\Settings;
use OCA\HealthCheck\Service\ShareService;
use OCA\HealthCheck\Service\Store;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * JSON API of the app. Every endpoint works on the data of the logged-in user only (also for administrators).
 * The two automation endpoints accept the same login (an app password of the user via Basic auth).
 */
class ApiController extends Controller {
	public function __construct(
		IRequest $request,
		private IUserSession $session,
		private DataService $data,
		private ImportService $import,
		private Settings $settings,
		private Store $store,
		private Calendar $calendar,
		private Outbound $outbound,
		private IngestService $ingest,
		private ShareService $shares,
		private AndroidStatus $android,
		private LabService $lab,
		private LabResultsService $labs,
		private ITimeFactory $time,
		private IURLGenerator $urls,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function uid(): string {
		$u = $this->session->getUser();
		if ($u === null) {
			throw new \DomainException('unauthorized');
		}
		if (!$this->settings->userAllowed($u->getUID())) {
			throw new \DomainException('forbidden');
		}
		return $u->getUID();
	}

	private function run(callable $fn): JSONResponse {
		try {
			return new JSONResponse($fn($this->uid()));
		} catch (\DomainException $e) {
			return new JSONResponse(['error' => $e->getMessage()], match ($e->getMessage()) { 'unauthorized' => Http::STATUS_UNAUTHORIZED, 'forbidden' => Http::STATUS_FORBIDDEN, default => Http::STATUS_CONFLICT });
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => 'validation', 'fields' => [$e->getMessage()]], Http::STATUS_BAD_REQUEST);
		} catch (\OverflowException $e) {
			return new JSONResponse(['error' => 'rate_limited'], Http::STATUS_TOO_MANY_REQUESTS);
		} catch (\Throwable $e) {
			$this->logger->error('Health Check: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			$code = $e instanceof \RuntimeException && preg_match('/^[a-z_]+$/', $e->getMessage()) ? $e->getMessage() : 'server_error';
			return new JSONResponse(['error' => $code], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private static function day(?string $d): ?string {
		return ($d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) ? $d : null;
	}

	#[NoAdminRequired]
	public function overview(): JSONResponse {
		return $this->run(fn ($uid) => $this->data->overview($uid));
	}

	#[NoAdminRequired]
	public function series(?string $from = null, ?string $to = null): JSONResponse {
		return $this->run(fn ($uid) => $this->data->series($uid, self::day($from), self::day($to)));
	}

	#[NoAdminRequired]
	public function report(int $days = 30, string $lang = ''): JSONResponse {
		return $this->run(fn ($uid) => $this->data->report($uid, $days, $lang));
	}

	#[NoAdminRequired]
	public function infographic(string $period = 'week'): JSONResponse {
		return $this->run(fn ($uid) => $this->data->infographic($uid, $period));
	}

	#[NoAdminRequired]
	public function wrapped(int $year = 0): JSONResponse {
		return $this->run(fn ($uid) => $this->data->wrapped($uid, $year));
	}

	#[NoAdminRequired]
	public function status(): JSONResponse {
		return $this->run(fn ($uid) => $this->data->status($uid) + ['imports' => $this->store->imports($uid, 10)]);
	}

	/** runs the import now (can take a minute; continues on the server when the browser gives up) */
	#[NoAdminRequired]
	public function importNow(): JSONResponse {
		return $this->run(function ($uid) {
			ignore_user_abort(true);
			$this->settings->activate($uid);
			return $this->import->run($uid, 'manual');
		});
	}

	#[NoAdminRequired]
	public function settings(): JSONResponse {
		return $this->run(fn ($uid) => $this->settings->forUser($uid));
	}

	#[NoAdminRequired]
	public function updateSettings(): JSONResponse {
		return $this->run(function ($uid) {
			$before = $this->settings->lang($uid);
			$bad = array_merge($this->settings->update($uid, $this->request->getParams()), $this->android->update($uid, $this->request->getParams()));
			if ($bad !== []) {
				throw new \InvalidArgumentException(implode(',', $bad));
			}
			// calendar titles follow the app language: rewrite the events whose rendered text changed
			if ($before !== $this->settings->lang($uid) && $this->settings->get($uid, 'calendar_sync', '1') === '1') {
				try {
					$this->calendar->sync($uid, $this->store->workouts($uid), $this->store->days($uid),
						$this->settings->get($uid, 'calendar_daily', '0') === '1', $this->settings->lang($uid));
				} catch (\Throwable $e) {
					$this->logger->warning('Health Check calendar resync failed: ' . $e->getMessage(), ['app' => Application::APP_ID]);
				}
			}
			return $this->settings->forUser($uid);
		});
	}

	#[NoAdminRequired]
	public function newSecret(): JSONResponse {
		return $this->run(fn ($uid) => ['secret' => $this->settings->newSecret($uid)]);
	}

	#[NoAdminRequired]
	public function calendarSync(): JSONResponse {
		return $this->run(function ($uid) {
			$this->settings->set($uid, 'calendar_sync', '1');
			return $this->calendar->sync($uid, $this->store->workouts($uid), $this->store->days($uid),
				$this->settings->get($uid, 'calendar_daily', '0') === '1', $this->settings->lang($uid));
		});
	}

	#[NoAdminRequired]
	public function calendarRemove(): JSONResponse {
		return $this->run(function ($uid) {
			$this->settings->set($uid, 'calendar_sync', '0');
			return ['removed' => $this->calendar->remove($uid)];
		});
	}

	#[NoAdminRequired]
	public function requestReport(): JSONResponse {
		return $this->run(function ($uid) {
			$r = $this->outbound->webhook($uid, 'manual');
			if (!$r['ok']) {
				throw new \DomainException($r['error'] ?? 'webhook_failed');
			}
			return $r;
		});
	}

	#[NoAdminRequired]
	public function reports(): JSONResponse {
		return $this->run(fn ($uid) => ['reports' => $this->store->aiReports($uid, 12)]);
	}

	#[NoAdminRequired]
	public function chats(): JSONResponse {
		return $this->run(fn ($uid) => ['chats' => $this->store->chats($uid, 20), 'available' => $this->settings->aiConfigured() && $this->settings->adminBool('ai_chat')]);
	}

	#[NoAdminRequired]
	public function ask(string $question = ''): JSONResponse {
		return $this->run(fn ($uid) => $this->data->ask($uid, $question));
	}

	/** creates (or rotates) the personal ingest token; shown only in this answer */
	#[NoAdminRequired]
	public function ingestToken(): JSONResponse {
		return $this->run(function ($uid) {
			$token = $this->ingest->newToken($uid);
			$server = rtrim($this->urls->getBaseUrl(), '/');
			// absolute, index.php-aware ingest URL: correct with and without pretty URLs
			$ingestUrl = $this->urls->linkToRouteAbsolute('healthcheck.ingest.push');
			return ['token' => $token, 'server' => $server, 'ingestUrl' => $ingestUrl,
				'pairUrl' => AndroidSync::pairUrl($server, $token, $ingestUrl)] + $this->ingest->info($uid);
		});
	}

	/** Habit Lab, Sleep Coach, training load and readiness (computed on request) */
	#[NoAdminRequired]
	public function lab(): JSONResponse {
		return $this->run(fn ($uid) => $this->lab->lab($uid));
	}

	#[NoAdminRequired]
	public function habits(): JSONResponse {
		return $this->run(fn ($uid) => $this->lab->habits($uid));
	}

	#[NoAdminRequired]
	public function setHabits(): JSONResponse {
		return $this->run(fn ($uid) => $this->lab->setHabits($uid, $this->request->getParams()));
	}

	// ---- lab results (blood work) ------------------------------------------------------------------------------------
	#[NoAdminRequired]
	public function labs(): JSONResponse {
		return $this->run(fn ($uid) => $this->labs->overview($uid));
	}

	#[NoAdminRequired]
	public function labsAdd(): JSONResponse {
		return $this->run(fn ($uid) => $this->labs->save($uid, null, $this->request->getParams()));
	}

	#[NoAdminRequired]
	public function labsUpdate(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->labs->save($uid, $id, $this->request->getParams()));
	}

	#[NoAdminRequired]
	public function labsDelete(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->labs->delete($uid, $id));
	}

	/** pasted text -> entry rows (nothing is stored) */
	#[NoAdminRequired]
	public function labsParse(string $text = ''): JSONResponse {
		return $this->run(fn ($uid) => $this->labs->parsePaste($text));
	}

	/** CSV text (read in the browser) -> reports; see docs/LABS.md for the format */
	#[NoAdminRequired]
	public function labsImport(string $csv = ''): JSONResponse {
		return $this->run(fn ($uid) => $this->labs->importCsv($uid, $csv));
	}

	#[NoAdminRequired]
	public function labsPrefs(): JSONResponse {
		return $this->run(function ($uid) {
			$bad = $this->labs->setPrefs($uid, $this->request->getParams());
			if ($bad !== []) {
				throw new \InvalidArgumentException($bad[0]);
			}
			return $this->labs->overview($uid);
		});
	}

	/** Sleep Coach reminder: pause for 1 or 7 days, 0 = resume */
	#[NoAdminRequired]
	public function bedtimeSnooze(): JSONResponse {
		return $this->run(function ($uid) {
			$until = BedtimeReminder::snoozeUntil($this->time->getTime(), $this->request->getParam('days'));
			if ($until === null) {
				throw new \InvalidArgumentException('days');
			}
			$until === 0 ? $this->settings->del($uid, 'bedtime_snooze_until') : $this->settings->set($uid, 'bedtime_snooze_until', (string)$until);
			return ['snoozeUntil' => $until ?: null];
		});
	}

	/** read-only token of the Home Assistant sensor (shown once) */
	#[NoAdminRequired]
	public function summaryToken(): JSONResponse {
		return $this->run(function ($uid) {
			if (!$this->settings->adminBool('allow_webhooks')) {
				throw new \RuntimeException('not_configured');
			}
			return ['token' => $this->ingest->newSummaryToken($uid), 'url' => rtrim($this->urls->getBaseUrl(), '/') . '/index.php/apps/healthcheck/api/summary/daily'];
		});
	}

	#[NoAdminRequired]
	public function summaryRevoke(): JSONResponse {
		return $this->run(function ($uid) {
			$this->ingest->revokeSummaryToken($uid);
			return ['ok' => true];
		});
	}

	/** sends the daily summary to the signed webhook right now (test) */
	#[NoAdminRequired]
	public function webhookDaily(): JSONResponse {
		return $this->run(fn ($uid) => $this->outbound->webhook($uid, 'daily', $this->lab->daily($uid)));
	}

	/** state of the Android companion: last pushes, error, freshness per metric, stale alert */
	#[NoAdminRequired]
	public function android(): JSONResponse {
		return $this->run(fn ($uid) => $this->android->status($uid) + ['server' => rtrim($this->urls->getBaseUrl(), '/')]);
	}

	#[NoAdminRequired]
	public function ingestRevoke(): JSONResponse {
		return $this->run(function ($uid) {
			$this->ingest->revoke($uid);
			return $this->ingest->info($uid);
		});
	}

	#[NoAdminRequired]
	public function weights(): JSONResponse {
		return $this->run(fn ($uid) => ['entries' => array_reverse($this->store->weights($uid))]);
	}

	#[NoAdminRequired]
	public function addWeight(): JSONResponse {
		return $this->run(fn ($uid) => $this->data->addWeight($uid, $this->request->getParams()));
	}

	#[NoAdminRequired]
	public function deleteWeight(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->data->deleteWeight($uid, $id));
	}

	#[NoAdminRequired]
	public function vitals(): JSONResponse {
		return $this->run(fn ($uid) => $this->data->vitals($uid));
	}

	#[NoAdminRequired]
	public function addMeasure(): JSONResponse {
		return $this->run(fn ($uid) => $this->data->addMeasure($uid, $this->request->getParams()));
	}

	#[NoAdminRequired]
	public function deleteMeasure(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->data->deleteMeasure($uid, $id));
	}

	#[NoAdminRequired]
	public function shares(): JSONResponse {
		return $this->run(fn ($uid) => $this->shares->list($uid));
	}

	/** creates a share link; the token is part of this answer only */
	#[NoAdminRequired]
	public function addShare(): JSONResponse {
		return $this->run(fn ($uid) => $this->shares->create($uid, $this->request->getParams()) + $this->shares->list($uid));
	}

	#[NoAdminRequired]
	public function revokeShare(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->shares->revoke($uid, $id));
	}

	#[NoAdminRequired]
	public function deleteShare(int $id): JSONResponse {
		return $this->run(fn ($uid) => $this->shares->delete($uid, $id));
	}

	#[NoAdminRequired]
	public function checkins(): JSONResponse {
		return $this->run(fn ($uid) => $this->data->checkins($uid));
	}

	#[NoAdminRequired]
	public function addCheckin(): JSONResponse {
		return $this->run(fn ($uid) => $this->data->addCheckin($uid, $this->request->getParams()));
	}

	#[NoAdminRequired]
	public function deleteCheckin(string $day): JSONResponse {
		return $this->run(fn ($uid) => $this->data->deleteCheckin($uid, $day));
	}

	/** download of the person's own data: format=json (everything) or csv (the daily table) */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function export(string $format = 'json'): Response {
		try {
			$uid = $this->uid();
		} catch (\DomainException $e) {
			return new JSONResponse(['error' => $e->getMessage()], $e->getMessage() === 'forbidden' ? Http::STATUS_FORBIDDEN : Http::STATUS_UNAUTHORIZED);
		}
		$doc = $this->data->export($uid);
		$stamp = gmdate('Ymd');
		if ($format === 'measures') {
			// single blood pressure and glucose readings (glucose in mg/dL and mmol/L)
			$h = fopen('php://temp', 'r+');
			fputcsv($h, ['date_time', 'day', 'kind', 'systolic_mmhg', 'diastolic_mmhg', 'pulse_bpm', 'glucose_mgdl', 'glucose_mmol', 'context', 'source', 'manual'], ',', '"', '\\');
			foreach ($doc['measures'] as $m) {
				fputcsv($h, [gmdate('c', $m['ts']), $m['day'], $m['kind'], $m['sys'] ?? '', $m['dia'] ?? '', $m['pulse'] ?? '', $m['value'] ?? '',
					$m['value'] === null ? '' : Vitals::toMmol((float)$m['value']), $m['context'] ?? '', $m['source'] ?? '', $m['manual'] ? '1' : '0'], ',', '"', '\\');
			}
			rewind($h);
			return new DataDownloadResponse((string)stream_get_contents($h), 'healthcheck-measures-' . $stamp . '.csv', 'text/csv; charset=utf-8');
		}
		if ($format === 'labs') {
			return new DataDownloadResponse($this->labs->exportCsv($uid), 'healthcheck-labs-' . $stamp . '.csv', 'text/csv; charset=utf-8');
		}
		if ($format === 'csv') {
			$rows = $doc['days'];
			$cols = $rows === [] ? ['day'] : array_keys($rows[0]);
			$h = fopen('php://temp', 'r+');
			fputcsv($h, $cols, ',', '"', '\\');
			foreach ($rows as $r) {
				fputcsv($h, array_map(fn ($c) => is_scalar($r[$c] ?? '') || ($r[$c] ?? null) === null ? ($r[$c] ?? '') : json_encode($r[$c]), $cols), ',', '"', '\\');
			}
			rewind($h);
			return new DataDownloadResponse((string)stream_get_contents($h), 'healthcheck-days-' . $stamp . '.csv', 'text/csv; charset=utf-8');
		}
		return new DataDownloadResponse((string)json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'healthcheck-' . $stamp . '.json', 'application/json');
	}

	#[NoAdminRequired]
	public function aiTask(string $kind): JSONResponse {
		return $this->run(fn ($uid) => $this->data->aiTask($uid, $kind, $this->request->getParams()));
	}

	#[NoAdminRequired]
	public function deleteAll(bool $calendar = true): JSONResponse {
		return $this->run(fn ($uid) => $this->data->deleteAll($uid, $calendar));
	}

	// ---- automation (n8n): Basic auth with an app password of the same user ----------------------------------
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function automationSummary(): JSONResponse {
		return $this->run(fn ($uid) => $this->data->automationSummary($uid));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function automationReport(): JSONResponse {
		return $this->run(fn ($uid) => $this->data->saveAutomationReport($uid, $this->request->getParams()));
	}
}
