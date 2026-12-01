<?php

declare(strict_types=1);

namespace Totoglu\React\Media;

use ProcessWire\ImageSizer;
use ProcessWire\InputfieldFile;
use ProcessWire\Language;
use ProcessWire\Page;
use ProcessWire\Pagefile;
use ProcessWire\Pagefiles;
use ProcessWire\Pageimage;
use ProcessWire\Wire;

/**
 * Internal helper that manages `Pagefile` rollback snapshots, sort-order restoration,
 * image dimension bounds, in-place cropping, and `$_FILES` entry normalization for `MediaGateway`.
 *
 * @internal
 */
final class MediaRollbackManager extends Wire
{
	/**
	 * Restore image bytes, mtime, stat cache, and `Pageimage` metadata after a failed transform.
	 */
	public function restoreTransformedImageBackup(
		string $backupFile,
		string $filename,
		int $prevMtime,
		Pageimage $targetFile,
		string $prevFocusStr,
	): void {
		if (!is_file($backupFile)) {
			return;
		}
		$this->wire()->files->copy($backupFile, $filename);
		@touch($filename, $prevMtime);
		clearstatcache(true, $filename);
		$targetFile->setQuietly('filesize', (int) @filesize($filename));
		$targetFile->set('modified', $prevMtime);
		if ($prevFocusStr !== '') {
			$targetFile->focus($prevFocusStr);
		}
		$targetFile->getImageInfo(true);
	}

	/**
	 * Snapshot an existing `Pagefile` (file copy + metadata) prior to a potentially destructive upload.
	 *
	 * @return array{basename: string, backupPath: string, index: int, filedata: array<string|int, mixed>, langDescriptions: array<int, array{0: Language, 1: string}>, description: string, tags: string, focus: string, isTemp: bool}|null
	 */
	public function snapshotPagefileForRollback(Pagefile $pf, string $backupDir, bool $noLang, int $index): ?array
	{
		$origPath = (string) $pf->filename();
		$bn = (string) $pf->basename;
		$backupPath = rtrim($backupDir, '/\\') . '/' . $bn;
		if ($origPath === '' || !is_file($origPath) || !$this->wire()->files->copy($origPath, $backupPath)) {
			return null;
		}
		$langs = !$noLang ? $this->wire()->languages : null;
		$langDescs = [];
		if (is_iterable($langs)) {
			foreach ($langs as $lang) {
				if ($lang instanceof Language) {
					$rawDesc = $pf->description($lang);
					$langDescs[(int) $lang->id] = [$lang, is_string($rawDesc) ? $rawDesc : ''];
				}
			}
		}
		$focus = '50 50 0';
		if ($pf instanceof Pageimage) {
			try {
				$focusInfo = $pf->focus();
				if (is_array($focusInfo) && isset($focusInfo['str']) && is_string($focusInfo['str'])) {
					$focus = $focusInfo['str'];
				}
			} catch (\Throwable) {
				$focus = '50 50 0';
			}
		}

		return [
			'basename' => $bn,
			'backupPath' => $backupPath,
			'index' => $index,
			'filedata' => is_array($pf->filedata) ? $pf->filedata : [],
			'langDescriptions' => $langDescs,
			'description' => (string) ($pf->description ?? ''),
			'tags' => (string) ($pf->tags ?? ''),
			'focus' => $focus,
			'isTemp' => (bool) $pf->isTemp(),
		];
	}

	/**
	 * Flush deferred `Pagefiles` unlink/rename queues immediately, calling `$page->trackChange()` first for page hosts.
	 *
	 * @param array<string, mixed> $resolved
	 */
	public function flushPagefilesSaveHooks(array $resolved, Pagefiles $pagefiles): void
	{
		$kind = strtolower(trim((string) ($resolved['kind'] ?? 'page')));
		if ($kind === '' || $kind === 'page') {
			$page = $resolved['page'] ?? null;
			$fieldName = (string) ($resolved['fieldName'] ?? '');
			if ($page instanceof Page && $fieldName !== '') {
				$page->trackChange($fieldName);
			}
		}
		$pagefiles->hookPageSave();
	}

