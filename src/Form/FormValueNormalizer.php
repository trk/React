<?php

declare(strict_types=1);

namespace Totoglu\React\Form;

use Totoglu\React\Icon\IconManager;

/**
 * Pure value, option, attribute, and media-token normalization helpers extracted from
 * `FormSchemaSerializer`. Contains zero ProcessWire runtime side effects or translation strings.
 */
final class FormValueNormalizer
{
	/**
	 * Normalize string or array token lists (`extensions`, `tagsList`) without triggering PHP array-to-string notices.
	 *
	 * @return list<string>
	 */
	public static function normalizeMediaTokenList(mixed $raw, bool $lowercase = true): array
	{
		$tokens = [];
		$append = static function (string $value) use (&$tokens, $lowercase): void {
			foreach (preg_split('/[\s,]+/', trim($value)) ?: [] as $part) {
				$clean = $lowercase ? ltrim(strtolower($part), '.') : $part;
				if ($clean !== '' && !in_array($clean, $tokens, true)) {
					$tokens[] = $clean;
				}
			}
		};

		if (is_array($raw)) {
			foreach ($raw as $item) {
				if (is_scalar($item)) {
					$append((string) $item);
				}
			}
		} elseif (is_scalar($raw)) {
			$append((string) $raw);
		}

		return $tokens;
	}

	/**
	 * Extract `<input type="hidden">` elements embedded in raw markup HTML into `$hiddenInputs` and `$values`.
	 *
	 * @param list<array{id?: string, name: string, value: string}> $hiddenInputs
	 * @param array<string, mixed> $values
	 */
	public static function extractHiddenInputsFromHtml(string $html, array &$hiddenInputs, array &$values): void
	{
		if (stripos($html, 'hidden') === false) {
			return;
		}

		$seenNames = [];
		foreach ($hiddenInputs as $existing) {
			if (isset($existing['name']) && is_string($existing['name']) && $existing['name'] !== '') {
				$seenNames[$existing['name']] = true;
			}
		}

		if (preg_match_all('/<input\b[^>]*>/i', $html, $matches) > 0) {
			foreach ($matches[0] as $tag) {
				if (preg_match('/\btype\s*=\s*(?:["\']hidden["\']|hidden\b)/i', $tag) !== 1) {
					continue;
				}
				if (preg_match('/\bname\s*=\s*["\']([^"\']+)["\']/i', $tag, $nameMatch) !== 1) {
					continue;
				}
				$hName = html_entity_decode($nameMatch[1], ENT_QUOTES, 'UTF-8');
				if ($hName === '' || str_ends_with($hName, '[]') || isset($seenNames[$hName])) {
					continue;
				}
				$hVal = '';
				if (preg_match('/\bvalue\s*=\s*["\']([^"\']*)["\']/i', $tag, $valMatch) === 1) {
					$hVal = html_entity_decode($valMatch[1], ENT_QUOTES, 'UTF-8');
				}
				$seenNames[$hName] = true;
				$hiddenInputs[] = [
					'name' => $hName,
					'value' => $hVal,
				];
				$values[$hName] = $hVal;
			}
		}
	}

	/**
	 * Find a `data-*` attribute matching `$suffix` (e.g. `data-rw-affix-prefix` or `data-*-affix-prefix`).
	 *
	 * @param array<string, mixed> $attrs
	 */
	public static function findDataAttribute(array $attrs, string $suffix, ?string $default = null): ?string
	{
		$directKey = 'data-rw-' . $suffix;
		if (isset($attrs[$directKey])) {
			return (string) $attrs[$directKey];
		}

		$needle = '-' . $suffix;
		foreach ($attrs as $key => $val) {
			$k = (string) $key;
			if (str_starts_with($k, 'data-') && str_ends_with($k, $needle)) {
				return (string) $val;
			}
		}

		return $default;
	}

