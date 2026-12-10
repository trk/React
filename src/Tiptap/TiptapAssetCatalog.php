<?php

declare(strict_types=1);

namespace Totoglu\React\Tiptap;

use ProcessWire\Field;
use ProcessWire\FieldtypeFile;
use ProcessWire\FieldtypeImage;
use ProcessWire\FieldtypeRepeater;
use ProcessWire\Language;
use ProcessWire\NullPage;
use ProcessWire\Page;
use ProcessWire\PageArray;
use ProcessWire\Pagefile;
use ProcessWire\Pagefiles;
use ProcessWire\PagefilesManager;
use ProcessWire\Pageimage;
use ProcessWire\Pageimages;
use ProcessWire\RepeaterPage;
use ProcessWire\Sanitizer;
use ProcessWire\Template;
use ProcessWire\User;
use ProcessWire\Wire;

/**
 * Internal helper that encapsulates page/file/image traversal, picker serialization,
 * access/target checks, and upload rollback snapshots for `TiptapMediaLinkGateway`.
 *
 * @internal
 */
final class TiptapAssetCatalog extends Wire
{
	/**
	 * Extract a ProcessWire `Page` ID from a `/site/assets/files/...` URL (supporting both `/123/` and extended `/1/2/3/` paths).
	 */
	public static function extractPageIdFromAssetUrl(string $rawUrl): int
	{
		$path = (string) parse_url(trim($rawUrl), PHP_URL_PATH);
		if ($path === '' || !str_contains($path, '/files/')) {
			return 0;
		}

		$afterFiles = substr($path, strpos($path, '/files/') + strlen('/files/'));
		$segments = explode('/', trim($afterFiles, '/'));
		if (count($segments) < 2) {
			return 0;
		}
		array_pop($segments);
		$digits = '';
		foreach ($segments as $seg) {
			if ($seg === '' || !ctype_digit($seg)) {
				break;
			}
			$digits .= $seg;
		}
		if ($digits === '' || strlen($digits) > 10) {
			return 0;
		}

		$dirStr = '/' . implode('/', $segments) . '/';
		if (count($segments) > 1) {
			$fromManager = (int) PagefilesManager::dirToPageID($dirStr);
			if ($fromManager > 0) {
				return $fromManager;
			}
		}

		return (int) $digits;
	}

	public function resolveMasterPage(Page $page): ?Page
	{
		$current = $page;
		$hops = 0;
		while ($current instanceof RepeaterPage && $hops < 16) {
			$hops++;
			$forPage = $current->getForPage();
			if (!$forPage instanceof Page || $forPage instanceof NullPage || (int) $forPage->id <= 0) {
				return null;
			}
			$current = $forPage;
		}

		return ($current instanceof Page && !$current instanceof NullPage && (int) $current->id > 0) ? $current : null;
	}

	/**
	 * @param list<string> $skipFields
	 */
	public function pageHasImageFields(Page $page, array $skipFields = [], int $level = 0): bool
	{
		if ($level > 4) {
			return false;
		}
		$template = $page->template;
		if (!$template instanceof Template || $template->fieldgroup === null) {
			return false;
		}
		foreach ($template->fieldgroup as $field) {
			if (!$field instanceof Field || in_array((string) $field->name, $skipFields, true)) {
				continue;
			}
			if ($this->isFieldImageCapable($field)) {
				return true;
			}
			if ($field->type instanceof FieldtypeRepeater) {
				if (!$page->viewable($field, false)) {
					continue;
				}
				$repVal = $page->get($field->name);
				if ($repVal instanceof Page) {
					$repVal = [$repVal];
				}
				if ($repVal instanceof PageArray || is_array($repVal)) {
					foreach ($repVal as $subPage) {
						if ($subPage instanceof Page && (int) $subPage->id > 0 && $this->pageHasImageFields($subPage, $skipFields, $level + 1)) {
							return true;
						}
					}
				}
			}
		}

		return false;
	}

	public function isFieldImageCapable(Field $field): bool
	{
		$ft = $field->type;
		if ($ft instanceof FieldtypeImage) {
			return true;
		}

		return is_object($ft) && method_exists($ft, 'getPageimages');
	}