	/**
	 * Restore a single backed-up `Pagefile` (file + metadata + sort position) into `$pagefiles`.
	 *
	 * @param array<string, mixed> $resolved
	 * @param array{basename: string, backupPath: string, index: int, filedata: array<string|int, mixed>, langDescriptions: array<int, array{0: Language, 1: string}>, description: string, tags: string, focus: string, isTemp: bool} $bak
	 * @param list<string> $orderedNamesBefore
	 */
	public function restoreSinglePagefileBackup(
		array $resolved,
		Pagefiles $pagefiles,
		array $bak,
		array $orderedNamesBefore,
	): void {
		$existing = $pagefiles->get($bak['basename']);
		if ($existing instanceof Pagefile) {
			if ($existing instanceof Pageimage) {
				$existing->removeVariations();
			}
			$pagefiles->remove($existing);
			$this->flushPagefilesSaveHooks($resolved, $pagefiles);
		}
		if (is_file($bak['backupPath'])) {
			$pagefiles->add($bak['backupPath']);
			$restored = $pagefiles->get($bak['basename']) ?: $pagefiles->last();
			if ($restored instanceof Pagefile) {
				if ($bak['filedata'] !== []) {
					$restored->set('filedata', $bak['filedata']);
				}
				if ($bak['langDescriptions'] !== []) {
					foreach ($bak['langDescriptions'] as [$langObj, $descVal]) {
						$restored->description($langObj, $descVal);
					}
				} elseif ($bak['description'] !== '') {
					$restored->description = $bak['description'];
				}
				if ($bak['tags'] !== '') {
					$restored->tags = $bak['tags'];
				}
				if ($restored instanceof Pageimage && $bak['focus'] !== '' && $bak['focus'] !== '50 50 0') {
					$restored->focus($bak['focus']);
				}
				$restored->isTemp($bak['isTemp']);
				$this->restorePagefilesOrder($pagefiles, $orderedNamesBefore, $bak['index'], $restored);
			}
		}
	}

	/**
	 * Roll back newly added upload items and restore backed-up `Pagefile` records & metadata.
	 *
	 * @param array<string, mixed> $resolved
	 * @param list<Pagefile> $addedItems
	 * @param list<array{basename: string, backupPath: string, index: int, filedata: array<string|int, mixed>, langDescriptions: array<int, array{0: Language, 1: string}>, description: string, tags: string, focus: string, isTemp: bool}> $backups
	 * @param list<string> $orderedNamesBefore
	 * @param callable(array<string, mixed>, Pagefiles, int): void $persistCallback
	 */
	public function restoreUploadBackups(
		array $resolved,
		Pagefiles $pagefiles,
		array $addedItems,
		array $backups,
		array $orderedNamesBefore,
		int $maxFiles,
		callable $persistCallback,
	): void {
		foreach ($addedItems as $added) {
			if ($added instanceof Pageimage) {
				$added->removeVariations();
			}
			$pagefiles->remove($added);
			$addedFile = (string) $added->filename();
			if ($addedFile !== '' && is_file($addedFile)) {
				$this->wire()->files->unlink($addedFile);
			}
		}
		$this->flushPagefilesSaveHooks($resolved, $pagefiles);
		foreach ($backups as $bak) {
			$this->restoreSinglePagefileBackup($resolved, $pagefiles, $bak, $orderedNamesBefore);
		}
		$this->flushPagefilesSaveHooks($resolved, $pagefiles);
		try {
			$persistCallback($resolved, $pagefiles, $maxFiles);
		} catch (\Throwable) {
			// Best-effort rollback persistence
		}
	}

	/**
	 * Restore a replacement/restored `Pagefile` back to its prior sort index inside `$pagefiles`.
	 *
	 * @param list<string> $orderedNamesBefore
	 */
	public function restorePagefilesOrder(
		Pagefiles $pagefiles,
		array $orderedNamesBefore,
		int $targetIndex,
		Pagefile $targetItem,
	): void {
		$reordered = [];
		$inserted = false;
		foreach ($orderedNamesBefore as $pos => $existingName) {
			if ($pos === $targetIndex) {
				$reordered[] = $targetItem;
				$inserted = true;
			}
			$pf = $pagefiles->get($existingName);
			if ($pf instanceof Pagefile && $pf !== $targetItem) {
				$reordered[] = $pf;
			}
		}
		if (!$inserted) {
			$reordered[] = $targetItem;
		}
		foreach ($reordered as $newSort => $pf) {
			$pf->set('sort', $newSort);
		}
		$pagefiles->sort('sort');
	}

