<?php

declare(strict_types=1);

namespace Totoglu\React\Tiptap;

use ProcessWire\Field;
use ProcessWire\FieldtypeFile;
use ProcessWire\FieldtypeImage;
use ProcessWire\FieldtypeRepeater;
use ProcessWire\ImageSizer;
use ProcessWire\Inputfield;
use ProcessWire\InputfieldFile;
use ProcessWire\InputfieldTiptap;
use ProcessWire\Language;
use ProcessWire\Languages;
use ProcessWire\NullPage;
use ProcessWire\Page;
use ProcessWire\PageArray;
use ProcessWire\Pagefile;
use ProcessWire\Pagefiles;
use ProcessWire\PagefilesManager;
use ProcessWire\Pageimage;
use ProcessWire\Pageimages;
use ProcessWire\React;
use ProcessWire\RepeaterPage;
use ProcessWire\Template;
use ProcessWire\User;
use ProcessWire\Wire;
use ProcessWire\WireException;
use ProcessWire\WirePageEditor;
use ProcessWire\WireUpload;
use Totoglu\React\Media\MediaGateway;
use Totoglu\React\Media\PageLinkMediaHostAdapter;
use Totoglu\React\Security\AccessGuard;
use Totoglu\React\Security\SignedTokenCodec;

/**
 * TiptapMediaLinkGateway
 *
 * Deep HMAC-signed backend gateway powering ProcessWire `pwlink` and `pwimage` capabilities
 * inside `InputfieldTiptap` across both classic ProcessWire Admin (`ProcessPageEdit`) and
 * standalone React / Inertia workspaces (`SchemaForm` & `MediaHostAdapterInterface` hosts).
 *
 * Honors `ProcessPageEditLink` and `ProcessPageEditImageSelect` module configurations, resolves
 * multi-language page URLs and cross-page files/images (including Repeater items), generates
 * canonical `-is` (`ImageSelect`) `Pageimage` variations (crop, resize, rotate, flip, HiDPI),
 * and handles drag-and-drop / clipboard image uploads into ProcessWire image fields.
 */
final class TiptapMediaLinkGateway extends Wire
{
	private ?TiptapAssetCatalog $assetCatalog = null;
	/**
	 * Actions on `/_react/tiptap` that mutate files/variations on disk and require POST + CSRF.
	 *
	 * @var list<string>
	 */
	public const array MUTATING_ACTIONS = [
		'resize',
		'upload',
		'library_upload',
	];

	/**
	 * Safe raster image extensions permitted for editor uploads.
	 *
	 * @var list<string>
	 */
	public const array UPLOAD_IMAGE_EXTENSIONS = [
		'jpg',
		'jpeg',
		'png',
		'gif',
		'webp',
		'avif',
	];

	/**
	 * Allowed keys persisted inside the signed `tiptapToken` envelope.
	 *
	 * @var list<string>
	 */
	private const array ALLOWED_ENVELOPE_KEYS = [
		'pageId',
		'editPageId',
		'fieldName',
		'uploadFieldName',
		'imageFields',
		'readOnly',
	];

	/**
	 * Sign a Tiptap context envelope bound to `$config->userAuthSalt` and the active user ID.
	 *
	 * @param array<string, mixed> $config
	 */
	public function sign(array $config, ?int $userId = null): string
	{
		$envelope = [];
		foreach (self::ALLOWED_ENVELOPE_KEYS as $key) {
			if (!array_key_exists($key, $config)) {
				continue;
			}
			$val = $config[$key];
			if ($val instanceof \Closure || is_object($val)) {
				continue;
			}
			$envelope[$key] = $val;
		}

		$resolvedUid = $userId ?? (int) $this->wire()->user->id;
		$envelope['typ'] = 'tiptap';
		$envelope['uid'] = $resolvedUid;

		return React::instance($this)->tokenCodec()->encode($envelope, 'tiptap');
	}

	/**
	 * Verify a signed `tiptapToken` and return the decoded envelope, or `null` if invalid/expired.
	 *
	 * @return array<string, mixed>|null
	 */
	public function verify(string $token, ?int $expectedUserId = null): ?array
	{
		$currentUid = $expectedUserId ?? (int) $this->wire()->user->id;
		$decoded = React::instance($this)->tokenCodec()->decode($token, $currentUid, SignedTokenCodec::DEFAULT_TTL, 'tiptap');
		if ($decoded === null || ($decoded['typ'] ?? '') !== 'tiptap') {
			return null;
		}

		return $decoded;
	}

	/**
	 * Build the complete client `pwContext` payload (`endpoint`, `tiptapToken`, `pageId`, `editPageId`,
	 * `uploadFieldName`, `canUploadImages`, `linkConfig`, `imageConfig`) for an `InputfieldTiptap` instance.
	 *
	 * @return array<string, mixed>
	 */
	public function buildContextForInputfield(InputfieldTiptap $inputfield): array
	{
		$hostPage = $this->resolveInputfieldHostPage($inputfield);
		$rawName = $inputfield->attr('name');
		$fieldName = is_scalar($rawName) ? trim((string) $rawName) : '';
		if ($inputfield->hasField instanceof Field && (string) $inputfield->hasField->name !== '') {
			$fieldName = (string) $inputfield->hasField->name;
		}
		$isReadOnly = $inputfield->isEffectivelyReadOnly();
		$rawImageFields = $inputfield->getSetting('imageFields') ?? $inputfield->get('imageFields') ?? [];
		$imageFields = $this->normalizeFieldNames($rawImageFields);

		return $this->assembleClientContext($hostPage, $fieldName, $imageFields, $isReadOnly);
	}

	/**
	 * Build client `pwContext` for a declarative `SchemaForm` rich-text definition.
	 *
	 * @param array<string, mixed> $raw
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>
	 */
	public function buildDeclarativeContext(array $raw, string $fieldName = '', array $options = []): array
	{
		$hostPage = null;
		$candidate = $raw['hasPage'] ?? $options['page'] ?? null;
		if ($candidate instanceof Page && !$candidate instanceof NullPage && (int) $candidate->id > 0) {
			$hostPage = $candidate;
		} elseif (is_numeric($candidate) && (int) $candidate > 0) {
			$found = $this->wire()->pages->get((int) $candidate);
			if ($found instanceof Page && !$found instanceof NullPage && (int) $found->id > 0) {
				$hostPage = $found;
			}
		} else {
			$process = $this->wire()->process;
			if ($process instanceof WirePageEditor) {
				try {
					$procPage = $process->getPage();
					if ($procPage instanceof Page && !$procPage instanceof NullPage && (int) $procPage->id > 0) {
						$hostPage = $procPage;
					}
				} catch (\Throwable) {
					$hostPage = null;
				}
			}
		}

		$isReadOnly = !empty($raw['readOnly']) || !empty($raw['readonly']) || !empty($raw['disabled']);
		$imageFields = $this->normalizeFieldNames($raw['imageFields'] ?? $raw['image_fields'] ?? []);

		return $this->assembleClientContext($hostPage, $fieldName, $imageFields, $isReadOnly);
	}

	/**
	 * Resolve normalized `ProcessPageEditLink` module settings for client & sanitizer consumption.
	 *
	 * @return array{
	 *   urlType: int,
	 *   extLinkRel: string,
	 *   extLinkTarget: string,
	 *   extLinkClass: string,
	 *   noLinkTextEdit: bool,
	 *   classOptions: list<array{value: string, default: bool}>,
	 *   relOptions: list<array{value: string, default: bool}>,
	 *   targetOptions: list<array{value: string, default: bool}>,
	 *   httpHosts: list<string>
	 * }
	 */
	public function getLinkConfig(): array
	{
		$modules = $this->wire()->modules;
		$config = $this->wire()->config;
		$sanitizer = $this->wire()->sanitizer;

		$raw = $modules->getModuleConfigData('ProcessPageEditLink');
		if (!is_array($raw)) {
			$raw = [];
		}

		$parseLines = static function (string $input, callable $validator) use ($sanitizer): array {
			$out = [];
			$seen = [];
			foreach (explode("\n", $input) as $line) {
				$trimmed = trim($line);
				if ($trimmed === '') {
					continue;
				}
				$isDefault = str_starts_with($trimmed, '+') || str_ends_with($trimmed, '+');
				$clean = trim($trimmed, "+ \t\r\n");
				if ($clean === '' || !$validator($clean, $sanitizer) || isset($seen[$clean])) {
					continue;
				}
				$seen[$clean] = true;
				$out[] = [
					'value' => $clean,
					'default' => $isDefault,
				];
			}

			return $out;
		};

		$rawClass = isset($raw['classOptions']) && is_string($raw['classOptions']) ? $raw['classOptions'] : '';
		$rawRel = isset($raw['relOptions']) && is_string($raw['relOptions']) && trim($raw['relOptions']) !== ''
			? $raw['relOptions']
			: "nofollow\nnoopener\nnoreferrer";
		$rawTarget = isset($raw['targetOptions']) && is_string($raw['targetOptions']) && trim($raw['targetOptions']) !== ''
			? $raw['targetOptions']
			: '_blank';

		$classOptions = $parseLines(
			$rawClass,
			static fn(string $v, $s): bool => $s->nameFilter($v, ['-', '_', ':'], '-') === $v,
		);
		$relOptions = $parseLines(
			$rawRel,
			static fn(string $v, $s): bool => $s->nameFilter($v, ['-'], '-') === $v,
		);
		$targetOptions = $parseLines(
			$rawTarget,
			static fn(string $v, $s): bool => $s->nameFilter($v, ['_', '-'], '_') === $v,
		);
		if ($targetOptions === []) {
			$targetOptions = [['value' => '_blank', 'default' => false]];
		}

		$hosts = [];
		$rawHosts = $config->httpHosts;
		if (is_array($rawHosts)) {
			foreach ($rawHosts as $h) {
				if (is_string($h) && trim($h) !== '') {
					$hosts[] = strtolower(trim($h));
				}
			}
		}
		$currentHost = strtolower(trim((string) $config->httpHost));
		if ($currentHost !== '' && !in_array($currentHost, $hosts, true)) {
			$hosts[] = $currentHost;
		}

		return [
			'urlType' => max(0, min(2, (int) ($raw['urlType'] ?? 0))),
			'extLinkRel' => trim((string) ($raw['extLinkRel'] ?? '')),
			'extLinkTarget' => trim((string) ($raw['extLinkTarget'] ?? '')),
			'extLinkClass' => trim((string) ($raw['extLinkClass'] ?? '')),
			'noLinkTextEdit' => !empty($raw['noLinkTextEdit']),
			'classOptions' => $classOptions,
			'relOptions' => $relOptions,
			'targetOptions' => $targetOptions,
			'httpHosts' => array_values(array_unique($hosts)),
		];
	}

