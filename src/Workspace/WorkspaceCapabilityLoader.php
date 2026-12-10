<?php

declare(strict_types=1);

namespace Totoglu\React\Workspace;

use ProcessWire\Module;
use ProcessWire\React;
use ProcessWire\Wire;

/**
 * Pull-discovery loader for downstream ProcessWire modules declaring `reactCapabilities`
 * in `getModuleInfo()`. Reads `Modules::getModuleInfo('*')` without instantiating module
 * PHP files and lazily pulls installed modules on demand per capability.
 */
final class WorkspaceCapabilityLoader extends Wire
{
	/** @var array<string, list<string>>|null */
	private ?array $capabilityModulesIndex = null;

	/** @var array<string, bool> */
	private array $pulledCapabilities = [];

	/** @var array<string, bool> */
	private array $pulledCapabilityModules = [];

	/**
	 * Discover installed modules declaring `reactCapabilities` without loading their PHP files.
	 *
	 * @return array<string, list<string>>
	 */
	public function discoverCapabilityModules(): array
	{
		if ($this->capabilityModulesIndex !== null) {
			return $this->capabilityModulesIndex;
		}

		$index = [];
		foreach (React::CAPABILITIES as $cap) {
			$index[$cap] = [];
		}

		$modules = $this->wire()->modules;
		$allInfo = $modules->getModuleInfo('*');

		if (!is_array($allInfo)) {
			return $this->capabilityModulesIndex = $index;
		}

		foreach ($allInfo as $info) {
			if (!is_array($info)) {
				continue;
			}
			$modName = isset($info['name']) && is_string($info['name']) ? trim($info['name']) : '';
			if ($modName === '' || $modName === 'React' || !$modules->isInstalled($modName)) {
				continue;
			}
			$caps = $info['reactCapabilities'] ?? null;
			if (!is_array($caps)) {
				continue;
			}
			foreach ($caps as $cap) {
				if (!is_string($cap)) {
					continue;
				}
				$cleanCap = trim($cap);
				if (!isset($index[$cleanCap])) {
					continue;
				}
				if (!in_array($modName, $index[$cleanCap], true)) {
					$index[$cleanCap][] = $modName;
				}
			}
		}

		foreach ($index as $cap => $modNames) {
			sort($modNames);
			$index[$cap] = $modNames;
		}

		return $this->capabilityModulesIndex = $index;
	}

	/**
	 * Lazily load installed modules declaring `$capability` in `getModuleInfo()['reactCapabilities']`.
	 * Uses `noPermissionCheck => true, noInstall => true, noThrow => true` so unprivileged admin or guest
	 * contexts never trigger `WirePermissionException`, while registries still enforce per-item RBAC.
	 *
	 * @return list<string> Module class names instantiated/pulled during this call
	 */
	public function pullCapabilities(string $capability): array
	{
		$cleanCap = trim($capability);
		if ($cleanCap === '' || !in_array($cleanCap, React::CAPABILITIES, true)) {
			return [];
		}
		if (isset($this->pulledCapabilities[$cleanCap])) {
			return [];
		}
		$this->pulledCapabilities[$cleanCap] = true;

		$modules = $this->wire()->modules;
		$candidates = $this->discoverCapabilityModules()[$cleanCap] ?? [];
		$pulled = [];

		foreach ($candidates as $moduleName) {
			if (isset($this->pulledCapabilityModules[$moduleName])) {
				continue;
			}
			$this->pulledCapabilityModules[$moduleName] = true;
			if (!$modules->isInstalled($moduleName)) {
				continue;
			}
			try {
				$mod = $modules->getModule($moduleName, [
					'noPermissionCheck' => true,
					'noInstall' => true,
					'noThrow' => true,
				]);
				if ($mod instanceof Module) {
					$pulled[] = $moduleName;
				}
			} catch (\Throwable $e) {
				if (!(bool) $this->wire()->config->demo) {
					$this->wire()->log->error(sprintf('React capability discovery failed for %s: %s', $moduleName, $e->getMessage()));
				}
			}
		}

		return $pulled;
	}

	/**
	 * Reset cached capability discovery and pull-state flags (used on uninstall or cache refresh).
	 */
	public function resetCapabilityCache(): void
	{
		$this->capabilityModulesIndex = null;
		$this->pulledCapabilities = [];
		$this->pulledCapabilityModules = [];
	}
}