	/**
	 * Resolve effective `minWidth`, `minHeight`, `maxWidth`, `maxHeight`, and `maxReject` bounds,
	 * swapping axes when `dimensionsByAspectRatio` is enabled on a portrait image.
	 *
	 * @param array<string, mixed> $envelope
	 * @return array{minW: int, minH: int, maxW: int, maxH: int, maxReject: bool}
	 */
	public function resolveImageDimensionBounds(int $w, int $h, array $envelope, ?InputfieldFile $inputfield = null): array
	{
		$liveMinW = (int) ($inputfield?->getSetting('minWidth') ?? 0);
		$liveMinH = (int) ($inputfield?->getSetting('minHeight') ?? 0);
		$liveMaxW = (int) ($inputfield?->getSetting('maxWidth') ?? 0);
		$liveMaxH = (int) ($inputfield?->getSetting('maxHeight') ?? 0);

		$minW = $liveMinW > 0 ? $liveMinW : (int) ($envelope['minWidth'] ?? 0);
		$minH = $liveMinH > 0 ? $liveMinH : (int) ($envelope['minHeight'] ?? 0);
		$maxW = $liveMaxW > 0 ? $liveMaxW : (int) ($envelope['maxWidth'] ?? 0);
		$maxH = $liveMaxH > 0 ? $liveMaxH : (int) ($envelope['maxHeight'] ?? 0);

		$maxReject = (bool) ($inputfield?->getSetting('maxReject') ?? ($envelope['maxReject'] ?? false));
		$byAspect = (bool) ($inputfield?->getSetting('dimensionsByAspectRatio') ?? ($envelope['dimensionsByAspectRatio'] ?? false));

		if ($byAspect && $w < $h) {
			[$minW, $minH] = [$minH, $minW];
			[$maxW, $maxH] = [$maxH, $maxW];
		}

		return [
			'minW' => $minW,
			'minH' => $minH,
			'maxW' => $maxW,
			'maxH' => $maxH,
			'maxReject' => $maxReject,
		];
	}

	/**
	 * Crop an image file in place using `InterventionImage` when installed, or ProcessWire `ImageSizer` as fallback.
	 */
	public function applyCropInPlace(string $filename, string $ext, int $x, int $y, int $width, int $height): bool
	{
		$modules = $this->wire()->modules;
		if ($modules->isInstalled('InterventionImage')) {
			try {
				$imgModule = $modules->get('InterventionImage');
				if (is_object($imgModule) && method_exists($imgModule, 'manager') && class_exists(\Intervention\Image\Format::class)) {
					$image = $imgModule->manager()->decodePath($filename);
					$image->crop($width, $height, x: $x, y: $y);
					$format = \Intervention\Image\Format::tryCreate($ext) ?? \Intervention\Image\Format::JPEG;
					$encoded = $image->encodeUsingFormat($format, quality: 90);
					$encoded->save($filename);

					return true;
				}
			} catch (\Throwable) {
				// Fall back to ProcessWire core ImageSizer below
			}
		}

		$sizer = $this->wire(new ImageSizer($filename));
		$sizer->setCropExtra([$x, $y, $width, $height]);

		return (bool) $sizer->resize($width, $height);
	}

	/**
	 * Normalize single or multi-file `$_FILES[key]` arrays into a list of single-file entries.
	 *
	 * @param array<string, mixed> $rawEntry
	 * @return list<array{name: string, tmp_name: string, size: int, error: int}>
	 */
	public static function normalizeSingleFileEntries(array $rawEntry): array
	{
		if (isset($rawEntry['name']) && is_array($rawEntry['name'])) {
			$list = [];
			foreach ($rawEntry['name'] as $k => $n) {
				$list[] = [
					'name' => (string) $n,
					'tmp_name' => (string) ($rawEntry['tmp_name'][$k] ?? ''),
					'size' => (int) ($rawEntry['size'][$k] ?? 0),
					'error' => (int) ($rawEntry['error'][$k] ?? UPLOAD_ERR_OK),
				];
			}

			return $list;
		}

		if (isset($rawEntry['name'], $rawEntry['tmp_name'])) {
			return [[
				'name' => (string) $rawEntry['name'],
				'tmp_name' => (string) $rawEntry['tmp_name'],
				'size' => (int) ($rawEntry['size'] ?? 0),
				'error' => (int) ($rawEntry['error'] ?? UPLOAD_ERR_OK),
			]];
		}

		return [];
	}
}
