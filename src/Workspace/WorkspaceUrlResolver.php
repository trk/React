<?php

declare(strict_types=1);

namespace Totoglu\React\Workspace;

use ProcessWire\Config;
use ProcessWire\Page;
use ProcessWire\Process;
use ProcessWire\React;
use ProcessWire\Template;
use ProcessWire\Wire;

/**
 * Resolves workspace shell mode, admin/gateway request context, launcher URL,
 * and `ws=1` query parameter propagation for `ProcessWire\React`.
 */
final class WorkspaceUrlResolver extends Wire
{
	private ?string $cachedLauncherUrl = null;
	private ?string $cachedLauncherAdminUrl = null;

	public function __construct(
		private readonly React $react,
	) {
		parent::__construct();
	}

	/**
	 * Invalidate cached `ProcessReactWorkspace` launcher URL lookups.
	 */
	public function resetLauncherCache(): void
	{
		$this->cachedLauncherUrl = null;
		$this->cachedLauncherAdminUrl = null;
	}

	/**
	 * Determine whether ProcessWire field/template/admin-icon hooks should register on the current request.
	 */
	public function shouldRegisterFieldHooks(?string $requestPath = null, ?bool $isCli = null): bool
	{
		$wire = $this->wire();
		$config = $wire->config;
		$cli = $isCli ?? ((bool) $config->cli || PHP_SAPI === 'cli');
		if ($cli) {
			return true;
		}

		$adminTemplates = $config->adminTemplates;
		$adminTemplateNames = is_array($adminTemplates) && $adminTemplates !== []
			? array_map('strval', $adminTemplates)
			: ['admin'];

		$page = $wire->page;
		if (
			$page instanceof Page
			&& $page->template instanceof Template
			&& in_array($page->template->name, $adminTemplateNames, true)
		) {
			return true;
		}

		$rawPath = $requestPath;
		if ($rawPath === null) {
			$parsed = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
			$rawPath = is_string($parsed) ? $parsed : '';
		}
		$normalizedPath = $rawPath !== '' ? rtrim($rawPath, '/') . '/' : '';
		if ($normalizedPath === '') {
			return false;
		}

		$rawAdminUrl = trim((string) $config->urls->admin);
		$adminUrl = $rawAdminUrl !== '' ? rtrim($rawAdminUrl, '/') . '/' : '';
		if ($adminUrl !== '' && str_starts_with($normalizedPath, $adminUrl)) {
			return true;
		}

		$rootPrefix = rtrim((string) ($config->urls->root ?: '/'), '/');
		$reactGatewayPrefix = ($rootPrefix === '' ? '' : $rootPrefix) . '/_react/';

		return str_starts_with($normalizedPath, $reactGatewayPrefix);
	}

	/**
	 * Resolve the active shell execution mode (`'workspace'` or `'admin'`) for a `ProcessReact` request.
	 */
	public function resolveShellMode(?Process $process = null): string
	{
		if ($process instanceof WorkspaceLauncherProcess) {
			return 'workspace';
		}

		if (!$this->react->isWorkspaceHubInstalled()) {
			return 'admin';
		}

		return $this->isWorkspaceContextRequest() ? 'workspace' : 'admin';
	}