	/**
	 * @param array<int|string, mixed> $rawOptions
	 * @return list<array<string, mixed>>
	 */
	public static function normalizeOptionItems(array $rawOptions): array
	{
		$normalizedOptions = [];
		foreach ($rawOptions as $optKey => $optVal) {
			if (is_array($optVal) && isset($optVal['value'])) {
				$optEntry = [
					'value' => (string) $optVal['value'],
					'label' => (string) ($optVal['label'] ?? $optVal['value']),
					'disabled' => !empty($optVal['disabled']),
				];
				if (!empty($optVal['icon']) && is_string($optVal['icon'])) {
					$optEntry['icon'] = self::normalizeIcon($optVal['icon']);
				}
				if (isset($optVal['description']) && is_string($optVal['description']) && $optVal['description'] !== '') {
					$optEntry['description'] = $optVal['description'];
				}
				if (isset($optVal['subtitle']) && is_string($optVal['subtitle']) && $optVal['subtitle'] !== '') {
					$optEntry['subtitle'] = $optVal['subtitle'];
				}
				if (isset($optVal['group']) && is_string($optVal['group']) && $optVal['group'] !== '') {
					$optEntry['group'] = $optVal['group'];
				}
				$normalizedOptions[] = $optEntry;
			} else {
				$normalizedOptions[] = [
					'value' => (string) $optKey,
					'label' => (string) $optVal,
				];
			}
		}

		return $normalizedOptions;
	}

	/**
	 * Normalize tag values into a deduplicated-order list of non-empty strings.
	 *
	 * @return list<string>
	 */
	public static function normalizeTagListValue(mixed $val, string $delimiter = ''): array
	{
		if (is_string($val)) {
			$trimmed = trim($val);
			if ($trimmed === '') {
				return [];
			}
			$parts = $delimiter !== ''
				? explode($delimiter === 'c' ? ',' : $delimiter, $trimmed)
				: (preg_split('/[,;\r\n]+/', $trimmed) ?: []);
			return array_values(array_filter(array_map('trim', $parts), static fn(string $s): bool => $s !== ''));
		}
		if (is_array($val)) {
			return array_values(array_filter(
				array_map(static fn(mixed $item): string => is_scalar($item) ? trim((string) $item) : '', $val),
				static fn(string $s): bool => $s !== '',
			));
		}
		return [];
	}

	/**
	 * Normalize a `daterange` value (`['from', 'to']`, JSON string, or `YYYY-MM-DD..YYYY-MM-DD`).
	 */
	public static function normalizeDateRangeValue(mixed $val): mixed
	{
		if (is_string($val)) {
			$trimmedRange = trim($val);
			if ($trimmedRange !== '' && str_starts_with($trimmedRange, '{')) {
				$decodedRange = json_decode($trimmedRange, true);
				if (is_array($decodedRange)) {
					$val = $decodedRange;
				}
			} elseif ($trimmedRange !== '' && preg_match('/^(\d{4}-\d{2}-\d{2})\s*(?:\.\.|\/|–)\s*(\d{4}-\d{2}-\d{2})$/', $trimmedRange, $rangeMatch) === 1) {
				return ['from' => $rangeMatch[1], 'to' => $rangeMatch[2]];
			}
		}
		if (is_array($val)) {
			$fromStr = trim((string) ($val['from'] ?? ''));
			$toStr = trim((string) ($val['to'] ?? ''));
			return ($fromStr !== '' || $toStr !== '') ? ['from' => $fromStr, 'to' => $toStr] : '';
		}
		return $val;
	}

	/**
	 * Normalize a `unit_number` value (`{value, unit}`, numeric scalar, JSON string, or `<number><unit>`).
	 */
	public static function normalizeUnitNumberValue(mixed $val, string $fallbackUnit): mixed
	{
		if (is_string($val) && trim($val) !== '' && str_starts_with(trim($val), '{')) {
			$decodedUnit = json_decode(trim($val), true);
			if (is_array($decodedUnit)) {
				$val = $decodedUnit;
			}
		}
		if (is_array($val)) {
			$numCandidate = $val['value'] ?? null;
			$numNorm = is_numeric($numCandidate) ? (0 + $numCandidate) : null;
			$unitNorm = trim((string) ($val['unit'] ?? $fallbackUnit)) ?: $fallbackUnit;
			return $numNorm !== null ? ['value' => $numNorm, 'unit' => $unitNorm] : '';
		}
		if (is_int($val) || is_float($val)) {
			return ['value' => $val, 'unit' => $fallbackUnit];
		}
		if (is_string($val) && trim($val) !== '' && preg_match('/^(-?\d+(?:\.\d+)?)\s*([A-Za-z%]+)?$/', trim($val), $um) === 1) {
			$parsedNum = str_contains($um[1], '.') ? (float) $um[1] : (int) $um[1];
			return ['value' => $parsedNum, 'unit' => trim((string) ($um[2] ?? $fallbackUnit)) ?: $fallbackUnit];
		}
		return $val;
	}