	public static function readImgWidth(Pageimage $img, bool $hidpi = false): int
	{
		$val = $hidpi ? $img->hidpiWidth() : $img->width();

		return is_int($val) ? $val : (is_numeric($val) ? (int) $val : 0);
	}

	public static function readImgHeight(Pageimage $img, bool $hidpi = false): int
	{
		$val = $hidpi ? $img->hidpiHeight() : $img->height();

		return is_int($val) ? $val : (is_numeric($val) ? (int) $val : 0);
	}

	/**
	 * @return list<array{url: string, basename: string, label: string, fieldLabel: string, ext: string, filesizeStr: string, description: string, pageId: int}>
	 */
	public function collectPageFiles(Page $page, string $prefixLabel, int $level = 0): array
	{
		if ($level > 4) {
			return [];
		}
		$template = $page->template;
		if (!$template instanceof Template || $template->fieldgroup === null) {
			return [];
		}

		$items = [];
		foreach ($template->fieldgroup as $field) {
			if (!$field instanceof Field) {
				continue;
			}
			if ($field->type instanceof FieldtypeFile) {
				if (!$page->viewable($field, false)) {
					continue;
				}
				$unformatted = $page->getUnformatted($field->name);
				$collection = $unformatted instanceof Pagefiles
					? $unformatted
					: ($unformatted instanceof Pagefile ? [$unformatted] : []);
				$fieldLabel = $prefixLabel . (string) ($field->getLabel() ?: $field->name);
				foreach ($collection as $pf) {
					if (!$pf instanceof Pagefile) {
						continue;
					}
					$entry = $this->serializeLinkFileItem($pf, $fieldLabel);
					$entry['pageId'] = (int) $page->id;
					$items[] = $entry;
				}
			} elseif ($field->type instanceof FieldtypeRepeater) {
				if (!$page->viewable($field, false)) {
					continue;
				}
				$repVal = $page->get($field->name);
				if ($repVal instanceof Page) {
					$repVal = [$repVal];
				}
				if (is_iterable($repVal)) {
					$subPrefix = $prefixLabel . (string) ($field->getLabel() ?: $field->name) . ' > ';
					foreach ($repVal as $subPage) {
						if ($subPage instanceof Page && (int) $subPage->id > 0 && !$subPage->isUnpublished() && !$subPage->isHidden() && $subPage->viewable(false)) {
							foreach ($this->collectPageFiles($subPage, $subPrefix, $level + 1) as $subFile) {
								$items[] = $subFile;
							}
						}
					}
				}
			}
		}

		return $items;
	}

	/**
	 * @param list<string> $skipFields
	 * @return list<array<string, mixed>>
	 */
	public function collectPageImages(Page $page, array $skipFields, ?Language $lang, string $prefixLabel = '', int $level = 0): array
	{
		if ($level > 4) {
			return [];
		}
		$template = $page->template;
		if (!$template instanceof Template || $template->fieldgroup === null) {
			return [];
		}

		$images = [];
		foreach ($template->fieldgroup as $field) {
			if (!$field instanceof Field || in_array((string) $field->name, $skipFields, true)) {
				continue;
			}
			if ($field->type instanceof FieldtypeRepeater) {
				if (!$page->viewable($field, false)) {
					continue;
				}
				$repVal = $page->get($field->name);
				if ($repVal instanceof Page) {
					$repVal = [$repVal];
				}
				if ($repVal instanceof PageArray || is_array($repVal)) {
					$subPrefix = $prefixLabel . (string) ($field->getLabel() ?: $field->name) . ' > ';
					foreach ($repVal as $subPage) {
						if ($subPage instanceof Page && (int) $subPage->id > 0 && !$subPage->isUnpublished() && !$subPage->isHidden() && $subPage->viewable(false)) {
							foreach ($this->collectPageImages($subPage, $skipFields, $lang, $subPrefix, $level + 1) as $subImg) {
								$images[] = $subImg;
							}
						}
					}
				}
				continue;
			}

			$ft = $field->type;
			if (!$this->isFieldImageCapable($field) || !is_object($ft) || !$page->viewable($field, false)) {
				continue;
			}

			$collection = $ft instanceof FieldtypeImage
				? $page->getUnformatted($field->name)
				: (method_exists($ft, 'getPageimages') ? $ft->getPageimages($page, $field) : null);
			if (!$collection instanceof Pageimages || $collection->count() === 0) {
				continue;
			}

			$fieldLabel = $prefixLabel . (string) ($field->getLabel() ?: $field->name);
			foreach ($collection as $img) {
				if (!$img instanceof Pageimage) {
					continue;
				}
				$images[] = $this->serializePickerImageItem($img, (int) $page->id, (string) $field->name, $fieldLabel, $lang);
			}
		}

		return $images;
	}

