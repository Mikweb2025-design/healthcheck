<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\HealthCheck\Domain;

/**
 * Which kind of file was dropped into /Health/Import, decided by its content (not only by the name):
 * apple (Export.zip / Export.xml of Apple Health), health_connect (Android Health Connect export zip, or the bare
 * SQLite database), csv (the documented generic CSV). Pure.
 */
final class ImportFormat {
	public const APPLE = 'apple';
	public const HEALTH_CONNECT = 'health_connect';
	public const CSV = 'csv';
	/** file name endings picked up from the import folder */
	public const EXTENSIONS = ['zip', 'xml', 'db', 'csv'];

	public static function accepted(string $name): bool {
		$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		return in_array($ext, self::EXTENSIONS, true);
	}

	public static function detect(string $path): ?string {
		$h = @fopen($path, 'rb');
		if ($h === false) {
			return null;
		}
		$head = (string)fread($h, 4096);
		fclose($h);
		if (str_starts_with($head, HealthConnect::SQLITE_MAGIC)) {
			return self::HEALTH_CONNECT;
		}
		if (str_starts_with($head, "PK\x03\x04")) {
			if (HealthParser::xmlEntry($path) !== null) {
				return self::APPLE;
			}
			if (HealthConnect::dbEntry($path) !== null) {
				return self::HEALTH_CONNECT;
			}
			return null;
		}
		$text = ltrim($head, "\xEF\xBB\xBF \r\n\t");
		if (str_starts_with($text, '<?xml') || str_starts_with($text, '<!DOCTYPE HealthData') || str_starts_with($text, '<HealthData')) {
			return str_contains($head, 'HealthData') ? self::APPLE : null;
		}
		$first = strtok($text, "\n");
		return $first !== false && CsvImport::header($first) !== null ? self::CSV : null;
	}
}
