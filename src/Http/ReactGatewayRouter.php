<?php

declare(strict_types=1);

namespace Totoglu\React\Http;

use ProcessWire\HookEvent;
use ProcessWire\React;
use ProcessWire\User;
use ProcessWire\Wire;
use ProcessWire\WireDatabaseException;
use ProcessWire\WireDatabaseQueryException;
use ProcessWire\WireException;
use ProcessWire\WireFilesException;
use ProcessWire\WirePermissionException;
use Totoglu\React\Relation\RelationItem;
use Totoglu\React\Security\AccessGuard;
use Totoglu\React\Theme\ThemePreset;
use Totoglu\React\Viewport\MarkupReactViewport;

/**
 * ReactGatewayRouter
 *
 * Handles `/_react/*` HTTP JSON/multipart endpoints (`viewport`, `workspace-prefs`,
 * `presence`, `relation`, `media`, `tiptap`, `icons`, `command-search`) with bounded JSON parsing,
 * ProcessWire CSRF enforcement, signed HMAC state verification, and RBAC scoping.
 */
final class ReactGatewayRouter extends Wire
{
	/**
	 * Actions on `/_react/relation` that mutate server state and require CSRF validation.
	 *
	 * @var list<string>
	 */
	private const array MUTATING_RELATION_ACTIONS = [
		'quick_create',
		'o2m_link',
		'o2m_unlink',
	];

	/**
	 * Core actions on `/_react/viewport` that mutate server state or user preferences and require CSRF validation.
	 * Pluggable viewport modes can declare additional mutating actions via `MarkupReactViewport::modeMutatingActions()`.
	 *
	 * @var list<string>
	 */
	private const array MUTATING_VIEWPORT_ACTIONS = [
		'bulk_action',
		'row_action',
		'toolbar_action',
		'empty_trash',
		'update_field',
		'toggle_field',
		'reorder',
		'quick_create',
		'save_quick_edit',
		'save_view',
		'delete_view',
		'toggle_column',
		'reset_columns',
		'export',
		'sort',
		'switch_view_mode',
		'select_view',
		'reset_filters',
	];

	/**
	 * Base client state keys accepted on `/_react/viewport` round-trips.
	 *
	 * @var list<string>
	 */
	private const array BASE_MUTABLE_STATE_KEYS = [
		'searchQuery',
		'filterValues',
		'sortField',
		'sortDirection',
		'page',
		'limit',
		'selectedIds',
		'hiddenColumns',
		'activeView',
		'viewMode',
		'quickEditRecordId',
	];

	public function __construct(private React $react)
	{
		parent::__construct();
	}

	private static function scalarString(mixed $value, string $default = ''): string
	{
		return is_scalar($value) ? (string) $value : $default;
	}

