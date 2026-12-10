<?php

declare(strict_types=1);

namespace Totoglu\React\Media;

use ProcessWire\Inputfield;
use ProcessWire\InputfieldFile;
use ProcessWire\InputfieldWrapper;
use ProcessWire\Language;
use ProcessWire\Page;
use ProcessWire\Pagefile;
use ProcessWire\Pagefiles;
use ProcessWire\Pageimage;
use ProcessWire\React;
use ProcessWire\RepeaterPage;
use ProcessWire\Wire;
use ProcessWire\WirePageEditor;

/**
 * Internal helper that serializes `Pagefile`/`Pageimage` records and collections
 * into `InputfieldMediaItem` payloads for `MediaGateway`.
 *
 * @internal
 */
final class MediaItemSerializer extends Wire
{
	/**
	 * Build a serialized `InputfieldMediaItem` array for a single `Pagefile` / `Pageimage`.
	 *
	 * @return array<string, mixed>
	 */
	public function serializeMediaItem(
		Pagefile $pagefile,
		Inputfield $inputfield,
		string $inputName,
		int $sortIndex,
		bool $noLang,
		bool $includeVisualAnalysis = false,
	): array {
		$hash = (string) $pagefile->hash;
		$itemId = $this->resolvePagefileInputId($inputfield, $pagefile, $inputName);

		$languages = !$noLang ? $this->wire()->languages : null;
		$defaultDesc = '';
		$descriptions = [];

		if (is_iterable($languages)) {
			foreach ($languages as $lang) {
				if (!$lang instanceof Language) {
					continue;
				}
				$rawDesc = $pagefile->description($lang);
				$langDesc = is_string($rawDesc) ? $rawDesc : '';
				if ($lang->isDefault()) {
					$defaultDesc = $langDesc;
					$descriptions['default'] = $langDesc;
				} else {
					$descriptions[(string) $lang->id] = $langDesc;
				}
			}
		} else {
			$defaultDesc = (string) ($pagefile->description ?? '');
		}

		$filename = (string) $pagefile->filename();
		$mtime = ($filename !== '' && is_file($filename)) ? (int) @filemtime($filename) : (int) ($pagefile->modified ?: 0);
		$baseUrl = (string) $pagefile->url();
		$cacheSuffix = $mtime > 0 ? (str_contains($baseUrl, '?') ? "&nc={$mtime}" : "?nc={$mtime}") : '';
		$fileUrl = $baseUrl . $cacheSuffix;
		$thumbUrl = $fileUrl;
		$width = 0;
		$height = 0;
		$focusStr = '50 50 0';
		$dominantColor = '';
		$palette = [];
		$lqip = '';

		if ($pagefile instanceof Pageimage) {
			try {
				$rawW = $pagefile->width();
				$rawH = $pagefile->height();
				$width = is_int($rawW) ? $rawW : 0;
				$height = is_int($rawH) ? $rawH : 0;
			} catch (\Throwable) {
				$width = 0;
				$height = 0;
			}

			try {
				$focusData = $pagefile->focus();
				if (is_array($focusData) && isset($focusData['str']) && is_string($focusData['str'])) {
					$focusStr = $focusData['str'];
				}
			} catch (\Throwable) {
				$focusStr = '50 50 0';
			}

			$ext = strtolower((string) $pagefile->ext());
			if ($ext !== 'svg' && $filename !== '' && is_file($filename)) {
				$thumbUrl = $this->resolveAdminThumbUrl($pagefile, $width, $height, $mtime, $fileUrl);
				[$dominantColor, $palette, $lqip] = $this->extractVisualMetadata($pagefile, $filename, $includeVisualAnalysis);
			}
		}

		[$customFields, $customValues] = $this->serializeItemCustomFields($inputfield, $pagefile);

		return [
			'id' => $itemId,
			'hash' => $hash,
			'name' => (string) $pagefile->name,
			'basename' => (string) $pagefile->basename(),
			'basenameNoExt' => (string) $pagefile->basename(false),
			'ext' => strtolower((string) $pagefile->ext()),
			'url' => $fileUrl,
			'thumbUrl' => $thumbUrl,
			'size' => ($filename !== '' && is_file($filename)) ? (int) @filesize($filename) : (int) $pagefile->filesize(),
			'filesizeStr' => (string) $pagefile->filesizeStr(),
			'description' => $defaultDesc,
			'descriptions' => $descriptions,
			'tags' => (string) ($pagefile->tags ?? ''),
			'sort' => $sortIndex,
			'isTemp' => (bool) $pagefile->isTemp(),
			'width' => $width,
			'height' => $height,
			'focus' => $focusStr,
			'dominantColor' => $dominantColor,
			'palette' => $palette,
			'lqip' => $lqip,
			'customFields' => $customFields,
			'customValues' => $customValues,
		];
	}