	/**
	 * @param list<string> $skipFields
	 */
	public function findOriginalPageimageOnPage(Page $page, string $rawFileOrSrc, array $skipFields, int $depth = 0): ?Pageimage
	{
		if ($depth > 4) {
			return null;
		}
		$template = $page->template;
		if (!$template instanceof Template || $template->fieldgroup === null) {
			return null;
		}

		foreach ($template->fieldgroup as $field) {
			if (!$field instanceof Field || in_array((string) $field->name, $skipFields, true)) {
				continue;
			}
			$ft = $field->type;
			if ($this->isFieldImageCapable($field) && is_object($ft)) {
				if (!$page->viewable($field, false)) {
					continue;
				}
				$collection = $ft instanceof FieldtypeImage
					? $page->getUnformatted($field->name)
					: (method_exists($ft, 'getPageimages') ? $ft->getPageimages($page, $field) : null);
				if (!$collection instanceof Pageimages) {
					continue;
				}
				$matched = self::findPageimageInCollection($collection, $rawFileOrSrc);
				if ($matched instanceof Pageimage) {
					return $matched;
				}
			} elseif ($ft instanceof FieldtypeRepeater) {
				if (!$page->viewable($field, false)) {
					continue;
				}
				$repVal = $page->get($field->name);
				if ($repVal instanceof Page) {
					$repVal = [$repVal];
				}
				if (is_iterable($repVal)) {
					foreach ($repVal as $subPage) {
						if (
							$subPage instanceof Page
							&& (int) $subPage->id > 0
							&& !$subPage->isUnpublished()
							&& !$subPage->isHidden()
							&& $subPage->viewable(false)
						) {
							$subFound = $this->findOriginalPageimageOnPage($subPage, $rawFileOrSrc, $skipFields, $depth + 1);
							if ($subFound instanceof Pageimage) {
								return $subFound;
							}
						}
					}
				}
			}
		}

		return null;
	}

	public static function findPageimageInCollection(Pagefiles $collection, string $rawFileOrSrc): ?Pageimage
	{
		$origBasename = TiptapMediaLinkGateway::extractOriginalBasename($rawFileOrSrc);
		if ($origBasename === '') {
			return null;
		}
		$exactBasename = basename((string) (parse_url($rawFileOrSrc, PHP_URL_PATH) ?: $rawFileOrSrc));

		$direct = $collection->get($exactBasename);
		if ($direct instanceof Pageimage) {
			return $direct;
		}
		$orig = $collection->get($origBasename);
		if ($orig instanceof Pageimage) {
			return $orig;
		}

		$origStem = strtolower((string) pathinfo($origBasename, PATHINFO_FILENAME));
		$firstDotPos = strpos($exactBasename, '.');
		$exactFirstStem = $firstDotPos !== false ? strtolower(substr($exactBasename, 0, $firstDotPos)) : strtolower($origStem);

		foreach ($collection as $candidateImg) {
			if (!$candidateImg instanceof Pageimage) {
				continue;
			}
			if ($candidateImg->isVariation($exactBasename) !== false) {
				return $candidateImg;
			}
			$candidateStem = strtolower((string) pathinfo($candidateImg->basename(), PATHINFO_FILENAME));
			if ($candidateStem !== '' && ($candidateStem === $origStem || $candidateStem === $exactFirstStem)) {
				return $candidateImg;
			}
		}

		return null;
	}