	/**
	 * Normalize a `spacing` value (`{top, right, bottom, left, unit, linked}`, JSON, CSS shorthand, or scalar).
	 */
	public static function normalizeSpacingValue(mixed $val, string $fallbackUnit): mixed
	{
		$extractSpacingToken = static function (string $tok): array {
			$tr = trim($tok);
			if ($tr === '') {
				return ['val' => '', 'unit' => ''];
			}
			if (strtolower($tr) === 'auto') {
				return ['val' => 'auto', 'unit' => ''];
			}
			if (preg_match('/^(-?\d+(?:\.\d+)?)\s*(px|rem|em|%|vw|vh|pt|ch)?$/i', $tr, $sm) === 1) {
				return ['val' => $sm[1], 'unit' => isset($sm[2]) ? strtolower($sm[2]) : ''];
			}
			return ['val' => $tr, 'unit' => ''];
		};
		if (is_string($val) && trim($val) !== '' && str_starts_with(trim($val), '{')) {
			$decodedSpacing = json_decode(trim($val), true);
			if (is_array($decodedSpacing)) {
				$val = $decodedSpacing;
			}
		}
		if (is_array($val)) {
			$tTok = $extractSpacingToken((string) ($val['top'] ?? ''));
			$rTok = $extractSpacingToken((string) ($val['right'] ?? ''));
			$bTok = $extractSpacingToken((string) ($val['bottom'] ?? ''));
			$lTok = $extractSpacingToken((string) ($val['left'] ?? ''));
			$unitNorm = trim((string) ($val['unit'] ?? $fallbackUnit)) ?: $fallbackUnit;
			$linked = array_key_exists('linked', $val)
				? (bool) $val['linked']
				: ($tTok['val'] !== '' && $tTok['val'] === $rTok['val'] && $rTok['val'] === $bTok['val'] && $bTok['val'] === $lTok['val']);
			return [
				'top' => $tTok['val'],
				'right' => $rTok['val'],
				'bottom' => $bTok['val'],
				'left' => $lTok['val'],
				'unit' => $unitNorm,
				'linked' => $linked,
			];
		}
		if (is_string($val) && trim($val) !== '') {
			$tokens = preg_split('/\s+/', trim($val)) ?: [];
			$parsedTokens = array_map($extractSpacingToken, array_slice($tokens, 0, 4));
			$detectedUnit = $fallbackUnit;
			foreach ($parsedTokens as $pt) {
				if ($pt['unit'] !== '') {
					$detectedUnit = $pt['unit'];
					break;
				}
			}
			$cnt = count($parsedTokens);
			$tVal = $parsedTokens[0]['val'] ?? '';
			$rVal = $cnt === 1 ? $tVal : ($parsedTokens[1]['val'] ?? '');
			$bVal = $cnt === 1 ? $tVal : ($cnt === 2 ? $tVal : ($parsedTokens[2]['val'] ?? ''));
			$lVal = $cnt === 1 ? $tVal : ($cnt <= 3 ? $rVal : ($parsedTokens[3]['val'] ?? ''));
			return [
				'top' => $tVal,
				'right' => $rVal,
				'bottom' => $bVal,
				'left' => $lVal,
				'unit' => $detectedUnit,
				'linked' => $cnt === 1 || ($tVal !== '' && $tVal === $rVal && $rVal === $bVal && $bVal === $lVal),
			];
		}
		if (is_int($val) || is_float($val)) {
			$nStr = (string) $val;
			return ['top' => $nStr, 'right' => $nStr, 'bottom' => $nStr, 'left' => $nStr, 'unit' => $fallbackUnit, 'linked' => true];
		}
		return '';
	}

