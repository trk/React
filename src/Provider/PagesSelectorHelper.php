<?php

declare(strict_types=1);

namespace Totoglu\React\Provider;

use ProcessWire\Config;
use ProcessWire\Field;
use ProcessWire\FieldtypeFieldsetOpen;
use ProcessWire\FieldtypeFile;
use ProcessWire\Inputfield;
use ProcessWire\InputfieldHidden;
use ProcessWire\InputfieldPassword;
use ProcessWire\InputfieldSubmit;
use ProcessWire\InputfieldWrapper;
use ProcessWire\Page;
use ProcessWire\Pageimage;
use ProcessWire\Pageimages;

/**
 * Internal pure-static selector, thumbnail, system-page, and quick-edit pruning helpers for `PagesDataProvider`.
 *
 * @internal
 */
final class PagesSelectorHelper
{
	/**
	 * Split a ProcessWire selector string into top-level comma-separated clauses,
	 * respecting quotes and nested `[...]` / `(...)` groups.
	 *
	 * @return list<string>
	 */
	public static function splitTopLevelSelectorClauses(string $selector): array
	{
		$trimmed = trim($selector);
		if ($trimmed === '') {
			return [];
		}

		$clauses = [];
		$depth = 0;
		$inSingle = false;
		$inDouble = false;
		$buffer = '';
		$len = strlen($trimmed);

		for ($i = 0; $i < $len; $i++) {
			$ch = $trimmed[$i];
			$prev = $i > 0 ? $trimmed[$i - 1] : '';
			if ($ch === "'" && !$inDouble && $prev !== '\\') {
				$inSingle = !$inSingle;
			} elseif ($ch === '"' && !$inSingle && $prev !== '\\') {
				$inDouble = !$inDouble;
			} elseif (!$inSingle && !$inDouble) {
				if ($ch === '[' || $ch === '(') {
					$depth++;
				} elseif (($ch === ']' || $ch === ')') && $depth > 0) {
					$depth--;
				} elseif ($ch === ',' && $depth === 0) {
					$clause = trim($buffer);
					if ($clause !== '') {
						$clauses[] = $clause;
					}
					$buffer = '';
					continue;
				}
			}
			$buffer .= $ch;
		}
		$tail = trim($buffer);
		if ($tail !== '') {
			$clauses[] = $tail;
		}

		return $clauses;
	}

