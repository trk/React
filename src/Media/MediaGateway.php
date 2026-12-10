<?php

declare(strict_types=1);

namespace Totoglu\React\Media;

use ProcessWire\Field;
use ProcessWire\FieldtypeFile;
use ProcessWire\ImageSizer;
use ProcessWire\Inputfield;
use ProcessWire\InputfieldFile;
use ProcessWire\InputfieldImage;
use ProcessWire\Language;
use ProcessWire\NullPage;
use ProcessWire\Page;
use ProcessWire\Pagefile;
use ProcessWire\Pagefiles;
use ProcessWire\Pageimage;
use ProcessWire\Pageimages;
use ProcessWire\React;
use ProcessWire\Sanitizer;
use ProcessWire\Template;
use ProcessWire\User;
use ProcessWire\Wire;
use ProcessWire\WireDatabaseException;
use ProcessWire\WireDatabaseQueryException;
use ProcessWire\WireException;
use ProcessWire\WireFilesException;
use ProcessWire\WirePageEditor;
use ProcessWire\WireUpload;
use Totoglu\React\Security\AccessGuard;
use Totoglu\React\Security\SignedTokenCodec;

/**
 * MediaGateway
 *
 * Unified HMAC-signed media endpoint and serializer helper for `InputfieldReactImage`,
 * `InputfieldReactFile`, `FormSchemaSerializer`, and pluggable `MediaHostAdapterInterface` hosts.
 *
 * Supports both ProcessWire `Page` fields (`FieldtypeImage` / `FieldtypeFile`, including Repeaters
 * and custom per-file `fileSchema` fields) and registered custom entity hosts without requiring
 * any custom `Fieldtype`.
 */
final class MediaGateway extends Wire
{
	/**
	 * Registered non-page `MediaHostAdapterInterface` instances keyed by lowercase `kind()`.
	 *
	 * @var array<string, MediaHostAdapterInterface>
	 */
	private array $hostAdapters = [];

	private ?MediaLibraryProviderInterface $libraryProvider = null;

	private ?UploadedFileValidator $fileValidator = null;
	private ?MediaItemSerializer $itemSerializer = null;
	private ?MediaRollbackManager $rollbackManager = null;
	/**
	 * Maximum decoded raster pixel budget (64 megapixels) and per-axis cap to prevent decompression bombs.
	 */
	public const int MAX_RASTER_PIXELS = 64_000_000;

	public const int MAX_RASTER_AXIS = 16_384;

	/**
	 * Safe default raster image extensions when none are explicitly configured (`svg` must be opted in explicitly).
	 *
	 * @var list<string>
	 */
	public const array DEFAULT_IMAGE_EXTENSIONS = [
		'jpg',
		'jpeg',
		'png',
		'gif',
		'webp',
	];

	/**
	 * Allowed keys persisted inside the signed `mediaToken` envelope.
	 *
	 * @var list<string>
	 */
	private const ALLOWED_ENVELOPE_KEYS = [
		'kind',
		'mediaProfile',
		'isImage',
		'inputName',
		'fieldName',
		'pageId',
		'rootPageId',
		'hostPageId',
		'ownerId',
		'prefix',
		'extensions',
		'maxFiles',
		'maxFilesize',
		'maxWidth',
		'maxHeight',
		'minWidth',
		'minHeight',
		'maxReject',
		'dimensionsByAspectRatio',
		'useImageEditor',
		'noUpload',
		'overwrite',
		'noLang',
		'readOnly',
		'allowLibrary',
	];

	/**
	 * Token claim keys reserved exclusively by `SignedTokenCodec` / `MediaGateway`.
	 *
	 * @var list<string>
	 */
	private const RESERVED_TOKEN_KEYS = [
		'typ',
		'uid',
		'iat',
		'exp',
	];

	/**
	 * Actions on `/_react/media` that mutate files/sidecars on disk/database and require POST + CSRF.
	 *
	 * @var list<string>
	 */
	public const MUTATING_ACTIONS = [
		'upload',
		'replace',
		'transform',
		'inspect',
		'clone',
		'library_attach',
	];

	/**
	 * Sign a media context envelope bound to `$config->userAuthSalt` and the active user ID.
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

		$kind = strtolower(trim((string) ($config['kind'] ?? '')));
		if (
			$kind !== ''
			&& $kind !== 'page'
			&& $kind !== PageLinkMediaHostAdapter::KIND
			&& $this->hasHostAdapter($kind)
		) {
			foreach ($config as $extKey => $extVal) {
				if (
					!is_string($extKey)
					|| $extKey === ''
					|| in_array($extKey, self::ALLOWED_ENVELOPE_KEYS, true)
					|| in_array($extKey, self::RESERVED_TOKEN_KEYS, true)
				) {
					continue;
				}
				if (is_scalar($extVal) || $extVal === null) {
					$envelope[$extKey] = $extVal;
				}
			}
		}

		$resolvedUid = $userId ?? (int) $this->wire()->user->id;
		$envelope['typ'] = 'media';
		$envelope['uid'] = $resolvedUid;

		return React::instance($this)->tokenCodec()->encode($envelope, 'media');
	}

	/**
	 * Verify a signed `mediaToken` and return the decoded envelope, or `null` if invalid/expired.
	 *
	 * @return array<string, mixed>|null
	 */
	public function verify(string $token, ?int $expectedUserId = null): ?array
	{
		$currentUid = $expectedUserId ?? (int) $this->wire()->user->id;
		$decoded = React::instance($this)->tokenCodec()->decode($token, $currentUid, SignedTokenCodec::DEFAULT_TTL, 'media');
		if (
			$decoded === null
			|| ($decoded['typ'] ?? '') !== 'media'
			|| !isset($decoded['kind'])
		) {
			return null;
		}

		return $decoded;
	}

	/**
	 * Determine whether `$hostPage` is a database-backed template `Page` (including `RepeaterPage`)
	 * rather than a virtual in-memory `Pagefiles` host object.
	 */
	public static function isPhysicalPageHost(mixed $hostPage): bool
	{
		return $hostPage instanceof Page
			&& !$hostPage instanceof NullPage
			&& (int) $hostPage->id > 0
			&& $hostPage->template instanceof Template
			&& (int) $hostPage->template->id > 0;
	}