	/**
	 * @return array{url: string, basename: string, label: string, fieldLabel: string, ext: string, filesizeStr: string, description: string, pageId: int}
	 */
	public function serializeLinkFileItem(Pagefile $pf, string $fieldLabel): array
	{
		$basename = (string) $pf->basename();
		$desc = trim((string) ($pf->description ?? ''));
		$shortDesc = mb_strlen($desc, 'UTF-8') > 60 ? (mb_substr($desc, 0, 57, 'UTF-8') . '...') : $desc;
		$label = $fieldLabel !== '' ? "{$fieldLabel}: {$basename}" : $basename;
		if ($shortDesc !== '') {
			$label .= " ({$shortDesc})";
		}

		return [
			'url' => (string) $pf->url(),
			'basename' => $basename,
			'label' => $label,
			'fieldLabel' => $fieldLabel,
			'ext' => strtolower((string) $pf->ext()),
			'filesizeStr' => (string) $pf->filesizeStr(),
			'description' => $desc,
			'pageId' => $pf->page instanceof Page ? (int) $pf->page->id : 0,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function serializePickerImageItem(
		Pageimage $img,
		int $pageId,
		string $fieldName,
		string $fieldLabel,
		?Language $lang,
	): array {
		$ext = strtolower((string) $img->ext());
		$origUrl = (string) $img->url();
		$thumbUrl = $origUrl;
		$w = self::readImgWidth($img);
		$h = self::readImgHeight($img);

		if ($ext !== 'svg' && $w > 320 && is_file((string) $img->filename()) && !(bool) $this->wire()->config->demo) {
			try {
				$thumb = $img->size(320, 240, ['upscaling' => false, 'delayed' => false]);
				if ($thumb instanceof Pageimage) {
					$thumbUrl = (string) $thumb->url();
				}
			} catch (\Throwable) {
				$thumbUrl = $origUrl;
			}
		}

		$desc = '';
		if ($lang instanceof Language) {
			$rawLangDesc = $img->description($lang);
			$desc = is_string($rawLangDesc) ? trim($rawLangDesc) : '';
		}
		if ($desc === '') {
			$desc = trim((string) ($img->description ?? ''));
		}

		return [
			'pageId' => $pageId,
			'field' => $fieldName,
			'fieldLabel' => $fieldLabel,
			'basename' => (string) $img->basename(),
			'ext' => $ext,
			'url' => $origUrl,
			'thumbUrl' => $thumbUrl,
			'width' => $w,
			'height' => $h,
			'filesizeStr' => (string) $img->filesizeStr(),
			'description' => $desc,
		];
	}

	public function resolveViewablePageTitle(Page $page, User $user, ?Language $lang = null): string
	{
		if (!$user->isSuperuser() && !$page->viewable('title', false)) {
			return (string) $page->name;
		}
		$title = '';
		if ($lang instanceof Language && method_exists($page, 'getLanguageValue')) {
			$title = trim((string) ($page->getLanguageValue($lang, 'title') ?: ''));
		}
		if ($title === '') {
			$title = trim((string) ($page->get('title|name') ?: $page->name));
		}

		return $title;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function serializePagePickerItem(
		Page $page,
		?Language $lang,
		string $fromUrl,
		int $urlType,
	): array {
		$title = $this->resolveViewablePageTitle($page, $this->wire()->user, $lang);

		$rootUrl = $this->resolveLocalizedPageUrl($page, $lang);
		$resolvedUrl = $rootUrl;
		if ($urlType > 0 && $fromUrl !== '' && $rootUrl !== '') {
			$resolvedUrl = self::computeRelativePageUrl($fromUrl, $rootUrl, $urlType === 1);
		}

		$templateLabel = $page->template instanceof Template
			? (string) ($page->template->getLabel() ?: $page->template->name)
			: '';

		return [
			'id' => (int) $page->id,
			'parentId' => (int) $page->parent_id,
			'title' => $title,
			'name' => (string) $page->name,
			'path' => (string) $page->path,
			'url' => $resolvedUrl,
			'rootUrl' => $rootUrl,
			'template' => $templateLabel,
			'numChildren' => (int) $page->numChildren(false),
			'unpublished' => $page->isUnpublished(),
			'hidden' => $page->isHidden(),
			'hasImages' => $this->pageHasImageFields($page),
		];
	}

	public function resolveLocalizedPageUrl(Page $page, ?Language $lang): string
	{
		if ($lang instanceof Language && method_exists($page, 'localUrl')) {
			try {
				$local = (string) $page->localUrl($lang);
				if ($local !== '') {
					return $local;
				}
			} catch (\Throwable) {
				// Fall back to standard $page->url
			}
		}

		return (string) $page->url;
	}

	/**
	 * Compute relative URL matching `ProcessPageEditLink.js` `absoluteToRelativePath()`.
	 */
	public static function computeRelativePageUrl(string $fromUrl, string $toUrl, bool $sameBranchOnly): string
	{
		if ($fromUrl === '' || $toUrl === '' || $fromUrl === $toUrl) {
			return './';
		}

		$fromParts = array_values(array_filter(explode('/', trim($fromUrl, '/')), static fn(string $s): bool => $s !== ''));
		$toParts = array_values(array_filter(explode('/', trim($toUrl, '/')), static fn(string $s): bool => $s !== ''));

		$common = 0;
		$maxCommon = min(count($fromParts), count($toParts));
		while ($common < $maxCommon && $fromParts[$common] === $toParts[$common]) {
			$common++;
		}

		if ($sameBranchOnly && $common === 0 && count($fromParts) > 0) {
			return $toUrl;
		}

		$upCount = count($fromParts) - $common;
		$prefix = $upCount > 0 ? str_repeat('../', $upCount) : './';
		$tail = implode('/', array_slice($toParts, $common));
		$trailingSlash = str_ends_with($toUrl, '/') && $tail !== '' ? '/' : '';

		return $prefix . $tail . $trailingSlash;
	}

	public function canReadPageInPicker(Page $page, User $user): bool
	{
		if ($page instanceof NullPage || (int) $page->id <= 0 || $page->isTrash()) {
			return false;
		}
		$config = $this->wire()->config;
		$adminRootId = (int) ($config->adminRootPageID ?: 2);
		if ((int) $page->id === $adminRootId) {
			return false;
		}
		foreach ($page->parents() as $ancestor) {
			if ($ancestor instanceof Page && (int) $ancestor->id === $adminRootId) {
				return false;
			}
		}
		if ($user->isSuperuser()) {
			return true;
		}

		return $page->viewable(false) || $page->editable();
	}

	public function canReadPageAssets(Page $page, User $user): bool
	{
		if ($page instanceof NullPage || (int) $page->id <= 0 || $page->isTrash()) {
			return false;
		}
		$config = $this->wire()->config;
		$adminRootId = (int) ($config->adminRootPageID ?: 2);
		if ((int) $page->id === $adminRootId) {
			return false;
		}
		if ($page instanceof RepeaterPage) {
			$master = $this->resolveMasterPage($page);
			if (!$master instanceof Page || $master->isTrash() || (int) $master->id === $adminRootId) {
				return false;
			}
			foreach ($master->parents() as $ancestor) {
				if ($ancestor instanceof Page && (int) $ancestor->id === $adminRootId) {
					return false;
				}
			}
			if ($user->isSuperuser()) {
				return true;
			}
			if ($page->isUnpublished()) {
				return $master->editable();
			}

			return $master->viewable(false) || $master->editable();
		}
		foreach ($page->parents() as $ancestor) {
			if ($ancestor instanceof Page && (int) $ancestor->id === $adminRootId) {
				return false;
			}
		}
		if ($user->isSuperuser()) {
			return true;
		}

		return $page->viewable(false) || $page->editable();
	}

	/**
	 * Ensure an upload target page (and its Repeater master, if applicable) is neither trashed nor inside the admin tree.
	 */
	public function isSafeUploadTargetPage(Page $page): bool
	{
		if ($page instanceof NullPage || (int) $page->id <= 0 || $page->isTrash()) {
			return false;
		}
		$config = $this->wire()->config;
		$adminRootId = (int) ($config->adminRootPageID ?: 2);
		$protectedIds = array_values(array_filter([
			$adminRootId,
			(int) $config->http404PageID,
			(int) $config->usersPageID,
			(int) $config->rolesPageID,
			(int) $config->permissionsPageID,
		], static fn(int $id): bool => $id > 0));

		$checkPage = $page instanceof RepeaterPage ? $this->resolveMasterPage($page) : $page;
		if (!$checkPage instanceof Page || $checkPage->isTrash()) {
			return false;
		}
		$checkId = (int) $checkPage->id;
		if (in_array($checkId, $protectedIds, true)) {
			return false;
		}
		if ($checkId !== 1 && $checkPage->hasStatus(Page::statusSystem)) {
			return false;
		}
		foreach ($checkPage->parents() as $ancestor) {
			if ($ancestor instanceof Page && in_array((int) $ancestor->id, $protectedIds, true)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Verify whether `$user` may create `-is` variations from `$imagePage`.
	 */
	public function canCreateImageVariation(Page $imagePage, User $user): bool
	{
		if ((bool) $this->wire()->config->demo) {
			return false;
		}
		if ($user->isSuperuser()) {
			return true;
		}
		if (!$user->hasPermission('page-edit')) {
			return false;
		}
		$imageMaster = $this->resolveMasterPage($imagePage) ?? $imagePage;
		$permissions = $this->wire()->permissions;
		if ($permissions->has('page-edit-images') && !$user->hasPermission('page-edit-images', $imageMaster)) {
			return false;
		}

		return $imageMaster->editable();
	}

	/**
	 * @return list<string>
	 */
	public function normalizeFieldNames(mixed $raw): array
	{
		$sanitizer = $this->wire()->sanitizer;
		$list = [];
		$items = is_array($raw)
			? $raw
			: (is_string($raw) ? (preg_split('/[\s,]+/', trim($raw)) ?: []) : []);
		foreach ($items as $item) {
			if (!is_scalar($item)) {
				continue;
			}
			$str = trim((string) $item);
			if ($str === 'x') {
				return ['x'];
			}
			$clean = $sanitizer->fieldName($str);
			if ($clean !== '' && !in_array($clean, $list, true)) {
				$list[] = $clean;
			}
		}

		return $list;
	}

	/**
	 * @param array<string, mixed> $raw
	 * @return list<array{name: string, type: string, tmp_name: string, error: int, size: int}>
	 */
	public static function normalizeCliFileEntries(array $raw): array
	{
		if (isset($raw['name']) && is_array($raw['name'])) {
			$out = [];
			foreach ($raw['name'] as $i => $nameVal) {
				$tmpVal = $raw['tmp_name'][$i] ?? '';
				if (!is_string($nameVal) || !is_string($tmpVal) || $tmpVal === '') {
					continue;
				}
				$out[] = [
					'name' => $nameVal,
					'type' => is_string($raw['type'][$i] ?? null) ? $raw['type'][$i] : 'application/octet-stream',
					'tmp_name' => $tmpVal,
					'error' => isset($raw['error'][$i]) ? (int) $raw['error'][$i] : UPLOAD_ERR_OK,
					'size' => isset($raw['size'][$i]) ? (int) $raw['size'][$i] : 0,
				];
			}

			return $out;
		}

		if (isset($raw['name'], $raw['tmp_name']) && is_string($raw['name']) && is_string($raw['tmp_name'])) {
			return [
				[
					'name' => $raw['name'],
					'type' => is_string($raw['type'] ?? null) ? $raw['type'] : 'application/octet-stream',
					'tmp_name' => $raw['tmp_name'],
					'error' => isset($raw['error']) ? (int) $raw['error'] : UPLOAD_ERR_OK,
					'size' => isset($raw['size']) ? (int) $raw['size'] : 0,
				],
			];
		}

		return [];
	}

	/**
	 * Determine whether incoming uploaded file entry matches an existing `Pageimage` basename in `$collection`.
	 *
	 * @param array<string, mixed> $fileEntry
	 */
	public function incomingMatchesExistingImage(array $fileEntry, Pageimages $collection): bool
	{
		$sanitizer = $this->wire()->sanitizer;
		$rawNames = [];
		$entryNames = $fileEntry['name'] ?? null;
		if (is_array($entryNames)) {
			foreach ($entryNames as $n) {
				if (is_string($n) && $n !== '') {
					$rawNames[] = $n;
				}
			}
		} elseif (is_string($entryNames) && $entryNames !== '') {
			$rawNames[] = $entryNames;
		}
		foreach ($rawNames as $rawName) {
			$candidate = strtolower(basename($rawName));
			$ext = strtolower((string) pathinfo($candidate, PATHINFO_EXTENSION));
			$stem = (string) pathinfo($candidate, PATHINFO_FILENAME);
			$sanitized = strtolower((string) $sanitizer->pageName($stem, Sanitizer::translate));
			if ($sanitized !== '' && $ext !== '' && $collection->get($sanitized . '.' . $ext) instanceof Pageimage) {
				return true;
			}
			if ($collection->get($candidate) instanceof Pageimage) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Snapshot an existing `Pageimage` file and metadata before an overwrite upload.
	 *
	 * @return array{path: string, description: string, langDescriptions: list<array{0: Language, 1: string}>, tags: string, focus: string, filedata: array<string|int, mixed>}|null
	 */
	public function snapshotExistingImageForRollback(Pageimage $existingItem, string $backupDir): ?array
	{
		$origPath = (string) $existingItem->filename();
		if ($origPath === '' || !is_file($origPath)) {
			return null;
		}
		$bakPath = $backupDir . '/' . basename($origPath);
		if (!$this->wire()->files->copy($origPath, $bakPath)) {
			return null;
		}
		$bakFocus = '50 50 0';
		try {
			$focusInfo = $existingItem->focus();
			if (is_array($focusInfo) && isset($focusInfo['str']) && is_string($focusInfo['str'])) {
				$bakFocus = $focusInfo['str'];
			}
		} catch (\Throwable) {
			$bakFocus = '50 50 0';
		}
		$bakLangDescs = [];
		$langs = $this->wire()->languages;
		if (is_iterable($langs)) {
			foreach ($langs as $langObj) {
				if ($langObj instanceof Language) {
					$rawLangDesc = $existingItem->description($langObj);
					$bakLangDescs[] = [$langObj, is_string($rawLangDesc) ? $rawLangDesc : ''];
				}
			}
		}
		$bakFiledata = is_array($existingItem->filedata) ? $existingItem->filedata : [];

		return [
			'path' => $bakPath,
			'description' => (string) ($existingItem->description ?? ''),
			'langDescriptions' => $bakLangDescs,
			'tags' => (string) ($existingItem->tags ?? ''),
			'focus' => $bakFocus,
			'filedata' => $bakFiledata,
		];
	}

	/**
	 * Remove any already-copied `Pageimage` files and generated variations from disk and restore backed-up prior files.
	 *
	 * @param list<Pageimage> $addedImages
	 * @param list<array{path: string, description: string, langDescriptions?: list<array{0: Language, 1: string}>, tags: string, focus: string, filedata?: array<string|int, mixed>}> $backedUpExisting
	 */
	public static function rollbackAddedImages(
		Pagefiles $collection,
		array $addedImages,
		array $backedUpExisting = [],
		?Page $page = null,
		string $fieldName = '',
	): void {
		foreach ($addedImages as $rollbackImg) {
			$rollbackImg->removeVariations();
			$rollbackPath = $rollbackImg->filename();
			$collection->remove($rollbackImg);
			if ($rollbackPath !== '' && is_file($rollbackPath)) {
				$collection->wire()->files->unlink($rollbackPath);
			}
		}
		if ($backedUpExisting !== []) {
			$trackPage = $page instanceof Page ? $page : $collection->get('page');
			$colField = $collection->get('field');
			$trackField = $fieldName !== '' ? $fieldName : ($colField instanceof Field ? (string) $colField->name : '');
			if ($trackPage instanceof Page && $trackField !== '') {
				$trackPage->trackChange($trackField);
			}
			$collection->hookPageSave();
			foreach ($backedUpExisting as $bak) {
				if (!is_file($bak['path'])) {
					continue;
				}
				$collection->add($bak['path']);
				$restored = $collection->get(basename($bak['path'])) ?: $collection->last();
				if ($restored instanceof Pageimage) {
					if (!empty($bak['filedata'])) {
						$restored->set('filedata', $bak['filedata']);
					}
					if (!empty($bak['langDescriptions'])) {
						foreach ($bak['langDescriptions'] as [$langObj, $descVal]) {
							if ($langObj instanceof Language) {
								$restored->description($langObj, $descVal);
							}
						}
					} elseif ($bak['description'] !== '') {
						$restored->description = $bak['description'];
					}
					if ($bak['tags'] !== '') {
						$restored->tags = $bak['tags'];
					}
					if ($bak['focus'] !== '' && $bak['focus'] !== '50 50 0') {
						$restored->focus($bak['focus']);
					}
				}
			}
			if ($trackPage instanceof Page && $trackField !== '') {
				$trackPage->trackChange($trackField);
			}
			$collection->hookPageSave();
		}
	}
}