	public static function hasTopLevelSortClause(string $selector): bool
	{
		foreach (self::splitTopLevelSelectorClauses($selector) as $clause) {
			if (preg_match('/^sort\s*=/i', $clause) === 1) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Strip top-level `limit=` and `start=` clauses from a base selector while preserving bracketed sub-selectors.
	 *
	 * @return array{0: string, 1: ?int}
	 */
	public static function stripTopLevelPaginationClauses(string $selector): array
	{
		$clauses = self::splitTopLevelSelectorClauses($selector);
		if ($clauses === []) {
			return ['', null];
		}

		$kept = [];
		$parsedLimit = null;
		foreach ($clauses as $clause) {
			if (preg_match('/^limit\s*=\s*(-?\d+)$/i', $clause, $m) === 1) {
				$rawLimit = (int) $m[1];
				if ($rawLimit > 0) {
					$parsedLimit = max(1, min(250, $rawLimit));
				}
				continue;
			}
			if (preg_match('/^start\s*=\s*-?\d+$/i', $clause) === 1) {
				continue;
			}
			$kept[] = $clause;
		}

		return [implode(', ', $kept), $parsedLimit];
	}

	/**
	 * Extract a sanitized thumbnail descriptor from an unformatted or formatted ProcessWire image value.
	 *
	 * @return array{src: string, alt: string, count: int}|null
	 */
	public static function extractPageThumb(mixed $media, string $fallbackAlt): ?array
	{
		$first = null;
		$count = 0;
		if ($media instanceof Pageimages) {
			$count = $media->count();
			$candidate = $media->first();
			if ($candidate instanceof Pageimage) {
				$first = $candidate;
			}
		} elseif ($media instanceof Pageimage) {
			$first = $media;
			$count = 1;
		}
		if ($first === null) {
			return null;
		}

		$src = (string) $first->url;
		try {
			if ($first->filename !== '' && is_file($first->filename) && !(bool) $first->wire()->config->demo) {
				$src = (string) $first->size(72, 72)->url;
			}
		} catch (\Throwable) {
			$src = (string) $first->url;
		}
		if ($src === '') {
			return null;
		}

		$alt = trim((string) $first->description) !== '' ? trim((string) $first->description) : ($fallbackAlt !== '' ? $fallbackAlt : (string) $first->basename);

		return [
			'src' => $src,
			'alt' => $alt,
			'count' => max(1, $count),
		];
	}

	/**
	 * Determine whether `$page` is a ProcessWire core/system page protected from destructive or status-disabling mutations.
	 */
	public static function isProtectedSystemPage(Page $page, Config $config): bool
	{
		$id = (int) $page->id;
		if ($id <= 1) {
			return true;
		}
		if ($page->hasStatus(Page::statusSystem) || $page->hasStatus(Page::statusSystemID)) {
			return true;
		}
		$systemIds = [
			(int) ($config->adminRootPageID ?: 2),
			(int) ($config->trashPageID ?: 7),
			(int) ($config->http404PageID ?: 27),
			(int) ($config->guestUserPageID ?: 40),
			(int) ($config->superUserPageID ?: 41),
			(int) ($config->usersPageID ?: 29),
			(int) ($config->rolesPageID ?: 30),
			(int) ($config->permissionsPageID ?: 31),
		];
		if (in_array($id, $systemIds, true)) {
			return true;
		}

		return false;
	}

	/**
	 * Reject raw `OP_UPDATE_FIELD` writes against file, layout, rich-text, or structured `Inputfield` types
	 * that require `Inputfield::processInput()` sanitization and normalization.
	 *
	 * @param list<string> $blockedRawInputfields
	 */
	public static function isBlockedRawUpdateField(Page $page, Field $fieldObj, array $blockedRawInputfields): bool
	{
		$fieldTypeObj = $fieldObj->type;
		if (
			$fieldTypeObj instanceof FieldtypeFile
			|| $fieldTypeObj instanceof FieldtypeFieldsetOpen
			|| ($fieldTypeObj !== null && in_array(strtolower($fieldTypeObj->className()), [
				'fieldtypeimage',
				'fieldtypefieldsetclose',
				'fieldtypefieldsettabopen',
			], true))
		) {
			return true;
		}

		$inputfieldClass = strtolower(trim((string) ($fieldObj->get('inputfieldClass') ?: $fieldObj->get('inputfield') ?: '')));
		if ($inputfieldClass !== '' && in_array($inputfieldClass, $blockedRawInputfields, true)) {
			return true;
		}

		$inputfieldObj = $fieldObj->getInputfield($page);
		if ($inputfieldObj instanceof Inputfield) {
			$resolvedClass = strtolower(trim($inputfieldObj->className()));
			if (in_array($resolvedClass, $blockedRawInputfields, true)) {
				return true;
			}
			$parents = array_map(
				static function (string $fqcn): string {
					$pos = strrpos($fqcn, '\\');

					return strtolower($pos !== false ? substr($fqcn, $pos + 1) : $fqcn);
				},
				array_merge([get_class($inputfieldObj)], array_values(class_parents($inputfieldObj) ?: [])),
			);
			if (array_intersect($parents, $blockedRawInputfields) !== []) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Recursively remove system/protected/non-editable fields and empty wrappers from `$wrapper`.
	 *
	 * @param array<string, Inputfield> $editableFields
	 * @param callable(Page, string, bool): bool $canWriteField
	 */
	public static function pruneQuickEditInputfields(
		InputfieldWrapper $wrapper,
		Page $p,
		array &$editableFields,
		callable $canWriteField,
	): void {
		$blocked = [
			'id',
			'pass',
			'roles',
			'permissions',
			'template',
			'templates_id',
			'parent',
			'parent_id',
			'status',
			'created',
			'modified',
			'created_users_id',
			'modified_users_id',
			'delete_page',
			'sortfield',
			'sortfield_reverse',
			'_pw_page_name',
			'_page_meta',
		];

		foreach ($wrapper->children() as $child) {
			if (!$child instanceof Inputfield) {
				continue;
			}
			$rawName = $child->attr('name');
			$name = is_scalar($rawName) ? trim((string) $rawName) : '';
			$lowerName = strtolower($name);
			if (
				$child instanceof InputfieldSubmit
				|| $child instanceof InputfieldHidden
				|| $child instanceof InputfieldPassword
				|| strtolower($child->className()) === 'inputfieldbutton'
				|| strtolower($child->className()) === 'inputfieldpassword'
				|| ($name !== '' && (
					in_array($lowerName, $blocked, true)
					|| str_starts_with($lowerName, 'submit_')
					|| str_starts_with($lowerName, '_after_submit_')
				))
			) {
				$wrapper->remove($child);
				continue;
			}

			if ($child instanceof InputfieldWrapper) {
				self::pruneQuickEditInputfields($child, $p, $editableFields, $canWriteField);
				if ($child->children()->count() === 0) {
					$wrapper->remove($child);
				}
				continue;
			}

			if ($name === '' || !$p->editable($name, false) || !$canWriteField($p, $name, true)) {
				$wrapper->remove($child);
				continue;
			}

			$child->resetTrackChanges(true);
			$editableFields[$name] = $child;
		}
	}
}