	/**
	 * Normalize a dual `range_slider` value (`{min, max}`, JSON string, or `min..max` string).
	 */
	public static function normalizeRangeSliderValue(mixed $val): mixed
	{
		$parseNumericToken = static function (mixed $candidate): int|float|null {
			if (is_int($candidate) || is_float($candidate)) {
				return $candidate;
			}
			if (is_string($candidate) && is_numeric(trim($candidate))) {
				$tr = trim($candidate);
				return str_contains($tr, '.') ? (float) $tr : (int) $tr;
			}
			return null;
		};
		if (is_string($val) && trim($val) !== '' && (str_starts_with(trim($val), '{') || str_starts_with(trim($val), '['))) {
			$decodedRange = json_decode(trim($val), true);
			if (is_array($decodedRange)) {
				$val = $decodedRange;
			}
		}
		if (is_array($val)) {
			$rawMin = $val['min'] ?? $val['from'] ?? $val[0] ?? null;
			$rawMax = $val['max'] ?? $val['to'] ?? $val[1] ?? null;
			$numMin = $parseNumericToken($rawMin);
			$numMax = $parseNumericToken($rawMax);
			return ($numMin !== null && $numMax !== null) ? ['min' => $numMin, 'max' => $numMax] : '';
		}
		if (is_string($val) && trim($val) !== '' && preg_match('/^(-?\d+(?:\.\d+)?)\s*(?:\.\.|–|—|,|-)\s*(-?\d+(?:\.\d+)?)$/', trim($val), $rm) === 1) {
			$numMin = str_contains($rm[1], '.') ? (float) $rm[1] : (int) $rm[1];
			$numMax = str_contains($rm[2], '.') ? (float) $rm[2] : (int) $rm[2];
			return ['min' => $numMin, 'max' => $numMax];
		}
		return $val;
	}

	/**
	 * Resolve canonical unit-number fallback unit from explicit settings or currency variant hints.
	 *
	 * @param array<string, mixed> $raw
	 */
	public static function resolveUnitNumberFallbackUnit(array $raw, string $explicitType = ''): string
	{
		$unitVariant = strtolower(trim((string) ($raw['unitVariant'] ?? $raw['unit_variant'] ?? '')));
		$explicitCurrency = is_scalar($raw['currency'] ?? null) ? trim((string) $raw['currency']) : '';
		$isCurrencyMode = $explicitType === 'currency'
			|| $explicitType === 'money'
			|| $unitVariant === 'currency'
			|| $explicitCurrency !== ''
			|| isset($raw['currencies']);

		$unitsSource = $raw['units'] ?? $raw['currencies'] ?? null;
		$firstUnit = '';
		if (is_array($unitsSource)) {
			foreach ($unitsSource as $unitCandidate) {
				$cleanCandidate = trim((string) $unitCandidate);
				if ($cleanCandidate !== '') {
					$firstUnit = $cleanCandidate;
					break;
				}
			}
		}

		foreach ([$raw['defaultUnit'] ?? null, $raw['default_unit'] ?? null, $explicitCurrency, $firstUnit] as $candidate) {
			$clean = is_scalar($candidate) ? trim((string) $candidate) : '';
			if ($clean !== '') {
				return $clean;
			}
		}

		return $isCurrencyMode ? 'EUR' : 'px';
	}

	/**
	 * Merge structured option metadata (`icon`, `description`, `subtitle`, `group`, `disabled`) onto base select options.
	 *
	 * @param list<array<string, mixed>> $baseOptions
	 * @param list<array<string, mixed>> $structuredOptions
	 * @return list<array<string, mixed>>
	 */
	public static function mergeStructuredSelectOptions(array $baseOptions, array $structuredOptions): array
	{
		if ($baseOptions === []) {
			return $structuredOptions;
		}
		$byValue = [];
		foreach ($structuredOptions as $entry) {
			if (isset($entry['value'])) {
				$byValue[(string) $entry['value']] = $entry;
			}
		}
		if ($byValue === []) {
			return $baseOptions;
		}

		$merged = [];
		foreach ($baseOptions as $opt) {
			$valKey = (string) ($opt['value'] ?? '');
			if ($valKey !== '' && isset($byValue[$valKey])) {
				$rich = $byValue[$valKey];
				foreach (['icon', 'description', 'subtitle', 'group'] as $metaKey) {
					if (!empty($rich[$metaKey])) {
						$opt[$metaKey] = $rich[$metaKey];
					}
				}
				if (!empty($rich['disabled'])) {
					$opt['disabled'] = true;
				}
				if (isset($rich['label']) && is_string($rich['label']) && $rich['label'] !== '' && ($opt['label'] ?? '') === '') {
					$opt['label'] = $rich['label'];
				}
			}
			$merged[] = $opt;
		}

		return $merged;
	}

