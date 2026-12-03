<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return [
	'routes' => [
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'page#report', 'url' => '/report', 'verb' => 'GET'],
		['name' => 'page#infographic', 'url' => '/infographic', 'verb' => 'GET'],
		['name' => 'page#manifest', 'url' => '/manifest', 'verb' => 'GET'],
		['name' => 'page#serviceWorker', 'url' => '/sw.js', 'verb' => 'GET'],
		['name' => 'page#ring', 'url' => '/ring/{kind}/{value}.svg', 'verb' => 'GET', 'requirements' => ['kind' => '[a-z]+', 'value' => '[0-9a-z]+']],

		['name' => 'api#overview', 'url' => '/api/overview', 'verb' => 'GET'],
		['name' => 'api#series', 'url' => '/api/series', 'verb' => 'GET'],
		['name' => 'api#report', 'url' => '/api/report', 'verb' => 'GET'],
		['name' => 'api#infographic', 'url' => '/api/infographic', 'verb' => 'GET'],
		['name' => 'api#wrapped', 'url' => '/api/wrapped', 'verb' => 'GET'],
		['name' => 'api#status', 'url' => '/api/status', 'verb' => 'GET'],
		['name' => 'api#importNow', 'url' => '/api/import', 'verb' => 'POST'],
		['name' => 'api#settings', 'url' => '/api/settings', 'verb' => 'GET'],
		['name' => 'api#updateSettings', 'url' => '/api/settings', 'verb' => 'PUT'],
		['name' => 'api#newSecret', 'url' => '/api/settings/secret', 'verb' => 'POST'],
		['name' => 'api#calendarSync', 'url' => '/api/calendar/sync', 'verb' => 'POST'],
		['name' => 'api#calendarRemove', 'url' => '/api/calendar/remove', 'verb' => 'POST'],
		['name' => 'api#requestReport', 'url' => '/api/ai/request', 'verb' => 'POST'],
		['name' => 'api#reports', 'url' => '/api/ai/reports', 'verb' => 'GET'],
		['name' => 'api#chats', 'url' => '/api/chat', 'verb' => 'GET'],
		['name' => 'api#ask', 'url' => '/api/chat', 'verb' => 'POST'],
		['name' => 'api#weights', 'url' => '/api/weights', 'verb' => 'GET'],
		['name' => 'api#addWeight', 'url' => '/api/weights', 'verb' => 'POST'],
		['name' => 'api#deleteWeight', 'url' => '/api/weights/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\d+']],
		['name' => 'api#vitals', 'url' => '/api/measures', 'verb' => 'GET'],
		['name' => 'api#addMeasure', 'url' => '/api/measures', 'verb' => 'POST'],
		['name' => 'api#deleteMeasure', 'url' => '/api/measures/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\d+']],
		['name' => 'api#shares', 'url' => '/api/shares', 'verb' => 'GET'],
		['name' => 'api#addShare', 'url' => '/api/shares', 'verb' => 'POST'],
		['name' => 'api#revokeShare', 'url' => '/api/shares/{id}/revoke', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
		['name' => 'api#deleteShare', 'url' => '/api/shares/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\d+']],
		['name' => 'api#checkins', 'url' => '/api/checkins', 'verb' => 'GET'],
		['name' => 'api#addCheckin', 'url' => '/api/checkins', 'verb' => 'POST'],
		['name' => 'api#deleteCheckin', 'url' => '/api/checkins/{day}', 'verb' => 'DELETE', 'requirements' => ['day' => '\d{4}-\d{2}-\d{2}']],
		['name' => 'api#export', 'url' => '/api/export', 'verb' => 'GET'],
		['name' => 'api#aiTask', 'url' => '/api/ai/task/{kind}', 'verb' => 'POST', 'requirements' => ['kind' => '[a-z]+']],
		['name' => 'api#deleteAll', 'url' => '/api/data', 'verb' => 'DELETE'],

		['name' => 'admin#get', 'url' => '/api/admin/settings', 'verb' => 'GET'],
		['name' => 'admin#save', 'url' => '/api/admin/settings', 'verb' => 'PUT'],
		['name' => 'admin#test', 'url' => '/api/admin/test', 'verb' => 'POST'],

		['name' => 'page#share', 'url' => '/s/{token}', 'verb' => 'GET', 'requirements' => ['token' => '[A-Za-z0-9]{32}']],
		['name' => 'share#open', 'url' => '/s/{token}/data', 'verb' => 'POST', 'requirements' => ['token' => '[A-Za-z0-9]{32}']],

		['name' => 'ingest#push', 'url' => '/api/ingest', 'verb' => 'POST'],
		['name' => 'ingest#ping', 'url' => '/api/ingest/ping', 'verb' => 'GET'],
		['name' => 'ingest#shortcut', 'url' => '/shortcut', 'verb' => 'GET'],
		['name' => 'api#ingestToken', 'url' => '/api/ingest/token', 'verb' => 'POST'],
		['name' => 'api#ingestRevoke', 'url' => '/api/ingest/token', 'verb' => 'DELETE'],
		['name' => 'ingest#summary', 'url' => '/api/summary/daily', 'verb' => 'GET'],
		['name' => 'api#summaryToken', 'url' => '/api/summary/token', 'verb' => 'POST'],
		['name' => 'api#summaryRevoke', 'url' => '/api/summary/token', 'verb' => 'DELETE'],
		['name' => 'api#webhookDaily', 'url' => '/api/webhook/daily', 'verb' => 'POST'],
		['name' => 'api#lab', 'url' => '/api/lab', 'verb' => 'GET'],
		['name' => 'api#habits', 'url' => '/api/habits', 'verb' => 'GET'],
		['name' => 'api#setHabits', 'url' => '/api/habits', 'verb' => 'PUT'],
		['name' => 'api#android', 'url' => '/api/android', 'verb' => 'GET'],
		['name' => 'api#automationSummary', 'url' => '/api/automation/summary', 'verb' => 'GET'],
		['name' => 'api#automationReport', 'url' => '/api/automation/report', 'verb' => 'POST'],
	],
];