	/**
	 * Serialize all items in `$pagefiles` into `InputfieldMediaItem[]`.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function serializeCollection(
		Pagefiles $pagefiles,
		Inputfield $inputfield,
		string $inputName,
		bool $noLang,
		bool $forceVisualAnalysis = false,
	): array {
		$count = $pagefiles->count();
		$includeVisual = $forceVisualAnalysis || $count <= 12;
		$result = [];
		$sortIdx = 0;

		foreach ($pagefiles as $pagefile) {
			if (!$pagefile instanceof Pagefile) {
				continue;
			}
			$result[] = $this->serializeMediaItem($pagefile, $inputfield, $inputName, $sortIdx++, $noLang, $includeVisual);
		}

		return $result;
	}

	/**
	 * Compute the exact item input ID (`{fieldName}_{context}{hash}`) expected by `InputfieldFile::processInputFile()`.
	 */
	public function resolvePagefileInputId(Inputfield $inputfield, Pagefile $pagefile, string $fallbackName): string
	{
		$rawAttrName = $inputfield->attr('name');
		$name = is_scalar($rawAttrName) && (string) $rawAttrName !== '' ? (string) $rawAttrName : $fallbackName;
		$context = '';
		$fileContext = (string) ($inputfield->getSetting('fileContext') ?? '');
		if ($fileContext !== '') {
			$context .= $fileContext . '_';
		}

		$hasPage = $inputfield->hasPage;
		if ($hasPage instanceof RepeaterPage) {
			$process = $this->wire()->process;
			$eid = (int) ($this->wire()->input->get('eid') ?? 0);
			if ($eid <= 0 && $process instanceof WirePageEditor) {
				try {
					$editedPage = $process->getPage();
					$eid = $editedPage instanceof Page ? (int) $editedPage->id : 0;
				} catch (\Throwable) {
					$eid = 0;
				}
			}
			if (!($process instanceof WirePageEditor && $eid === (int) $hasPage->id) && !str_contains($name, '_repeater')) {
				$context .= "repeater{$hasPage->id}_";
			}
		}

		return $name . '_' . $context . $pagefile->hash;
	}

	/**
	 * Generate or resolve a lightweight `260px` admin thumbnail URL so large multi-megabyte originals
	 * are never downloaded just to render grid thumbnails.
	 */
	private function resolveAdminThumbUrl(Pageimage $pagefile, int $width, int $height, int $mtime, string $fallbackUrl): string
	{
		if ((bool) $this->wire()->config->demo || $width <= 0 || $height <= 0 || ($width <= 360 && $height <= 260)) {
			return $fallbackUrl;
		}

		try {
			$thumb = $width >= $height
				? $pagefile->height(260, ['upscaling' => false, 'cropping' => false])
				: $pagefile->width(260, ['upscaling' => false, 'cropping' => false]);
			if ($thumb instanceof Pageimage) {
				$tUrl = (string) $thumb->url();
				if ($tUrl !== '') {
					$tFile = (string) $thumb->filename();
					$tMtime = ($tFile !== '' && is_file($tFile)) ? (int) @filemtime($tFile) : $mtime;

					return $tMtime > 0
						? ($tUrl . (str_contains($tUrl, '?') ? "&nc={$tMtime}" : "?nc={$tMtime}"))
						: $tUrl;
				}
			}
		} catch (\Throwable) {
			// Fall back to original URL if variation creation fails
		}

		return $fallbackUrl;
	}