	/**
	 * Redact password reset values and language values from serialized control payloads.
	 *
	 * @param array<string, mixed> $control
	 * @return array<string, mixed>
	 */
	public static function redactPasswordControlState(array $control): array
	{
		unset($control['resetValue']);
		if (isset($control['languages']) && is_array($control['languages'])) {
			foreach ($control['languages'] as $idx => $langTab) {
				if (is_array($langTab)) {
					$control['languages'][$idx]['value'] = '';
				}
			}
		}
		if (isset($control['i18n']) && is_array($control['i18n']) && isset($control['i18n']['languages']) && is_array($control['i18n']['languages'])) {
			foreach ($control['i18n']['languages'] as $idx => $langTab) {
				if (is_array($langTab)) {
					$control['i18n']['languages'][$idx]['value'] = '';
				}
			}
		}

		return $control;
	}

	/**
	 * Normalize a delimited string or array into a deduplicated list of non-empty strings.
	 *
	 * @return list<string>
	 */
	public static function normalizeStringList(mixed $raw): array
	{
		if (is_string($raw)) {
			$raw = preg_split('/[\s,|]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
		}
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $item) {
			if (is_string($item)) {
				$clean = trim($item);
				if ($clean !== '' && !in_array($clean, $out, true)) {
					$out[] = $clean;
				}
			}
		}

		return $out;
	}

	/**
	 * Determine whether a serialized control type represents a file/image media inputfield.
	 *
	 * @param array<string, mixed> $control
	 */
	public static function isMediaControlType(string $type, array $control = []): bool
	{
		if (!empty($control['isImage']) || !empty($control['isFile'])) {
			return true;
		}

		$normalized = strtolower(trim($type));
		return in_array($normalized, [
			'file',
			'files',
			'image',
			'images',
			'media',
			'react_file',
			'react_image',
			'inputfieldfile',
			'inputfieldimage',
			'inputfieldreactfile',
			'inputfieldreactimage',
		], true);
	}

	/**
	 * Extract non-empty filenames from a serialized `files` entry list.
	 *
	 * @return list<string>
	 */
	public static function extractFileNamesFromMediaList(mixed $files): array
	{
		if (!is_array($files)) {
			return [];
		}

		$names = [];
		foreach ($files as $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$fileName = (string) ($entry['name'] ?? '');
			if ($fileName !== '') {
				$names[] = $fileName;
			}
		}

		return $names;
	}

	public static function normalizeIcon(string $icon): string
	{
		$trimmed = trim($icon);
		if ($trimmed === '') {
			return '';
		}
		$restored = str_ireplace(IconManager::ADMIN_SAFE_REPLACEMENT, 'fa-', $trimmed);
		if (str_starts_with($restored, 'fa-' . IconManager::ADMIN_PREFIX)) {
			return substr($restored, strlen('fa-' . IconManager::ADMIN_PREFIX));
		}
		if (str_starts_with($restored, IconManager::ADMIN_PREFIX)) {
			return substr($restored, strlen(IconManager::ADMIN_PREFIX));
		}
		if (str_starts_with($restored, 'fa-')) {
			return substr($restored, 3);
		}

		return $restored;
	}

	public static function normalizeTabsLayout(mixed $raw): ?string
	{
		if (!is_string($raw) && !is_numeric($raw)) {
			return null;
		}
		$normalized = strtolower(trim((string) $raw));
		if ($normalized === 'vertical' || $normalized === 'horizontal') {
			return $normalized;
		}

		return null;
	}
}