	/**
	 * @return list<string>
	 */
	private static function scalarStringList(mixed $value, int $maxItems = 500): array
	{
		if (!is_array($value)) {
			return [];
		}
		$out = [];
		foreach ($value as $item) {
			if (!is_scalar($item)) {
				continue;
			}
			$out[] = (string) $item;
			if (count($out) >= $maxItems) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Decode a JSON request body with strict byte-size and nesting-depth bounds.
	 *
	 * @param callable(int): string $readRawStream
	 * @return array<string, mixed>|null
	 */
	public function decodeJsonRequestBody(
		callable $readRawStream,
		int $maxBytes = 2097152,
		int $maxDepth = 64,
	): ?array {
		$safeMaxBytes = max(1, $maxBytes);
		if (
			isset($_SERVER['CONTENT_LENGTH'])
			&& is_numeric($_SERVER['CONTENT_LENGTH'])
			&& (int) $_SERVER['CONTENT_LENGTH'] > $safeMaxBytes
		) {
			return null;
		}

		$rawBody = $readRawStream($safeMaxBytes + 1);
		if ($rawBody === '' || strlen($rawBody) > $safeMaxBytes) {
			return null;
		}

		$decoded = json_decode($rawBody, true, max(1, $maxDepth));

		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * Verify CSRF token (`X-CSRF-TOKEN`, `X-XSRF-TOKEN`, or form payload token) for mutating `/_react/*` requests.
	 *
	 * @param array<string, mixed> $requestPayload
	 */
	public function verifyRequestCsrf(array $requestPayload): bool
	{
		try {
			$csrf = $this->wire()->session->CSRF;
			$expectedName = (string) $csrf->getTokenName();
			$expectedValue = (string) $csrf->getTokenValue();
			if ($expectedValue === '') {
				return false;
			}

			$headerValue = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
			if ($headerValue !== '' && hash_equals($expectedValue, $headerValue)) {
				return true;
			}

			$xsrfValue = trim((string) ($_SERVER['HTTP_X_XSRF_TOKEN'] ?? ''));
			if ($xsrfValue !== '') {
				$decodedXsrf = rawurldecode($xsrfValue);
				if (hash_equals($expectedValue, $xsrfValue) || hash_equals($expectedValue, $decodedXsrf)) {
					return true;
				}
			}

			if (isset($requestPayload['csrf']) && is_array($requestPayload['csrf'])) {
				$rawCsrf = $requestPayload['csrf']['value'] ?? '';
				$suppliedValue = is_scalar($rawCsrf) ? (string) $rawCsrf : '';
				if ($suppliedValue !== '' && hash_equals($expectedValue, $suppliedValue)) {
					return true;
				}
			}

			if ($expectedName !== '' && isset($requestPayload[$expectedName]) && is_scalar($requestPayload[$expectedName])) {
				$suppliedValue = (string) $requestPayload[$expectedName];
				if ($suppliedValue !== '' && hash_equals($expectedValue, $suppliedValue)) {
					return true;
				}
			}

			return (bool) $csrf->hasValidToken('', false);
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Emit standard security headers and JSON-encode an API gateway response.
	 *
	 * @param array<string, mixed> $response
	 */
	public function respondJson(array $response, string $cacheControl = 'no-store'): string
	{
		if (!headers_sent()) {
			header('Content-Type: application/json; charset=UTF-8');
			header('X-Content-Type-Options: nosniff');
			if ($cacheControl !== '') {
				header('Cache-Control: ' . $cacheControl);
			}
		}

		$status = (int) ($response['status'] ?? (!empty($response['ok']) ? 200 : 400));
		unset($response['status']);
		http_response_code($status);

		return (string) json_encode(
			$response,
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}

	/**
	 * Determine whether an exception message is safe to expose to non-debug HTTP clients.
	 */
	private function isClientSafeException(\Throwable $e): bool
	{
		if ((bool) $this->wire()->config->debug) {
			return true;
		}

		$isInternalWireException = $e instanceof WireDatabaseException
			|| $e instanceof WireDatabaseQueryException
			|| $e instanceof WireFilesException;

		return ($e instanceof WireException && !$isInternalWireException)
			|| $e instanceof \InvalidArgumentException
			|| $e instanceof \DomainException;
	}

	/**
	 * Execute a gateway HTTP callback and map unexpected internal exceptions to safe JSON responses.
	 *
	 * @param callable(): array<string, mixed> $callback
	 */
	private function respondJsonGuarded(
		callable $callback,
		string $logPrefix,
		string $fallbackError,
		string $cacheControl = 'no-store',
	): string {
		try {
			return $this->respondJson($callback(), $cacheControl);
		} catch (WirePermissionException $e) {
			$msg = trim($e->getMessage());

			return $this->respondJson([
				'ok' => false,
				'status' => 403,
				'error' => $msg !== '' ? $msg : $this->_('Access denied.'),
			], $cacheControl);
		} catch (\Throwable $e) {
			$this->wire()->log->error($logPrefix . ': ' . $e->getMessage());
			$isSafe = $this->isClientSafeException($e);

			return $this->respondJson([
				'ok' => false,
				'status' => 422,
				'error' => $isSafe ? $e->getMessage() : $fallbackError,
			], $cacheControl);
		}
	}

	/**
	 * Resolve a `MarkupReactViewport` module instance by short class name.
	 */
	public function resolveViewportInstance(string $viewportClass): MarkupReactViewport
	{
		$shortName = str_contains($viewportClass, '\\')
			? substr($viewportClass, strrpos($viewportClass, '\\') + 1)
			: $viewportClass;

		$modules = $this->wire()->modules;
		if ($shortName !== '') {
			try {
				if ($modules->isInstalled($shortName)) {
					$mod = $modules->get($shortName);
					if ($mod instanceof MarkupReactViewport) {
						return clone $mod;
					}
				}
			} catch (\Throwable) {
				// Fallback below
			}
		}

		$cleanClass = ltrim(trim($viewportClass), '\\');
		$candidates = [];
		if (
			$cleanClass !== ''
			&& str_contains($cleanClass, '\\')
			&& preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*$/', $cleanClass) === 1
		) {
			$candidates[] = $cleanClass;
		}
		if ($shortName !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $shortName) === 1) {
			$candidates[] = 'ProcessWire\\' . $shortName;
		}

		foreach ($candidates as $fqcn) {
			if (is_subclass_of($fqcn, MarkupReactViewport::class)) {
				$rc = new \ReflectionClass($fqcn);
				if (!$rc->isAbstract() && !$rc->isInterface() && !$rc->isTrait()) {
					/** @var MarkupReactViewport $inst */
					$inst = $rc->newInstance();
					$this->wire($inst);
					$inst->init();

					return $inst;
				}
			}
		}

		if ($shortName === 'MarkupReactCards') {
			return $this->react->cards();
		}

		return $this->react->table();
	}

	/**
	 * Handle JSON viewport requests sent to `/_react/viewport`.
	 */
	public function handleViewportRequest(HookEvent $event): string
	{
		$payload = $this->react->readJsonRequestBody() ?? [];

		if ($payload === []) {
			$post = $this->wire()->input->post->getArray();
			if (is_array($post) && $post !== []) {
				$payload = $post;
			}
		}

		$payload['_requestMethod'] = strtoupper(trim((string) ($this->wire()->input->requestMethod() ?: 'POST')));

		return $this->respondJsonGuarded(
			fn(): array => $this->handleViewportAction($payload, true),
			'React viewport error',
			$this->_('Viewport request failed.'),
		);
	}

	/**
	 * Execute a signed viewport action and return the structured response array.
	 *
	 * @param array<string, mixed> $requestPayload
	 * @return array{ok: bool, status?: int, error?: string, viewport?: array<string, mixed>}
	 */
	public function handleViewportAction(array $requestPayload, bool $enforceCsrf = false): array
	{
		$user = $this->wire()->user;
		if (!AccessGuard::isAuthenticated($user)) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Authentication required.'),
			];
		}

		$stateToken = trim(self::scalarString($requestPayload['stateToken'] ?? ''));
		$action = trim(self::scalarString($requestPayload['action'] ?? 'fetch', 'fetch'));
		$actionPayload = isset($requestPayload['payload']) && is_array($requestPayload['payload'])
			? $requestPayload['payload']
			: $requestPayload;

		if (in_array($action, self::MUTATING_VIEWPORT_ACTIONS, true)) {
			$reqMethod = strtoupper(trim(self::scalarString($requestPayload['_requestMethod'] ?? (!$this->wire()->config->cli ? (string) $this->wire()->input->requestMethod() : ''))));
			if ($reqMethod !== '' && $reqMethod !== 'POST') {
				return [
					'ok' => false,
					'status' => 405,
					'error' => $this->_('Method not allowed. POST required.'),
				];
			}
			if ((bool) $this->wire()->config->demo) {
				return [
					'ok' => false,
					'status' => 403,
					'error' => $this->_('Mutations are disabled in demo mode.'),
				];
			}
		}

		if ($stateToken === '') {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('Missing viewport stateToken.'),
			];
		}

		$verifier = $this->react->table();
		$envelope = $verifier->verifyViewportState($stateToken);
		if ($envelope === null) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Invalid or expired viewport stateToken.'),
			];
		}

		if ($enforceCsrf && in_array($action, self::MUTATING_VIEWPORT_ACTIONS, true)) {
			if (!$this->verifyRequestCsrf($requestPayload)) {
				return [
					'ok' => false,
					'status' => 419,
					'error' => $this->_('CSRF token validation failed.'),
				];
			}
		}

		$viewportClass = (string) ($envelope['viewportClass'] ?? 'MarkupReactTable');
		$viewport = $this->resolveViewportInstance($viewportClass);
		$viewport->resetViewportState();
		$viewport->fill($envelope);

		$clientState = isset($requestPayload['state']) && is_array($requestPayload['state'])
			? $requestPayload['state']
			: [];
		if (array_key_exists('viewMode', $clientState)) {
			$candidateMode = strtolower(trim(self::scalarString($clientState['viewMode'])));
			$allowedModes = is_array($envelope['allowedViewModes'] ?? null) ? $envelope['allowedViewModes'] : ['table', 'cards'];
			if ($candidateMode !== '' && in_array($candidateMode, $allowedModes, true)) {
				$viewport->viewMode = $candidateMode;
			}
		}

		$modeMutatingActions = $viewport->allMutatingActions();
		if (in_array($action, $modeMutatingActions, true)) {
			$reqMethod = strtoupper(trim(self::scalarString($requestPayload['_requestMethod'] ?? (!$this->wire()->config->cli ? (string) $this->wire()->input->requestMethod() : ''))));
			if ($reqMethod !== '' && $reqMethod !== 'POST') {
				return [
					'ok' => false,
					'status' => 405,
					'error' => $this->_('Method not allowed. POST required.'),
				];
			}
			if ((bool) $this->wire()->config->demo) {
				return [
					'ok' => false,
					'status' => 403,
					'error' => $this->_('Mutations are disabled in demo mode.'),
				];
			}
			if ($enforceCsrf && !$this->verifyRequestCsrf($requestPayload)) {
				return [
					'ok' => false,
					'status' => 419,
					'error' => $this->_('CSRF token validation failed.'),
				];
			}
		}

		$candidateState = $clientState;
		if (isset($clientState['modeState']) && is_array($clientState['modeState'])) {
			$candidateState = array_replace($clientState['modeState'], $clientState);
		}
		$allowedMutableStateKeys = array_values(array_unique(array_merge(
			self::BASE_MUTABLE_STATE_KEYS,
			$viewport->allMutableStateKeys()
		)));
		$safeClientState = [];
		$safeModeState = [];
		foreach ($allowedMutableStateKeys as $stateKey) {
			if (!array_key_exists($stateKey, $candidateState) || $stateKey === 'viewMode') {
				continue;
			}
			$rawStateVal = $candidateState[$stateKey];
			if ($stateKey === 'page') {
				$safeClientState['pageNum'] = is_numeric($rawStateVal) ? max(1, (int) $rawStateVal) : 1;
			} elseif ($stateKey === 'limit') {
				if (is_numeric($rawStateVal)) {
					$safeClientState['limit'] = max(1, min(500, (int) $rawStateVal));
				}
			} elseif ($stateKey === 'sortDirection') {
				if (is_string($rawStateVal)) {
					$dir = strtolower(trim($rawStateVal));
					if (in_array($dir, ['asc', 'desc'], true)) {
						$safeClientState['sortDirection'] = $dir;
					}
				}
			} elseif (in_array($stateKey, ['searchQuery', 'sortField', 'activeView', 'quickEditRecordId'], true)) {
				if (is_scalar($rawStateVal)) {
					$safeClientState[$stateKey] = (string) $rawStateVal;
				}
			} elseif (in_array($stateKey, ['selectedIds', 'hiddenColumns'], true)) {
				if (is_array($rawStateVal)) {
					$safeClientState[$stateKey] = self::scalarStringList($rawStateVal, 500);
				}
			} elseif ($stateKey === 'filterValues') {
				if (is_array($rawStateVal)) {
					$cleanFilterValues = [];
					foreach ($rawStateVal as $fk => $fv) {
						if (is_string($fk) && is_scalar($fv)) {
							$cleanFilterValues[$fk] = $fv;
						}
					}
					$safeClientState['filterValues'] = $cleanFilterValues;
				}
			} elseif (property_exists($viewport, $stateKey)) {
				$safeClientState[$stateKey] = $rawStateVal;
			} else {
				$safeModeState[$stateKey] = $rawStateVal;
			}
		}
		if ($safeClientState !== []) {
			$viewport->fill($safeClientState);
		}
		if ($safeModeState !== []) {
			$viewport->modeState = array_replace($viewport->modeState, $safeModeState);
			$viewport->applyModeSignedState($viewport->modeState);
		}

		try {
			$updatedViewport = $viewport->executeAction($action, $actionPayload);
		} catch (WirePermissionException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$this->wire()->log->error('React viewport error: ' . $e->getMessage());
			$isSafe = $this->isClientSafeException($e) || (bool) $this->wire()->config->debug;

			return [
				'ok' => false,
				'status' => 422,
				'error' => $isSafe ? $e->getMessage() : $this->_('Viewport action failed.'),
			];
		}

		if (isset($updatedViewport['ok']) && $updatedViewport['ok'] === false) {
			return [
				'ok' => false,
				'status' => 422,
				'error' => (string) ($updatedViewport['error'] ?? $this->_('Viewport action failed.')),
				'viewport' => $updatedViewport,
			];
		}

		return [
			'ok' => true,
			'status' => 200,
			'viewport' => $updatedViewport,
		];
	}