	/**
	 * Determine whether the current HTTP request carries an active Workspace shell context.
	 */
	public function isWorkspaceContextRequest(): bool
	{
		$input = $this->wire()->input;
		if ((string) $input->get('ws') === '1' || (string) $input->post('_rw_ws') === '1') {
			return true;
		}
		if ((int) $input->get('modal') === 1 || (string) $input->post('_rw_modal') === '1') {
			return false;
		}

		$shellHeader = strtolower(trim((string) ($_SERVER['HTTP_X_REACT_SHELL'] ?? '')));
		if ($shellHeader === 'workspace') {
			return true;
		}
		if ($shellHeader === 'admin') {
			return false;
		}

		$isInertiaHeader = strtolower(trim((string) ($_SERVER['HTTP_X_INERTIA'] ?? ''))) === 'true';
		if ($isInertiaHeader) {
			$referer = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));
			if ($referer !== '') {
				$parts = parse_url($referer);
				if (is_array($parts)) {
					$queryStr = (string) ($parts['query'] ?? '');
					if ($queryStr !== '') {
						parse_str($queryStr, $queryParams);
						if (($queryParams['ws'] ?? null) === '1') {
							return true;
						}
					}
					$refPath = rtrim((string) ($parts['path'] ?? ''), '/') . '/';
					$launcherPath = rtrim((string) parse_url($this->resolveLauncherUrl(), PHP_URL_PATH), '/') . '/';
					if ($launcherPath !== '/' && $refPath === $launcherPath) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Append `ws=1` to a local ProcessWire admin module URL when appropriate.
	 */
	public function withWorkspaceQuery(string $url): string
	{
		$trimmed = trim($url);
		if (
			$trimmed === ''
			|| str_starts_with($trimmed, '#')
			|| preg_match('/^(?:javascript|mailto|tel|data|blob):/i', $trimmed) === 1
		) {
			return $url;
		}

		$config = $this->wire()->config;
		$parts = parse_url($trimmed);
		if (!is_array($parts)) {
			return $url;
		}

		if (!$this->isLocalUrlHost($parts, $config)) {
			return $url;
		}

		$queryStr = (string) ($parts['query'] ?? '');
		if ($queryStr !== '') {
			parse_str($queryStr, $queryParams);
			if (
				array_key_exists('ws', $queryParams)
				|| ($queryParams['modal'] ?? null) === '1'
				|| isset($queryParams['export'])
				|| isset($queryParams['download_token'])
			) {
				return $url;
			}
		}

		$path = (string) ($parts['path'] ?? '');
		$rawAdminUrl = trim((string) $config->urls->admin);
		if ($rawAdminUrl === '') {
			return $url;
		}
		$adminUrl = rtrim($rawAdminUrl, '/') . '/';
		$launcherPath = rtrim((string) parse_url($this->resolveLauncherUrl(), PHP_URL_PATH), '/') . '/';
		$normalizedPath = $path !== '' ? rtrim($path, '/') . '/' : '';

		if ($normalizedPath !== '') {
			if (
				!str_starts_with($normalizedPath, $adminUrl)
				|| $normalizedPath === $adminUrl
				|| $normalizedPath === $launcherPath
				|| str_starts_with($normalizedPath, $adminUrl . 'login/')
				|| str_contains($normalizedPath, '/_react/')
			) {
				return $url;
			}
		}

		$hashPos = strpos($trimmed, '#');
		$fragment = isset($parts['fragment']) && $parts['fragment'] !== '' ? '#' . $parts['fragment'] : '';
		$withoutFragment = $hashPos !== false ? substr($trimmed, 0, $hashPos) : $trimmed;
		$separator = str_contains($withoutFragment, '?') ? '&' : '?';

		return $withoutFragment . $separator . 'ws=1' . $fragment;
	}

	/**
	 * Strip the `ws` workspace-mode query parameter from a local ProcessWire admin module URL
	 * while preserving all other query parameters and fragments.
	 */
	public function withoutWorkspaceQuery(string $url): string
	{
		$trimmed = trim($url);
		if (
			$trimmed === ''
			|| str_starts_with($trimmed, '#')
			|| preg_match('/^(?:javascript|mailto|tel|data|blob):/i', $trimmed) === 1
		) {
			return $url;
		}

		$config = $this->wire()->config;
		$parts = parse_url($trimmed);
		if (!is_array($parts)) {
			return $url;
		}

		if (!$this->isLocalUrlHost($parts, $config)) {
			return $url;
		}

		$queryStr = (string) ($parts['query'] ?? '');
		if ($queryStr === '') {
			return $url;
		}

		parse_str($queryStr, $queryParams);
		if (!array_key_exists('ws', $queryParams)) {
			return $url;
		}

		$path = (string) ($parts['path'] ?? '');
		$rawAdminUrl = trim((string) $config->urls->admin);
		if ($rawAdminUrl === '') {
			return $url;
		}
		$adminUrl = rtrim($rawAdminUrl, '/') . '/';
		$normalizedPath = $path !== '' ? rtrim($path, '/') . '/' : '';
		if ($normalizedPath !== '' && !str_starts_with($normalizedPath, $adminUrl)) {
			return $url;
		}

		unset($queryParams['ws']);

		$hashPos = strpos($trimmed, '#');
		$withoutFragment = $hashPos !== false ? substr($trimmed, 0, $hashPos) : $trimmed;
		$qPos = strpos($withoutFragment, '?');
		$baseBeforeQuery = $qPos !== false ? substr($withoutFragment, 0, $qPos) : $withoutFragment;
		$fragment = isset($parts['fragment']) && $parts['fragment'] !== '' ? '#' . $parts['fragment'] : '';
		$querySuffix = $queryParams !== []
			? '?' . http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986)
			: '';

		return $baseBeforeQuery . $querySuffix . $fragment;
	}

	/**
	 * Resolve the admin URL of the optional `ProcessReactWorkspace` (`Admin > Workspace`) hub page.
	 */
	public function resolveLauncherUrl(): string
	{
		$config = $this->wire()->config;
		$pages = $this->wire()->pages;
		$adminUrl = (string) $config->urls->admin;

		if ($this->cachedLauncherUrl === null || $this->cachedLauncherAdminUrl !== $adminUrl) {
			$resolvedLauncher = rtrim($adminUrl, '/') . '/workspace/';
			try {
				$wsPage = $pages->get('template=admin, name=workspace, include=all');
				if ($wsPage instanceof Page && $wsPage->id > 0) {
					$resolvedLauncher = (string) $wsPage->url;
				}
			} catch (\Throwable) {
				// Keep default launcher URL
			}
			$this->cachedLauncherAdminUrl = $adminUrl;
			$this->cachedLauncherUrl = $resolvedLauncher;
		}

		return $this->cachedLauncherUrl;
	}

	/**
	 * Determine whether parsed URL parts reference the current ProcessWire host (or a relative URL).
	 *
	 * @param array{scheme?: string, host?: string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string} $parts
	 */
	private function isLocalUrlHost(array $parts, Config $config): bool
	{
		if (!isset($parts['host']) || $parts['host'] === '') {
			return true;
		}

		$currentHost = strtolower((string) ($config->httpHost ?: ''));
		if ($currentHost === '') {
			return true;
		}

		$host = strtolower((string) $parts['host']);
		$targetHost = $host . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');

		return $targetHost === $currentHost || $host === $currentHost;
	}
}
