<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/** What the body map needs from storage. Every method is scoped to the given user id; an id of someone else behaves as "does not exist". */
interface SymptomsRepository {
	/** @return list<array{id:int,day:string,region:string,kind:string,severity:int,note:?string}> oldest first */
	public function entries(string $uid, string $from, string $to): array;

	public function find(string $uid, int $id): ?array;

	public function exists(string $uid, string $day, string $region): bool;

	/** insert or replace the entry of (day, region); returns it */
	public function upsert(string $uid, array $clean, int $now): array;

	public function delete(string $uid, int $id): bool;

	/** entries created since the timestamp (for the daily limit) */
	public function createdSince(string $uid, int $ts): int;

	/** latest change of any entry, 0 without entries */
	public function updatedAt(string $uid): int;
}