	/**
	 * Extract `InterventionImage` visual metadata (`dominantColor`, `palette`, `lqip`), reading cached sidecars
	 * (`{basename}.colors.json` and `{basename}.lqip.webp`) immediately when present, or computing them when requested.
	 *
	 * @return array{0: string, 1: list<string>, 2: string}
	 */
	private function extractVisualMetadata(Pageimage $pagefile, string $filename, bool $computeIfMissing): array
	{
		if ((bool) $this->wire()->config->demo) {
			$computeIfMissing = false;
		}
		$dominantColor = '';
		$palette = [];
		$lqip = '';

		$colorsPath = $filename . '.colors.json';
		$lqipPath = $filename . '.lqip.webp';

		if (!is_link($colorsPath) && is_file($colorsPath)) {
			$colorsBytes = @filesize($colorsPath);
			$rawColors = ($colorsBytes !== false && $colorsBytes > 0 && $colorsBytes <= 65536)
				? @file_get_contents($colorsPath, false, null, 0, 65536)
				: false;
			if (is_string($rawColors) && $rawColors !== '') {
				$decoded = json_decode($rawColors, true, 16);
				if (is_array($decoded)) {
					if (
						!empty($decoded['dominant'])
						&& is_string($decoded['dominant'])
						&& preg_match('/^#[0-9a-fA-F]{3,8}$/', $decoded['dominant']) === 1
					) {
						$dominantColor = $decoded['dominant'];
					}
					$rawPalette = is_array($decoded['palette'] ?? null)
						? $decoded['palette']
						: (is_array($decoded['6'] ?? null) ? $decoded['6'] : []);
					if ($rawPalette !== []) {
						$palette = array_values(array_filter(
							array_map('strval', $rawPalette),
							static fn(string $hex): bool => preg_match('/^#[0-9a-fA-F]{3,8}$/', $hex) === 1,
						));
					}
				}
			}
		}

		if (!is_link($lqipPath) && is_file($lqipPath)) {
			$lqipBytes = @filesize($lqipPath);
			$rawLqip = ($lqipBytes !== false && $lqipBytes > 0 && $lqipBytes <= 65536)
				? @file_get_contents($lqipPath, false, null, 0, 65536)
				: false;
			if (is_string($rawLqip) && $rawLqip !== '') {
				$lqip = 'data:image/webp;base64,' . base64_encode($rawLqip);
			}
		}

		if (!$computeIfMissing) {
			return [$dominantColor, $palette, $lqip];
		}

		$dims = @getimagesize($filename);
		if (
			!is_array($dims)
			|| (int) $dims[0] <= 0
			|| (int) $dims[1] <= 0
			|| (int) $dims[0] > MediaGateway::MAX_RASTER_AXIS
			|| (int) $dims[1] > MediaGateway::MAX_RASTER_AXIS
			|| ((int) $dims[0] * (int) $dims[1]) > MediaGateway::MAX_RASTER_PIXELS
		) {
			return [$dominantColor, $palette, $lqip];
		}

		$modules = $this->wire()->modules;
		if (!$modules->isInstalled('InterventionImage')) {
			return [$dominantColor, $palette, $lqip];
		}

		if ($dominantColor === '') {
			try {
				$dom = $pagefile->dominantColor(true);
				if (is_string($dom) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $dom) === 1) {
					$dominantColor = $dom;
				}
			} catch (\Throwable) {
				$dominantColor = '';
			}
		}

		if ($palette === []) {
			try {
				$pal = $pagefile->palette(6, true);
				if (is_array($pal)) {
					$palette = array_values(array_filter(
						array_map('strval', $pal),
						static fn(string $hex): bool => preg_match('/^#[0-9a-fA-F]{3,8}$/', $hex) === 1,
					));
				}
			} catch (\Throwable) {
				$palette = [];
			}
		}

		if ($lqip === '') {
			try {
				$lqipUri = $pagefile->lqip();
				if (
					is_string($lqipUri)
					&& strlen($lqipUri) <= 98304
					&& preg_match('/^data:image\/(?:webp|png|jpe?g|gif|avif);base64,[A-Za-z0-9+\/=]+$/i', $lqipUri) === 1
				) {
					$lqip = $lqipUri;
				}
			} catch (\Throwable) {
				$lqip = '';
			}
		}

		return [$dominantColor, $palette, $lqip];
	}

	/**
	 * Serialize ProcessWire custom per-file `InputfieldWrapper` (`getItemInputfields($pagefile)`)
	 * into `SchemaForm` nodes and flat initial values.
	 *
	 * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
	 */
	private function serializeItemCustomFields(Inputfield $inputfield, Pagefile $pagefile): array
	{
		if (!$inputfield instanceof InputfieldFile) {
			return [[], []];
		}

		$hadTempEid = false;
		$input = $this->wire()->input;
		$hasPage = $inputfield->hasPage;
		if (
			$hasPage instanceof RepeaterPage
			&& !($this->wire()->process instanceof WirePageEditor)
			&& (int) ($input->get('eid') ?? 0) === 0
		) {
			$input->get->set('eid', -1);
			$hadTempEid = true;
		}

		try {
			$itemWrapper = $inputfield->getItemInputfields($pagefile);
			if (!$itemWrapper instanceof InputfieldWrapper || $itemWrapper->count() === 0) {
				return [[], []];
			}

			$serializer = React::instance($this)->forms();
			$serialized = $serializer->serialize($itemWrapper, ['isFragment' => true]);
			$fields = isset($serialized['fields']) && is_array($serialized['fields']) ? array_values($serialized['fields']) : [];
			$values = isset($serialized['values']) && is_array($serialized['values']) ? $serialized['values'] : [];

			return [$fields, $values];
		} catch (\Throwable) {
			return [[], []];
		} finally {
			if ($hadTempEid) {
				unset($input->get['eid']);
			}
		}
	}
}
