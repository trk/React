<?php

declare(strict_types=1);

namespace Totoglu\React\Viewport;

use Totoglu\React\Contract\ReactDataProviderInterface;
use Totoglu\React\Contract\ReactExportProvider;
use Totoglu\React\Data\ReactRecord;
use Totoglu\React\Security\UrlSanitizer;

/**
 * Internal helper for serializing viewport records and building CSV/JSON export payloads.
 *
 * @internal
 */
final class ViewportExportBuilder
{
	/**
	 * Convert a normalized `ReactRecord` into the flat row payload expected by the client viewport.
	 *
	 * @return array<string, mixed>
	 */
	public static function serializeReactRecord(ReactRecord $record): array
	{
		$resolvedThumb = self::resolveRecordThumb($record);
		$row = array_replace($record->values, [
			'id' => $record->id,
			'title' => $record->title,
			'name' => $record->name,
			'status' => $record->statusLabel,
			'_statusMask' => $record->status,
			'_statusVariant' => $record->statusVariant,
			'_statusLabel' => $record->statusLabel,
			'_editUrl' => $record->editUrl,
			'_viewUrl' => $record->viewUrl,
			'_subtitle' => $record->subtitle,
			'_hasDraft' => $record->hasDraft,
			'hasDraft' => $record->hasDraft,
			'_locked' => $record->isLocked(),
			'_depth' => $record->depth,
			'_sort' => $record->sort,
			'_formatted' => $record->formatted,
		]);

		if ($record->icon !== '' && $record->icon !== []) {
			$row['_icon'] = $record->icon;
		}
		if ($resolvedThumb !== null) {
			$row['_thumb'] = $resolvedThumb;
		}
		if ($record->badges !== []) {
			$row['_badges'] = $record->badges;
		}
		if ($record->cells !== []) {
			$row['_cells'] = $record->cells;
		}
		if ($record->meta !== []) {
			$row['_meta'] = $record->meta;
		}

		foreach ($record->formatted as $colKey => $formattedVal) {
			if (!array_key_exists($colKey, $row)) {
				$row[$colKey] = $formattedVal;
			}
		}

		return $row;
	}

	/**
	 * Resolve a sanitized `{ src, darkSrc?, alt, count, aspect? }` thumbnail descriptor from `ReactRecord::$thumb` or `$thumbHtml`.
	 *
	 * @return array{src: string, darkSrc?: string, alt: string, count: int, aspect?: string}|null
	 */
	public static function resolveRecordThumb(ReactRecord $record): ?array
	{
		if (is_array($record->thumb)) {
			$safeSrc = UrlSanitizer::sanitizeImageSrc((string) ($record->thumb['src'] ?? ''));
			if ($safeSrc !== '') {
				$out = [
					'src' => $safeSrc,
					'alt' => (string) ($record->thumb['alt'] ?? $record->title),
					'count' => max(1, (int) ($record->thumb['count'] ?? 1)),
				];
				$rawDark = isset($record->thumb['darkSrc']) && is_string($record->thumb['darkSrc'])
					? UrlSanitizer::sanitizeImageSrc($record->thumb['darkSrc'])
					: '';
				if ($rawDark !== '') {
					$out['darkSrc'] = $rawDark;
				}
				$rawAspect = isset($record->thumb['aspect']) && is_string($record->thumb['aspect'])
					? strtolower(trim($record->thumb['aspect']))
					: '';
				if ($rawAspect === 'video' || $rawAspect === 'square') {
					$out['aspect'] = $rawAspect;
				}

				return $out;
			}
		}

		if ($record->thumbHtml !== '' && preg_match('/\bsrc="([^"]+)"/i', $record->thumbHtml, $srcMatch) === 1) {
			$decodedSrc = html_entity_decode($srcMatch[1], ENT_QUOTES, 'UTF-8');
			$safeSrc = UrlSanitizer::sanitizeImageSrc($decodedSrc);
			if ($safeSrc !== '') {
				$alt = $record->title;
				if (preg_match('/\balt="([^"]*)"/i', $record->thumbHtml, $altMatch) === 1) {
					$alt = html_entity_decode($altMatch[1], ENT_QUOTES, 'UTF-8');
				}
				$count = 1;
				if (preg_match('/>\+(\d+)</', $record->thumbHtml, $cntMatch) === 1) {
					$count = 1 + max(0, (int) $cntMatch[1]);
				}

				return [
					'src' => $safeSrc,
					'alt' => $alt,
					'count' => $count,
				];
			}
		}

		return null;
	}