	/**
	 * Resolve normalized `ProcessPageEditImageSelect` module settings.
	 *
	 * @return array{
	 *   alignLeftClass: string,
	 *   alignCenterClass: string,
	 *   alignRightClass: string,
	 *   hidpiDefault: bool,
	 *   noSizeAttrs: bool,
	 *   maxWidth: int,
	 *   skipFields: list<string>
	 * }
	 */
	public function getImageConfig(): array
	{
		$raw = $this->wire()->modules->getModuleConfigData('ProcessPageEditImageSelect');
		if (!is_array($raw)) {
			$raw = [];
		}

		$sanitizer = $this->wire()->sanitizer;
		$cleanClass = static function (mixed $val, string $fallback) use ($sanitizer): string {
			$str = is_string($val) ? trim($val) : '';
			if ($str === '') {
				return $fallback;
			}
			$filtered = $sanitizer->nameFilter($str, ['-', '_'], '_');

			return $filtered !== '' ? $filtered : $fallback;
		};

		$skipFields = [];
		$rawSkip = isset($raw['skipFields']) && is_string($raw['skipFields']) ? $raw['skipFields'] : '';
		foreach (preg_split('/[\s,]+/', trim($rawSkip)) ?: [] as $sf) {
			$cleanSf = $sanitizer->fieldName($sf);
			if ($cleanSf !== '' && !in_array($cleanSf, $skipFields, true)) {
				$skipFields[] = $cleanSf;
			}
		}

		return [
			'alignLeftClass' => $cleanClass($raw['alignLeftClass'] ?? '', 'align_left'),
			'alignCenterClass' => $cleanClass($raw['alignCenterClass'] ?? '', 'align_center'),
			'alignRightClass' => $cleanClass($raw['alignRightClass'] ?? '', 'align_right'),
			'hidpiDefault' => !empty($raw['hidpiDefault']),
			'noSizeAttrs' => !empty($raw['noSizeAttrs']),
			'maxWidth' => max(0, (int) ($raw['maxWidth'] ?? 0)),
			'skipFields' => $skipFields,
		];
	}