	private function canAccessWorkspacePrefs(User $user): bool
	{
		return AccessGuard::isAuthenticatedOrSuperuser($user)
			&& (React::checkAccess(['user' => $user]) || $user->hasPermission('page-edit'));
	}

	/**
	 * Handle JSON workspace preference mutations sent to `/_react/workspace-prefs`.
	 */
	public function handleWorkspacePrefsRequest(HookEvent $event): string
	{
		$user = $this->wire()->user;
		if (!$this->canAccessWorkspacePrefs($user)) {
			return $this->respondJson([
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Workspace or page edit access required.'),
			]);
		}

		$payload = $this->react->readJsonRequestBody() ?? [];

		if ($payload === []) {
			$post = $this->wire()->input->post->getArray();
			if (is_array($post) && $post !== []) {
				$payload = $post;
			}
		}

		$payload['_requestMethod'] = strtoupper(trim((string) ($this->wire()->input->requestMethod() ?: 'POST')));

		return $this->respondJsonGuarded(
			fn(): array => $this->handleWorkspacePrefsAction($payload, true, $user),
			'React workspace-prefs error',
			$this->_('Workspace preference request failed.'),
		);
	}

	/**
	 * Execute a workspace preference action and return the reconciled preference state.
	 *
	 * @param array<string, mixed> $requestPayload
	 * @return array{
	 *     ok: bool,
	 *     status?: int,
	 *     error?: string,
	 *     preferences?: array<string, mixed>,
	 *     themeMode?: string,
	 *     themePreset?: string,
	 *     userThemePreset?: string,
	 *     siteDefaultThemePreset?: string,
	 *     themeCss?: string,
	 *     shellLayout?: string,
	 *     userShellLayout?: string,
	 *     siteDefaultShellLayout?: string,
	 *     sidebarCollapsed?: bool,
	 *     availableShellLayouts?: list<array<string, mixed>>,
	 *     preset?: array<string, mixed>
	 * }
	 */
	public function handleWorkspacePrefsAction(array $requestPayload, bool $enforceCsrf = false, ?User $user = null): array
	{
		$resolvedUser = $user ?? $this->wire()->user;
		if (!$this->canAccessWorkspacePrefs($resolvedUser)) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Workspace or page edit access required.'),
			];
		}

		$reqMethod = strtoupper(trim((string) ($requestPayload['_requestMethod'] ?? (!$this->wire()->config->cli ? (string) $this->wire()->input->requestMethod() : ''))));
		if ($reqMethod !== '' && $reqMethod !== 'POST') {
			return [
				'ok' => false,
				'status' => 405,
				'error' => $this->_('Method not allowed. POST required.'),
			];
		}

		if ($enforceCsrf && !$this->verifyRequestCsrf($requestPayload)) {
			return [
				'ok' => false,
				'status' => 419,
				'error' => $this->_('CSRF token validation failed.'),
			];
		}

		$action = strtolower(trim(self::scalarString($requestPayload['action'] ?? 'save', 'save')));
		if ($action === '') {
			$action = 'save';
		}
		$allowedPrefActions = [
			'save',
			'toggle_favorite',
			'set_favorites',
			'toggle_widget',
			'reorder_widgets',
			'resize_widget',
			'reset',
			'export_layout',
			'import_layout',
			'set_theme_mode',
			'set_theme_preset',
			'set_shell_layout',
			'set_sidebar_collapsed',
		];
		if (!in_array($action, $allowedPrefActions, true)) {
			return [
				'ok' => false,
				'status' => 422,
				'error' => $this->_('Unsupported workspace preference action.'),
			];
		}
		if ($action !== 'export_layout' && (bool) $this->wire()->config->demo) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Mutations are disabled in demo mode.'),
			];
		}
		$store = $this->react->workspacePreferences();

		if ($action === 'import_layout') {
			$rawPreset = $requestPayload['preset'] ?? $requestPayload;
			if (is_string($rawPreset)) {
				if (strlen($rawPreset) > 65536) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => $this->_('Dashboard layout preset exceeds maximum size.'),
					];
				}
				$decodedPreset = json_decode($rawPreset, true, 16);
				if (json_last_error() !== JSON_ERROR_NONE || !is_array($decodedPreset)) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => $this->_('Invalid JSON format in dashboard layout preset.'),
					];
				}
				$rawPreset = $decodedPreset;
			}
			if (!is_array($rawPreset)) {
				return [
					'ok' => false,
					'status' => 422,
					'error' => $this->_('Dashboard layout preset must be a JSON object.'),
				];
			}

			$layoutTarget = isset($rawPreset['layout']) && is_array($rawPreset['layout']) ? $rawPreset['layout'] : $rawPreset;
			$validatedLayout = $this->validateWorkspaceThemeAndLayoutFields($layoutTarget, $resolvedUser);
			if (isset($validatedLayout['errorResponse'])) {
				return $validatedLayout['errorResponse'];
			}
			$validatedPayload = $validatedLayout['payload'];
			if (isset($rawPreset['layout']) && is_array($rawPreset['layout'])) {
				$rawPreset['layout'] = $validatedPayload;
			} else {
				$rawPreset = $validatedPayload;
			}

			try {
				$store->importPreset($rawPreset, $resolvedUser);
				if (array_key_exists('themeMode', $validatedPayload) && is_string($validatedPayload['themeMode'])) {
					$this->syncAdminDarkModeMeta($validatedPayload['themeMode'], $resolvedUser);
				}
			} catch (\InvalidArgumentException $e) {
				return [
					'ok' => false,
					'status' => 422,
					'error' => $e->getMessage(),
				];
			}
		} elseif ($action === 'set_theme_mode') {
			$rawModeInput = $requestPayload['themeMode'] ?? 'system';
			$resolvedMode = $this->validateThemeModeInput($rawModeInput, false);
			if ($resolvedMode === null) {
				return [
					'ok' => false,
					'status' => 422,
					'error' => $this->_('Invalid themeMode value.'),
				];
			}
			$store->setThemeMode($resolvedMode, $resolvedUser);
			$this->syncAdminDarkModeMeta($resolvedMode, $resolvedUser);
		} elseif ($action === 'set_theme_preset') {
			$rawPresetInput = $requestPayload['themePreset'] ?? '';
			$resolvedPreset = $this->validateThemePresetInput($rawPresetInput);
			if ($resolvedPreset === null) {
				return [
					'ok' => false,
					'status' => 422,
					'error' => $this->_('Invalid themePreset value.'),
				];
			}
			$store->setThemePreset($resolvedPreset, $resolvedUser);
		} elseif ($action === 'set_shell_layout') {
			$rawLayoutInput = array_key_exists('shellLayout', $requestPayload)
				? $requestPayload['shellLayout']
				: ($requestPayload['layout'] ?? '');
			$resolvedLayout = $this->validateShellLayoutInput($rawLayoutInput);
			if ($resolvedLayout === null) {
				return [
					'ok' => false,
					'status' => 422,
					'error' => $this->_('Invalid shellLayout value.'),
				];
			}
			$store->setShellLayout($resolvedLayout, $resolvedUser);
		} elseif ($action === 'set_sidebar_collapsed') {
			$rawCollapsed = array_key_exists('collapsed', $requestPayload)
				? $requestPayload['collapsed']
				: ($requestPayload['sidebarCollapsed'] ?? null);
			$collapsed = $this->parseStrictBool($rawCollapsed);
			if ($collapsed === null) {
				return [
					'ok' => false,
					'status' => 422,
					'error' => $this->_('Invalid collapsed value.'),
				];
			}
			$store->setSidebarCollapsed($collapsed, $resolvedUser);
		} elseif ($action === 'save') {
			$validated = $this->validateWorkspaceThemeAndLayoutFields($requestPayload, $resolvedUser);
			if (isset($validated['errorResponse'])) {
				return $validated['errorResponse'];
			}
			$savePayload = $validated['payload'];
			$store->savePreferences($savePayload, $resolvedUser);
			if (array_key_exists('themeMode', $savePayload) && is_string($savePayload['themeMode'])) {
				$this->syncAdminDarkModeMeta($savePayload['themeMode'], $resolvedUser);
			}
		} elseif ($action !== 'export_layout') {
			match ($action) {
				'toggle_favorite' => $store->toggleFavorite(self::scalarString($requestPayload['workspaceId'] ?? ''), $resolvedUser),
				'set_favorites' => $store->savePreferences(['favorites' => is_array($requestPayload['favorites'] ?? null) ? $requestPayload['favorites'] : []], $resolvedUser),
				'toggle_widget' => $store->toggleWidgetVisibility(
					self::scalarString($requestPayload['widgetId'] ?? ''),
					array_key_exists('visible', $requestPayload) ? (bool) $requestPayload['visible'] : null,
					$resolvedUser
				),
				'reorder_widgets' => $store->reorderWidgets(is_array($requestPayload['widgetOrder'] ?? null) ? $requestPayload['widgetOrder'] : [], $resolvedUser),
				'resize_widget' => $store->setWidgetSize(
					self::scalarString($requestPayload['widgetId'] ?? ''),
					self::scalarString($requestPayload['size'] ?? 'md', 'md'),
					$resolvedUser
				),
				'reset' => $store->reset($resolvedUser),
			};
		}

		$isLightweightPrefAction = in_array($action, [
			'set_theme_mode',
			'set_theme_preset',
			'set_shell_layout',
			'set_sidebar_collapsed',
		], true);
		$themeService = $this->react->theme();
		if ($isLightweightPrefAction) {
			$accessibleWorkspaces = [];
			$accessibleWidgets = null;
			$reconciled = $store->load($resolvedUser);
		} else {
			$accessibleWorkspaces = $this->react->workspaces()->accessible($resolvedUser);
			$accessibleWidgets = $this->react->widgets()->accessible($resolvedUser);
			$reconciled = $store->reconcile($accessibleWorkspaces, $accessibleWidgets, $resolvedUser);
		}

		$response = [
			'ok' => true,
			'status' => 200,
			'preferences' => $reconciled,
			'themeMode' => $themeService->resolveEffectiveThemeMode($resolvedUser),
			'themePreset' => $themeService->activePreset($resolvedUser)->value,
			'userThemePreset' => $themeService->userPresetOverride($resolvedUser),
			'siteDefaultThemePreset' => $themeService->siteDefaultPreset()->value,
			'themeCss' => $themeService->resolveThemeTokenCss($resolvedUser),
			'shellLayout' => $this->react->resolveEffectiveShellLayout($resolvedUser),
			'userShellLayout' => $this->react->userShellLayoutOverride($resolvedUser),
			'siteDefaultShellLayout' => $this->react->siteDefaultShellLayout(),
			'sidebarCollapsed' => $this->react->resolveSidebarCollapsed($resolvedUser),
			'availableShellLayouts' => $this->react->shellLayouts()->toArray(),
		];

		if ($action === 'export_layout') {
			$response['preset'] = $store->exportPreset($accessibleWorkspaces, $accessibleWidgets, $resolvedUser);
		}

		return $response;
	}

	/**
	 * Validate optional `themeMode`, `themePreset`, and `shellLayout` fields in bulk `save` / `import_layout` payloads.
	 *
	 * @param array<string, mixed> $payload
	 * @return array{payload: array<string, mixed>, errorResponse?: array{ok: bool, status: int, error: string}}
	 */
	private function validateWorkspaceThemeAndLayoutFields(array $payload, User $user): array
	{
		if (array_key_exists('themeMode', $payload)) {
			$mode = $this->validateThemeModeInput($payload['themeMode'], true);
			if ($mode === null) {
				return [
					'payload' => $payload,
					'errorResponse' => [
						'ok' => false,
						'status' => 422,
						'error' => $this->_('Invalid themeMode value.'),
					],
				];
			}
			$payload['themeMode'] = $mode;
		}
		if (array_key_exists('themePreset', $payload)) {
			$preset = $this->validateThemePresetInput($payload['themePreset']);
			if ($preset === null) {
				return [
					'payload' => $payload,
					'errorResponse' => [
						'ok' => false,
						'status' => 422,
						'error' => $this->_('Invalid themePreset value.'),
					],
				];
			}
			$payload['themePreset'] = $preset;
		}
		if (array_key_exists('shellLayout', $payload)) {
			$layout = $this->validateShellLayoutInput($payload['shellLayout']);
			if ($layout === null) {
				return [
					'payload' => $payload,
					'errorResponse' => [
						'ok' => false,
						'status' => 422,
						'error' => $this->_('Invalid shellLayout value.'),
					],
				];
			}
			$payload['shellLayout'] = $layout;
		}

		return ['payload' => $payload];
	}

	private function validateThemeModeInput(mixed $raw, bool $allowEmpty): ?string
	{
		if (!is_string($raw) && !is_int($raw)) {
			return null;
		}
		$mode = strtolower(trim((string) $raw));
		if ($mode === 'auto' || $mode === '-1') {
			$mode = 'system';
		} elseif ($mode === '1') {
			$mode = 'dark';
		} elseif ($mode === '0') {
			$mode = 'light';
		}
		if ($mode === '') {
			if (!$allowEmpty) {
				return null;
			}
		} elseif (!in_array($mode, ['light', 'dark', 'system'], true)) {
			return null;
		}
		$adminSettings = $this->wire()->config->AdminThemeUikit;
		if (is_array($adminSettings) && !empty($adminSettings['noDarkMode'])) {
			return 'light';
		}

		return $mode;
	}

	private function validateThemePresetInput(mixed $raw): ?string
	{
		if (!is_string($raw)) {
			return null;
		}
		$clean = strtolower(trim($raw));
		if ($clean === '' || $clean === 'default') {
			return '';
		}
		$preset = ThemePreset::tryFrom($clean);
		if ($preset === null || ($preset === ThemePreset::Custom && !$this->react->theme()->hasValidCustomTokens())) {
			return null;
		}

		return $preset->value;
	}

	private function validateShellLayoutInput(mixed $raw): ?string
	{
		if (!is_string($raw)) {
			return null;
		}
		$clean = strtolower(trim($raw));
		if ($clean === '' || $clean === 'default') {
			return '';
		}

		return $this->react->shellLayouts()->has($clean) ? $clean : null;
	}

	private function syncAdminDarkModeMeta(string $mode, User $user): void
	{
		$metaValue = match ($mode) {
			'dark' => 1,
			'light' => 0,
			default => -1,
		};
		$user->meta('adminDarkMode', $metaValue);
	}

	private function parseStrictBool(mixed $value): ?bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value)) {
			if ($value === 1) {
				return true;
			}
			if ($value === 0) {
				return false;
			}

			return null;
		}
		if (is_string($value)) {
			$norm = strtolower(trim($value));
			if ($norm === 'true' || $norm === '1') {
				return true;
			}
			if ($norm === 'false' || $norm === '0') {
				return false;
			}
		}

		return null;
	}

	/**
	 * Handle JSON concurrent edit presence requests sent to `/_react/presence`.
	 */
	public function handlePresenceRequest(HookEvent $event): string
	{
		$user = $this->wire()->user;
		if (!AccessGuard::isAuthenticated($user) || !React::checkAccess(['user' => $user])) {
			return $this->respondJson([
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Workspace access required.'),
			]);
		}

		$payload = $this->react->readJsonRequestBody() ?? [];

		if ($payload === []) {
			$post = $this->wire()->input->post->getArray();
			if (is_array($post) && $post !== []) {
				$payload = $post;
			}
		}

		$payload['_requestMethod'] = strtoupper(trim((string) ($this->wire()->input->requestMethod() ?: 'POST')));

		return $this->respondJsonGuarded(
			fn(): array => $this->handlePresenceAction($payload, true, $user),
			'React presence error',
			$this->_('Presence request failed.'),
		);
	}

	/**
	 * Execute a concurrent edit presence action (`heartbeat`, `leave`, `saved`).
	 *
	 * @param array<string, mixed> $requestPayload
	 * @return array{ok: bool, status?: int, error?: string, presence?: array<string, mixed>}
	 */
	public function handlePresenceAction(array $requestPayload, bool $enforceCsrf = false, ?User $user = null): array
	{
		$resolvedUser = $user ?? $this->wire()->user;
		if (!AccessGuard::isAuthenticated($resolvedUser) || !React::checkAccess(['user' => $resolvedUser])) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Workspace access required.'),
			];
		}

		$reqMethod = strtoupper(trim((string) ($requestPayload['_requestMethod'] ?? (!$this->wire()->config->cli ? (string) $this->wire()->input->requestMethod() : ''))));
		if ($reqMethod !== '' && $reqMethod !== 'POST') {
			return [
				'ok' => false,
				'status' => 405,
				'error' => $this->_('Method not allowed. POST required.'),
			];
		}

		if ($enforceCsrf && !$this->verifyRequestCsrf($requestPayload)) {
			return [
				'ok' => false,
				'status' => 419,
				'error' => $this->_('CSRF token validation failed.'),
			];
		}

		if ((bool) $this->wire()->config->demo) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Mutations are disabled in demo mode.'),
			];
		}

		$action = strtolower(trim(self::scalarString($requestPayload['action'] ?? 'heartbeat', 'heartbeat')));
		if ($action === '') {
			$action = 'heartbeat';
		}
		if (!in_array($action, ['heartbeat', 'leave', 'saved'], true)) {
			return [
				'ok' => false,
				'status' => 422,
				'error' => $this->_('Unsupported presence action.'),
			];
		}

		$presenceToken = trim(self::scalarString($requestPayload['presenceToken'] ?? ''));
		$verified = $presenceToken !== '' ? $this->react->verifyPresenceToken($presenceToken, $resolvedUser) : null;
		if ($verified === null) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Invalid or expired presenceToken.'),
			];
		}

		$requestedKey = trim(self::scalarString($requestPayload['resourceKey'] ?? ''));
		if ($requestedKey !== '' && $requestedKey !== $verified['resourceKey']) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Presence token does not match requested resource.'),
			];
		}

		if ($action === 'saved' && $verified['canMarkSaved'] !== true) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('You do not have permission to mark this resource as saved.'),
			];
		}

		$store = $this->react->presence();
		$resourceKey = $verified['resourceKey'];
		$clientId = self::scalarString($requestPayload['clientId'] ?? '');

		$snapshot = match ($action) {
			'leave' => $store->leave($resourceKey, $resolvedUser, $clientId),
			'saved' => $store->markSaved($resourceKey, $resolvedUser, $clientId),
			default => $store->heartbeat($resourceKey, $resolvedUser, $clientId),
		};

		return [
			'ok' => true,
			'status' => 200,
			'presence' => $snapshot,
		];
	}

	/**
	 * Handle JSON relation requests sent to `/_react/relation`.
	 */
	public function handleRelationRequest(HookEvent $event): string
	{
		$payload = $this->react->readJsonRequestBody() ?? [];

		if ($payload === []) {
			$input = $this->wire()->input;
			$post = $input->post->getArray();
			if (is_array($post) && $post !== []) {
				$payload = $post;
			} else {
				$get = $input->get->getArray();
				if (is_array($get) && $get !== []) {
					$payload = $get;
				}
			}
		}

		$payload['_requestMethod'] = strtoupper(trim((string) ($this->wire()->input->requestMethod() ?: 'POST')));

		return $this->respondJsonGuarded(
			fn(): array => $this->handleRelationAction($payload, true),
			'React relation error',
			$this->_('Relation request failed.'),
		);
	}

	/**
	 * Execute a signed relation action (`search`, `tree`, `hydrate`, `o2m_list`, `quick_create`, `o2m_link`, `o2m_unlink`).
	 *
	 * @param array<string, mixed> $requestPayload
	 * @return array<string, mixed>
	 */
	public function handleRelationAction(array $requestPayload, bool $enforceCsrf = false, ?User $user = null): array
	{
		$resolvedUser = $user ?? $this->wire()->user;
		if (!AccessGuard::isAuthenticated($resolvedUser)) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Authentication required.'),
			];
		}

		$token = trim(self::scalarString($requestPayload['relationToken'] ?? ''));
		if ($token === '') {
			return [
				'ok' => false,
				'status' => 400,
				'error' => $this->_('Missing relationToken.'),
			];
		}

		$config = $this->react->relationSigner()->verify($token, (int) $resolvedUser->id);
		if ($config === null) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Invalid or expired relationToken.'),
			];
		}

		$action = strtolower(trim(self::scalarString($requestPayload['action'] ?? 'search', 'search')));
		if (in_array($action, self::MUTATING_RELATION_ACTIONS, true)) {
			$reqMethod = strtoupper(trim(self::scalarString($requestPayload['_requestMethod'] ?? (!$this->wire()->config->cli ? (string) $this->wire()->input->requestMethod() : ''))));
			if ($reqMethod !== '' && $reqMethod !== 'POST') {
				return [
					'ok' => false,
					'status' => 405,
					'error' => $this->_('Method not allowed. POST required.'),
				];
			}
			if ((bool) $this->wire()->config->demo) {
				return [
					'ok' => false,
					'status' => 403,
					'error' => $this->_('Mutations are disabled in demo mode.'),
				];
			}
			if (!empty($config['readOnly'])) {
				return [
					'ok' => false,
					'status' => 403,
					'error' => $this->_('Relation field is read-only.'),
				];
			}
			if ($enforceCsrf && !$this->verifyRequestCsrf($requestPayload)) {
				return [
					'ok' => false,
					'status' => 419,
					'error' => $this->_('CSRF token validation failed.'),
				];
			}
		}

		$registry = $this->react->relations();
		$cardinality = strtolower((string) ($config['cardinality'] ?? 'm2o'));
		$dependsValue = $requestPayload['dependsValue'] ?? null;

		$activeResource = strtolower(trim((string) ($config['resource'] ?? 'page')));
		$dependsMap = is_array($config['dependsResourceMap'] ?? null) ? $config['dependsResourceMap'] : [];
		if ($dependsMap !== [] && is_scalar($dependsValue)) {
			$depKey = trim((string) $dependsValue);
			if ($depKey !== '' && isset($dependsMap[$depKey]) && is_string($dependsMap[$depKey])) {
				$activeResource = strtolower(trim($dependsMap[$depKey]));
			}
		}

		$allowedResources = is_array($config['allowedResources'] ?? null)
			? array_values(array_map(static fn($r): string => strtolower(trim((string) $r)), $config['allowedResources']))
			: [];
		if ($cardinality === 'm2a' && $allowedResources === []) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('No allowed resources configured for this polymorphic field.'),
			];
		}

		$requestedResource = strtolower(trim(self::scalarString($requestPayload['resource'] ?? '')));
		if ($requestedResource !== '' && $requestedResource !== '_all') {
			if ($cardinality === 'm2a') {
				if (!in_array($requestedResource, $allowedResources, true)) {
					return [
						'ok' => false,
						'status' => 403,
						'error' => $this->_('Requested resource is not permitted for this polymorphic field.'),
					];
				}
				$activeResource = $requestedResource;
			} elseif ($dependsMap !== [] && in_array($requestedResource, array_values($dependsMap), true)) {
				$activeResource = $requestedResource;
			}
		}

		$users = $this->wire()->users;
		$previousUser = $this->wire()->user;
		$switchedUser = false;
		if ((int) $previousUser->id !== (int) $resolvedUser->id) {
			$users->setCurrentUser($resolvedUser);
			$switchedUser = true;
		}

		try {
			if ($action === 'search') {
				$queryParams = [
					'q' => mb_substr(trim(self::scalarString($requestPayload['q'] ?? '')), 0, 250),
					'page' => is_numeric($requestPayload['page'] ?? null) ? max(1, (int) $requestPayload['page']) : 1,
					'limit' => is_numeric($requestPayload['limit'] ?? null)
						? max(1, min(100, (int) $requestPayload['limit']))
						: max(1, min(100, (int) ($config['limit'] ?? 25))),
					'dependsValue' => $dependsValue,
					'exclude' => is_array($requestPayload['exclude'] ?? null) ? array_slice($requestPayload['exclude'], 0, 500) : [],
				];

				if ($cardinality === 'm2a' && ($requestedResource === '' || $requestedResource === '_all')) {
					$targets = $allowedResources !== [] ? $allowedResources : [$activeResource];
					$mergedItems = [];
					$totalCount = 0;
					$hasMoreAny = false;
					$perResourceLimit = max(5, (int) ceil($queryParams['limit'] / max(1, count($targets))));
					foreach ($targets as $resName) {
						if (!$registry->has($resName)) {
							continue;
						}
						$sub = $registry->get($resName)->query(
							array_replace($queryParams, ['limit' => $perResourceLimit]),
							$config
						);
						foreach ($sub['items'] as $item) {
							$mergedItems[] = $item->toArray();
						}
						$totalCount += $sub['total'];
						$hasMoreAny = $hasMoreAny || $sub['hasMore'];
					}

					return [
						'ok' => true,
						'status' => 200,
						'resource' => '_all',
						'items' => $mergedItems,
						'total' => $totalCount,
						'hasMore' => $hasMoreAny,
					];
				}

				if (!$registry->has($activeResource)) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => sprintf($this->_('Unknown relation resource "%s".'), $activeResource),
					];
				}

				$res = $registry->get($activeResource)->query($queryParams, $config);

				return [
					'ok' => true,
					'status' => 200,
					'resource' => $activeResource,
					'items' => array_map(static fn(RelationItem $i): array => $i->toArray(), $res['items']),
					'total' => $res['total'],
					'hasMore' => $res['hasMore'],
				];
			}

			if ($action === 'tree') {
				if (!$registry->has($activeResource)) {
					return ['ok' => false, 'status' => 422, 'error' => $this->_('Unknown relation resource.')];
				}
				$parentId = $requestPayload['parentId'] ?? ($config['parentId'] ?? 0);
				$nodes = $registry->get($activeResource)->tree(
					is_numeric($parentId) ? (int) $parentId : self::scalarString($parentId),
					$config
				);

				return [
					'ok' => true,
					'status' => 200,
					'items' => array_map(static fn(RelationItem $i): array => $i->toArray(), $nodes),
				];
			}

			if ($action === 'hydrate') {
				$rawValues = is_array($requestPayload['values'] ?? null) ? array_slice($requestPayload['values'], 0, 500) : [];
				if ($cardinality === 'm2a') {
					$tokens = self::scalarStringList($rawValues, 500);
					$items = $registry->hydrateMorphTokens($tokens, $allowedResources, $config);
				} else {
					if (!$registry->has($activeResource)) {
						return ['ok' => false, 'status' => 422, 'error' => $this->_('Unknown relation resource.')];
					}
					$cleanVals = [];
					foreach ($rawValues as $rv) {
						if (is_int($rv) || is_string($rv)) {
							$cleanVals[] = $rv;
						}
					}
					$items = $registry->get($activeResource)->hydrate($cleanVals, $config);
					if ($items === [] && $cleanVals !== [] && $dependsMap !== []) {
						foreach (array_unique(array_values($dependsMap)) as $altRes) {
							$altName = strtolower(trim((string) $altRes));
							if ($altName === '' || $altName === $activeResource || !$registry->has($altName)) {
								continue;
							}
							$items = $registry->get($altName)->hydrate($cleanVals, $config);
							if ($items !== []) {
								break;
							}
						}
					}
				}

				return [
					'ok' => true,
					'status' => 200,
					'items' => array_map(static fn(RelationItem $i): array => $i->toArray(), $items),
				];
			}

			if ($action === 'o2m_list') {
				$targetRes = strtolower(trim((string) ($config['targetResource'] ?? $activeResource)));
				$ownerId = $config['ownerId'] ?? '';
				$foreignField = trim((string) ($config['foreignField'] ?? ''));
				if (!$registry->has($targetRes) || $ownerId === '' || $ownerId === 0 || $foreignField === '') {
					return ['ok' => true, 'status' => 200, 'items' => [], 'total' => 0, 'hasMore' => false];
				}
				$res = $registry->get($targetRes)->queryReverse(
					is_int($ownerId) ? $ownerId : self::scalarString($ownerId),
					$foreignField,
					[
						'q' => mb_substr(trim(self::scalarString($requestPayload['q'] ?? '')), 0, 250),
						'page' => is_numeric($requestPayload['page'] ?? null) ? max(1, (int) $requestPayload['page']) : 1,
						'limit' => is_numeric($requestPayload['limit'] ?? null)
							? max(1, min(100, (int) $requestPayload['limit']))
							: max(1, min(100, (int) ($config['limit'] ?? 25))),
					],
					$config
				);

				return [
					'ok' => true,
					'status' => 200,
					'items' => array_map(static fn(RelationItem $i): array => $i->toArray(), $res['items']),
					'total' => $res['total'],
					'hasMore' => $res['hasMore'],
				];
			}

			if ($action === 'quick_create') {
				if (empty($config['creatable'])) {
					return ['ok' => false, 'status' => 403, 'error' => $this->_('Inline creation is not enabled for this field.')];
				}
				$createRes = $cardinality === 'o2m'
					? strtolower(trim((string) ($config['targetResource'] ?? $activeResource)))
					: $activeResource;
				if (!$registry->has($createRes)) {
					return ['ok' => false, 'status' => 422, 'error' => $this->_('Unknown relation resource.')];
				}
				$createPayload = is_array($requestPayload['payload'] ?? null) ? $requestPayload['payload'] : $requestPayload;
				$created = $registry->get($createRes)->quickCreate($createPayload, $config);

				return [
					'ok' => true,
					'status' => 200,
					'item' => $created->toArray(),
				];
			}

			if ($action === 'o2m_link' || $action === 'o2m_unlink') {
				if ($cardinality !== 'o2m') {
					return [
						'ok' => false,
						'status' => 403,
						'error' => $this->_('O2M relation action requires cardinality o2m.'),
					];
				}
				if ($action === 'o2m_link' && array_key_exists('allowLink', $config) && !$config['allowLink']) {
					return ['ok' => false, 'status' => 403, 'error' => $this->_('Linking existing records is not enabled for this field.')];
				}
				if ($action === 'o2m_unlink' && array_key_exists('allowUnlink', $config) && !$config['allowUnlink']) {
					return ['ok' => false, 'status' => 403, 'error' => $this->_('Unlinking records is not enabled for this field.')];
				}
				$targetRes = strtolower(trim((string) ($config['targetResource'] ?? $activeResource)));
				$ownerId = $config['ownerId'] ?? '';
				$foreignField = trim((string) ($config['foreignField'] ?? ''));
				$targetVal = $requestPayload['targetValue'] ?? ($requestPayload['id'] ?? '');
				$cleanOwner = is_int($ownerId) ? $ownerId : self::scalarString($ownerId);
				$cleanTarget = is_int($targetVal) ? $targetVal : self::scalarString($targetVal);
				if (!$registry->has($targetRes) || $cleanOwner === '' || $cleanOwner === 0 || $foreignField === '' || $cleanTarget === '') {
					return ['ok' => false, 'status' => 422, 'error' => $this->_('Missing ownerId, foreignField, or targetValue.')];
				}

				$adapter = $registry->get($targetRes);
				$ok = $action === 'o2m_link'
					? $adapter->link($cleanOwner, $foreignField, $cleanTarget, $config)
					: $adapter->unlink($cleanOwner, $foreignField, $cleanTarget, $config);

				if (!$ok) {
					return [
						'ok' => false,
						'status' => 422,
						'error' => $this->_('Operation denied or failed.'),
					];
				}

				$refreshed = $adapter->queryReverse($cleanOwner, $foreignField, ['page' => 1, 'limit' => $config['limit'] ?? 25], $config);

				return [
					'ok' => true,
					'status' => 200,
					'items' => array_map(static fn(RelationItem $i): array => $i->toArray(), $refreshed['items']),
					'total' => $refreshed['total'],
					'hasMore' => $refreshed['hasMore'],
				];
			}

			return [
				'ok' => false,
				'status' => 400,
				'error' => sprintf($this->_('Unsupported relation action "%s".'), $action),
			];
		} catch (WirePermissionException $e) {
			$msg = trim($e->getMessage());

			return [
				'ok' => false,
				'status' => 403,
				'error' => $msg !== '' ? $msg : $this->_('Access denied.'),
			];
		} catch (\Throwable $e) {
			$isInternalWireException = $e instanceof WireDatabaseException
				|| $e instanceof WireDatabaseQueryException
				|| $e instanceof WireFilesException;
			$isClientException = ($e instanceof WireException && !$isInternalWireException)
				|| $e instanceof \InvalidArgumentException
				|| $e instanceof \DomainException;
			if (!$isClientException) {
				$this->wire()->log->error('React relation error: ' . $e->getMessage());
			}
			$isSafeClientException = $isClientException || (bool) $this->wire()->config->debug;

			return [
				'ok' => false,
				'status' => 422,
				'error' => $isSafeClientException ? $e->getMessage() : $this->_('Relation request failed.'),
			];
		} finally {
			if ($switchedUser) {
				$users->setCurrentUser($previousUser);
			}
		}
	}

	/**
	 * Handle multipart/JSON media requests sent to `/_react/media`.
	 */
	public function handleMediaRequest(HookEvent $event): string
	{
		$payload = [];
		$contentType = strtolower(trim((string) ($_SERVER['CONTENT_TYPE'] ?? '')));
		if (str_contains($contentType, 'application/json')) {
			$payload = $this->react->readJsonRequestBody() ?? [];
		}

		if ($payload === []) {
			$post = $this->wire()->input->post->getArray();
			if (is_array($post) && $post !== []) {
				$payload = $post;
			} elseif (!str_contains($contentType, 'application/json') && !str_contains($contentType, 'multipart/form-data')) {
				$payload = $this->react->readJsonRequestBody() ?? [];
			}
		}

		$payload['_requestMethod'] = strtoupper(trim((string) ($this->wire()->input->requestMethod() ?: 'POST')));

		return $this->respondJsonGuarded(
			fn(): array => $this->handleMediaAction($payload, true),
			'React media error',
			$this->_('Media request failed.'),
		);
	}

	/**
	 * Execute a signed media action (`upload`, `replace`, `transform`, `inspect`) via `MediaGateway`.
	 *
	 * @param array<string, mixed> $requestPayload
	 * @param array<string, mixed>|null $uploadedFiles
	 * @return array<string, mixed>
	 */
	public function handleMediaAction(
		array $requestPayload,
		bool $enforceCsrf = false,
		?User $user = null,
		?array $uploadedFiles = null,
	): array {
		return $this->react->media()->handleAction($requestPayload, $enforceCsrf, $user, $uploadedFiles);
	}

	/**
	 * Handle `GET` / `POST` editor link, image, variation, and upload requests sent to `/_react/tiptap`.
	 */
	public function handleTiptapRequest(HookEvent $event): string
	{
		$reqMethod = strtoupper(trim((string) ($this->wire()->input->requestMethod() ?: 'GET')));
		$payload = [];
		$get = $this->wire()->input->get->getArray();
		if (is_array($get) && $get !== []) {
			$payload = $get;
		}

		if ($reqMethod !== 'GET' && $reqMethod !== 'HEAD') {
			$contentType = strtolower(trim((string) ($_SERVER['CONTENT_TYPE'] ?? '')));
			$bodyData = [];
			if (str_contains($contentType, 'application/json')) {
				$bodyData = $this->react->readJsonRequestBody() ?? [];
			}
			if ($bodyData === []) {
				$post = $this->wire()->input->post->getArray();
				if (is_array($post) && $post !== []) {
					$bodyData = $post;
				} elseif (!str_contains($contentType, 'application/json') && !str_contains($contentType, 'multipart/form-data')) {
					$bodyData = $this->react->readJsonRequestBody() ?? [];
				}
			}
			if ($bodyData !== []) {
				$payload = array_merge($payload, $bodyData);
			}
		}

		$payload['_requestMethod'] = $reqMethod;

		return $this->respondJsonGuarded(
			fn(): array => $this->handleTiptapAction($payload, true),
			'React tiptap error',
			$this->_('Editor media request failed.'),
		);
	}

	/**
	 * Execute a signed Tiptap link/media action (`pages`, `files`, `images`, `inspectImage`, `resize`, `upload`).
	 *
	 * @param array<string, mixed> $requestPayload
	 * @param array<string, mixed>|null $uploadedFiles
	 * @return array<string, mixed>
	 */
	public function handleTiptapAction(
		array $requestPayload,
		bool $enforceCsrf = false,
		?User $user = null,
		?array $uploadedFiles = null,
	): array {
		return $this->react->tiptap()->handleAction($requestPayload, $enforceCsrf, $user, $uploadedFiles);
	}

	/**
	 * Handle read-only vector icon catalog queries and microtask hydration requests sent to `/_react/icons`.
	 */
	public function handleIconsRequest(HookEvent $event): string
	{
		$get = $this->wire()->input->get->getArray();
		$payload = is_array($get) ? $get : [];
		$payload['_requestMethod'] = strtoupper(trim((string) ($this->wire()->input->requestMethod() ?: 'GET')));

		return $this->respondJson($this->handleIconsAction($payload), 'public, max-age=3600');
	}

	/**
	 * Execute a read-only `/_react/icons` action (`query` or `hydrate`).
	 *
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	public function handleIconsAction(array $params): array
	{
		$rawMethod = $params['_requestMethod'] ?? 'GET';
		$reqMethod = strtoupper(trim(is_scalar($rawMethod) ? (string) $rawMethod : 'GET'));
		if ($reqMethod !== '' && $reqMethod !== 'GET' && $reqMethod !== 'HEAD') {
			return [
				'ok' => false,
				'status' => 405,
				'error' => $this->_('Method not allowed. GET required.'),
			];
		}

		$rawAction = $params['action'] ?? 'query';
		$action = strtolower(trim(is_scalar($rawAction) ? (string) $rawAction : 'query'));
		if ($action === 'hydrate') {
			$rawNamesParam = $params['names'] ?? '';
			$rawNames = substr(trim(is_scalar($rawNamesParam) ? (string) $rawNamesParam : ''), 0, 4096);
			$parts = $rawNames !== ''
				? array_values(array_filter(array_map('trim', explode(',', $rawNames)), static fn(string $s): bool => $s !== ''))
				: [];

			return [
				'ok' => true,
				'status' => 200,
				'icons' => $this->react->icons()->hydrateIcons($parts),
			];
		}

		$rawQuery = $params['q'] ?? '';
		$rawCategory = $params['category'] ?? 'all';
		$rawStyle = $params['style'] ?? 'all';
		$query = substr(trim(is_scalar($rawQuery) ? (string) $rawQuery : ''), 0, 120);
		$category = substr(trim(is_scalar($rawCategory) ? (string) $rawCategory : 'all'), 0, 80);
		$style = substr(trim(is_scalar($rawStyle) ? (string) $rawStyle : 'all'), 0, 20);
		$offset = is_numeric($params['offset'] ?? null) ? max(0, min(10000, (int) $params['offset'])) : 0;
		$limit = is_numeric($params['limit'] ?? null) ? max(1, min(200, (int) $params['limit'])) : 96;
		$includeMeta = !empty($params['meta']);

		$res = $this->react->icons()->queryCatalog($query, $category, $style, $offset, $limit, $includeMeta);
		$res['status'] = 200;

		return $res;
	}

	/**
	 * Handle read-only command palette record search requests sent to `/_react/command-search`.
	 */
	public function handleCommandSearchRequest(HookEvent $event): string
	{
		$input = $this->wire()->input;
		$get = $input->get->getArray();
		$payload = is_array($get) ? $get : [];
		if (!array_key_exists('q', $payload)) {
			$rawQ = $input->get('q');
			if ($rawQ !== null) {
				$payload['q'] = $rawQ;
			}
		}
		$payload['_requestMethod'] = strtoupper(trim((string) ($this->wire()->input->requestMethod() ?: 'GET')));

		return $this->respondJsonGuarded(
			fn(): array => $this->handleCommandSearchAction($payload),
			'React command-search error',
			$this->_('Search request failed.'),
			'no-store, private',
		);
	}

	/**
	 * Execute an RBAC-scoped read-only `/_react/command-search` query.
	 *
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	public function handleCommandSearchAction(array $params, ?User $user = null): array
	{
		$resolvedUser = $user ?? $this->wire()->user;
		if (
			!AccessGuard::isAuthenticatedOrSuperuser($resolvedUser)
			|| (!React::checkAccess(['user' => $resolvedUser]) && !$resolvedUser->hasPermission('page-edit'))
		) {
			return [
				'ok' => false,
				'status' => 403,
				'error' => $this->_('Workspace or page edit access required.'),
			];
		}

		$reqMethod = strtoupper(trim(self::scalarString($params['_requestMethod'] ?? 'GET', 'GET')));
		if ($reqMethod !== '' && $reqMethod !== 'GET' && $reqMethod !== 'HEAD') {
			return [
				'ok' => false,
				'status' => 405,
				'error' => $this->_('Method not allowed. GET required.'),
			];
		}

		$rawQuery = $params['q'] ?? '';
		$queryStr = is_string($rawQuery) || is_numeric($rawQuery) ? (string) $rawQuery : '';
		$cleanQuery = mb_substr(trim($queryStr), 0, 80, 'UTF-8');
		$limit = is_numeric($params['limit'] ?? null) ? (int) $params['limit'] : 16;
		$perProviderLimit = is_numeric($params['perProviderLimit'] ?? null) ? (int) $params['perProviderLimit'] : 5;

		$items = $this->react->commandSearch()->search($cleanQuery, $resolvedUser, $limit, $perProviderLimit);

		return [
			'ok' => true,
			'status' => 200,
			'query' => $cleanQuery,
			'items' => $items,
		];
	}
}