	/**
	 * Build a CSV or JSON export payload for the active viewport query and display columns.
	 *
	 * @param array<string, mixed> $criteria
	 * @param array<string, array<string, mixed>> $displayColumns
	 * @param list<string> $ids
	 * @param callable(ReactRecord): array<string, mixed>|null $recordSerializer
	 * @return array{filename: string, content: string, mime: string}
	 */
	public static function generateExportPayload(
		ReactDataProviderInterface $provider,
		string $format,
		array $criteria,
		array $displayColumns,
		string $componentId = '',
		array $ids = [],
		?callable $recordSerializer = null
	): array {
		$exportFormat = in_array($format, ['csv', 'json'], true) ? $format : 'csv';
		if ($ids !== []) {
			$criteria['ids'] = $ids;
		}

		if ($provider instanceof ReactExportProvider) {
			$exported = $provider->export($exportFormat, $criteria);

			return [
				'filename' => (string) ($exported['filename'] ?? "export.{$exportFormat}"),
				'content' => (string) ($exported['body'] ?? ''),
				'mime' => (string) ($exported['contentType'] ?? ($exportFormat === 'json' ? 'application/json' : 'text/csv; charset=utf-8')),
			];
		}

		$slug = preg_replace('/[^a-zA-Z0-9_-]/', '-', $componentId !== '' ? $componentId : 'records') ?: 'records';
		$maxExportRows = 5000;
		$chunkLimit = 250;
		$pageNum = 1;
		/** @var list<ReactRecord> $allItems */
		$allItems = [];
		/** @var array<string, true> $seenIds */
		$seenIds = [];

		while (count($allItems) < $maxExportRows) {
			$result = $provider->query(array_replace($criteria, [
				'pageNum' => $pageNum,
				'limit' => $chunkLimit,
			]));
			if ($result->items === []) {
				break;
			}
			$added = 0;
			foreach ($result->items as $rec) {
				$recKey = (string) $rec->id;
				if ($recKey !== '' && isset($seenIds[$recKey])) {
					continue;
				}
				if ($recKey !== '') {
					$seenIds[$recKey] = true;
				}
				$allItems[] = $rec;
				$added++;
				if (count($allItems) >= $maxExportRows) {
					break 2;
				}
			}
			if (
				$added === 0
				|| count($result->items) < $chunkLimit
				|| ($result->total > 0 && count($allItems) >= $result->total)
			) {
				break;
			}
			$pageNum++;
		}

		if ($exportFormat === 'json') {
			$serializer = $recordSerializer ?? static fn(ReactRecord $r): array => self::serializeReactRecord($r);
			$rows = array_map($serializer, $allItems);

			return [
				'filename' => "{$slug}.json",
				'content' => (string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
				'mime' => 'application/json; charset=UTF-8',
			];
		}

		$fh = fopen('php://temp', 'r+');
		if ($fh === false) {
			return ['filename' => "{$slug}.csv", 'content' => '', 'mime' => 'text/csv'];
		}

		$headers = ['id'];
		foreach (array_keys($displayColumns) as $colKey) {
			$headers[] = self::sanitizeCsvCell((string) $colKey);
		}
		fputcsv($fh, $headers, ',', '"', '');

		foreach ($allItems as $rec) {
			$line = [self::sanitizeCsvCell((string) $rec->id)];
			foreach (array_keys($displayColumns) as $colKey) {
				$line[] = self::sanitizeCsvCell((string) $rec->getDisplayValue((string) $colKey));
			}
			fputcsv($fh, $line, ',', '"', '');
		}

		rewind($fh);
		$csv = (string) stream_get_contents($fh);
		fclose($fh);

		return [
			'filename' => "{$slug}.csv",
			'content' => $csv,
			'mime' => 'text/csv; charset=utf-8',
		];
	}

	/**
	 * Neutralize spreadsheet formula injection characters (`=`, `+`, `-`, `@`, `\t`, `\r`, `\n`)
	 * at the start of a CSV cell value (CWE-1236).
	 *
	 * Prepends a single quote (`'`) if the value or its trimmed prefix starts with a formula trigger,
	 * while preserving legitimate negative numeric literals (e.g. `-42`, `-3.14`).
	 */
	public static function sanitizeCsvCell(string $value): string
	{
		if ($value === '') {
			return '';
		}

		$dangerous = ['=', '+', '-', '@', "\t", "\r", "\n"];
		$trimmedFirst = ltrim($value, " \t\r\n")[0] ?? '';

		if ($trimmedFirst !== '' && in_array($trimmedFirst, $dangerous, true)) {
			if ($trimmedFirst === '-' && preg_match('/^-[0-9]+(\.[0-9]+)?$/', trim($value)) === 1) {
				return $value;
			}
			return "'" . $value;
		}

		if (in_array($value[0], $dangerous, true)) {
			if ($value[0] === '-' && preg_match('/^-[0-9]+(\.[0-9]+)?$/', $value) === 1) {
				return $value;
			}
			return "'" . $value;
		}

		return $value;
	}
}