	/**
	 * Resolve disk/URL metadata for a selected link-field media filename on `$hostPage`.
	 *
	 * @return array{
	 *   name: string,
	 *   url: string,
	 *   ext: string,
	 *   size: int,
	 *   width: int,
	 *   height: int
	 * }|null
	 */
	public function resolveLinkSelectedMedia(mixed $hostPage, string $fieldName, string $filename): ?array
	{
		$rawName = trim($filename);
		if ($rawName === '' || str_contains($rawName, '/') || str_contains($rawName, '\\')) {
			return null;
		}
		$bn = basename($rawName);
		if ($bn === '' || $bn === '.' || $bn === '..') {
			return null;
		}

		$resolvedHost = $hostPage;
		if (!$resolvedHost instanceof Page || (int) $resolvedHost->id <= 0) {
			$proc = $this->wire()->process;
			if ($proc instanceof WirePageEditor) {
				try {
					$cand = $proc->getPage();
					if ($cand instanceof Page && $cand->id > 0) {
						$resolvedHost = $cand;
					}
				} catch (\Throwable) {
					$resolvedHost = null;
				}
			}
		}

		$diskDir = '';
		$urlDir = '';
		if ($resolvedHost instanceof Page && !$resolvedHost instanceof NullPage && !self::isPhysicalPageHost($resolvedHost)) {
			$diskDir = rtrim($resolvedHost->filesManager()->path(), '/') . '/';
			$urlDir = rtrim($resolvedHost->filesManager()->url(), '/') . '/';
		} elseif (self::isPhysicalPageHost($resolvedHost) && $resolvedHost instanceof Page) {
			$cleanField = (string) preg_replace('/_repeater\d+$/', '', trim($fieldName));
			if ($cleanField === '') {
				return null;
			}
			$diskDir = PageLinkMediaHostAdapter::directoryPathFor($resolvedHost, $cleanField);
			$urlDir = PageLinkMediaHostAdapter::directoryUrlFor($resolvedHost, $cleanField);
		}

		$diskFile = $diskDir . $bn;
		$realDir = $diskDir !== '' && !is_link(rtrim($diskDir, '/\\')) ? realpath($diskDir) : false;
		$realFile = is_string($realDir) && !is_link($diskFile) && is_file($diskFile) ? realpath($diskFile) : false;
		if (
			!is_string($realDir)
			|| !is_string($realFile)
			|| !str_starts_with($realFile, rtrim($realDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
		) {
			return null;
		}

		$ext = strtolower(pathinfo($bn, PATHINFO_EXTENSION));
		$mediaUrl = $urlDir . rawurlencode($bn);
		$sizeBytes = (int) (@filesize($realFile) ?: 0);
		$width = 0;
		$height = 0;
		if ($ext !== 'svg') {
			$dims = @getimagesize($realFile);
			if (is_array($dims)) {
				$width = (int) $dims[0];
				$height = (int) $dims[1];
			}
		}

		return [
			'name' => $bn,
			'url' => $mediaUrl,
			'ext' => $ext,
			'size' => $sizeBytes,
			'width' => $width,
			'height' => $height,
		];
	}

	/**
	 * Register a custom `MediaHostAdapterInterface` for virtual or entity-backed `Pagefiles` hosts.
	 */
	public function registerHostAdapter(MediaHostAdapterInterface $adapter): void
	{
		$kind = strtolower(trim($adapter->kind()));
		if ($kind === '' || $kind === 'page') {
			return;
		}
		if ($adapter instanceof Wire) {
			$this->wire($adapter);
		}
		$this->hostAdapters[$kind] = $adapter;
	}

	/**
	 * Check whether a `MediaHostAdapterInterface` is registered for `$kind`.
	 */
	public function hasHostAdapter(string $kind): bool
	{
		return isset($this->hostAdapters[strtolower(trim($kind))]);
	}

	/**
	 * Retrieve a registered `MediaHostAdapterInterface` by `$kind`.
	 */
	public function getHostAdapter(string $kind): ?MediaHostAdapterInterface
	{
		return $this->hostAdapters[strtolower(trim($kind))] ?? null;
	}

	/**
	 * Register or clear the optional domain-agnostic `MediaLibraryProviderInterface`.
	 */
	public function registerLibraryProvider(?MediaLibraryProviderInterface $provider): void
	{
		if ($provider instanceof Wire) {
			$this->wire($provider);
		}
		$this->libraryProvider = $provider;
	}

	/**
	 * Check whether a `MediaLibraryProviderInterface` is currently registered.
	 */
	public function hasLibraryProvider(): bool
	{
		return $this->libraryProvider !== null;
	}

	/**
	 * Return the registered `MediaLibraryProviderInterface`, or `null` when none is registered.
	 */
	public function getLibraryProvider(): ?MediaLibraryProviderInterface
	{
		return $this->libraryProvider;
	}

	/**
	 * Return the shared `UploadedFileValidator` helper.
	 */
	public function fileValidator(): UploadedFileValidator
	{
		if ($this->fileValidator === null) {
			$this->fileValidator = new UploadedFileValidator();
			$this->wire($this->fileValidator);
		}

		return $this->fileValidator;
	}

	/**
	 * Extract a host owner identifier from a signed media envelope (`ownerId` or adapter-supplied `*Uuid`).
	 *
	 * @param array<string, mixed> $envelope
	 */
	public function resolveEnvelopeOwnerId(array $envelope): string
	{
		$ownerId = trim((string) ($envelope['ownerId'] ?? ''));
		if ($ownerId !== '') {
			return $ownerId;
		}

		foreach ($envelope as $key => $value) {
			if (
				is_string($key)
				&& str_ends_with($key, 'Uuid')
				&& is_string($value)
				&& trim($value) !== ''
			) {
				return trim($value);
			}
		}

		return '';
	}

	/**
	 * Build a fallback envelope for a registered non-builtin `MediaHostAdapterInterface`
	 * when no host `Inputfield` / `VirtualFileHost` is attached directly.
	 *
	 * @param array<string, mixed> $rawConfig
	 * @return array<string, mixed>|null
	 */
	public function buildCustomHostFallbackEnvelope(
		array $rawConfig,
		string $ownerId,
		string $inputName,
		bool $readOnly = false,
	): ?array {
		if ($ownerId === '') {
			return null;
		}

		$requestedKind = isset($rawConfig['hostKind']) && is_string($rawConfig['hostKind'])
			? strtolower(trim($rawConfig['hostKind']))
			: '';
		$targetKind = '';

		if (
			$requestedKind !== ''
			&& $requestedKind !== 'page'
			&& $requestedKind !== PageLinkMediaHostAdapter::KIND
			&& $this->hasHostAdapter($requestedKind)
		) {
			$targetKind = $requestedKind;
		} else {
			foreach (array_keys($this->hostAdapters) as $kind) {
				if ($kind !== PageLinkMediaHostAdapter::KIND) {
					$targetKind = $kind;
					break;
				}
			}
		}

		if ($targetKind === '') {
			return null;
		}

		$declFieldName = isset($rawConfig['fieldName']) && is_string($rawConfig['fieldName']) && trim($rawConfig['fieldName']) !== ''
			? trim($rawConfig['fieldName'])
			: $inputName;

		$envelope = [
			'kind' => $targetKind,
			'ownerId' => $ownerId,
			'fieldName' => $declFieldName,
			'inputName' => $inputName,
			'readOnly' => $readOnly,
		];

		$skipConfigKeys = [
			'types',
			'defaultType',
			'media',
			'mediaProfiles',
			'selector',
			'templates',
			'parentId',
			'typeLabels',
			'enableLabel',
			'enableAriaLabel',
			'enableTarget',
			'enableRel',
			'enableAnchor',
			'enableQuery',
			'hostKind',
			'ownerId',
			'fieldName',
			'inputName',
			'readOnly',
			'typ',
			'uid',
			'iat',
			'exp',
		];

		foreach ($rawConfig as $key => $val) {
			if (!is_string($key) || $key === '' || in_array($key, $skipConfigKeys, true)) {
				continue;
			}
			if (is_scalar($val) || $val === null) {
				$envelope[$key] = $val;
			}
		}

		return $envelope;
	}

	/**
	 * Resolve the effective `maxFiles` limit (`0` = unlimited, `1` = single asset, `> 1` = bounded collection) for a media `Inputfield`.
	 */
	public function resolveInputfieldMaxFiles(Inputfield $inputfield): int
	{
		$maxFiles = max(0, (int) ($inputfield->getSetting('maxFiles') ?? 0));
		if ($maxFiles === 0) {
			$maxItems = max(0, (int) ($inputfield->getSetting('maxItems') ?? 0));
			if ($maxItems > 0) {
				$maxFiles = $maxItems;
			} elseif ($inputfield->hasField instanceof Field) {
				$fieldMax = max(0, (int) ($inputfield->hasField->get('maxFiles') ?? 0));
				if ($fieldMax > 0) {
					$maxFiles = $fieldMax;
				}
			}
		}
		if ($maxFiles === 0 && $inputfield->getSetting('multiple') === false) {
			$maxFiles = 1;
		}

		return $maxFiles;
	}

	/**
	 * Resolve the authoritative lowercase list of allowed file extensions for an `Inputfield` and/or envelope.
	 *
	 * @param array<string, mixed> $envelope
	 * @return list<string>
	 */
	public function resolveAllowedExtensions(Inputfield $inputfield, array $envelope = [], bool $isImage = false): array
	{
		$normalize = static function (mixed $source): array {
			$tokens = [];
			if (is_array($source)) {
				foreach ($source as $item) {
					if (is_scalar($item)) {
						foreach (preg_split('/[\s,]+/', strtolower(trim((string) $item))) ?: [] as $part) {
							$clean = ltrim($part, '.');
							if ($clean !== '' && !in_array($clean, $tokens, true)) {
								$tokens[] = $clean;
							}
						}
					}
				}
			} elseif (is_string($source) && trim($source) !== '') {
				foreach (preg_split('/[\s,]+/', strtolower(trim($source))) ?: [] as $part) {
					$clean = ltrim($part, '.');
					if ($clean !== '' && !in_array($clean, $tokens, true)) {
						$tokens[] = $clean;
					}
				}
			}

			return $tokens;
		};

		$hasField = $inputfield->hasField;
		if ($hasField instanceof Field && $hasField->type instanceof FieldtypeFile) {
			try {
				$extInfo = $hasField->type->getValidFileExtensions($inputfield);
				if (is_array($extInfo) && !empty($extInfo['valid']) && is_array($extInfo['valid'])) {
					$validList = $normalize($extInfo['valid']);
					if ($validList !== []) {
						return $validList;
					}
				}
			} catch (\Throwable) {
				// Fall through to inputfield / envelope settings
			}
		}

		$fromInputfield = $normalize($inputfield->getSetting('extensions'));
		if ($fromInputfield !== []) {
			return $fromInputfield;
		}

		$fromEnvelope = $normalize($envelope['extensions'] ?? []);
		if ($fromEnvelope !== []) {
			return $fromEnvelope;
		}

		return $isImage ? self::DEFAULT_IMAGE_EXTENSIONS : [];
	}

	/**
	 * Extract a signable media context envelope from a ProcessWire `InputfieldFile` / `InputfieldImage`
	 * bound either to a `Page` or to a registered `MediaHostAdapterInterface` virtual host.
	 *
	 * @param list<string> $extensions
	 * @return array<string, mixed>|null
	 */
	public function buildEnvelopeFromInputfield(
		Inputfield $inputfield,
		bool $isImage,
		string $inputName,
		array $extensions,
		bool $readOnly = false,
	): ?array {
		$val = $inputfield->val();
		$hostPage = null;
		$dataFieldName = '';

		if ($val instanceof Pagefiles || $val instanceof Pagefile) {
			$hostPage = $val->page;
			if ($val->field !== null && (string) $val->field->name !== '') {
				$dataFieldName = (string) $val->field->name;
			}
		}

		if (!$hostPage instanceof Page) {
			$hasPage = $inputfield->hasPage;
			if ($hasPage instanceof Page) {
				$hostPage = $hasPage;
			}
		}

		if ($dataFieldName === '') {
			$hasField = $inputfield->hasField;
			if ($hasField instanceof Field) {
				$dataFieldName = (string) $hasField->name;
			} elseif (is_string($hasField) && $hasField !== '') {
				$dataFieldName = $hasField;
			} else {
				$explicitFieldName = $inputfield->get('_rwDataFieldName');
				if (is_string($explicitFieldName) && $explicitFieldName !== '') {
					$dataFieldName = $explicitFieldName;
				}
			}
		}

		$resolvedExtensions = $extensions !== []
			? $extensions
			: $this->resolveAllowedExtensions($inputfield, [], $isImage);

		$effectiveReadOnly = $readOnly;
		if (!$effectiveReadOnly) {
			$checkPage = $hostPage;
			if (!$checkPage instanceof Page || $checkPage instanceof NullPage || (int) $checkPage->id <= 0) {
				$process = $this->wire()->process;
				if ($process instanceof WirePageEditor) {
					try {
						$candidate = $process->getPage();
						if ($candidate instanceof Page && $candidate->id > 0) {
							$checkPage = $candidate;
						}
					} catch (\Throwable) {
						$checkPage = null;
					}
				}
			}
			if ($checkPage instanceof Page && !$checkPage instanceof NullPage && (int) $checkPage->id > 0) {
				$checkField = $inputfield->hasField instanceof Field ? $inputfield->hasField : null;
				if (!$checkField instanceof Field) {
					$candidateFieldName = $dataFieldName;
					if ($candidateFieldName === '' && $inputName !== '') {
						$cleanCandidate = (string) preg_replace('/_repeater\d+$/', '', $inputName);
						$candidateFieldName = $cleanCandidate !== '' ? $cleanCandidate : $inputName;
					}
					if ($candidateFieldName !== '') {
						$resolvedField = $checkPage->getField($candidateFieldName);
						if ($resolvedField instanceof Field) {
							$checkField = $resolvedField;
						}
					}
				}
				if ($checkField instanceof Field && !AccessGuard::canEditFieldByLanguage($this->wire(), $checkPage, $checkField, $this->wire()->user)) {
					$effectiveReadOnly = true;
				}
			}
		}

		$common = [
			'isImage' => $isImage,
			'inputName' => $inputName,
			'extensions' => $resolvedExtensions,
			'maxFiles' => $this->resolveInputfieldMaxFiles($inputfield),
			'maxFilesize' => (int) ($inputfield->getSetting('maxFilesize') ?? 0),
			'maxWidth' => (int) ($inputfield->getSetting('maxWidth') ?? 0),
			'maxHeight' => (int) ($inputfield->getSetting('maxHeight') ?? 0),
			'minWidth' => (int) ($inputfield->getSetting('minWidth') ?? 0),
			'minHeight' => (int) ($inputfield->getSetting('minHeight') ?? 0),
			'maxReject' => (bool) $inputfield->getSetting('maxReject'),
			'dimensionsByAspectRatio' => (bool) $inputfield->getSetting('dimensionsByAspectRatio'),
			'useImageEditor' => $isImage && ((int) ($inputfield->getSetting('useImageEditor') ?? 1) > 0),
			'noUpload' => (bool) $inputfield->getSetting('noUpload'),
			'overwrite' => (bool) $inputfield->getSetting('overwrite'),
			'noLang' => (bool) $inputfield->getSetting('noLang'),
			'readOnly' => $effectiveReadOnly,
			'allowLibrary' => (bool) ($inputfield->getSetting('allowLibrary') ?? $inputfield->hasField?->get('allowLibrary') ?? false),
		];

		// Case 1: Custom entity / virtual file host registered via `MediaHostAdapterInterface`
		foreach ($this->hostAdapters as $adapter) {
			$customEnvelope = $adapter->buildEnvelope($inputfield, $hostPage, $dataFieldName, $inputName, $common);
			if (is_array($customEnvelope) && $customEnvelope !== []) {
				return $customEnvelope;
			}
		}

		// Case 2: Standard ProcessWire `Page` (including `RepeaterPage`)
		if (!$hostPage instanceof Page || $hostPage instanceof NullPage || (int) $hostPage->id <= 0) {
			$process = $this->wire()->process;
			if ($process instanceof WirePageEditor) {
				try {
					$candidate = $process->getPage();
					if ($candidate instanceof Page && $candidate->id > 0) {
						$hostPage = $candidate;
					}
				} catch (\Throwable) {
					$hostPage = null;
				}
			}
		}

		if ($hostPage instanceof Page && !$hostPage instanceof NullPage && (int) $hostPage->id > 0) {
			$resolvedFieldName = $dataFieldName;
			if ($resolvedFieldName === '' && $inputName !== '') {
				$cleanCandidate = (string) preg_replace('/_repeater\d+$/', '', $inputName);
				$resolvedFieldName = $cleanCandidate !== '' ? $cleanCandidate : $inputName;
			}
			if ($resolvedFieldName === '') {
				return null;
			}

			$rootPage = $hostPage;
			while ($rootPage instanceof \ProcessWire\RepeaterPage) {
				$forPage = $rootPage->getForPage();
				if (!$forPage instanceof Page || $forPage->id <= 0) {
					break;
				}
				$rootPage = $forPage;
			}

			return array_merge($common, [
				'kind' => 'page',
				'fieldName' => $resolvedFieldName,
				'pageId' => (int) $hostPage->id,
				'rootPageId' => (int) $rootPage->id,
			]);
		}

		return null;
	}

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
		return $this->itemSerializer()->serializeMediaItem(
			$pagefile,
			$inputfield,
			$inputName,
			$sortIndex,
			$noLang,
			$includeVisualAnalysis,
		);
	}

	private function itemSerializer(): MediaItemSerializer
	{
		if ($this->itemSerializer === null) {
			$serializer = new MediaItemSerializer();
			$this->wire($serializer);
			$this->itemSerializer = $serializer;
		}

		return $this->itemSerializer;
	}

	private function rollbackManager(): MediaRollbackManager
	{
		if ($this->rollbackManager === null) {
			$manager = new MediaRollbackManager();
			$this->wire($manager);
			$this->rollbackManager = $manager;
		}

		return $this->rollbackManager;
	}

	/**
	 * Execute a signed media action (`upload`, `replace`, `transform`, `inspect`).
	 *
	 * @param array<string, mixed> $requestPayload
	 * @param array<string, mixed>|null $uploadedFiles Optional explicit `$_FILES`-shaped map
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

		$rawToken = $requestPayload['mediaToken'] ?? '';
		$token = is_scalar($rawToken) ? trim((string) $rawToken) : '';
		if ($token === '') {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('Missing mediaToken.'),
			];
		}

		$envelope = $this->verify($token, (int) $resolvedUser->id);
		if ($envelope === null) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Invalid or expired mediaToken.'),
			];
		}

		$rawAction = $requestPayload['action'] ?? 'upload';
		$action = strtolower(trim(is_scalar($rawAction) ? (string) $rawAction : 'upload'));
		$isMutating = in_array($action, self::MUTATING_ACTIONS, true);
		$requireEdit = $isMutating && $action !== 'inspect';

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
			if ($requireEdit && (bool) $this->wire()->config->demo) {
				return [
					'ok' => false,
					'status' => 403,
					'error' => $this->_('This media field is read-only.'),
				];
			}
			if ($requireEdit && !empty($envelope['readOnly'])) {
				return [
					'ok' => false,
					'status' => 403,
					'error' => $this->_('This media field is read-only.'),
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

		if (isset($requestPayload['_clientOwnerId']) && is_scalar($requestPayload['_clientOwnerId'])) {
			$envelope['_clientOwnerId'] = trim((string) $requestPayload['_clientOwnerId']);
		}
		if (isset($requestPayload['_clientInputName']) && is_scalar($requestPayload['_clientInputName'])) {
			$envelope['_clientInputName'] = trim((string) $requestPayload['_clientInputName']);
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
		if ($requireEdit && $prevPagesOf) {
			$pages->of(false);
		}

		try {
			$resolved = $this->resolveTargetContext($envelope, $resolvedUser, $requireEdit);
			if (empty($resolved['ok'])) {
				return $resolved;
			}

			/** @var Pagefiles $pagefiles */
			$pagefiles = $resolved['pagefiles'];
			/** @var InputfieldFile $inputfield */
			$inputfield = $resolved['inputfield'];
			$inputName = (string) ($resolved['inputName'] ?? $envelope['inputName'] ?? $inputfield->attr('name') ?: '');
			$noLang = !empty($envelope['noLang']);

			if ($requireEdit) {
				$attrs = $inputfield->getAttributes();
				$collapsed = (int) ($inputfield->collapsed ?? 0);
				$liveReadOnly = !empty($envelope['readOnly'])
					|| (bool) $inputfield->getSetting('readOnly')
					|| in_array($collapsed, [Inputfield::collapsedNoLocked, Inputfield::collapsedYesLocked], true)
					|| !empty($attrs['disabled'])
					|| !empty($attrs['readonly']);
				if ($liveReadOnly) {
					return [
						'ok' => false,
						'status' => 403,
						'error' => $this->_('This media field is read-only.'),
					];
				}
				if (
					($action === 'upload' || $action === 'replace')
					&& (!empty($envelope['noUpload']) || (bool) $inputfield->getSetting('noUpload'))
				) {
					return [
						'ok' => false,
						'status' => 403,
						'error' => $this->_('Uploads are disabled for this media field.'),
					];
				}
			}

			return match ($action) {
				'upload' => $this->executeUpload($resolved, $envelope, $pagefiles, $inputfield, $inputName, $noLang, $uploadedFiles),
				'replace' => $this->executeReplace($resolved, $envelope, $requestPayload, $pagefiles, $inputfield, $inputName, $noLang, $uploadedFiles),
				'transform' => $this->executeTransform($resolved, $envelope, $requestPayload, $pagefiles, $inputfield, $inputName, $noLang, $resolvedUser),
				'inspect' => $this->executeInspect($requestPayload, $pagefiles, $inputfield, $inputName, $noLang),
				'clone' => $this->executeClone($resolved, $envelope, $requestPayload, $pagefiles, $inputfield, $inputName, $noLang, $resolvedUser),
				'library_browse' => $this->executeLibraryBrowse($envelope, $requestPayload, $resolvedUser),
				'library_resolve' => $this->executeLibraryResolve($envelope, $requestPayload, $resolvedUser),
				'library_attach' => $this->executeLibraryAttach($resolved, $envelope, $requestPayload, $pagefiles, $inputfield, $inputName, $noLang, $resolvedUser),
				default => [
					'ok' => false,
					'status' => 400,
					'error' => $this->_('Unsupported media action.'),
				],
			};
		} finally {
			if ($requireEdit && $prevPagesOf) {
				$pages->of(true);
			}
			if ($switchedUser) {
				$users->setCurrentUser($previousUser);
			}
		}
	}

	/**
	 * Verify a signed `mediaToken` for `$user` and resolve its target `Pagefiles` context.
	 *
	 * @return array<string, mixed>
	 */
	public function resolveVerifiedContext(string $mediaToken, User $user, bool $requireEdit = false): array
	{
		$envelope = $this->verify($mediaToken, (int) $user->id);
		if ($envelope === null) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Invalid or expired mediaToken.'),
			];
		}

		$resolved = $this->resolveTargetContext($envelope, $user, $requireEdit);
		if (!empty($resolved['ok'])) {
			$resolved['envelope'] = $envelope;
		}

		return $resolved;
	}

	/**
	 * Resolve and authorize the underlying `Page` or custom `MediaHostAdapterInterface` target.
	 *
	 * @param array<string, mixed> $envelope
	 * @return array<string, mixed>
	 */
	private function resolveTargetContext(array $envelope, User $user, bool $requireEdit): array
	{
		$kind = strtolower(trim((string) ($envelope['kind'] ?? 'page')));

		if ($kind !== '' && $kind !== 'page') {
			$adapter = $this->getHostAdapter($kind);
			if ($adapter === null) {
				return [
					'ok' => false,
					'status' => 400,
					'error' => $this->_('Requested media host adapter is not available.'),
				];
			}

			return $adapter->resolveTargetContext($envelope, $user, $requireEdit);
		}

		$pageId = (int) ($envelope['pageId'] ?? 0);
		$rootPageId = (int) ($envelope['rootPageId'] ?? 0);
		$fieldName = trim((string) ($envelope['fieldName'] ?? ''));
		$inputName = trim((string) ($envelope['inputName'] ?? $fieldName));

		$pages = $this->wire()->pages;
		$fields = $this->wire()->fields;
		if ($pageId <= 0 || $fieldName === '') {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('Invalid page media context.'),
			];
		}

		$page = $pages->get($pageId);
		if (!$page instanceof Page || $page instanceof NullPage || (int) $page->id <= 0 || $page->isTrash()) {
			return [
				'ok' => false,
				'status' => 404,
				'error' => $this->_('Target page not found.'),
			];
		}

		$field = $fields->get($fieldName);
		if (
			!$field instanceof Field
			|| !$field->type instanceof FieldtypeFile
			|| !$page->template instanceof \ProcessWire\Template
			|| $page->template->fieldgroup === null
			|| !$page->template->fieldgroup->hasField($field)
		) {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('Target field is not a ProcessWire file or image field.'),
			];
		}

		$rootPage = $page;
		if ($page instanceof \ProcessWire\RepeaterPage) {
			$hops = 0;
			while ($rootPage instanceof \ProcessWire\RepeaterPage && $hops < 16) {
				$hops++;
				$forPage = $rootPage->getForPage();
				if (!$forPage instanceof Page || $forPage instanceof NullPage || $forPage->id <= 0) {
					$rootPage = null;
					break;
				}
				$rootPage = $forPage;
			}
			if ($rootPage instanceof \ProcessWire\RepeaterPage) {
				$rootPage = null;
			}
			if (
				$rootPage instanceof Page
				&& $rootPageId > 0
				&& $rootPageId !== (int) $page->id
				&& $rootPageId !== (int) $rootPage->id
			) {
				$rootPage = null;
			}
		} elseif ($rootPageId > 0 && $rootPageId !== (int) $page->id) {
			$candidateRoot = $pages->get($rootPageId);
			$rootPage = ($candidateRoot instanceof Page && !$candidateRoot instanceof NullPage && $candidateRoot->id > 0)
				? $candidateRoot
				: null;
		}

		if (!$rootPage instanceof Page || $rootPage instanceof NullPage || $rootPage->id <= 0 || $rootPage->isTrash()) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('You do not have permission to modify this media field.'),
			];
		}

		if (!$user->isSuperuser()) {
			$allowed = $requireEdit
				? (
					$page->editable($fieldName)
					&& ($page === $rootPage || $rootPage->editable())
					&& AccessGuard::canEditFieldByLanguage($this->wire(), $page, $field, $user)
				)
				: (($page->viewable($fieldName) || $page->editable($fieldName))
					&& ($page === $rootPage || $rootPage->viewable() || $rootPage->editable()));
			if (!$allowed) {
				return [
					'ok' => false,
					'status' => 403,
					'error' => $this->_('You do not have permission to modify this media field.'),
				];
			}
		}

		$prevOf = $page->of();
		$page->of(false);
		try {
			$rawVal = $page->getUnformatted($fieldName);
			$pagefiles = $rawVal instanceof Pagefile ? $rawVal->pagefiles : $rawVal;
			if (!$pagefiles instanceof Pagefiles) {
				$isImg = !empty($envelope['isImage']);
				$pagefiles = $isImg ? new Pageimages($page) : new Pagefiles($page);
				$this->wire($pagefiles);
				$pagefiles->setField($field);
				$page->set($fieldName, $pagefiles);
			}

			$inputfield = $field->getInputfield($page);
			if (!$inputfield instanceof InputfieldFile) {
				$inputfield = !empty($envelope['isImage'])
					? $this->wire(new InputfieldImage())
					: $this->wire(new InputfieldFile());
			}
			if ($inputName !== '') {
				$inputfield->attr('name', $inputName);
			}
			$inputfield->hasPage = $page;
			$inputfield->hasField = $field;
			$inputfield->val($pagefiles);
		} finally {
			$page->of($prevOf);
		}

		return [
			'ok' => true,
			'kind' => 'page',
			'page' => $page,
			'rootPage' => $rootPage,
			'field' => $field,
			'fieldName' => $fieldName,
			'pagefiles' => $pagefiles,
			'inputfield' => $inputfield,
		];
	}

	/**
	 * Handle `action=upload` for one or more uploaded files.
	 *
	 * @param array<string, mixed> $resolved
	 * @param array<string, mixed> $envelope
	 * @param array<string, mixed>|null $uploadedFiles
	 * @return array<string, mixed>
	 */
	private function executeUpload(
		array $resolved,
		array $envelope,
		Pagefiles $pagefiles,
		InputfieldFile $inputfield,
		string $inputName,
		bool $noLang,
		?array $uploadedFiles,
	): array {
		$filesBag = $uploadedFiles ?? $_FILES;
		$hasStreamHeader = !empty($_SERVER['HTTP_X_FILENAME']);
		$uploadKey = $this->detectFilesKey($filesBag, $inputName);
		if ($uploadKey === '' && !$hasStreamHeader) {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('No uploaded files received.'),
			];
		}
		if ($uploadKey === '') {
			$uploadKey = 'files';
		}

		$pagefiles->page->filesManager()->createPath();
		$destPath = $pagefiles->path();

		$resolvedInputMax = $this->resolveInputfieldMaxFiles($inputfield);
		$envelopeMax = max(0, (int) ($envelope['maxFiles'] ?? 0));
		$maxFiles = $resolvedInputMax > 0 ? $resolvedInputMax : $envelopeMax;
		$overwrite = (bool) $inputfield->overwrite || !empty($envelope['overwrite']);

		if ($maxFiles > 1 && $pagefiles->count() >= $maxFiles) {
			if (!$overwrite || !$this->incomingMatchesExistingPagefile($filesBag, $uploadKey, $pagefiles)) {
				return [
					'ok' => false,
					'status' => 422,
					'error' => sprintf($this->_('Maximum file limit (%d) reached.'), $maxFiles),
				];
			}
		}

		$maxUploadBatch = $maxFiles === 1
			? 1
			: ($maxFiles > 1 && !$overwrite ? max(1, $maxFiles - $pagefiles->count()) : 0);

		$uploadBackupDirObj = null;
		/** @var array<string, array{basename: string, backupPath: string, index: int, filedata: array<string|int, mixed>, langDescriptions: array<int, array{0: Language, 1: string}>, description: string, tags: string, focus: string, isTemp: bool}> $backupsByBasename */
		$backupsByBasename = [];
		$orderedNamesBefore = [];

		try {
			if (($maxFiles === 1 || $overwrite) && $pagefiles->count() > 0) {
				$affectedBasenames = $maxFiles !== 1 && $overwrite
					? $this->collectIncomingCandidateBasenames($filesBag, $uploadKey)
					: [];
				$uploadBackupDir = '';
				$idxPos = 0;
				foreach ($pagefiles as $pfExisting) {
					if (!$pfExisting instanceof Pagefile) {
						continue;
					}
					$existingBase = (string) $pfExisting->basename;
					$orderedNamesBefore[] = $existingBase;
					$lowerBase = strtolower($existingBase);
					if ($maxFiles !== 1 && !isset($affectedBasenames[$lowerBase])) {
						$idxPos++;
						continue;
					}
					if ($uploadBackupDirObj === null) {
						$uploadBackupDirObj = $this->wire()->files->tempDir('rw-media-upload-bak-' . bin2hex(random_bytes(4)));
						$uploadBackupDir = (string) $uploadBackupDirObj->get();
						if (!is_dir($uploadBackupDir)) {
							$this->wire()->files->mkdir($uploadBackupDir, true);
						}
					}
					$snap = $this->snapshotPagefileForRollback($pfExisting, $uploadBackupDir, $noLang, $idxPos);
					if ($snap === null) {
						return [
							'ok' => false,
							'status' => 500,
							'error' => $this->_('File upload failed validation.'),
						];
					}
					$backupsByBasename[$lowerBase] = $snap;
					$idxPos++;
				}
			}

			$hostKind = strtolower(trim((string) ($resolved['kind'] ?? 'page')));
			[$savedPaths, $uploadErrors] = $this->runValidatedUpload($uploadKey, $destPath, $envelope, $inputfield, $overwrite || $maxFiles === 1, $uploadedFiles, $maxUploadBatch, $hostKind);
			if ($savedPaths === []) {
				return [
					'ok' => false,
					'status' => 422,
					'error' => $uploadErrors !== [] ? implode(' ', $uploadErrors) : $this->_('File upload failed validation.'),
				];
			}

			$addedHashes = [];
			/** @var list<Pagefile> $addedItems */
			$addedItems = [];
			$validationErrors = [];

			foreach ($savedPaths as $fullPath) {
				if (!is_file($fullPath)) {
					continue;
				}
				$added = null;
				$basename = basename($fullPath);
				$lowerBase = strtolower($basename);
				try {
					$existingSame = $pagefiles->get($basename);

					if ($maxFiles === 1 && $pagefiles->count() >= 1) {
						foreach (iterator_to_array($pagefiles) as $existing) {
							if (!$existing instanceof Pagefile) {
								continue;
							}
							if ($existing instanceof Pageimage) {
								$existing->removeVariations();
							}
							if ($existing->basename !== $basename) {
								$pagefiles->remove($existing);
							}
						}
						clearstatcache(true, $fullPath);
					} elseif ($existingSame instanceof Pagefile && $overwrite) {
						if ($existingSame instanceof Pageimage) {
							$existingSame->removeVariations();
						}
						clearstatcache(true, $fullPath);
					} elseif ($maxFiles > 1 && $pagefiles->count() >= $maxFiles) {
						$this->wire()->files->unlink($fullPath);
						$validationErrors[] = sprintf($this->_('Maximum file limit (%d) reached.'), $maxFiles);
						continue;
					}

					$pagefiles->add($fullPath);
					$added = $pagefiles->get($basename);
					if (!$added instanceof Pagefile) {
						$added = $pagefiles->last();
					}
					if (!$added instanceof Pagefile) {
						continue;
					}

					if ($added instanceof Pageimage) {
						$this->validateAndConstrainUploadedImage($added, $envelope, $inputfield);
					}

					if ($resolved['kind'] === 'page' && !$overwrite && $maxFiles !== 1) {
						$added->isTemp(true);
					}

					$addedItems[] = $added;
					$addedHashes[(string) $added->hash] = true;
				} catch (\Throwable $e) {
					if ($added instanceof Pagefile) {
						if ($added instanceof Pageimage) {
							$added->removeVariations();
						}
						$pagefiles->remove($added);
					}
					if (is_file($fullPath)) {
						$this->wire()->files->unlink($fullPath);
					}
					if (isset($backupsByBasename[$lowerBase])) {
						$this->flushPagefilesSaveHooks($resolved, $pagefiles);
						$this->restoreSinglePagefileBackup($resolved, $pagefiles, $backupsByBasename[$lowerBase], $orderedNamesBefore);
						unset($backupsByBasename[$lowerBase]);
					}
					$this->wire()->log->error('React media upload error: ' . $e->getMessage());
					$isInternalWireException = $e instanceof WireDatabaseException
						|| $e instanceof WireDatabaseQueryException
						|| $e instanceof WireFilesException;
					$isSafeClientException = ($e instanceof WireException && !$isInternalWireException)
						|| (bool) $this->wire()->config->debug;
					$validationErrors[] = $isSafeClientException
						? $e->getMessage()
						: $this->_('File upload validation failed.');
				}
			}

			if ($addedHashes === [] && $validationErrors !== []) {
				$this->restoreUploadBackups($resolved, $pagefiles, $addedItems, array_values($backupsByBasename), $orderedNamesBefore, $maxFiles);

				return [
					'ok' => false,
					'status' => 422,
					'error' => implode(' ', $validationErrors),
				];
			}

			try {
				$this->persistPagefiles($resolved, $pagefiles, $maxFiles);
			} catch (\Throwable $e) {
				$this->restoreUploadBackups($resolved, $pagefiles, $addedItems, array_values($backupsByBasename), $orderedNamesBefore, $maxFiles);
				$this->wire()->log->error('React media upload persist failed: ' . $e->getMessage());

				return [
					'ok' => false,
					'status' => 500,
					'error' => $this->_('File upload validation failed.'),
				];
			}

			$allFiles = $this->serializeCollection($pagefiles, $inputfield, $inputName, $noLang, true);
			$newItems = array_values(array_filter(
				$allFiles,
				static fn(array $item): bool => isset($addedHashes[(string) ($item['hash'] ?? '')]),
			));

			return [
				'ok' => true,
				'status' => 200,
				'items' => $newItems,
				'files' => $allFiles,
				'warnings' => array_values(array_merge($uploadErrors, $validationErrors)),
			];
		} finally {
			if ($uploadBackupDirObj !== null) {
				try {
					$uploadBackupDirObj->remove();
				} catch (\Throwable) {
					// Best-effort cleanup of upload backup directory
				}
			}
		}
	}

	/**
	 * Handle `action=replace` for replacing an existing `Pagefile` / `Pageimage` in place
	 * while preserving descriptions (all languages), tags, focal point, custom fields, and sort index.
	 *
	 * @param array<string, mixed> $resolved
	 * @param array<string, mixed> $envelope
	 * @param array<string, mixed> $requestPayload
	 * @param array<string, mixed>|null $uploadedFiles
	 * @return array<string, mixed>
	 */
	private function executeReplace(
		array $resolved,
		array $envelope,
		array $requestPayload,
		Pagefiles $pagefiles,
		InputfieldFile $inputfield,
		string $inputName,
		bool $noLang,
		?array $uploadedFiles,
	): array {
		$targetHash = is_scalar($requestPayload['targetHash'] ?? null) ? trim((string) $requestPayload['targetHash']) : '';
		$targetName = is_scalar($requestPayload['targetName'] ?? null) ? trim((string) $requestPayload['targetName']) : '';
		$targetFile = $this->findPagefileByHashOrName($pagefiles, $targetHash, $targetName);
		if (!$targetFile instanceof Pagefile) {
			return [
				'ok' => false,
				'status' => 404,
				'error' => $this->_('Target file to replace was not found.'),
			];
		}

		$filesBag = $uploadedFiles ?? $_FILES;
		$uploadKey = $this->detectFilesKey($filesBag, $inputName);
		if ($uploadKey === '') {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('No replacement file received.'),
			];
		}

		// Snapshot metadata & sort order from the existing file before replacing it
		$languages = !$noLang ? $this->wire()->languages : null;
		$savedLangDescriptions = [];
		if (is_iterable($languages)) {
			foreach ($languages as $lang) {
				if ($lang instanceof Language) {
					$rawLangDesc = $targetFile->description($lang);
					$savedLangDescriptions[(int) $lang->id] = [$lang, is_string($rawLangDesc) ? $rawLangDesc : ''];
				}
			}
		}
		$savedDefaultDesc = (string) ($targetFile->description ?? '');
		$savedTags = (string) ($targetFile->tags ?? '');
		$savedFocus = '50 50 0';
		if ($targetFile instanceof Pageimage) {
			try {
				$focusInfo = $targetFile->focus();
				if (is_array($focusInfo) && isset($focusInfo['str']) && is_string($focusInfo['str'])) {
					$savedFocus = $focusInfo['str'];
				}
			} catch (\Throwable) {
				$savedFocus = '50 50 0';
			}
		}
		$savedFiledata = is_array($targetFile->filedata) ? $targetFile->filedata : [];
		$wasTemp = (bool) $targetFile->isTemp();

		$orderedNamesBefore = [];
		$targetIndex = 0;
		$idx = 0;
		foreach ($pagefiles as $pf) {
			if ($pf === $targetFile) {
				$targetIndex = $idx;
			} elseif ($pf instanceof Pagefile) {
				$orderedNamesBefore[] = (string) $pf->name;
			}
			$idx++;
		}

		$tempDirObj = $this->wire()->files->tempDir('rw-media-replace-' . bin2hex(random_bytes(4)));
		$stagingDir = (string) $tempDirObj->get();
		if (!is_dir($stagingDir)) {
			$this->wire()->files->mkdir($stagingDir, true);
		}

		try {
			[$savedPaths, $uploadErrors] = $this->runValidatedUpload($uploadKey, $stagingDir, $envelope, $inputfield, true, $uploadedFiles);
			if ($savedPaths === []) {
				return [
					'ok' => false,
					'status' => 422,
					'error' => $uploadErrors !== [] ? implode(' ', $uploadErrors) : $this->_('Replacement file failed validation.'),
				];
			}

			$stagedPath = $savedPaths[0];
			if (!empty($envelope['isImage']) && strtolower(pathinfo($stagedPath, PATHINFO_EXTENSION)) !== 'svg') {
				$dims = @getimagesize($stagedPath);
				if (!is_array($dims) || (int) $dims[0] <= 0 || (int) $dims[1] <= 0) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => $this->_('Invalid replacement image.'),
					];
				}
				$bounds = $this->resolveImageDimensionBounds((int) $dims[0], (int) $dims[1], $envelope, $inputfield);
				if (($bounds['minW'] > 0 && (int) $dims[0] < $bounds['minW']) || ($bounds['minH'] > 0 && (int) $dims[1] < $bounds['minH'])) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => sprintf($this->_('Image (%dx%d) does not meet minimum size (%dx%d).'), (int) $dims[0], (int) $dims[1], $bounds['minW'], $bounds['minH']),
					];
				}
				if (
					$bounds['maxReject']
					&& (($bounds['maxW'] > 0 && (int) $dims[0] > $bounds['maxW']) || ($bounds['maxH'] > 0 && (int) $dims[1] > $bounds['maxH']))
				) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => sprintf($this->_('Image (%dx%d) exceeds maximum allowed dimensions (%dx%d).'), (int) $dims[0], (int) $dims[1], $bounds['maxW'], $bounds['maxH']),
					];
				}
			}

			$backupDir = $stagingDir . '/backup';
			if (!is_dir($backupDir)) {
				$this->wire()->files->mkdir($backupDir, true);
			}
			$originalDiskPath = (string) $targetFile->filename();
			$backupOriginalPath = ($originalDiskPath !== '' && is_file($originalDiskPath))
				? $backupDir . '/' . basename($originalDiskPath)
				: '';
			if ($backupOriginalPath !== '' && !$this->wire()->files->copy($originalDiskPath, $backupOriginalPath)) {
				return [
					'ok' => false,
					'status' => 500,
					'error' => $this->_('Failed to replace media file.'),
				];
			}

			$pagefiles->page->filesManager()->createPath();
			$replacement = null;
			try {
				if ($targetFile instanceof Pageimage) {
					$targetFile->removeVariations();
				}
				$pagefiles->remove($targetFile);
				$this->flushPagefilesSaveHooks($resolved, $pagefiles);

				$pagefiles->add($stagedPath);
				$replacement = $pagefiles->last();
				if (!$replacement instanceof Pagefile) {
					throw new WireException($this->_('Failed to attach replacement file.'));
				}

				if ($replacement instanceof Pageimage) {
					$this->validateAndConstrainUploadedImage($replacement, $envelope, $inputfield);
				}

				if ($savedFiledata !== []) {
					$replacement->set('filedata', $savedFiledata);
				}
				if ($savedLangDescriptions !== []) {
					foreach ($savedLangDescriptions as [$langObj, $descVal]) {
						$replacement->description($langObj, $descVal);
					}
				} elseif ($savedDefaultDesc !== '') {
					$replacement->description = $savedDefaultDesc;
				}
				if ($savedTags !== '') {
					$replacement->tags = $savedTags;
				}
				if ($replacement instanceof Pageimage && $savedFocus !== '' && $savedFocus !== '50 50 0') {
					$replacement->focus($savedFocus);
				}
				$replacement->isTemp($wasTemp);

				$this->restorePagefilesOrder($pagefiles, $orderedNamesBefore, $targetIndex, $replacement);

				$maxFiles = (int) ($envelope['maxFiles'] ?? $inputfield->maxFiles ?? 0);
				$this->persistPagefiles($resolved, $pagefiles, $maxFiles);
			} catch (\Throwable $e) {
				if ($replacement instanceof Pagefile) {
					if ($replacement instanceof Pageimage) {
						$replacement->removeVariations();
					}
					$pagefiles->remove($replacement);
					$this->flushPagefilesSaveHooks($resolved, $pagefiles);
				}
				if ($backupOriginalPath !== '' && is_file($backupOriginalPath)) {
					$pagefiles->add($backupOriginalPath);
					$restored = $pagefiles->last();
					if ($restored instanceof Pagefile) {
						if ($savedFiledata !== []) {
							$restored->set('filedata', $savedFiledata);
						}
						if ($savedLangDescriptions !== []) {
							foreach ($savedLangDescriptions as [$langObj, $descVal]) {
								$restored->description($langObj, $descVal);
							}
						} elseif ($savedDefaultDesc !== '') {
							$restored->description = $savedDefaultDesc;
						}
						if ($savedTags !== '') {
							$restored->tags = $savedTags;
						}
						if ($restored instanceof Pageimage && $savedFocus !== '' && $savedFocus !== '50 50 0') {
							$restored->focus($savedFocus);
						}
						$restored->isTemp($wasTemp);
						$this->restorePagefilesOrder($pagefiles, $orderedNamesBefore, $targetIndex, $restored);
					}
					try {
						$this->persistPagefiles($resolved, $pagefiles, (int) ($envelope['maxFiles'] ?? $inputfield->maxFiles ?? 0));
					} catch (\Throwable) {
						// Best-effort rollback persistence
					}
				}

				$this->wire()->log->error('React media replace failed: ' . $e->getMessage());
				$isInternalWireException = $e instanceof WireDatabaseException
					|| $e instanceof WireDatabaseQueryException
					|| $e instanceof WireFilesException;
				$isSafe = ($e instanceof WireException && !$isInternalWireException)
					|| (bool) $this->wire()->config->debug;

				return [
					'ok' => false,
					'status' => 500,
					'error' => $isSafe ? $e->getMessage() : $this->_('Failed to replace media file.'),
				];
			}

			$allFiles = $this->serializeCollection($pagefiles, $inputfield, $inputName, $noLang, true);
			$replacedHash = (string) $replacement->hash;
			$replacedSerialized = null;
			foreach ($allFiles as $fItem) {
				if (($fItem['hash'] ?? '') === $replacedHash) {
					$replacedSerialized = $fItem;
					break;
				}
			}

			return [
				'ok' => true,
				'status' => 200,
				'item' => $replacedSerialized,
				'files' => $allFiles,
			];
		} finally {
			$tempDirObj->remove();
		}
	}

	/**
	 * Handle `action=transform` (`crop`, `rotate`, `flip_h`, `flip_v`) on an existing raster `Pageimage`.
	 *
	 * @param array<string, mixed> $resolved
	 * @param array<string, mixed> $envelope
	 * @param array<string, mixed> $requestPayload
	 * @return array<string, mixed>
	 */
	private function executeTransform(
		array $resolved,
		array $envelope,
		array $requestPayload,
		Pagefiles $pagefiles,
		InputfieldFile $inputfield,
		string $inputName,
		bool $noLang,
		User $user,
	): array {
		$editorEnabled = array_key_exists('useImageEditor', $envelope)
			? (bool) $envelope['useImageEditor']
			: true;
		$liveEditorSetting = $inputfield->getSetting('useImageEditor');
		if ($liveEditorSetting !== null) {
			$editorEnabled = ((int) $liveEditorSetting) > 0;
		}
		if (!$editorEnabled) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('You do not have image editing permission.'),
			];
		}

		if (in_array($resolved['kind'], ['page', PageLinkMediaHostAdapter::KIND], true) && !$user->isSuperuser()) {
			$permissions = $this->wire()->permissions;
			$rootPage = $resolved['rootPage'] ?? $resolved['page'];
			if ($permissions->has('page-edit-images') && !$user->hasPermission('page-edit-images', $rootPage)) {
				return [
					'ok' => false,
					'status' => 403,
					'error' => $this->_('You do not have image editing permission.'),
				];
			}
		}

		$targetHash = is_scalar($requestPayload['targetHash'] ?? null) ? trim((string) $requestPayload['targetHash']) : '';
		$targetName = is_scalar($requestPayload['targetName'] ?? null) ? trim((string) $requestPayload['targetName']) : '';
		$targetFile = $this->findPagefileByHashOrName($pagefiles, $targetHash, $targetName);
		if (!$targetFile instanceof Pageimage) {
			return [
				'ok' => false,
				'status' => 404,
				'error' => $this->_('Target image was not found.'),
			];
		}

		$ext = strtolower((string) $targetFile->ext());
		if ($ext === 'svg') {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('Vector SVG images cannot be raster-transformed.'),
			];
		}

		$filename = (string) $targetFile->filename();
		if ($filename === '' || !is_file($filename)) {
			return [
				'ok' => false,
				'status' => 404,
				'error' => $this->_('Image file does not exist on disk.'),
			];
		}

		$rawOp = $requestPayload['operation'] ?? '';
		$operation = is_scalar($rawOp) ? strtolower(trim((string) $rawOp)) : '';
		$rawSrcW = $targetFile->width();
		$rawSrcH = $targetFile->height();
		$srcW = max(1, is_int($rawSrcW) ? $rawSrcW : 1);
		$srcH = max(1, is_int($rawSrcH) ? $rawSrcH : 1);

		$focusBefore = ['top' => 50.0, 'left' => 50.0, 'zoom' => 0];
		try {
			$f = $targetFile->focus();
			if (is_array($f)) {
				$focusBefore = [
					'top' => (float) ($f['top'] ?? 50.0),
					'left' => (float) ($f['left'] ?? 50.0),
					'zoom' => (int) ($f['zoom'] ?? 0),
				];
			}
		} catch (\Throwable) {
			// Keep centered default
		}

		$nextFocusStr = null;
		$prevMtime = (int) @filemtime($filename);
		$prevFocusStr = round($focusBefore['top'], 1) . ' ' . round($focusBefore['left'], 1) . ' ' . $focusBefore['zoom'];
		$transformBackupDirObj = $this->wire()->files->tempDir('rw-media-xfm-' . bin2hex(random_bytes(4)));
		$transformBackupDir = rtrim((string) $transformBackupDirObj->get(), '/\\');
		if (!is_dir($transformBackupDir)) {
			$this->wire()->files->mkdir($transformBackupDir, true);
		}
		$transformBackupFile = $transformBackupDir . '/' . basename($filename);
		if (!$this->wire()->files->copy($filename, $transformBackupFile)) {
			try {
				$transformBackupDirObj->remove();
			} catch (\Throwable) {
				// Best-effort cleanup
			}

			return [
				'ok' => false,
				'status' => 500,
				'error' => $this->_('Image transformation failed.'),
			];
		}

		try {
			if ($operation === 'crop') {
				$crop = is_array($requestPayload['crop'] ?? null) ? $requestPayload['crop'] : $requestPayload;
				$cropX = max(0, min($srcW - 1, (int) round(is_numeric($crop['x'] ?? null) ? (float) $crop['x'] : 0.0)));
				$cropY = max(0, min($srcH - 1, (int) round(is_numeric($crop['y'] ?? null) ? (float) $crop['y'] : 0.0)));
				$cropW = max(1, min($srcW - $cropX, (int) round(is_numeric($crop['width'] ?? null) ? (float) $crop['width'] : (float) $srcW)));
				$cropH = max(1, min($srcH - $cropY, (int) round(is_numeric($crop['height'] ?? null) ? (float) $crop['height'] : (float) $srcH)));

				$minW = (int) ($envelope['minWidth'] ?? 0);
				$minH = (int) ($envelope['minHeight'] ?? 0);
				if (($minW > 0 && $cropW < $minW) || ($minH > 0 && $cropH < $minH)) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => sprintf($this->_('Cropped area (%dx%d) is smaller than minimum required dimensions (%dx%d).'), $cropW, $cropH, $minW, $minH),
					];
				}

				if (!$this->applyCropInPlace($filename, $ext, $cropX, $cropY, $cropW, $cropH)) {
					$this->restoreTransformedImageBackup($transformBackupFile, $filename, $prevMtime, $targetFile, $prevFocusStr);

					return [
						'ok' => false,
						'status' => 500,
						'error' => $this->_('Failed to crop image.'),
					];
				}
				$nextFocusStr = '50 50 0';
			} elseif ($operation === 'rotate') {
				$degrees = (int) ($requestPayload['degrees'] ?? 90);
				if (!in_array($degrees, [90, -90, 180, -180, 270, -270], true)) {
					return [
						'ok' => false,
						'status' => 400,
						'error' => $this->_('Invalid rotation angle.'),
					];
				}
				$sizer = $this->wire(new ImageSizer($filename));
				if (!$sizer->rotate($degrees)) {
					$this->restoreTransformedImageBackup($transformBackupFile, $filename, $prevMtime, $targetFile, $prevFocusStr);

					return [
						'ok' => false,
						'status' => 500,
						'error' => $this->_('Failed to rotate image.'),
					];
				}
				$normDeg = (($degrees % 360) + 360) % 360;
				[$newTop, $newLeft] = match ($normDeg) {
					90 => [$focusBefore['left'], 100.0 - $focusBefore['top']],
					180 => [100.0 - $focusBefore['top'], 100.0 - $focusBefore['left']],
					default => [100.0 - $focusBefore['left'], $focusBefore['top']],
				};
				$nextFocusStr = round($newTop, 1) . ' ' . round($newLeft, 1) . ' ' . $focusBefore['zoom'];
			} elseif ($operation === 'flip_h') {
				$sizer = $this->wire(new ImageSizer($filename));
				if (!$sizer->flipHorizontal()) {
					$this->restoreTransformedImageBackup($transformBackupFile, $filename, $prevMtime, $targetFile, $prevFocusStr);

					return [
						'ok' => false,
						'status' => 500,
						'error' => $this->_('Failed to flip image horizontally.'),
					];
				}
				$nextFocusStr = round($focusBefore['top'], 1) . ' ' . round(100.0 - $focusBefore['left'], 1) . ' ' . $focusBefore['zoom'];
			} elseif ($operation === 'flip_v') {
				$sizer = $this->wire(new ImageSizer($filename));
				if (!$sizer->flipVertical()) {
					$this->restoreTransformedImageBackup($transformBackupFile, $filename, $prevMtime, $targetFile, $prevFocusStr);

					return [
						'ok' => false,
						'status' => 500,
						'error' => $this->_('Failed to flip image vertically.'),
					];
				}
				$nextFocusStr = round(100.0 - $focusBefore['top'], 1) . ' ' . round($focusBefore['left'], 1) . ' ' . $focusBefore['zoom'];
			} else {
				return [
					'ok' => false,
					'status' => 400,
					'error' => $this->_('Unsupported transform operation.'),
				];
			}

			clearstatcache(true, $filename);
			$nextMtime = max(time(), $prevMtime + 1);
			@touch($filename, $nextMtime);
			clearstatcache(true, $filename);

			$files = $this->wire()->files;
			$lqipSidecar = $filename . '.lqip.webp';
			if (is_file($lqipSidecar)) {
				$files->unlink($lqipSidecar);
			}
			if ($operation === 'crop') {
				$colorsSidecar = $filename . '.colors.json';
				if (is_file($colorsSidecar)) {
					$files->unlink($colorsSidecar);
				}
			}

			$targetFile->removeVariations();
			$dims = @getimagesize($filename);
			if (is_array($dims) && (int) $dims[0] > 0 && (int) $dims[1] > 0) {
				$targetFile->setImageInfo([
					'width' => (int) $dims[0],
					'height' => (int) $dims[1],
				]);
			} else {
				$targetFile->getImageInfo(true);
			}
			$targetFile->setQuietly('filesize', (int) @filesize($filename));
			$targetFile->set('modified', $nextMtime);
			$targetFile->focus($nextFocusStr);

			$maxFiles = (int) ($envelope['maxFiles'] ?? $inputfield->maxFiles ?? 0);
			$this->persistPagefiles($resolved, $pagefiles, $maxFiles);
		} catch (\Throwable $e) {
			$this->restoreTransformedImageBackup($transformBackupFile, $filename, $prevMtime, $targetFile, $prevFocusStr);
			$this->wire()->log->error('React media transform failed: ' . $e->getMessage());

			return [
				'ok' => false,
				'status' => 500,
				'error' => (bool) $this->wire()->config->debug
					? $e->getMessage()
					: $this->_('Image transformation failed.'),
			];
		} finally {
			try {
				$transformBackupDirObj->remove();
			} catch (\Throwable) {
				// Best-effort cleanup of transform backup directory
			}
		}

		$allFiles = $this->serializeCollection($pagefiles, $inputfield, $inputName, $noLang, true);
		$updatedItem = null;
		foreach ($allFiles as $fItem) {
			if (($fItem['hash'] ?? '') === (string) $targetFile->hash) {
				$updatedItem = $fItem;
				break;
			}
		}

		return [
			'ok' => true,
			'status' => 200,
			'item' => $updatedItem,
			'files' => $allFiles,
		];
	}

	/**
	 * Restore image bytes, mtime, stat cache, and `Pageimage` metadata after a failed transform.
	 */
	private function restoreTransformedImageBackup(
		string $backupFile,
		string $filename,
		int $prevMtime,
		Pageimage $targetFile,
		string $prevFocusStr,
	): void {
		$this->rollbackManager()->restoreTransformedImageBackup(
			$backupFile,
			$filename,
			$prevMtime,
			$targetFile,
			$prevFocusStr,
		);
	}

	/**
	 * Handle `action=clone` via registered `MediaHostAdapterInterface` implementations that expose `cloneFromSource()`.
	 *
	 * @param array<string, mixed> $resolved
	 * @param array<string, mixed> $envelope
	 * @param array<string, mixed> $requestPayload
	 * @return array<string, mixed>
	 */
	private function executeClone(
		array $resolved,
		array $envelope,
		array $requestPayload,
		Pagefiles $pagefiles,
		InputfieldFile $inputfield,
		string $inputName,
		bool $noLang,
		User $user,
	): array {
		$kind = strtolower(trim((string) ($resolved['kind'] ?? $envelope['kind'] ?? 'page')));
		$adapter = $this->getHostAdapter($kind);
		if ($adapter === null || !method_exists($adapter, 'cloneFromSource')) {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('Media cloning is not supported for this host.'),
			];
		}

		/** @var array<string, mixed> $cloneOutcome */
		$cloneOutcome = $adapter->cloneFromSource($resolved, $envelope, $requestPayload, $pagefiles, $inputfield, $user);
		if (empty($cloneOutcome['ok'])) {
			return $cloneOutcome;
		}

		$clonedPagefiles = ($cloneOutcome['pagefiles'] ?? null) instanceof Pagefiles
			? $cloneOutcome['pagefiles']
			: $pagefiles;
		$allFiles = $this->serializeCollection($clonedPagefiles, $inputfield, $inputName, $noLang, false);

		return [
			'ok' => true,
			'status' => 200,
			'items' => $allFiles,
			'files' => $allFiles,
		];
	}

	/**
	 * Handle `action=inspect` to lazily compute `InterventionImage` color palette & LQIP for a single asset.
	 *
	 * @param array<string, mixed> $requestPayload
	 * @return array<string, mixed>
	 */
	private function executeInspect(
		array $requestPayload,
		Pagefiles $pagefiles,
		InputfieldFile $inputfield,
		string $inputName,
		bool $noLang,
	): array {
		$targetHash = is_scalar($requestPayload['targetHash'] ?? null) ? trim((string) $requestPayload['targetHash']) : '';
		$targetName = is_scalar($requestPayload['targetName'] ?? null) ? trim((string) $requestPayload['targetName']) : '';
		$targetFile = $this->findPagefileByHashOrName($pagefiles, $targetHash, $targetName);
		if (!$targetFile instanceof Pagefile) {
			return [
				'ok' => false,
				'status' => 404,
				'error' => $this->_('Target file was not found.'),
			];
		}

		$sortIdx = 0;
		foreach ($pagefiles as $pf) {
			if ($pf === $targetFile) {
				break;
			}
			$sortIdx++;
		}

		return [
			'ok' => true,
			'status' => 200,
			'item' => $this->serializeMediaItem($targetFile, $inputfield, $inputName, $sortIdx, $noLang, !(bool) $this->wire()->config->demo),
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
		return $this->itemSerializer()->serializeCollection(
			$pagefiles,
			$inputfield,
			$inputName,
			$noLang,
			$forceVisualAnalysis,
		);
	}

	/**
	 * Persist modified `$pagefiles` either onto the ProcessWire `Page` or via its `MediaHostAdapterInterface`.
	 *
	 * @param array<string, mixed> $resolved
	 */
	private function persistPagefiles(array $resolved, Pagefiles $pagefiles, int $maxFiles): void
	{
		$kind = strtolower(trim((string) ($resolved['kind'] ?? 'page')));
		if ($kind !== '' && $kind !== 'page') {
			$adapter = $this->getHostAdapter($kind);
			if ($adapter !== null) {
				$adapter->persistPagefiles($resolved, $pagefiles, $maxFiles);
			}

			return;
		}

		/** @var Page $page */
		$page = $resolved['page'];
		$fieldName = (string) $resolved['fieldName'];
		$prevOf = $page->of();
		$page->of(false);
		try {
			$page->trackChange($fieldName);
			$page->save($fieldName, ['quiet' => true]);
		} finally {
			$page->of($prevOf);
		}
	}

	/**
	 * Collect lowercase candidate basenames that incoming uploaded files may resolve to after sanitization.
	 *
	 * @param array<string, mixed> $filesBag
	 * @return array<string, true>
	 */
	private function collectIncomingCandidateBasenames(array $filesBag, string $uploadKey): array
	{
		$sanitizer = $this->wire()->sanitizer;
		$rawNames = [];

		if (!empty($_SERVER['HTTP_X_FILENAME'])) {
			$rawNames[] = (string) $_SERVER['HTTP_X_FILENAME'];
		}
		if (isset($filesBag[$uploadKey]) && is_array($filesBag[$uploadKey]) && isset($filesBag[$uploadKey]['name'])) {
			$entryNames = $filesBag[$uploadKey]['name'];
			if (is_array($entryNames)) {
				foreach ($entryNames as $n) {
					if (is_string($n) && $n !== '') {
						$rawNames[] = $n;
					}
				}
			} elseif (is_string($entryNames) && $entryNames !== '') {
				$rawNames[] = $entryNames;
			}
		}

		$candidates = [];
		foreach ($rawNames as $rawName) {
			$candidate = strtolower(basename($rawName));
			if ($candidate === '' || $candidate === '.' || $candidate === '..') {
				continue;
			}
			$candidates[$candidate] = true;
			$ext = strtolower((string) pathinfo($candidate, PATHINFO_EXTENSION));
			$stemRaw = (string) pathinfo($candidate, PATHINFO_FILENAME);
			$sanitized = strtolower((string) $sanitizer->pageName($stemRaw, Sanitizer::translate));
			if ($sanitized !== '' && $ext !== '') {
				$candidates[$sanitized . '.' . $ext] = true;
			}
			$wireFilename = strtolower((string) $sanitizer->filename($candidate, Sanitizer::translate));
			$wireFilename = trim($wireFilename, '_');
			if ($wireFilename !== '') {
				$candidates[$wireFilename] = true;
				if ($ext !== '') {
					$wireStem = trim(str_replace('.', '_', basename($wireFilename, '.' . $ext)), '_');
					if ($wireStem !== '') {
						$candidates[$wireStem . '.' . $ext] = true;
					}
				}
			}
		}

		return $candidates;
	}

	/**
	 * Determine whether at least one incoming uploaded filename matches an existing `Pagefile` in `$pagefiles`.
	 *
	 * @param array<string, mixed> $filesBag
	 */
	private function incomingMatchesExistingPagefile(array $filesBag, string $uploadKey, Pagefiles $pagefiles): bool
	{
		foreach ($this->collectIncomingCandidateBasenames($filesBag, $uploadKey) as $candidate => $_) {
			if ($pagefiles->get($candidate) instanceof Pagefile) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Stage incoming uploads in an isolated temporary directory, execute `UploadedFileValidator` and
	 * `Sanitizer::validateFile()`, and move validated files into `$destinationPath` without ever
	 * overwriting live files prior to validation.
	 *
	 * @param array<string, mixed> $envelope
	 * @param array<string, mixed>|null $uploadedFiles
	 * @return array{0: list<string>, 1: list<string>}
	 */
	private function runValidatedUpload(
		string $uploadKey,
		string $destinationPath,
		array $envelope,
		InputfieldFile $inputfield,
		bool $overwrite,
		?array $uploadedFiles = null,
		int $maxUploadBatch = 0,
		string $hostKind = '',
	): array {
		$prevFiles = null;
		if ($uploadedFiles !== null) {
			$prevFiles = $_FILES;
			$_FILES = $uploadedFiles;
		}

		$filesApi = $this->wire()->files;
		$tempDirObj = $filesApi->tempDir('rw-media-upload-' . bin2hex(random_bytes(4)));
		$stagingRoot = rtrim((string) $tempDirObj->get(), '/\\') . '/';
		if (!is_dir($stagingRoot)) {
			$filesApi->mkdir($stagingRoot, true);
		}
		$destRoot = rtrim($destinationPath, '/\\') . '/';

		try {
			$isImage = !empty($envelope['isImage']) || $inputfield instanceof InputfieldImage;
			$extensions = $this->resolveAllowedExtensions($inputfield, $envelope, $isImage);
			$allowSvg = !$isImage || $extensions === [] || in_array('svg', $extensions, true);

			$liveMaxFilesize = (int) ($inputfield->getSetting('maxFilesize') ?? 0);
			$maxFilesize = $liveMaxFilesize > 0 ? $liveMaxFilesize : (int) ($envelope['maxFilesize'] ?? 0);
			$savedNames = [];
			$errors = [];

			$cliEntries = ($uploadedFiles !== null && PHP_SAPI === 'cli' && isset($_FILES[$uploadKey]) && is_array($_FILES[$uploadKey]))
				? $this->normalizeSingleFileEntries($_FILES[$uploadKey])
				: null;

			if ($cliEntries !== null) {
				if ($maxUploadBatch > 0 && count($cliEntries) > $maxUploadBatch) {
					$cliEntries = array_slice($cliEntries, 0, $maxUploadBatch);
					$errors[] = sprintf($this->_('Maximum file limit (%d) reached.'), $maxUploadBatch);
				}
				foreach ($cliEntries as $idx => $entry) {
					$slotKey = '_rw_cli_upload_' . $idx;
					$_FILES[$slotKey] = array_merge($entry, ['ajax' => true]);
					$ul = new WireUpload($slotKey);
					$this->wire($ul);
					$ul->setDestinationPath($stagingRoot);
					$ul->setOverwrite(false);
					$ul->setLowercase(true);
					if ($maxUploadBatch > 0) {
						$ul->setMaxFiles(1);
					}
					if ($extensions !== []) {
						$ul->setValidExtensions($extensions);
					}
					if ($maxFilesize > 0) {
						$ul->setMaxFileSize($maxFilesize);
					}
					foreach ($ul->execute() as $name) {
						$savedNames[] = $name;
					}
					foreach ($ul->getErrors() as $err) {
						$errors[] = (string) $err;
					}
					unset($_FILES[$slotKey]);
				}
			} else {
				$ul = new WireUpload($uploadKey);
				$this->wire($ul);
				$ul->setDestinationPath($stagingRoot);
				$ul->setOverwrite(false);
				$ul->setLowercase(true);
				if ($maxUploadBatch > 0) {
					$ul->setMaxFiles($maxUploadBatch);
				}
				if ($extensions !== []) {
					$ul->setValidExtensions($extensions);
				}
				if ($maxFilesize > 0) {
					$ul->setMaxFileSize($maxFilesize);
				}
				$savedNames = $ul->execute();
				$errors = array_values(array_map('strval', $ul->getErrors()));
			}

			$savedPaths = [];
			$sanitizer = $this->wire()->sanitizer;
			$realStaging = realpath(rtrim($stagingRoot, '/\\'));
			$stagingPrefix = is_string($realStaging) ? rtrim($realStaging, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : '';

			foreach ($savedNames as $savedName) {
				$safeBase = basename((string) $savedName);
				$stagedPath = $stagingRoot . $safeBase;
				if ($safeBase === '' || is_link($stagedPath) || !is_file($stagedPath)) {
					continue;
				}
				$realStaged = realpath($stagedPath);
				if ($stagingPrefix === '' || !is_string($realStaged) || !str_starts_with($realStaged, $stagingPrefix)) {
					continue;
				}

				$ext = strtolower((string) pathinfo($realStaged, PATHINFO_EXTENSION));
				$contentErr = $this->validateUploadedFileContent($realStaged, $ext, $isImage, $allowSvg);
				if ($contentErr !== null) {
					$filesApi->unlink($realStaged);
					$errors[] = $contentErr;
					continue;
				}

				$valid = $sanitizer->validateFile($realStaged, ['extensions' => $extensions]);
				if ($valid === false) {
					$filesApi->unlink($realStaged);
					$errors[] = sprintf($this->_('File "%s" failed content security validation.'), $safeBase);
					continue;
				}

				if ($isImage && $ext !== 'svg') {
					$dims = @getimagesize($realStaged);
					$imgW = is_array($dims) ? (int) $dims[0] : 0;
					$imgH = is_array($dims) ? (int) $dims[1] : 0;
					if ($imgW <= 0 || $imgH <= 0) {
						$filesApi->unlink($realStaged);
						$errors[] = $this->_('Invalid image dimensions.');
						continue;
					}
					$bounds = $this->resolveImageDimensionBounds($imgW, $imgH, $envelope, $inputfield);
					if (($bounds['minW'] > 0 && $imgW < $bounds['minW']) || ($bounds['minH'] > 0 && $imgH < $bounds['minH'])) {
						$filesApi->unlink($realStaged);
						$errors[] = sprintf($this->_('Image (%dx%d) does not meet minimum size requirements (%dx%d).'), $imgW, $imgH, $bounds['minW'], $bounds['minH']);
						continue;
					}
					if ($bounds['maxReject'] && (($bounds['maxW'] > 0 && $imgW > $bounds['maxW']) || ($bounds['maxH'] > 0 && $imgH > $bounds['maxH']))) {
						$filesApi->unlink($realStaged);
						$errors[] = sprintf($this->_('Image (%dx%d) exceeds maximum allowed dimensions (%dx%d).'), $imgW, $imgH, $bounds['maxW'], $bounds['maxH']);
						continue;
					}
				}

				$trimmedDest = rtrim($destRoot, '/\\');
				if (is_link($trimmedDest)) {
					$filesApi->unlink($realStaged);
					$errors[] = sprintf($this->_('File "%s" failed content security validation.'), $safeBase);
					continue;
				}
				if (!is_dir($destRoot)) {
					$filesApi->mkdir($destRoot, true);
				}
				$realDest = realpath($trimmedDest);
				if (!is_string($realDest) || !is_dir($realDest)) {
					$filesApi->unlink($realStaged);
					$errors[] = sprintf($this->_('File "%s" failed content security validation.'), $safeBase);
					continue;
				}
				if ($hostKind === 'page' || $hostKind === 'page_link') {
					$realFilesRoot = realpath(rtrim((string) $this->wire()->config->paths->files, '/\\'));
					$filesPrefix = is_string($realFilesRoot) ? rtrim($realFilesRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : '';
					if ($filesPrefix === '' || !str_starts_with(rtrim($realDest, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR, $filesPrefix)) {
						$filesApi->unlink($realStaged);
						$errors[] = sprintf($this->_('File "%s" failed content security validation.'), $safeBase);
						continue;
					}
				}
				$destPrefix = rtrim($realDest, '/\\') . '/';
				$targetBase = $safeBase;
				$targetPath = $destPrefix . $targetBase;
				if (!$overwrite && file_exists($targetPath)) {
					$pi = pathinfo($safeBase);
					$stem = (string) ($pi['filename'] ?? 'file');
					$extPart = isset($pi['extension']) && $pi['extension'] !== '' ? '.' . $pi['extension'] : '';
					$counter = 1;
					while (file_exists($targetPath) && $counter < 1000) {
						$targetBase = $stem . '-' . $counter . $extPart;
						$targetPath = $destPrefix . $targetBase;
						$counter++;
					}
				}
				if (
					$targetBase === '.'
					|| $targetBase === '..'
					|| str_contains($targetBase, '/')
					|| str_contains($targetBase, '\\')
					|| !str_starts_with($targetPath, $destPrefix)
					|| is_link($targetPath)
				) {
					$filesApi->unlink($realStaged);
					$errors[] = sprintf($this->_('File "%s" failed content security validation.'), $safeBase);
					continue;
				}

				$moved = @rename($realStaged, $targetPath);
				if (!$moved) {
					$moved = $filesApi->copy($realStaged, $targetPath);
					$filesApi->unlink($realStaged);
				}
				if ($moved && is_file($targetPath)) {
					$savedPaths[] = $targetPath;
				}
			}

			return [$savedPaths, $errors];
		} finally {
			if ($prevFiles !== null) {
				$_FILES = $prevFiles;
			}
			try {
				$tempDirObj->remove();
			} catch (\Throwable) {
				// Best-effort cleanup of staging temp directory
			}
		}
	}

	/**
	 * Perform built-in MIME, SVG XSS, and raster decompression-bomb validation on an uploaded file.
	 */
	private function validateUploadedFileContent(string $fullPath, string $ext, bool $isImage, bool $allowSvg = true): ?string
	{
		return $this->fileValidator()->validate($fullPath, $ext, $isImage, $allowSvg);
	}

	/**
	 * Reject SVG payloads containing active scripts, inline event handlers, external entities, or dangerous URIs.
	 */
	public function validateSafeSvgFile(string $fullPath, string $basename): ?string
	{
		return $this->fileValidator()->validateSvgFile($fullPath, $basename);
	}

	/**
	 * Snapshot an existing `Pagefile` (file copy + metadata) prior to a potentially destructive upload.
	 *
	 * @return array{basename: string, backupPath: string, index: int, filedata: array<string|int, mixed>, langDescriptions: array<int, array{0: Language, 1: string}>, description: string, tags: string, focus: string, isTemp: bool}|null
	 */
	private function snapshotPagefileForRollback(Pagefile $pf, string $backupDir, bool $noLang, int $index): ?array
	{
		return $this->rollbackManager()->snapshotPagefileForRollback($pf, $backupDir, $noLang, $index);
	}

	/**
	 * Flush deferred `Pagefiles` unlink/rename queues immediately, calling `$page->trackChange()` first for page hosts.
	 *
	 * @param array<string, mixed> $resolved
	 */
	private function flushPagefilesSaveHooks(array $resolved, Pagefiles $pagefiles): void
	{
		$this->rollbackManager()->flushPagefilesSaveHooks($resolved, $pagefiles);
	}

	/**
	 * Restore a single backed-up `Pagefile` (file + metadata + sort position) into `$pagefiles`.
	 *
	 * @param array<string, mixed> $resolved
	 * @param array{basename: string, backupPath: string, index: int, filedata: array<string|int, mixed>, langDescriptions: array<int, array{0: Language, 1: string}>, description: string, tags: string, focus: string, isTemp: bool} $bak
	 * @param list<string> $orderedNamesBefore
	 */
	private function restoreSinglePagefileBackup(
		array $resolved,
		Pagefiles $pagefiles,
		array $bak,
		array $orderedNamesBefore,
	): void {
		$this->rollbackManager()->restoreSinglePagefileBackup($resolved, $pagefiles, $bak, $orderedNamesBefore);
	}

	/**
	 * Roll back newly added upload items and restore backed-up `Pagefile` records & metadata.
	 *
	 * @param array<string, mixed> $resolved
	 * @param list<Pagefile> $addedItems
	 * @param list<array{basename: string, backupPath: string, index: int, filedata: array<string|int, mixed>, langDescriptions: array<int, array{0: Language, 1: string}>, description: string, tags: string, focus: string, isTemp: bool}> $backups
	 * @param list<string> $orderedNamesBefore
	 */
	private function restoreUploadBackups(
		array $resolved,
		Pagefiles $pagefiles,
		array $addedItems,
		array $backups,
		array $orderedNamesBefore,
		int $maxFiles,
	): void {
		$this->rollbackManager()->restoreUploadBackups(
			$resolved,
			$pagefiles,
			$addedItems,
			$backups,
			$orderedNamesBefore,
			$maxFiles,
			fn(array $r, Pagefiles $p, int $m) => $this->persistPagefiles($r, $p, $m),
		);
	}

	/**
	 * Restore a replacement/restored `Pagefile` back to its prior sort index inside `$pagefiles`.
	 *
	 * @param list<string> $orderedNamesBefore
	 */
	private function restorePagefilesOrder(
		Pagefiles $pagefiles,
		array $orderedNamesBefore,
		int $targetIndex,
		Pagefile $targetItem,
	): void {
		$this->rollbackManager()->restorePagefilesOrder($pagefiles, $orderedNamesBefore, $targetIndex, $targetItem);
	}

	/**
	 * Resolve effective `minWidth`, `minHeight`, `maxWidth`, `maxHeight`, and `maxReject` bounds,
	 * swapping axes when `dimensionsByAspectRatio` is enabled on a portrait image.
	 *
	 * @param array<string, mixed> $envelope
	 * @return array{minW: int, minH: int, maxW: int, maxH: int, maxReject: bool}
	 */
	private function resolveImageDimensionBounds(int $w, int $h, array $envelope, ?InputfieldFile $inputfield = null): array
	{
		return $this->rollbackManager()->resolveImageDimensionBounds($w, $h, $envelope, $inputfield);
	}

	/**
	 * Validate `minWidth`/`minHeight`, enforce `maxReject` / `dimensionsByAspectRatio`,
	 * and apply server-side `maxWidth`/`maxHeight` constraints on uploaded images.
	 *
	 * @param array<string, mixed> $envelope
	 * @throws WireException
	 */
	public function validateAndConstrainUploadedImage(Pageimage $image, array $envelope, ?InputfieldFile $inputfield = null): void
	{
		if (strtolower((string) $image->ext()) === 'svg') {
			return;
		}

		$rawW = $image->width();
		$rawH = $image->height();
		$w = is_int($rawW) ? $rawW : 0;
		$h = is_int($rawH) ? $rawH : 0;
		if ($w <= 0 || $h <= 0) {
			throw new WireException($this->_('Invalid image dimensions.'));
		}
		if ($w > self::MAX_RASTER_AXIS || $h > self::MAX_RASTER_AXIS || ($w * $h) > self::MAX_RASTER_PIXELS) {
			throw new WireException($this->_('Image resolution exceeds maximum safe pixel limit.'));
		}

		$bounds = $this->resolveImageDimensionBounds($w, $h, $envelope, $inputfield);
		$minW = $bounds['minW'];
		$minH = $bounds['minH'];
		if (($minW > 0 && $w < $minW) || ($minH > 0 && $h < $minH)) {
			throw new WireException(
				sprintf($this->_('Image (%dx%d) does not meet minimum size requirements (%dx%d).'), $w, $h, $minW, $minH),
			);
		}

		$maxW = $bounds['maxW'];
		$maxH = $bounds['maxH'];
		if (($maxW > 0 && $w > $maxW) || ($maxH > 0 && $h > $maxH)) {
			if ($bounds['maxReject']) {
				throw new WireException(
					sprintf($this->_('Image (%dx%d) exceeds maximum allowed dimensions (%dx%d).'), $w, $h, $maxW, $maxH),
				);
			}
			$sizer = $this->wire(new ImageSizer($image->filename()));
			$sizer->setUpscaling(false);
			$sizer->setCropping(false);
			$sizer->resize($maxW > 0 ? $maxW : 0, $maxH > 0 ? $maxH : 0);
			clearstatcache(true, $image->filename());
			$dims = @getimagesize($image->filename());
			if (is_array($dims) && (int) $dims[0] > 0 && (int) $dims[1] > 0) {
				$image->setImageInfo([
					'width' => (int) $dims[0],
					'height' => (int) $dims[1],
				]);
			}
			$image->setQuietly('filesize', (int) @filesize($image->filename()));
		}
	}

	/**
	 * Crop an image file in place using `InterventionImage` when installed, or ProcessWire `ImageSizer` as fallback.
	 */
	private function applyCropInPlace(string $filename, string $ext, int $x, int $y, int $width, int $height): bool
	{
		return $this->rollbackManager()->applyCropInPlace($filename, $ext, $x, $y, $width, $height);
	}

	/**
	 * Compute the exact item input ID (`{fieldName}_{context}{hash}`) expected by `InputfieldFile::processInputFile()`.
	 */
	public function resolvePagefileInputId(Inputfield $inputfield, Pagefile $pagefile, string $fallbackName): string
	{
		return $this->itemSerializer()->resolvePagefileInputId($inputfield, $pagefile, $fallbackName);
	}

	/**
	 * Locate a `Pagefile` in `$pagefiles` by hash or basename.
	 */
	private function findPagefileByHashOrName(Pagefiles $pagefiles, string $hash, string $name): ?Pagefile
	{
		if ($hash !== '') {
			foreach ($pagefiles as $pf) {
				if ($pf instanceof Pagefile && (string) $pf->hash === $hash) {
					return $pf;
				}
			}
		}
		if ($name !== '') {
			$found = $pagefiles->get(basename($name));
			if ($found instanceof Pagefile) {
				return $found;
			}
		}

		return null;
	}

	/**
	 * Detect the active upload field key inside `$_FILES`.
	 *
	 * @param array<string, mixed> $filesBag
	 */
	private function detectFilesKey(array $filesBag, string $inputName): string
	{
		foreach (['files', 'file', $inputName] as $candidate) {
			if ($candidate !== '' && isset($filesBag[$candidate]) && is_array($filesBag[$candidate])) {
				return $candidate;
			}
		}
		foreach ($filesBag as $key => $entry) {
			if (is_string($key) && $key !== '' && is_array($entry)) {
				return $key;
			}
		}

		return '';
	}

	/**
	 * Browse items from the registered `MediaLibraryProviderInterface` when `allowLibrary` is enabled on the field.
	 *
	 * @param array<string, mixed> $envelope
	 * @param array<string, mixed> $requestPayload
	 * @return array<string, mixed>
	 */
	private function executeLibraryBrowse(array $envelope, array $requestPayload, User $user): array
	{
		if (empty($envelope['allowLibrary'])) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Library selection is not enabled for this field.'),
			];
		}

		$provider = React::instance($this)->mediaLibrary();
		if ($provider === null) {
			return [
				'ok' => false,
				'status' => 404,
				'error' => $this->_('Media library provider is not available.'),
			];
		}

		$isImage = !empty($envelope['isImage']);
		$params = [
			'q' => is_scalar($requestPayload['q'] ?? null) ? trim((string) $requestPayload['q']) : '',
			'kind' => is_scalar($requestPayload['kind'] ?? null) && trim((string) $requestPayload['kind']) !== ''
				? strtolower(trim((string) $requestPayload['kind']))
				: ($isImage ? 'image' : ''),
			'folder' => is_scalar($requestPayload['folder'] ?? null) ? trim((string) $requestPayload['folder']) : '',
			'page' => max(1, (int) ($requestPayload['page'] ?? 1)),
			'limit' => max(1, min(100, (int) ($requestPayload['limit'] ?? 24))),
			'extensions' => is_array($envelope['extensions'] ?? null) ? $envelope['extensions'] : [],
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
	 * Resolve a single library item descriptor when `allowLibrary` is enabled on the field.
	 *
	 * @param array<string, mixed> $envelope
	 * @param array<string, mixed> $requestPayload
	 * @return array<string, mixed>
	 */
	private function executeLibraryResolve(array $envelope, array $requestPayload, User $user): array
	{
		if (empty($envelope['allowLibrary'])) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Library selection is not enabled for this field.'),
			];
		}

		$provider = React::instance($this)->mediaLibrary();
		if ($provider === null) {
			return [
				'ok' => false,
				'status' => 404,
				'error' => $this->_('Media library provider is not available.'),
			];
		}

		$id = is_scalar($requestPayload['id'] ?? null) ? trim((string) $requestPayload['id']) : '';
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
	 * Attach a resolved library item into the target `Pagefiles` field by validating and copying its file.
	 *
	 * @param array<string, mixed> $resolved
	 * @param array<string, mixed> $envelope
	 * @param array<string, mixed> $requestPayload
	 * @return array<string, mixed>
	 */
	private function executeLibraryAttach(
		array $resolved,
		array $envelope,
		array $requestPayload,
		Pagefiles $pagefiles,
		InputfieldFile $inputfield,
		string $inputName,
		bool $noLang,
		User $user,
	): array {
		if (empty($envelope['allowLibrary'])) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Library selection is not enabled for this field.'),
			];
		}

		$provider = React::instance($this)->mediaLibrary();
		if ($provider === null) {
			return [
				'ok' => false,
				'status' => 404,
				'error' => $this->_('Media library provider is not available.'),
			];
		}

		$id = is_scalar($requestPayload['id'] ?? null) ? trim((string) $requestPayload['id']) : '';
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

		$localPath = is_string($item['localPath'] ?? null) ? trim($item['localPath']) : '';
		if ($localPath === '' || is_link($localPath) || !is_file($localPath)) {
			return [
				'ok' => false,
				'status' => 422,
				'error' => $this->_('Library item does not have a local file available for attachment.'),
			];
		}

		$isImage = !empty($envelope['isImage']) || $pagefiles instanceof Pageimages;
		$allowedExts = $this->resolveAllowedExtensions($inputfield, $envelope, $isImage);
		$allowSvg = in_array('svg', $allowedExts, true);
		$resolvedInputMax = $this->resolveInputfieldMaxFiles($inputfield);
		$envelopeMax = max(0, (int) ($envelope['maxFiles'] ?? 0));
		$maxFiles = $resolvedInputMax > 0 ? $resolvedInputMax : $envelopeMax;
		$overwrite = (bool) $inputfield->overwrite || !empty($envelope['overwrite']);

		$filename = basename(is_string($item['filename'] ?? null) && trim($item['filename']) !== '' ? $item['filename'] : $localPath);
		$cleanFilename = (string) $this->wire()->sanitizer->filename($filename, Sanitizer::translate);
		if ($cleanFilename === '') {
			$cleanFilename = $filename;
		}
		$ext = strtolower((string) pathinfo($cleanFilename, PATHINFO_EXTENSION));
		if ($allowedExts !== [] && !in_array($ext, $allowedExts, true)) {
			return [
				'ok' => false,
				'status' => 422,
				'error' => $this->_('File upload failed validation.'),
			];
		}

		if ($maxFiles > 1 && $pagefiles->count() >= $maxFiles) {
			$matchesExisting = $overwrite && ($pagefiles->get($cleanFilename) instanceof Pagefile || $pagefiles->get($filename) instanceof Pagefile);
			if (!$matchesExisting) {
				return [
					'ok' => false,
					'status' => 422,
					'error' => sprintf($this->_('Maximum file limit (%d) reached.'), $maxFiles),
				];
			}
		}

		$tempDir = $this->wire()->files->tempDir('rw-lib-attach-' . (int) $user->id . '-' . bin2hex(random_bytes(4)));
		$tempPath = rtrim((string) $tempDir->get(), '/\\') . '/';
		$backupDirObj = null;
		$backups = [];
		$orderedNamesBefore = [];
		$added = null;
		try {
			$stagedPath = $tempPath . $cleanFilename;
			$this->wire()->files->copy($localPath, $stagedPath);
			if (!is_file($stagedPath) || is_link($stagedPath)) {
				return [
					'ok' => false,
					'status' => 422,
					'error' => $this->_('File upload failed validation.'),
				];
			}

			$valErr = $this->fileValidator()->validate($stagedPath, $ext, $isImage, $allowSvg);
			if ($valErr !== null) {
				return [
					'ok' => false,
					'status' => 422,
					'error' => $valErr,
				];
			}

			if ($this->wire()->sanitizer->validateFile($stagedPath, ['pagefile' => null]) === false) {
				return [
					'ok' => false,
					'status' => 422,
					'error' => $this->_('File upload validation failed.'),
				];
			}

			// Pre-validate raster image bounds before touching live Pagefiles
			if ($isImage && $ext !== 'svg') {
				$imgInfo = @getimagesize($stagedPath);
				if (!is_array($imgInfo) || (int) $imgInfo[0] <= 0 || (int) $imgInfo[1] <= 0) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => $this->_('File upload failed validation.'),
					];
				}
				$imgW = (int) $imgInfo[0];
				$imgH = (int) $imgInfo[1];
				if ($imgW > self::MAX_RASTER_AXIS || $imgH > self::MAX_RASTER_AXIS || ($imgW * $imgH) > self::MAX_RASTER_PIXELS) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => $this->_('File upload failed validation.'),
					];
				}
				$bounds = $this->resolveImageDimensionBounds($imgW, $imgH, $envelope, $inputfield);
				if (($bounds['minW'] > 0 && $imgW < $bounds['minW']) || ($bounds['minH'] > 0 && $imgH < $bounds['minH'])) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => sprintf($this->_('Image (%dx%d) does not meet minimum size (%dx%d).'), $imgW, $imgH, $bounds['minW'], $bounds['minH']),
					];
				}
				if (
					$bounds['maxReject']
					&& (($bounds['maxW'] > 0 && $imgW > $bounds['maxW']) || ($bounds['maxH'] > 0 && $imgH > $bounds['maxH']))
				) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => sprintf($this->_('Image (%dx%d) exceeds maximum allowed dimensions (%dx%d).'), $imgW, $imgH, $bounds['maxW'], $bounds['maxH']),
					];
				}
			}

			// Snapshot existing live files before mutating for rollback safety
			if (($maxFiles === 1 || $overwrite) && $pagefiles->count() > 0) {
				$backupDirObj = $this->wire()->files->tempDir('rw-lib-bak-' . bin2hex(random_bytes(4)));
				$backupDir = (string) $backupDirObj->get();
				if (!is_dir($backupDir)) {
					$this->wire()->files->mkdir($backupDir, true);
				}
				$idxPos = 0;
				foreach ($pagefiles as $pfExisting) {
					if (!$pfExisting instanceof Pagefile) {
						continue;
					}
					$existingBase = (string) $pfExisting->basename;
					$orderedNamesBefore[] = $existingBase;
					if ($maxFiles === 1 || strcasecmp($existingBase, $cleanFilename) === 0) {
						$snap = $this->snapshotPagefileForRollback($pfExisting, $backupDir, $noLang, $idxPos);
						if ($snap !== null) {
							$backups[] = $snap;
						}
					}
					$idxPos++;
				}
			}

			if ($maxFiles === 1 && $pagefiles->count() > 0) {
				$pagefiles->removeAll();
				$this->flushPagefilesSaveHooks($resolved, $pagefiles);
			} elseif ($overwrite && $pagefiles->count() > 0) {
				$removedMatch = false;
				foreach ($pagefiles as $pfExisting) {
					if ($pfExisting instanceof Pagefile && strcasecmp((string) $pfExisting->basename, $cleanFilename) === 0) {
						$pagefiles->remove($pfExisting);
						$removedMatch = true;
					}
				}
				if ($removedMatch) {
					$this->flushPagefilesSaveHooks($resolved, $pagefiles);
				}
			}

			$pagefiles->add($stagedPath);
			$added = $pagefiles->last();
			if (!$added instanceof Pagefile) {
				if ($backups !== []) {
					$this->restoreUploadBackups($resolved, $pagefiles, [], $backups, $orderedNamesBefore, $maxFiles);
				}
				return [
					'ok' => false,
					'status' => 422,
					'error' => $this->_('File upload failed validation.'),
				];
			}

			if ($added instanceof Pageimage) {
				$this->validateAndConstrainUploadedImage($added, $envelope, $inputfield);
				$added->removeVariations();
			}

			$altText = is_string($item['alt'] ?? null) ? trim($item['alt']) : '';
			if ($altText !== '') {
				$added->description = $altText;
			}

			$this->persistPagefiles($resolved, $pagefiles, $maxFiles);

			$sortIndex = max(0, $pagefiles->count() - 1);
			$serialized = $this->serializeMediaItem($added, $inputfield, $inputName, $sortIndex, $noLang, false);

			return [
				'ok' => true,
				'item' => $serialized,
				'uploaded' => [$serialized],
			];
		} catch (\Throwable $e) {
			if ($added instanceof Pagefile) {
				if ($added instanceof Pageimage) {
					$added->removeVariations();
				}
				$addedPath = (string) $added->filename();
				$pagefiles->remove($added);
				if ($addedPath !== '' && is_file($addedPath)) {
					$this->wire()->files->unlink($addedPath);
				}
			}
			if ($backups !== []) {
				$this->restoreUploadBackups($resolved, $pagefiles, [], $backups, $orderedNamesBefore, $maxFiles);
			}
			$isInternalWireException = $e instanceof WireDatabaseException
				|| $e instanceof WireDatabaseQueryException
				|| $e instanceof WireFilesException;
			$isSafeClientException = ($e instanceof WireException && !$isInternalWireException)
				|| (bool) $this->wire()->config->debug;

			return [
				'ok' => false,
				'status' => 422,
				'error' => $isSafeClientException ? $e->getMessage() : $this->_('File upload failed validation.'),
			];
		} finally {
			$tempDir->remove();
			if ($backupDirObj !== null) {
				$backupDirObj->remove();
			}
		}
	}

	/**
	 * Normalize single or multi-file `$_FILES[key]` arrays into a list of single-file entries.
	 *
	 * @param array<string, mixed> $rawEntry
	 * @return list<array{name: string, tmp_name: string, size: int, error: int}>
	 */
	private function normalizeSingleFileEntries(array $rawEntry): array
	{
		return MediaRollbackManager::normalizeSingleFileEntries($rawEntry);
	}
}