	/**
	 * Execute a signed Tiptap link/media action (`pages`, `files`, `images`, `inspectImage`, `resize`, `upload`).
	 *
	 * @param array<string, mixed> $requestPayload
	 * @param array<string, mixed>|null $uploadedFiles
	 * @return array<string, mixed>
	 */
	public function handleAction(
		array $requestPayload,
		bool $enforceCsrf = false,
		?User $user = null,
		?array $uploadedFiles = null,
	): array {
		$workspace = React::instance($this);
		$resolvedUser = $user ?? $this->wire()->user;
		if (!AccessGuard::isAuthenticated($resolvedUser)) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Authentication required.'),
			];
		}

		$rawToken = $requestPayload['tiptapToken'] ?? '';
		$token = is_scalar($rawToken) ? trim((string) $rawToken) : '';
		if ($token === '') {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('Missing editor context token.'),
			];
		}

		$envelope = $this->verify($token, (int) $resolvedUser->id);
		if ($envelope === null) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Invalid or expired editor context token.'),
			];
		}

		$rawAction = $requestPayload['action'] ?? 'pages';
		$action = strtolower(trim(is_scalar($rawAction) ? (string) $rawAction : 'pages'));
		$isMutating = in_array($action, self::MUTATING_ACTIONS, true);

		if ($isMutating) {
			$rawReqMethod = $requestPayload['_requestMethod'] ?? (!$this->wire()->config->cli ? (string) $this->wire()->input->requestMethod() : '');
			$reqMethod = strtoupper(trim(is_scalar($rawReqMethod) ? (string) $rawReqMethod : ''));
			if ($reqMethod !== '' && $reqMethod !== 'POST') {
				return [
					'ok' => false,
					'status' => 405,
					'error' => $this->_('Method not allowed. POST required.'),
				];
			}
			if ((bool) $this->wire()->config->demo || !empty($envelope['readOnly'])) {
				return [
					'ok' => false,
					'status' => 403,
					'error' => $this->_('This rich text field is read-only.'),
				];
			}
			if ($enforceCsrf && !$workspace->verifyRequestCsrf($requestPayload)) {
				return [
					'ok' => false,
					'status' => 419,
					'error' => $this->_('CSRF token validation failed.'),
				];
			}
		}

		$users = $this->wire()->users;
		$previousUser = $this->wire()->user;
		$switchedUser = false;
		if ((int) $previousUser->id !== (int) $resolvedUser->id) {
			$users->setCurrentUser($resolvedUser);
			$switchedUser = true;
		}

		$pages = $this->wire()->pages;
		$prevPagesOf = $pages->of();
		if ($isMutating && $prevPagesOf) {
			$pages->of(false);
		}

		try {
			return match ($action) {
				'pages' => $this->executePagesQuery($envelope, $requestPayload, $resolvedUser),
				'files' => $this->executeFilesQuery($envelope, $requestPayload, $resolvedUser),
				'images' => $this->executeImagesQuery($envelope, $requestPayload, $resolvedUser),
				'inspectimage', 'inspect_image', 'inspect' => $this->executeInspectImage($envelope, $requestPayload, $resolvedUser),
				'resize' => $this->executeResize($envelope, $requestPayload, $resolvedUser),
				'upload' => $this->executeUpload($envelope, $requestPayload, $resolvedUser, $uploadedFiles),
				'library_browse' => $this->executeLibraryBrowse($requestPayload, $resolvedUser),
				'library_resolve' => $this->executeLibraryResolve($requestPayload, $resolvedUser),
				'library_upload' => $this->executeLibraryUpload($requestPayload, $resolvedUser, $uploadedFiles),
				default => [
					'ok' => false,
					'status' => 400,
					'error' => $this->_('Unsupported Tiptap action.'),
				],
			};
		} finally {
			if ($isMutating && $prevPagesOf) {
				$pages->of(true);
			}
			if ($switchedUser) {
				$users->setCurrentUser($previousUser);
			}
		}
	}

	/**
	 * Extract a ProcessWire `Page` ID from a `/site/assets/files/...` URL (supporting both `/123/` and extended `/1/2/3/` paths).
	 */
	public static function extractPageIdFromAssetUrl(string $rawUrl): int
	{
		return TiptapAssetCatalog::extractPageIdFromAssetUrl($rawUrl);
	}

	private function assetCatalog(): TiptapAssetCatalog
	{
		if ($this->assetCatalog === null) {
			$catalog = new TiptapAssetCatalog();
			$this->wire($catalog);
			$this->assetCatalog = $catalog;
		}

		return $this->assetCatalog;
	}

	/**
	 * Resolve original basename from a ProcessWire variation filename
	 * (e.g. `photo.400x0-is-hidpi.jpg` or `photo.-crop-x10-y10-200x120-is.jpg` -> `photo.jpg`).
	 */
	public static function extractOriginalBasename(string $filename): string
	{
		$base = basename(trim($filename));
		$qPos = strpos($base, '?');
		if ($qPos !== false) {
			$base = substr($base, 0, $qPos);
		}
		$dot1 = strpos($base, '.');
		$dot2 = strrpos($base, '.');
		if ($dot1 === false || $dot2 === false || $dot1 === $dot2) {
			return $base;
		}
		$middle = substr($base, $dot1 + 1, $dot2 - $dot1 - 1);
		if (preg_match('/^(?:\d+x\d+|-[a-z0-9_-]+|crop[a-z0-9_-]*)/i', $middle) === 1) {
			return substr($base, 0, $dot1) . substr($base, $dot2);
		}

		return $base;
	}

	/**
	 * @param list<string> $imageFields
	 * @return array<string, mixed>
	 */
	private function assembleClientContext(
		?Page $hostPage,
		string $fieldName,
		array $imageFields,
		bool $isReadOnly,
	): array {
		$user = $this->wire()->user;
		$config = $this->wire()->config;
		$rootUrl = rtrim((string) ($config->urls->root ?: '/'), '/') . '/';
		$endpoint = $rootUrl . '_react/tiptap';

		$pageId = 0;
		$editPageId = 0;
		$uploadFieldName = '';
		$canUploadImages = false;
		$pageTitle = '';
		$pagePath = '';

		if (MediaGateway::isPhysicalPageHost($hostPage)) {
			/** @var Page $hostPage */
			$candidatePageId = (int) $hostPage->id;
			$master = $this->resolveMasterPage($hostPage);

			// If Repeater item has no image fields of its own, default image selection to master page
			if ($hostPage instanceof RepeaterPage && !$this->pageHasImageFields($hostPage) && $master instanceof Page && (int) $master->id > 0) {
				$candidatePageId = (int) $master->id;
				$targetForUpload = $master;
			} else {
				$targetForUpload = $hostPage;
			}

			$displayPage = $this->wire()->pages->get($candidatePageId);
			if (
				$displayPage instanceof Page
				&& !$displayPage instanceof NullPage
				&& (int) $displayPage->id > 0
				&& $this->canReadPageAssets($displayPage, $user)
			) {
				$pageId = $candidatePageId;
				$editPageId = $master instanceof Page ? (int) $master->id : $pageId;
				$pageTitle = $this->resolveViewablePageTitle($displayPage, $user);
				$pagePath = (string) $displayPage->path;

				if (!$isReadOnly && !(bool) $config->demo) {
					$uploadField = $this->resolveUploadImageField($targetForUpload, $imageFields, '', $user);
					if (
						$uploadField instanceof Field
						&& $targetForUpload->editable($uploadField->name, false)
						&& AccessGuard::canEditFieldByLanguage($this->wire(), $targetForUpload, $uploadField, $user)
					) {
						$uploadFieldName = (string) $uploadField->name;
						$canUploadImages = true;
					}
				}
			}
		}

		$tiptapToken = '';
		if (AccessGuard::isAuthenticated($user)) {
			$tiptapToken = $this->sign([
				'pageId' => $pageId,
				'editPageId' => $editPageId,
				'fieldName' => $fieldName,
				'uploadFieldName' => $uploadFieldName,
				'imageFields' => $imageFields,
				'readOnly' => $isReadOnly,
			], (int) $user->id);
		}

		$libraryProvider = React::instance($this)->mediaLibrary();

		return [
			'endpoint' => $endpoint,
			'tiptapToken' => $tiptapToken,
			'pageId' => $pageId,
			'editPageId' => $editPageId,
			'pageTitle' => $pageTitle,
			'pagePath' => $pagePath,
			'uploadFieldName' => $uploadFieldName,
			'canUploadImages' => $canUploadImages,
			'hasLibraryProvider' => $libraryProvider !== null,
			'librarySupportsEmbeds' => $libraryProvider !== null && $libraryProvider->supportsEmbeds(),
			'linkConfig' => $this->getLinkConfig(),
			'imageConfig' => $this->getImageConfig(),
		];
	}

	private function resolveInputfieldHostPage(InputfieldTiptap $inputfield): ?Page
	{
		$hasPage = $inputfield->hasPage;
		if ($hasPage instanceof Page && !$hasPage instanceof NullPage && (int) $hasPage->id > 0) {
			return $hasPage;
		}
		$process = $this->wire()->process;
		if ($process instanceof WirePageEditor) {
			try {
				$procPage = $process->getPage();
				if ($procPage instanceof Page && !$procPage instanceof NullPage && (int) $procPage->id > 0) {
					return $procPage;
				}
			} catch (\Throwable) {
				return null;
			}
		}

		return null;
	}

	private function resolveMasterPage(Page $page): ?Page
	{
		return $this->assetCatalog()->resolveMasterPage($page);
	}

	/**
	 * @param list<string> $skipFields
	 */
	private function pageHasImageFields(Page $page, array $skipFields = [], int $level = 0): bool
	{
		return $this->assetCatalog()->pageHasImageFields($page, $skipFields, $level);
	}

	private static function readImgWidth(Pageimage $img, bool $hidpi = false): int
	{
		return TiptapAssetCatalog::readImgWidth($img, $hidpi);
	}

	private static function readImgHeight(Pageimage $img, bool $hidpi = false): int
	{
		return TiptapAssetCatalog::readImgHeight($img, $hidpi);
	}

	/**
	 * Resolve the target `FieldtypeImage` field for drag-drop/paste/modal uploads on `$page`
	 * (mirrors `InputfieldTinyMCETools::getImageField()`).
	 *
	 * @param list<string> $configuredFields
	 */
	private function resolveUploadImageField(Page $page, array $configuredFields, string $requestedField = '', ?User $user = null): ?Field
	{
		$resolvedUser = $user ?? $this->wire()->user;
		$masterPage = $this->resolveMasterPage($page) ?? $page;
		$permissions = $this->wire()->permissions;
		if ($permissions->has('page-edit-images') && !$resolvedUser->isSuperuser() && !$resolvedUser->hasPermission('page-edit-images', $masterPage)) {
			return null;
		}
		if (in_array('x', $configuredFields, true)) {
			return null;
		}

		$template = $page->template;
		if (!$template instanceof Template || $template->fieldgroup === null) {
			return null;
		}

		$skipFields = $this->getImageConfig()['skipFields'];

		$canEditField = function (Field $field) use ($page, $masterPage, $skipFields, $resolvedUser): bool {
			if (!$field->type instanceof FieldtypeImage) {
				return false;
			}
			if (in_array((string) $field->name, $skipFields, true)) {
				return false;
			}
			if ((bool) $field->get('noUpload')) {
				return false;
			}
			if (!AccessGuard::canEditFieldByLanguage($this->wire(), $page, $field, $resolvedUser)) {
				return false;
			}
			if ($page instanceof RepeaterPage) {
				return $masterPage->editable() && $page->editable($field->name);
			}

			return $page->editable($field->name);
		};

		if ($requestedField !== '') {
			$cleanReq = $this->wire()->sanitizer->fieldName($requestedField);
			if ($cleanReq !== '' && ($configuredFields === [] || in_array($cleanReq, $configuredFields, true))) {
				$explicit = $page->getField($cleanReq);
				if ($explicit instanceof Field && $canEditField($explicit)) {
					return $explicit;
				}
			}
		}

		foreach ($configuredFields as $fieldName) {
			$candidate = $page->getField($fieldName);
			if ($candidate instanceof Field && $canEditField($candidate)) {
				return $candidate;
			}
		}

		if ($configuredFields !== []) {
			return null;
		}

		$alternates = [];
		foreach ($template->fieldgroup as $field) {
			if (!$field instanceof Field || !$canEditField($field)) {
				continue;
			}
			$maxFiles = (int) $field->get('maxFiles');
			if ($maxFiles === 0) {
				return $field;
			}
			if ($maxFiles === 1) {
				continue;
			}
			$unformatted = $page->getUnformatted($field->name);
			if ($unformatted instanceof Pageimages && $unformatted->count() >= $maxFiles) {
				continue;
			}
			$alternates[] = $field;
		}

		return $alternates[0] ?? null;
	}

	/**
	 * Return all editable, non-full `FieldtypeImage` options on `$page` for the Image Studio upload selector
	 * (mirrors `ProcessPageEditImageSelect::getImageFields($page, true)`).
	 *
	 * @param list<string> $configuredFields
	 * @param list<string> $skipFields
	 * @return list<array{name: string, label: string, maxFiles: int}>
	 */
	private function listEditableUploadFields(Page $page, array $configuredFields, array $skipFields = [], ?User $user = null): array
	{
		if (in_array('x', $configuredFields, true)) {
			return [];
		}
		$template = $page->template;
		if (!$template instanceof Template || $template->fieldgroup === null) {
			return [];
		}
		$resolvedUser = $user ?? $this->wire()->user;
		$masterPage = $this->resolveMasterPage($page) ?? $page;
		$permissions = $this->wire()->permissions;
		if ($permissions->has('page-edit-images') && !$resolvedUser->isSuperuser() && !$resolvedUser->hasPermission('page-edit-images', $masterPage)) {
			return [];
		}
		$out = [];
		foreach ($template->fieldgroup as $field) {
			if (!$field instanceof Field || !$field->type instanceof FieldtypeImage) {
				continue;
			}
			$fieldName = (string) $field->name;
			if (in_array($fieldName, $skipFields, true)) {
				continue;
			}
			if ((bool) $field->get('noUpload')) {
				continue;
			}
			if ($configuredFields !== [] && !in_array($fieldName, $configuredFields, true)) {
				continue;
			}
			$editable = ($page instanceof RepeaterPage
				? ($masterPage->editable() && $page->editable($fieldName))
				: $page->editable($fieldName))
				&& AccessGuard::canEditFieldByLanguage($this->wire(), $page, $field, $resolvedUser);
			if (!$editable) {
				continue;
			}
			$maxFiles = max(0, (int) ($field->get('maxFiles') ?? 0));
			$overwrite = (bool) ($field->get('overwrite') ?? false);
			if ($maxFiles > 0 && !$overwrite) {
				$unformatted = $page->getUnformatted($fieldName);
				if ($unformatted instanceof Pageimages && $unformatted->count() >= $maxFiles) {
					continue;
				}
			}
			$out[] = [
				'name' => $fieldName,
				'label' => (string) ($field->getLabel() ?: $fieldName),
				'maxFiles' => $maxFiles,
			];
		}

		return $out;
	}

	/**
	 * Search or browse ProcessWire pages for `pwlink` and cross-page `pwimage` / `pwlink` file selection.
	 *
	 * @param array<string, mixed> $envelope
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function executePagesQuery(array $envelope, array $payload, User $user): array
	{
		$pages = $this->wire()->pages;
		$config = $this->wire()->config;
		$sanitizer = $this->wire()->sanitizer;
		$languages = $this->wire()->languages;

		$adminRootId = (int) ($config->adminRootPageID ?: 2);
		$trashPageId = (int) ($config->trashPageID ?: 7);
		$http404PageId = (int) ($config->http404PageID ?: 27);
		$editPageId = self::numericInt(
			$payload['editPageId'] ?? null,
			self::numericInt($envelope['editPageId'] ?? $envelope['pageId'] ?? null)
		);
		$langId = self::numericInt($payload['langId'] ?? null);
		$targetLang = ($langId > 0 && $languages instanceof Languages) ? $languages->get($langId) : null;
		if (!$targetLang instanceof Language || (int) $targetLang->id <= 0) {
			$targetLang = null;
		}

		$editPage = $editPageId > 0 ? $pages->get($editPageId) : null;
		$fromUrl = ($editPage instanceof Page && $this->canReadPageInPicker($editPage, $user))
			? $this->resolveLocalizedPageUrl($editPage, $targetLang)
			: '';

		$linkConfig = $this->getLinkConfig();
		$urlType = (int) $linkConfig['urlType'];

		$query = is_scalar($payload['q'] ?? null) ? trim((string) $payload['q']) : '';
		$parentId = isset($payload['parentId']) && is_numeric($payload['parentId']) ? (int) $payload['parentId'] : 0;
		$limit = max(1, min(50, self::numericInt($payload['limit'] ?? null, 30)));

		$items = [];

		$titleField = $this->wire()->fields->get('title');
		$canSearchTitle = (bool) $user->isSuperuser() || !$titleField instanceof Field;
		if (!$canSearchTitle) {
			$canSearchTitle = !(bool) $titleField->useRoles || (bool) $titleField->viewable(null, $user);
			if ($canSearchTitle) {
				foreach ($this->wire()->templates as $tpl) {
					if (!$tpl instanceof Template || $tpl->fieldgroup === null || !$tpl->fieldgroup->hasField($titleField)) {
						continue;
					}
					$ctx = $tpl->fieldgroup->getFieldContext($titleField);
					if ($ctx instanceof Field && (bool) $ctx->useRoles && !$ctx->viewable(null, $user)) {
						$canSearchTitle = false;
						break;
					}
				}
			}
		}
		$sortClause = $canSearchTitle ? 'sort=title' : 'sort=name, sort=id';

		if ($query !== '') {
			$safeQ = $sanitizer->selectorValue($query);
			$selectorParts = [
				"has_parent!={$adminRootId}|{$trashPageId}",
				"id!={$adminRootId}|{$trashPageId}|{$http404PageId}",
				"status<" . Page::statusTrash,
			];
			$searchExpr = $canSearchTitle ? 'title|name%=' : 'name%=';
			if (ctype_digit($query) && (int) $query > 0) {
				$idVal = (int) $query;
				$selectorParts[] = "(id={$idVal}), ({$searchExpr}{$safeQ})";
			} else {
				$selectorParts[] = "{$searchExpr}{$safeQ}";
			}
			if ($user->isSuperuser() || $user->hasPermission('page-edit')) {
				$selectorParts[] = 'include=hidden';
			}
			$selectorParts[] = $sortClause;
			$selectorParts[] = "limit={$limit}";

			$found = $pages->find(implode(', ', $selectorParts));
			foreach ($found as $p) {
				if (!$p instanceof Page || !$this->canReadPageInPicker($p, $user)) {
					continue;
				}
				$items[] = $this->serializePagePickerItem($p, $targetLang, $fromUrl, $urlType);
			}
		} else {
			$effectiveParentId = $parentId > 0 ? $parentId : 1;
			if ($effectiveParentId === $adminRootId || $effectiveParentId === $trashPageId) {
				return [
					'ok' => true,
					'items' => [],
					'parentId' => $effectiveParentId,
				];
			}
			$parentPage = $pages->get($effectiveParentId);
			if (!$parentPage instanceof Page || $parentPage instanceof NullPage || (int) $parentPage->id <= 0) {
				return [
					'ok' => true,
					'items' => [],
					'parentId' => $effectiveParentId,
				];
			}

			// Include homepage itself at top when browsing root (`parentId = 1` and explicit root requested)
			if ($effectiveParentId === 1 && !empty($payload['includeRoot']) && $this->canReadPageInPicker($parentPage, $user)) {
				$rootSerialized = $this->serializePagePickerItem($parentPage, $targetLang, $fromUrl, $urlType);
				$rootSerialized['isHome'] = true;
				$items[] = $rootSerialized;
			}

			$childSelector = "parent_id={$effectiveParentId}, id!={$adminRootId}|{$trashPageId}|{$http404PageId}, status<" . Page::statusTrash;
			if ($user->isSuperuser() || $user->hasPermission('page-edit')) {
				$childSelector .= ', include=unpublished';
			}
			$childSelector .= ", {$sortClause}, limit={$limit}";

			$children = $pages->find($childSelector);
			foreach ($children as $child) {
				if (!$child instanceof Page || !$this->canReadPageInPicker($child, $user)) {
					continue;
				}
				$items[] = $this->serializePagePickerItem($child, $targetLang, $fromUrl, $urlType);
			}
		}

		return [
			'ok' => true,
			'items' => $items,
			'parentId' => $parentId > 0 ? $parentId : 1,
		];
	}

	/**
	 * List viewable `Pagefile` items on a ProcessWire `Page` (including Repeater items) or a verified `MediaHostAdapter` token.
	 *
	 * @param array<string, mixed> $envelope
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function executeFilesQuery(array $envelope, array $payload, User $user): array
	{
		$mediaToken = is_scalar($payload['mediaToken'] ?? null) ? trim((string) $payload['mediaToken']) : '';
		if ($mediaToken !== '') {
			$resolved = React::instance($this)->media()->resolveVerifiedContext($mediaToken, $user, false);
			if (empty($resolved['ok'])) {
				return $resolved;
			}
			/** @var Pagefiles $pfCollection */
			$pfCollection = $resolved['pagefiles'];
			$fieldLabel = isset($resolved['inputfield']) && $resolved['inputfield'] instanceof Inputfield
				? (string) ($resolved['inputfield']->label ?: ($resolved['fieldName'] ?? 'Files'))
				: (string) ($resolved['fieldName'] ?? 'Files');
			$files = [];
			foreach ($pfCollection as $pf) {
				if (!$pf instanceof Pagefile) {
					continue;
				}
				$files[] = $this->serializeLinkFileItem($pf, $fieldLabel);
			}

			return [
				'ok' => true,
				'pageId' => 0,
				'files' => $files,
			];
		}

		$targetPageId = self::numericInt(
			$payload['pageId'] ?? null,
			self::numericInt($envelope['pageId'] ?? $envelope['editPageId'] ?? null)
		);
		if ($targetPageId <= 0) {
			return [
				'ok' => true,
				'pageId' => 0,
				'files' => [],
			];
		}

		$page = $this->wire()->pages->get($targetPageId);
		if (!$page instanceof Page || !$this->canReadPageAssets($page, $user)) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('You do not have permission to view files on this page.'),
			];
		}

		$files = $this->collectPageFiles($page, '');
		usort($files, static fn(array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));

		return [
			'ok' => true,
			'pageId' => (int) $page->id,
			'pageTitle' => $this->resolveViewablePageTitle($page, $user),
			'pagePath' => (string) $page->path,
			'files' => $files,
		];
	}

	/**
	 * List viewable `Pageimage` items on a ProcessWire `Page` (including Repeater items) or a verified `MediaHostAdapter` token.
	 *
	 * @param array<string, mixed> $envelope
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function executeImagesQuery(array $envelope, array $payload, User $user): array
	{
		$langId = self::numericInt($payload['langId'] ?? null);
		$languages = $this->wire()->languages;
		$targetLang = ($langId > 0 && $languages instanceof Languages) ? $languages->get($langId) : null;
		if (!$targetLang instanceof Language || (int) $targetLang->id <= 0) {
			$targetLang = null;
		}

		$mediaToken = is_scalar($payload['mediaToken'] ?? null) ? trim((string) $payload['mediaToken']) : '';
		if ($mediaToken !== '') {
			$resolved = React::instance($this)->media()->resolveVerifiedContext($mediaToken, $user, false);
			if (empty($resolved['ok'])) {
				return $resolved;
			}
			/** @var Pagefiles $pfCollection */
			$pfCollection = $resolved['pagefiles'];
			$fieldLabel = isset($resolved['inputfield']) && $resolved['inputfield'] instanceof Inputfield
				? (string) ($resolved['inputfield']->label ?: ($resolved['fieldName'] ?? 'Images'))
				: (string) ($resolved['fieldName'] ?? 'Images');
			$fieldName = (string) ($resolved['fieldName'] ?? '');
			$images = [];
			foreach ($pfCollection as $img) {
				if (!$img instanceof Pageimage) {
					continue;
				}
				$serialized = $this->serializePickerImageItem($img, 0, $fieldName, $fieldLabel, $targetLang);
				$serialized['mediaToken'] = $mediaToken;
				$images[] = $serialized;
			}

			$hostEnv = is_array($resolved['envelope'] ?? null) ? $resolved['envelope'] : [];
			$canUpload = empty($envelope['readOnly'])
				&& empty($hostEnv['readOnly'])
				&& empty($hostEnv['noUpload'])
				&& !(bool) $this->wire()->config->demo;

			return [
				'ok' => true,
				'pageId' => 0,
				'hasImageFields' => true,
				'canUpload' => $canUpload,
				'uploadFields' => $canUpload && $fieldName !== '' ? [['name' => $fieldName, 'label' => $fieldLabel, 'maxFiles' => (int) ($hostEnv['maxFiles'] ?? 0)]] : [],
				'images' => $images,
			];
		}

		$targetPageId = self::numericInt(
			$payload['pageId'] ?? null,
			self::numericInt($envelope['pageId'] ?? $envelope['editPageId'] ?? null)
		);
		if ($targetPageId <= 0) {
			return [
				'ok' => true,
				'pageId' => 0,
				'hasImageFields' => false,
				'canUpload' => false,
				'uploadFields' => [],
				'images' => [],
			];
		}

		$page = $this->wire()->pages->get($targetPageId);
		if (!$page instanceof Page || !$this->canReadPageAssets($page, $user)) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('You do not have permission to view images on this page.'),
			];
		}

		$imgConfig = $this->getImageConfig();
		$hasImageFields = $this->pageHasImageFields($page, $imgConfig['skipFields']);
		$images = $this->collectPageImages($page, $imgConfig['skipFields'], $targetLang);

		$configuredUploadFields = $this->normalizeFieldNames($envelope['imageFields'] ?? []);
		$uploadFields = (empty($envelope['readOnly']) && !(bool) $this->wire()->config->demo)
			? $this->listEditableUploadFields($page, $configuredUploadFields, $imgConfig['skipFields'], $user)
			: [];

		return [
			'ok' => true,
			'pageId' => (int) $page->id,
			'pageTitle' => $this->resolveViewablePageTitle($page, $user),
			'pagePath' => (string) $page->path,
			'hasImageFields' => $hasImageFields,
			'canUpload' => $uploadFields !== [],
			'uploadFields' => $uploadFields,
			'images' => $images,
		];
	}

	/**
	 * Inspect an existing `img[src]` inside the editor and resolve its original `Pageimage` metadata.
	 *
	 * @param array<string, mixed> $envelope
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function executeInspectImage(array $envelope, array $payload, User $user): array
	{
		$rawSrc = is_scalar($payload['src'] ?? null) ? trim((string) $payload['src']) : '';
		if ($rawSrc === '') {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('Missing image URL.'),
			];
		}

		$mediaToken = is_scalar($payload['mediaToken'] ?? null) ? trim((string) $payload['mediaToken']) : '';
		if ($mediaToken !== '') {
			$mediaGateway = React::instance($this)->media();
			$resolved = $mediaGateway->resolveVerifiedContext($mediaToken, $user, false);
			if (!empty($resolved['ok']) && isset($resolved['pagefiles']) && $resolved['pagefiles'] instanceof Pagefiles) {
				$found = self::findPageimageInCollection($resolved['pagefiles'], $rawSrc);
				if ($found instanceof Pageimage) {
					$hostEnv = is_array($resolved['envelope'] ?? null) ? $resolved['envelope'] : [];
					$canEditImages = empty($envelope['readOnly'])
						&& !(bool) $this->wire()->config->demo
						&& empty($hostEnv['readOnly'])
						&& !empty($mediaGateway->resolveVerifiedContext($mediaToken, $user, true)['ok']);

					return [
						'ok' => true,
						'found' => true,
						'pageId' => 0,
						'mediaToken' => $mediaToken,
						'basename' => (string) $found->basename(),
						'originalUrl' => (string) $found->url(),
						'originalWidth' => self::readImgWidth($found),
						'originalHeight' => self::readImgHeight($found),
						'description' => (string) ($found->description ?? ''),
						'canEditImages' => $canEditImages,
					];
				}
			}
		}

		$explicitPageId = self::numericInt($payload['pageId'] ?? null);
		$pageId = $explicitPageId > 0 ? $explicitPageId : self::extractPageIdFromAssetUrl($rawSrc);
		if ($pageId <= 0) {
			$pageId = (int) ($envelope['pageId'] ?? $envelope['editPageId'] ?? 0);
		}
		if ($pageId <= 0) {
			return [
				'ok' => true,
				'found' => false,
			];
		}

		$page = $this->wire()->pages->get($pageId);
		if (!$page instanceof Page || !$this->canReadPageAssets($page, $user)) {
			return [
				'ok' => true,
				'found' => false,
			];
		}

		$foundImage = $this->findOriginalPageimageOnPage($page, $rawSrc);
		if (!$foundImage instanceof Pageimage) {
			return [
				'ok' => true,
				'found' => false,
			];
		}

		return [
			'ok' => true,
			'found' => true,
			'pageId' => (int) $foundImage->page->id,
			'pageTitle' => $this->resolveViewablePageTitle($foundImage->page, $user),
			'basename' => (string) $foundImage->basename(),
			'originalUrl' => (string) $foundImage->url(),
			'originalWidth' => self::readImgWidth($foundImage),
			'originalHeight' => self::readImgHeight($foundImage),
			'description' => (string) ($foundImage->description ?? ''),
			'canEditImages' => $this->canCreateImageVariation($foundImage->page, $user),
		];
	}

	/**
	 * Generate a canonical `-is` (`ProcessPageEditImageSelect`) variation with optional crop, rotation, flip, and HiDPI.
	 *
	 * @param array<string, mixed> $envelope
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function executeResize(array $envelope, array $payload, User $user): array
	{
		$rawFileInput = $payload['file'] ?? $payload['src'] ?? '';
		$rawFile = is_scalar($rawFileInput) ? trim((string) $rawFileInput) : '';
		if ($rawFile === '') {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('Missing source image filename.'),
			];
		}

		$image = null;
		$ownerPageId = 0;
		$mediaToken = is_scalar($payload['mediaToken'] ?? null) ? trim((string) $payload['mediaToken']) : '';

		if ($mediaToken !== '') {
			$resolved = React::instance($this)->media()->resolveVerifiedContext($mediaToken, $user, true);
			if (empty($resolved['ok'])) {
				return $resolved;
			}
			$hostEnv = is_array($resolved['envelope'] ?? null) ? $resolved['envelope'] : [];
			$useImageEditorDenied = !empty($hostEnv)
				&& array_key_exists('useImageEditor', $hostEnv)
				&& empty($hostEnv['useImageEditor']);
			if (!empty($hostEnv['readOnly']) || !empty($envelope['readOnly']) || (bool) $this->wire()->config->demo || $useImageEditorDenied) {
				return [
					'ok' => false,
					'status' => 403,
					'error' => $this->_('You do not have permission to resize images here.'),
				];
			}
			$permissions = $this->wire()->permissions;
			if (in_array($resolved['kind'] ?? '', ['page', PageLinkMediaHostAdapter::KIND], true) && $permissions->has('page-edit-images') && !$user->isSuperuser()) {
				$resolvedRoot = $resolved['rootPage'] ?? null;
				$hasEditImages = $resolvedRoot instanceof Page
					? $user->hasPermission('page-edit-images', $resolvedRoot)
					: $user->hasPermission('page-edit-images');
				if (!$hasEditImages) {
					return [
						'ok' => false,
						'status' => 403,
						'error' => $this->_('You do not have permission to resize images here.'),
					];
				}
			}
			$resolvedPage = $resolved['page'] ?? ($resolved['rootPage'] ?? null);
			$resolvedField = $resolved['field'] ?? null;
			if (
				$resolvedPage instanceof Page
				&& $resolvedField instanceof Field
				&& !AccessGuard::canEditFieldByLanguage($this->wire(), $resolvedPage, $resolvedField, $user)
			) {
				return [
					'ok' => false,
					'status' => 403,
					'error' => $this->_('You do not have permission to resize images here.'),
				];
			}
			/** @var Pagefiles $pfCollection */
			$pfCollection = $resolved['pagefiles'];
			$candidate = self::findPageimageInCollection($pfCollection, $rawFile);
			if ($candidate instanceof Pageimage) {
				$image = $candidate;
			}
		} else {
			$pageId = self::numericInt($payload['pageId'] ?? null);
			if ($pageId <= 0) {
				$pageId = self::extractPageIdFromAssetUrl($rawFile);
			}
			if ($pageId <= 0) {
				$pageId = (int) ($envelope['pageId'] ?? $envelope['editPageId'] ?? 0);
			}
			if ($pageId <= 0) {
				return [
					'ok' => false,
					'status' => 400,
					'error' => $this->_('Target image page could not be determined.'),
				];
			}
			$page = $this->wire()->pages->get($pageId);
			if (!$page instanceof Page || !$this->canReadPageAssets($page, $user)) {
				return [
					'ok' => false,
					'status' => 403,
					'error' => $this->_('You do not have permission to access this image.'),
				];
			}
			if (!$this->canCreateImageVariation($page, $user)) {
				return [
					'ok' => false,
					'status' => 403,
					'error' => $this->_('You do not have permission to resize images here.'),
				];
			}
			$image = $this->findOriginalPageimageOnPage($page, $rawFile);
			if ($image instanceof Pageimage) {
				$imgOwner = $image->page;
				$imgField = $image->field;
				$hasFieldEdit = $imgOwner instanceof Page
					&& $imgField instanceof Field
					&& AccessGuard::canEditFieldByLanguage($this->wire(), $imgOwner, $imgField, $user)
					&& (
						!$imgOwner instanceof RepeaterPage
							? $imgOwner->editable($imgField->name)
							: (($imgMaster = $this->resolveMasterPage($imgOwner)) instanceof Page && $imgMaster->editable() && $imgOwner->editable($imgField->name))
					);
				if (!$hasFieldEdit) {
					return [
						'ok' => false,
						'status' => 403,
						'error' => $this->_('You do not have permission to resize images here.'),
					];
				}
				$ownerPageId = (int) $imgOwner->id;
			}
		}

		if (!$image instanceof Pageimage) {
			return [
				'ok' => false,
				'status' => 404,
				'error' => $this->_('Source image was not found.'),
			];
		}

		$ext = strtolower((string) $image->ext());
		if ($ext === 'svg') {
			$reqW = max(0, min(MediaGateway::MAX_RASTER_AXIS, self::numericInt($payload['width'] ?? null)));

			return [
				'ok' => true,
				'src' => (string) $image->url(),
				'originalSrc' => (string) $image->url(),
				'name' => (string) $image->basename(),
				'width' => $reqW > 0 ? $reqW : self::readImgWidth($image),
				'height' => 0,
				'pageId' => $ownerPageId,
				'hidpi' => false,
				'nosize' => (bool) $this->getImageConfig()['noSizeAttrs'],
			];
		}

		$originalUrl = (string) $image->url();
		$originalBasename = (string) $image->basename();
		$workingImage = $image;

		// Optional explicit pixel crop (`crop: { x, y, width, height }`)
		$cropSuffix = null;
		$cropRaw = $payload['crop'] ?? null;
		if (is_string($cropRaw) && str_starts_with(trim($cropRaw), '{')) {
			$decodedCrop = json_decode($cropRaw, true, 8);
			$cropRaw = is_array($decodedCrop) ? $decodedCrop : null;
		}
		if (is_array($cropRaw)) {
			$cx = max(0, self::numericInt($cropRaw['x'] ?? null));
			$cy = max(0, self::numericInt($cropRaw['y'] ?? null));
			$cw = max(0, self::numericInt($cropRaw['width'] ?? null));
			$ch = max(0, self::numericInt($cropRaw['height'] ?? null));
			$origW = self::readImgWidth($workingImage);
			$origH = self::readImgHeight($workingImage);
			if ($cw > 0 && $ch > 0 && $origW > 0 && $origH > 0) {
				$cx = min($cx, max(0, $origW - 1));
				$cy = min($cy, max(0, $origH - 1));
				$cw = min($cw, $origW - $cx);
				$ch = min($ch, $origH - $cy);
				if ($cw > 0 && $ch > 0 && ($cx > 0 || $cy > 0 || $cw < $origW || $ch < $origH)) {
					$cropped = $workingImage->crop($cx, $cy, $cw, $ch, [
						'cleanFilename' => true,
						'suffix' => ['is'],
						'webpAdd' => false,
						'delayed' => false,
					]);
					if ($cropped instanceof Pageimage) {
						$workingImage = $cropped;
						$cropSuffix = "cropx{$cx}y{$cy}";
					}
				}
			}
		}

		$hidpi = $this->wire()->sanitizer->bool($payload['hidpi'] ?? false);
		$reqWidth = max(0, self::numericInt($payload['width'] ?? null));
		$reqHeight = max(0, self::numericInt($payload['height'] ?? null));
		$rotate = self::numericInt($payload['rotate'] ?? null);
		if (!in_array($rotate, [-270, -180, -90, 0, 90, 180, 270], true)) {
			$rotate = 0;
		}
		$rawFlip = $payload['flip'] ?? '';
		$flip = is_scalar($rawFlip) ? strtolower(trim((string) $rawFlip)) : '';
		if ($flip !== 'h' && $flip !== 'v') {
			$flip = '';
		}

		// Requested dimensions are display (logical) pixels; HiDPI variations store 2x physical pixels
		$scale = $hidpi ? 2 : 1;
		$srcW = max(1, self::readImgWidth($workingImage));
		$srcH = max(1, self::readImgHeight($workingImage));
		$physW = $reqWidth * $scale;
		$physH = $reqHeight * $scale;

		if ($physW > 0 && $physH > 0 && !empty($payload['forceDimensions'])) {
			$projW = $physW;
			$projH = $physH;
		} elseif ($physW > 0) {
			$projW = $physW;
			$projH = max(1, (int) round($physW * ($srcH / $srcW)));
		} elseif ($physH > 0) {
			$projH = $physH;
			$projW = max(1, (int) round($physH * ($srcW / $srcH)));
		} else {
			$projW = $srcW;
			$projH = $srcH;
		}

		if (
			$projW > MediaGateway::MAX_RASTER_AXIS
			|| $projH > MediaGateway::MAX_RASTER_AXIS
			|| ($projW * $projH) > MediaGateway::MAX_RASTER_PIXELS
		) {
			return [
				'ok' => false,
				'status' => 422,
				'error' => $this->_('Requested image dimensions exceed the maximum allowed pixel limit.'),
			];
		}

		$needsResize = false;

		if ($rotate !== 0 || $flip !== '') {
			$needsResize = true;
		} elseif ($reqWidth > 0) {
			$maxLogicalWidth = self::readImgWidth($workingImage, $hidpi);
			if ($reqWidth < $maxLogicalWidth) {
				$needsResize = true;
			}
		} elseif ($reqHeight > 0) {
			$maxLogicalHeight = self::readImgHeight($workingImage, $hidpi);
			if ($reqHeight < $maxLogicalHeight) {
				$needsResize = true;
			}
		}

		if ($needsResize) {
			$suffixes = ['is'];
			if ($cropSuffix !== null) {
				$suffixes[] = $cropSuffix;
			}
			$options = [
				'cleanFilename' => true,
				'suffix' => $suffixes,
				'hidpi' => $hidpi,
				'webpAdd' => false,
				'delayed' => false,
			];
			if ($rotate !== 0) {
				$options['rotate'] = $rotate;
			}
			if ($flip !== '') {
				$options['flip'] = $flip;
			}
			if ($physW > 0 && $physH > 0 && !empty($payload['forceDimensions'])) {
				$resized = $workingImage->size($physW, $physH, $options);
			} elseif ($physW > 0) {
				$resized = $workingImage->width($physW, $options);
			} elseif ($physH > 0) {
				$resized = $workingImage->height($physH, $options);
			} else {
				$targetW = $srcW;
				$resized = $workingImage->width($targetW, $options);
			}
		} else {
			$resized = $workingImage;
		}

		if (!$resized instanceof Pageimage) {
			$resized = $workingImage;
		}

		$outWidth = self::readImgWidth($resized, $hidpi);
		$outHeight = self::readImgHeight($resized, $hidpi);
		$imgCfg = $this->getImageConfig();

		return [
			'ok' => true,
			'src' => (string) $resized->url(),
			'originalSrc' => $originalUrl,
			'name' => $originalBasename,
			'width' => $outWidth,
			'height' => $outHeight,
			'pageId' => $ownerPageId,
			'hidpi' => $hidpi,
			'nosize' => (bool) $imgCfg['noSizeAttrs'],
		];
	}

	/**
	 * Upload raster image file(s) into the target `FieldtypeImage` field on the host `Page`
	 * (or delegate to `MediaGateway` when a sibling `mediaToken` is provided).
	 *
	 * @param array<string, mixed> $envelope
	 * @param array<string, mixed> $payload
	 * @param array<string, mixed>|null $uploadedFiles
	 * @return array<string, mixed>
	 */
	private function executeUpload(
		array $envelope,
		array $payload,
		User $user,
		?array $uploadedFiles = null,
	): array {
		$mediaToken = is_scalar($payload['mediaToken'] ?? null) ? trim((string) $payload['mediaToken']) : '';
		if ($mediaToken !== '') {
			$delegatedPayload = [
				'mediaToken' => $mediaToken,
				'action' => 'upload',
				'_requestMethod' => 'POST',
			];
			$mediaRes = React::instance($this)->media()->handleAction(
				$delegatedPayload,
				false,
				$user,
				$uploadedFiles,
			);
			if (empty($mediaRes['ok'])) {
				return $mediaRes;
			}
			$uploadedList = isset($mediaRes['items']) && is_array($mediaRes['items'])
				? $mediaRes['items']
				: (isset($mediaRes['uploaded']) && is_array($mediaRes['uploaded'])
					? $mediaRes['uploaded']
					: (isset($mediaRes['files']) && is_array($mediaRes['files']) ? array_slice($mediaRes['files'], -1) : []));
			$normalizedItems = [];
			foreach ($uploadedList as $uItem) {
				if (!is_array($uItem)) {
					continue;
				}
				$rawUrl = (string) ($uItem['url'] ?? '');
				$cleanUrl = (string) preg_replace('/[?&]nc=\d+$/', '', $rawUrl);
				$normalizedItems[] = [
					'pageId' => 0,
					'mediaToken' => $mediaToken,
					'field' => is_scalar($payload['fieldName'] ?? null) ? (string) $payload['fieldName'] : '',
					'basename' => (string) ($uItem['basename'] ?? $uItem['name'] ?? ''),
					'url' => $cleanUrl !== '' ? $cleanUrl : $rawUrl,
					'thumbUrl' => (string) ($uItem['thumbUrl'] ?? $rawUrl),
					'width' => (int) ($uItem['width'] ?? 0),
					'height' => (int) ($uItem['height'] ?? 0),
					'description' => (string) ($uItem['description'] ?? ''),
					'filesizeStr' => (string) ($uItem['filesizeStr'] ?? ''),
				];
			}

			return [
				'ok' => true,
				'uploaded' => $normalizedItems,
			];
		}

		$targetPageId = self::numericInt(
			$payload['pageId'] ?? null,
			self::numericInt($envelope['pageId'] ?? $envelope['editPageId'] ?? null)
		);
		if ($targetPageId <= 0) {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('No target page available for image upload.'),
			];
		}

		$page = $this->wire()->pages->get($targetPageId);
		if (!$page instanceof Page || $page instanceof NullPage || (int) $page->id <= 0 || !$this->isSafeUploadTargetPage($page)) {
			return [
				'ok' => false,
				'status' => 404,
				'error' => $this->_('Target page not found.'),
			];
		}

		$wasFormatted = $page->of();
		$page->of(false);

		try {
			$configuredFields = $this->normalizeFieldNames($envelope['imageFields'] ?? []);
			$rawFieldName = $payload['fieldName'] ?? $envelope['uploadFieldName'] ?? '';
			$requestedField = is_scalar($rawFieldName) ? trim((string) $rawFieldName) : '';

			$imageField = $this->resolveUploadImageField($page, $configuredFields, $requestedField, $user);
			if (!$imageField instanceof Field) {
				return [
					'ok' => false,
					'status' => 403,
					'error' => $this->_('No editable image field is available on this page.'),
				];
			}

			$filesBag = $uploadedFiles ?? $_FILES;
			if ($filesBag === []) {
				return [
					'ok' => false,
					'status' => 400,
					'error' => $this->_('No image file was received.'),
				];
			}

			$uploadKey = '';
			foreach (['files', 'file', (string) $imageField->name] as $candidateKey) {
				if ($candidateKey !== '' && isset($filesBag[$candidateKey]) && is_array($filesBag[$candidateKey])) {
					$uploadKey = $candidateKey;
					break;
				}
			}
			if ($uploadKey === '') {
				foreach ($filesBag as $k => $v) {
					if (is_string($k) && $k !== '' && is_array($v)) {
						$uploadKey = $k;
						break;
					}
				}
			}
			if ($uploadKey === '') {
				return [
					'ok' => false,
					'status' => 400,
					'error' => $this->_('No valid image file was received.'),
				];
			}

			$fieldInputfield = $imageField->getInputfield($page);
			$allowedExts = self::UPLOAD_IMAGE_EXTENSIONS;
			if ($fieldInputfield instanceof InputfieldFile) {
				$fieldExts = React::instance($this)->media()->resolveAllowedExtensions($fieldInputfield, [], true);
				if ($fieldExts !== []) {
					$intersected = array_values(array_intersect($fieldExts, self::UPLOAD_IMAGE_EXTENSIONS));
					if ($intersected === []) {
						return [
							'ok' => false,
							'status' => 422,
							'error' => $this->_('No compatible raster image extensions are enabled on this field.'),
						];
					}
					$allowedExts = $intersected;
				}
			}

			$maxFiles = max(0, (int) ($imageField->get('maxFiles') ?? 0));
			$overwrite = (bool) ($imageField->get('overwrite') ?? false);
			$maxFilesize = max(0, (int) ($imageField->get('maxFilesize') ?? 0));

			/** @var Pageimages|mixed $existingCollection */
			$existingCollection = $page->getUnformatted($imageField->name);
			if (!$existingCollection instanceof Pageimages) {
				return [
					'ok' => false,
					'status' => 400,
					'error' => $this->_('Target field does not hold an image collection.'),
				];
			}

			if ($maxFiles > 0 && $existingCollection->count() >= $maxFiles) {
				$hasMatchingOverwrite = $overwrite
					&& ($maxFiles === 1 || $this->incomingMatchesExistingImage($filesBag[$uploadKey], $existingCollection));
				if (!$hasMatchingOverwrite) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => $this->_('The image field on this page has reached its maximum file limit.'),
					];
				}
			}

			$tempDir = $this->wire()->files->tempDir('rw-tiptap-upload-' . (int) $user->id . '-' . bin2hex(random_bytes(4)));
			$tempPath = (string) $tempDir->get();
			$sanitizer = $this->wire()->sanitizer;

			$savedGlobalFiles = $_FILES;
			$_FILES = [$uploadKey => $filesBag[$uploadKey]];

			try {
				$uploadedNames = [];
				$uploadErrors = [];
				$remaining = $maxFiles === 1
					? 1
					: (($maxFiles > 0 && !$overwrite) ? max(1, $maxFiles - $existingCollection->count()) : 0);

				if ($uploadedFiles !== null && PHP_SAPI === 'cli' && is_array($_FILES[$uploadKey])) {
					$cliEntries = self::normalizeCliFileEntries($_FILES[$uploadKey]);
					if ($remaining > 0 && count($cliEntries) > $remaining) {
						$cliEntries = array_slice($cliEntries, 0, $remaining);
					}
					foreach ($cliEntries as $idx => $entry) {
						// WireUpload deletes tmp_name on move; stage a copy inside $tempPath first so caller fixture survives
						$srcTmp = (string) ($entry['tmp_name'] ?? '');
						if ($srcTmp === '' || !is_file($srcTmp)) {
							continue;
						}
						$stagedCopy = rtrim($tempPath, '/') . '/_cli_stage_' . $idx . '_' . basename((string) ($entry['name'] ?? 'file'));
						$this->wire()->files->copy($srcTmp, $stagedCopy);
						$slotKey = '_rw_tiptap_cli_ul_' . $idx;
						$_FILES[$slotKey] = array_merge($entry, [
							'tmp_name' => $stagedCopy,
							'ajax' => true,
						]);
						$ul = new WireUpload($slotKey);
						$this->wire($ul);
						$ul->setValidExtensions($allowedExts);
						$ul->setDestinationPath($tempPath);
						$ul->setOverwrite(false);
						$ul->setLowercase(true);
						if ($maxFilesize > 0) {
							$ul->setMaxFileSize($maxFilesize);
						}
						foreach ($ul->execute() as $savedName) {
							$uploadedNames[] = $savedName;
						}
						foreach ($ul->getErrors() as $err) {
							$uploadErrors[] = (string) $err;
						}
						unset($_FILES[$slotKey]);
						if (is_file($stagedCopy)) {
							$this->wire()->files->unlink($stagedCopy);
						}
					}
				} else {
					$uploader = new WireUpload($uploadKey);
					$this->wire($uploader);
					$uploader->setValidExtensions($allowedExts);
					$uploader->setDestinationPath($tempPath);
					$uploader->setOverwrite(false);
					$uploader->setLowercase(true);
					if ($remaining > 0) {
						$uploader->setMaxFiles($remaining);
					}
					if ($maxFilesize > 0) {
						$uploader->setMaxFileSize($maxFilesize);
					}
					$uploadedNames = $uploader->execute();
					$uploadErrors = $uploader->getErrors();
				}

				if (!is_array($uploadedNames) || $uploadedNames === []) {
					$errMsg = is_array($uploadErrors) && $uploadErrors !== []
						? implode(' ', array_map('strval', $uploadErrors))
						: $this->_('Image upload failed validation.');

					return [
						'ok' => false,
						'status' => 422,
						'error' => $errMsg,
					];
				}

				$realTempDir = realpath($tempPath);
				if (!is_string($realTempDir)) {
					return [
						'ok' => false,
						'status' => 500,
						'error' => $this->_('Temporary upload directory is unavailable.'),
					];
				}
				$basePrefix = rtrim($realTempDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

				$fileValidator = React::instance($this)->media()->fileValidator();
				$mediaGateway = React::instance($this)->media();
				$allowSvg = in_array('svg', $allowedExts, true);
				$fieldEnvelope = [
					'minWidth' => (int) ($imageField->get('minWidth') ?? 0),
					'minHeight' => (int) ($imageField->get('minHeight') ?? 0),
					'maxWidth' => (int) ($imageField->get('maxWidth') ?? 0),
					'maxHeight' => (int) ($imageField->get('maxHeight') ?? 0),
					'maxReject' => (bool) ($imageField->get('maxReject') ?? false),
					'dimensionsByAspectRatio' => (bool) ($imageField->get('dimensionsByAspectRatio') ?? false),
				];
				$addedImages = [];
				$backedUpByBasename = [];
				$backupDir = rtrim($tempPath, '/\\') . '/_backup';
				foreach ($uploadedNames as $rawUploadedName) {
					$safeBase = basename((string) $rawUploadedName);
					$candidatePath = $tempPath . $safeBase;
					if ($safeBase === '' || is_link($candidatePath) || !is_file($candidatePath)) {
						continue;
					}
					$realCandidate = realpath($candidatePath);
					if (!is_string($realCandidate) || !str_starts_with($realCandidate, $basePrefix)) {
						continue;
					}

					$ext = strtolower((string) pathinfo($realCandidate, PATHINFO_EXTENSION));
					$validatorErr = $fileValidator->validate($realCandidate, $ext, true, $allowSvg);
					if ($validatorErr !== null) {
						self::rollbackAddedImages($existingCollection, $addedImages, array_values($backedUpByBasename), $page, (string) $imageField->name);

						return [
							'ok' => false,
							'status' => 422,
							'error' => $validatorErr,
						];
					}

					$isValid = $sanitizer->validateFile($realCandidate, ['pagefile' => null]);
					if ($isValid === false) {
						self::rollbackAddedImages($existingCollection, $addedImages, array_values($backedUpByBasename), $page, (string) $imageField->name);

						return [
							'ok' => false,
							'status' => 422,
							'error' => $this->_('Uploaded image was rejected by security validation.'),
						];
					}

					$incomingBase = basename($realCandidate);
					$lowerIncoming = strtolower($incomingBase);
					$existingSame = $existingCollection->get($incomingBase);
					if (
						$maxFiles > 1
						&& !($overwrite && $existingSame instanceof Pageimage)
						&& $existingCollection->count() >= $maxFiles
					) {
						self::rollbackAddedImages($existingCollection, $addedImages, array_values($backedUpByBasename), $page, (string) $imageField->name);

						return [
							'ok' => false,
							'status' => 422,
							'error' => $this->_('The image field on this page has reached its maximum file limit.'),
						];
					}

					if ($maxFiles === 1 && $overwrite && $existingCollection->count() > 0 && $backedUpByBasename === []) {
						if (!is_dir($backupDir)) {
							$this->wire()->files->mkdir($backupDir, true);
						}
						foreach (iterator_to_array($existingCollection) as $existingItem) {
							if (!$existingItem instanceof Pageimage) {
								continue;
							}
							$lowerExisting = strtolower((string) $existingItem->basename);
							if (!isset($backedUpByBasename[$lowerExisting])) {
								$snap = $this->snapshotExistingImageForRollback($existingItem, $backupDir);
								if ($snap === null && (string) $existingItem->filename() !== '' && is_file((string) $existingItem->filename())) {
									self::rollbackAddedImages($existingCollection, $addedImages, array_values($backedUpByBasename), $page, (string) $imageField->name);

									return [
										'ok' => false,
										'status' => 500,
										'error' => $this->_('Uploaded image could not be saved to the page field.'),
									];
								}
								if ($snap !== null) {
									$backedUpByBasename[$lowerExisting] = $snap;
								}
							}
							$existingItem->removeVariations();
						}
						$existingCollection->removeAll();
						$page->trackChange($imageField->name);
						$existingCollection->hookPageSave();
					} elseif ($overwrite && $existingSame instanceof Pageimage && !isset($backedUpByBasename[$lowerIncoming])) {
						if (!is_dir($backupDir)) {
							$this->wire()->files->mkdir($backupDir, true);
						}
						$snap = $this->snapshotExistingImageForRollback($existingSame, $backupDir);
						if ($snap === null && (string) $existingSame->filename() !== '' && is_file((string) $existingSame->filename())) {
							self::rollbackAddedImages($existingCollection, $addedImages, array_values($backedUpByBasename), $page, (string) $imageField->name);

							return [
								'ok' => false,
								'status' => 500,
								'error' => $this->_('Uploaded image could not be saved to the page field.'),
							];
						}
						if ($snap !== null) {
							$backedUpByBasename[$lowerIncoming] = $snap;
						}
						$existingSame->removeVariations();
						$existingCollection->remove($existingSame);
						$page->trackChange($imageField->name);
						$existingCollection->hookPageSave();
					}

					try {
						$existingCollection->add($realCandidate);
						$added = $existingCollection->get($incomingBase);
						if (!$added instanceof Pageimage) {
							$added = $existingCollection->last();
						}
						if ($added instanceof Pageimage) {
							$addedImages[] = $added;
							$mediaGateway->validateAndConstrainUploadedImage(
								$added,
								$fieldEnvelope,
								$fieldInputfield instanceof InputfieldFile ? $fieldInputfield : null,
							);
							$added->removeVariations();
						}
					} catch (\Throwable $e) {
						self::rollbackAddedImages($existingCollection, $addedImages, array_values($backedUpByBasename), $page, (string) $imageField->name);
						$this->wire()->log->error('React Tiptap upload attach failed: ' . $e->getMessage());
						$isClientValidation = $e instanceof WireException
							&& !$e instanceof \ProcessWire\WireDatabaseException
							&& !$e instanceof \ProcessWire\WireDatabaseQueryException
							&& !$e instanceof \ProcessWire\WireFilesException;

						return [
							'ok' => false,
							'status' => 422,
							'error' => $isClientValidation
								? $e->getMessage()
								: $this->_('Uploaded image could not be saved to the page field.'),
						];
					}
					if ($maxFiles === 1) {
						break;
					}
				}

				if ($addedImages !== []) {
					// Re-assert outputFormatting off before saveField in case any Pagefile::install hook toggled it
					$page->of(false);
					try {
						$page->save($imageField->name);
					} catch (\Throwable $e) {
						self::rollbackAddedImages($existingCollection, $addedImages, array_values($backedUpByBasename), $page, (string) $imageField->name);
						$this->wire()->log->error('React Tiptap upload save failed: ' . $e->getMessage());

						return [
							'ok' => false,
							'status' => 422,
							'error' => $this->_('Uploaded image could not be saved to the page field.'),
						];
					}
				}

				$fieldLabel = (string) ($imageField->getLabel() ?: $imageField->name);
				$serializedUploaded = [];
				foreach ($addedImages as $img) {
					$serializedUploaded[] = $this->serializePickerImageItem(
						$img,
						(int) $page->id,
						(string) $imageField->name,
						$fieldLabel,
						null,
					);
				}

				return [
					'ok' => true,
					'pageId' => (int) $page->id,
					'fieldName' => (string) $imageField->name,
					'uploaded' => $serializedUploaded,
				];
			} finally {
				$_FILES = $savedGlobalFiles;
				$tempDir->remove();
			}
		} finally {
			$page->of($wasFormatted);
		}
	}

	/**
	 * @return list<array{url: string, basename: string, label: string, fieldLabel: string, ext: string, filesizeStr: string, description: string, pageId: int}>
	 */
	private function collectPageFiles(Page $page, string $prefixLabel, int $level = 0): array
	{
		return $this->assetCatalog()->collectPageFiles($page, $prefixLabel, $level);
	}

	/**
	 * @param list<string> $skipFields
	 * @return list<array<string, mixed>>
	 */
	private function collectPageImages(Page $page, array $skipFields, ?Language $lang, string $prefixLabel = '', int $level = 0): array
	{
		return $this->assetCatalog()->collectPageImages($page, $skipFields, $lang, $prefixLabel, $level);
	}

	private function findOriginalPageimageOnPage(Page $page, string $rawFileOrSrc, int $depth = 0): ?Pageimage
	{
		return $this->assetCatalog()->findOriginalPageimageOnPage(
			$page,
			$rawFileOrSrc,
			$this->getImageConfig()['skipFields'],
			$depth,
		);
	}

	private static function findPageimageInCollection(Pagefiles $collection, string $rawFileOrSrc): ?Pageimage
	{
		return TiptapAssetCatalog::findPageimageInCollection($collection, $rawFileOrSrc);
	}

	/**
	 * @return array{url: string, basename: string, label: string, fieldLabel: string, ext: string, filesizeStr: string, description: string, pageId: int}
	 */
	private function serializeLinkFileItem(Pagefile $pf, string $fieldLabel): array
	{
		return $this->assetCatalog()->serializeLinkFileItem($pf, $fieldLabel);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializePickerImageItem(
		Pageimage $img,
		int $pageId,
		string $fieldName,
		string $fieldLabel,
		?Language $lang,
	): array {
		return $this->assetCatalog()->serializePickerImageItem($img, $pageId, $fieldName, $fieldLabel, $lang);
	}

	private function resolveViewablePageTitle(Page $page, User $user, ?Language $lang = null): string
	{
		return $this->assetCatalog()->resolveViewablePageTitle($page, $user, $lang);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializePagePickerItem(
		Page $page,
		?Language $lang,
		string $fromUrl,
		int $urlType,
	): array {
		return $this->assetCatalog()->serializePagePickerItem($page, $lang, $fromUrl, $urlType);
	}

	private function resolveLocalizedPageUrl(Page $page, ?Language $lang): string
	{
		return $this->assetCatalog()->resolveLocalizedPageUrl($page, $lang);
	}

	/**
	 * Compute relative URL matching `ProcessPageEditLink.js` `absoluteToRelativePath()`.
	 */
	public static function computeRelativePageUrl(string $fromUrl, string $toUrl, bool $sameBranchOnly): string
	{
		return TiptapAssetCatalog::computeRelativePageUrl($fromUrl, $toUrl, $sameBranchOnly);
	}

	private function canReadPageInPicker(Page $page, User $user): bool
	{
		return $this->assetCatalog()->canReadPageInPicker($page, $user);
	}

	private function canReadPageAssets(Page $page, User $user): bool
	{
		return $this->assetCatalog()->canReadPageAssets($page, $user);
	}

	/**
	 * Ensure an upload target page (and its Repeater master, if applicable) is neither trashed nor inside the admin tree.
	 */
	private function isSafeUploadTargetPage(Page $page): bool
	{
		return $this->assetCatalog()->isSafeUploadTargetPage($page);
	}

	/**
	 * Verify whether `$user` may create `-is` variations from `$imagePage`.
	 */
	private function canCreateImageVariation(Page $imagePage, User $user): bool
	{
		return $this->assetCatalog()->canCreateImageVariation($imagePage, $user);
	}

	/**
	 * @return list<string>
	 */
	private function normalizeFieldNames(mixed $raw): array
	{
		return $this->assetCatalog()->normalizeFieldNames($raw);
	}

	/**
	 * @param array<string, mixed> $raw
	 * @return list<array{name: string, type: string, tmp_name: string, error: int, size: int}>
	 */
	private static function normalizeCliFileEntries(array $raw): array
	{
		return TiptapAssetCatalog::normalizeCliFileEntries($raw);
	}

	/**
	 * Determine whether incoming uploaded file entry matches an existing `Pageimage` basename in `$collection`.
	 *
	 * @param array<string, mixed> $fileEntry
	 */
	private function incomingMatchesExistingImage(array $fileEntry, Pageimages $collection): bool
	{
		return $this->assetCatalog()->incomingMatchesExistingImage($fileEntry, $collection);
	}

	/**
	 * Snapshot an existing `Pageimage` file and metadata before an overwrite upload.
	 *
	 * @return array{path: string, description: string, langDescriptions: list<array{0: Language, 1: string}>, tags: string, focus: string, filedata: array<string|int, mixed>}|null
	 */
	private function snapshotExistingImageForRollback(Pageimage $existingItem, string $backupDir): ?array
	{
		return $this->assetCatalog()->snapshotExistingImageForRollback($existingItem, $backupDir);
	}

	/**
	 * Remove any already-copied `Pageimage` files and generated variations from disk and restore backed-up prior files.
	 *
	 * @param list<Pageimage> $addedImages
	 * @param list<array{path: string, description: string, langDescriptions?: list<array{0: Language, 1: string}>, tags: string, focus: string, filedata?: array<string|int, mixed>}> $backedUpExisting
	 */
	private static function rollbackAddedImages(
		Pagefiles $collection,
		array $addedImages,
		array $backedUpExisting = [],
		?Page $page = null,
		string $fieldName = '',
	): void {
		TiptapAssetCatalog::rollbackAddedImages($collection, $addedImages, $backedUpExisting, $page, $fieldName);
	}

	/**
	 * Browse items from the optional registered `MediaLibraryProviderInterface`.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function executeLibraryBrowse(array $payload, User $user): array
	{
		$provider = React::instance($this)->mediaLibrary();
		if ($provider === null) {
			return [
				'ok' => false,
				'status' => 404,
				'error' => $this->_('Media library provider is not available.'),
			];
		}

		$params = [
			'q' => is_scalar($payload['q'] ?? null) ? trim((string) $payload['q']) : '',
			'kind' => is_scalar($payload['kind'] ?? null) ? strtolower(trim((string) $payload['kind'])) : '',
			'folder' => is_scalar($payload['folder'] ?? null) ? trim((string) $payload['folder']) : '',
			'page' => max(1, self::numericInt($payload['page'] ?? null, 1)),
			'limit' => max(1, min(100, self::numericInt($payload['limit'] ?? null, 24))),
		];

		$result = $provider->browse($params, $user);

		return [
			'ok' => true,
			'items' => is_array($result['items'] ?? null) ? $result['items'] : [],
			'folders' => is_array($result['folders'] ?? null) ? $result['folders'] : [],
			'total' => (int) ($result['total'] ?? 0),
			'hasMore' => !empty($result['hasMore']),
			'supportsEmbeds' => $provider->supportsEmbeds(),
		];
	}

	/**
	 * Resolve a single item from the optional registered `MediaLibraryProviderInterface`.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function executeLibraryResolve(array $payload, User $user): array
	{
		$provider = React::instance($this)->mediaLibrary();
		if ($provider === null) {
			return [
				'ok' => false,
				'status' => 404,
				'error' => $this->_('Media library provider is not available.'),
			];
		}

		$id = is_scalar($payload['id'] ?? null) ? trim((string) $payload['id']) : '';
		if ($id === '') {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('Missing media library item identifier.'),
			];
		}

		$item = $provider->resolve($id, $user);
		if ($item === null) {
			return [
				'ok' => false,
				'status' => 404,
				'error' => $this->_('Media library item not found.'),
			];
		}

		unset($item['localPath']);

		return [
			'ok' => true,
			'item' => $item,
		];
	}

	/**
	 * Upload a validated image directly into the registered `MediaLibraryProviderInterface`.
	 *
	 * @param array<string, mixed> $payload
	 * @param array<string, mixed>|null $uploadedFiles
	 * @return array<string, mixed>
	 */
	private function executeLibraryUpload(array $payload, User $user, ?array $uploadedFiles = null): array
	{
		$provider = React::instance($this)->mediaLibrary();
		if ($provider === null) {
			return [
				'ok' => false,
				'status' => 404,
				'error' => $this->_('Media library provider is not available.'),
			];
		}

		$filesBag = $uploadedFiles ?? $_FILES;
		$uploadKey = '';
		$uploadEntry = null;
		foreach (['files', 'file', 'image'] as $cand) {
			if (isset($filesBag[$cand]) && is_array($filesBag[$cand])) {
				$uploadKey = $cand;
				$uploadEntry = $filesBag[$cand];
				break;
			}
		}
		if ($uploadKey === '' || $uploadEntry === null) {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('No uploaded files received.'),
			];
		}

		$tempDir = $this->wire()->files->tempDir('rw-tiptap-lib-ul-' . (int) $user->id . '-' . bin2hex(random_bytes(4)));
		$tempPath = (string) $tempDir->get();
		$sanitizer = $this->wire()->sanitizer;
		$savedGlobalFiles = $_FILES;
		$_FILES = [$uploadKey => $uploadEntry];

		try {
			$uploadedNames = [];
			$uploadErrors = [];
			if ($uploadedFiles !== null && PHP_SAPI === 'cli') {
				$cliEntries = self::normalizeCliFileEntries($uploadEntry);
				foreach ($cliEntries as $idx => $entry) {
					$srcTmp = (string) ($entry['tmp_name'] ?? '');
					if ($srcTmp === '' || !is_file($srcTmp)) {
						continue;
					}
					$stagedCopy = rtrim($tempPath, '/') . '/_cli_lib_' . $idx . '_' . basename((string) ($entry['name'] ?? 'file'));
					$this->wire()->files->copy($srcTmp, $stagedCopy);
					$slotKey = '_rw_tiptap_lib_cli_' . $idx;
					$_FILES[$slotKey] = array_merge($entry, [
						'tmp_name' => $stagedCopy,
						'ajax' => true,
					]);
					$ul = new WireUpload($slotKey);
					$this->wire($ul);
					$ul->setValidExtensions(self::UPLOAD_IMAGE_EXTENSIONS);
					$ul->setDestinationPath($tempPath);
					$ul->setOverwrite(false);
					$ul->setLowercase(true);
					foreach ($ul->execute() as $savedName) {
						$uploadedNames[] = $savedName;
					}
					foreach ($ul->getErrors() as $err) {
						$uploadErrors[] = (string) $err;
					}
					unset($_FILES[$slotKey]);
					if (is_file($stagedCopy)) {
						$this->wire()->files->unlink($stagedCopy);
					}
				}
			} else {
				$uploader = new WireUpload($uploadKey);
				$this->wire($uploader);
				$uploader->setValidExtensions(self::UPLOAD_IMAGE_EXTENSIONS);
				$uploader->setDestinationPath($tempPath);
				$uploader->setOverwrite(false);
				$uploader->setLowercase(true);
				$uploadedNames = $uploader->execute();
				$uploadErrors = $uploader->getErrors();
			}

			if (!is_array($uploadedNames) || $uploadedNames === []) {
				$errMsg = is_array($uploadErrors) && $uploadErrors !== []
					? implode(' ', array_map('strval', $uploadErrors))
					: $this->_('Image upload failed validation.');

				return [
					'ok' => false,
					'status' => 422,
					'error' => $errMsg,
				];
			}

			$realTempDir = realpath($tempPath);
			if (!is_string($realTempDir)) {
				return [
					'ok' => false,
					'status' => 500,
					'error' => $this->_('Temporary upload directory is unavailable.'),
				];
			}
			$basePrefix = rtrim($realTempDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
			$fileValidator = React::instance($this)->media()->fileValidator();
			$context = [
				'folder' => is_scalar($payload['folder'] ?? null) ? trim((string) $payload['folder']) : '',
				'source' => 'tiptap',
			];
			$uploadedItems = [];

			foreach ($uploadedNames as $rawUploadedName) {
				$safeBase = basename((string) $rawUploadedName);
				$candidatePath = $tempPath . $safeBase;
				if ($safeBase === '' || is_link($candidatePath) || !is_file($candidatePath)) {
					continue;
				}
				$realCandidate = realpath($candidatePath);
				if (!is_string($realCandidate) || !str_starts_with($realCandidate, $basePrefix)) {
					continue;
				}

				$ext = strtolower((string) pathinfo($realCandidate, PATHINFO_EXTENSION));
				$validatorErr = $fileValidator->validate($realCandidate, $ext, true, false);
				if ($validatorErr !== null) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => $validatorErr,
					];
				}
				if ($sanitizer->validateFile($realCandidate, ['pagefile' => null]) === false) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => $this->_('Uploaded image was rejected by security validation.'),
					];
				}

				$finfo = new \finfo(FILEINFO_MIME_TYPE);
				$detectedMime = (string) ($finfo->file($realCandidate) ?: 'application/octet-stream');
				$uploadedItem = $provider->upload([
					'path' => $realCandidate,
					'name' => $safeBase,
					'mimeType' => $detectedMime,
					'size' => (int) (@filesize($realCandidate) ?: 0),
				], $context, $user);
				unset($uploadedItem['localPath']);
				$uploadedItems[] = $uploadedItem;
			}

			return [
				'ok' => true,
				'uploaded' => $uploadedItems,
			];
		} catch (\Throwable $e) {
			$isSafeWireError = $e instanceof WireException
				&& !$e instanceof \ProcessWire\WireDatabaseException
				&& !$e instanceof \ProcessWire\WireDatabaseQueryException
				&& !$e instanceof \ProcessWire\WireFilesException;

			return [
				'ok' => false,
				'status' => 422,
				'error' => ($isSafeWireError || $this->wire()->config->debug) ? $e->getMessage() : $this->_('Image upload failed validation.'),
			];
		} finally {
			$_FILES = $savedGlobalFiles;
			$tempDir->remove();
		}
	}

	/**
	 * Safely parse a numeric scalar to int without coercing non-empty arrays to `1`.
	 */
	private static function numericInt(mixed $value, int $default = 0): int
	{
		return is_numeric($value) ? (int) $value : $default;
	}
}
