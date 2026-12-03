<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\AdminTheme;
use ProcessWire\InputfieldWrapper;
use ProcessWire\Page;
use ProcessWire\React;
use ProcessWire\User;
use Totoglu\React\Inertia\EmbeddedAdminPageResponse;
use Totoglu\React\Inertia\ProcessReact;
use Totoglu\React\Workspace\WorkspaceDefinition;
use Totoglu\React\Workspace\WorkspacePreferenceStore;
use function ProcessWire\bootReactForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

if (!class_exists('RwShellLayoutTestProcess', false)) {
	class RwShellLayoutTestProcess extends ProcessReact
	{
		public static function getModuleInfo(): array
		{
			return ['title' => 'Shell Test Process', 'version' => 1];
		}

		public function getWorkspaceDefinition(): WorkspaceDefinition
		{
			return WorkspaceDefinition::fromArray([
				'id' => 'rw-shell-test',
				'title' => 'Shell Test Process',
				'description' => 'Named fixture process for sidebar shell verification.',
				'icon' => 'layout-sidebar',
				'url' => '/processwire/setup/rw-shell-test/',
				'process' => 'RwShellLayoutTestProcess',
				'permission' => 'page-edit',
			]);
		}

		public function getModuleScriptAssets(): array
		{
			return [];
		}
	}
}

beforeEach(function (): void {
	bootReactForTesting();
	$react = React::instance();
	$this->origModuleConfig = wire('modules')->getConfig('React');
	$this->prevUser = wire('user');

	$store = $react->workspacePreferences();
	$superId = (int) (wire('config')->superUserPageID ?: 41);
	$superuser = wire('users')->get($superId);
	if ($superuser instanceof User && $superuser->id > 0) {
		wire('users')->setCurrentUser($superuser);
	}
	$this->superPrefPath = $superuser instanceof User ? $store->filePath($superuser) : '';
	$this->superPrefBackup = ($this->superPrefPath !== '' && is_file($this->superPrefPath))
		? (string) file_get_contents($this->superPrefPath)
		: null;
	if ($this->superPrefPath !== '' && is_file($this->superPrefPath)) {
		@unlink($this->superPrefPath);
	}
});

afterEach(function (): void {
	$react = React::instance();
	wire('modules')->saveConfig('React', is_array($this->origModuleConfig) ? $this->origModuleConfig : []);

	$store = $react->workspacePreferences();
	foreach ([987701, 987702] as $syntheticId) {
		$u = new User();
		wire($u);
		$u->id = $syntheticId;
		$store->reset($u);
	}

	if ($this->superPrefPath !== '') {
		if ($this->superPrefBackup === null) {
			if (is_file($this->superPrefPath)) {
				unlink($this->superPrefPath);
			}
		} else {
			file_put_contents($this->superPrefPath, $this->superPrefBackup);
		}
	}

	if (isset($this->prevUser) && $this->prevUser instanceof User && $this->prevUser->id > 0) {
		wire('users')->setCurrentUser($this->prevUser);
	}
});

test('WorkspacePreferenceStore persists, sanitizes, reconciles, exports, imports, and resets sidebarCollapsed', function (): void {
	$react = React::instance();
	$store = $react->workspacePreferences();

	$editor = new User();
	wire($editor);
	$editor->id = 987701;
	$editor->name = 'rw-shell-pref-editor';
	$store->reset($editor);

	$initial = $store->load($editor);
	expect($initial['sidebarCollapsed'])->toBeFalse()
		->and(array_key_exists('shellLayout', $initial))->toBeFalse()
		->and(WorkspacePreferenceStore::DEFAULT_PREFERENCES['sidebarCollapsed'])->toBeFalse();

	$afterCollapse = $store->setSidebarCollapsed(true, $editor);
	expect($afterCollapse['sidebarCollapsed'])->toBeTrue();

	// Non-boolean values sanitize safely to false
	$store->savePreferences([
		'sidebarCollapsed' => 'not-a-bool',
	], $editor);
	$sanitized = $store->load($editor);
	expect($sanitized['sidebarCollapsed'])->toBeFalse();

	// Reconcile preserves sidebarCollapsed across calls
	$store->savePreferences([
		'favorites' => ['entries', 'stale-mod'],
		'sidebarCollapsed' => true,
	], $editor);
	$reconciled = $store->reconcile(['entries' => ['id' => 'entries', 'title' => 'Entries']], null, $editor);
	expect($reconciled['favorites'])->toBe(['entries'])
		->and($reconciled['sidebarCollapsed'])->toBeTrue();

	// Export and import preset JSON retain sidebarCollapsed (both full envelope and flat import)
	$exported = $store->exportPreset(['entries' => ['id' => 'entries', 'title' => 'Entries']], [], $editor);
	expect($exported['schema'])->toBe(WorkspacePreferenceStore::PRESET_SCHEMA)
		->and($exported['layout']['sidebarCollapsed'])->toBeTrue()
		->and(array_key_exists('shellLayout', $exported['layout']))->toBeFalse();

	$reset = $store->reset($editor);
	expect($reset['sidebarCollapsed'])->toBeFalse()
		->and(is_file($store->filePath($editor)))->toBeFalse();

	$imported = $store->importPreset($exported, $editor);
	expect($imported['sidebarCollapsed'])->toBeTrue();

	$flatImported = $store->importPreset(['sidebarCollapsed' => false], $editor);
	expect($flatImported['sidebarCollapsed'])->toBeFalse();
});

test('ReactGatewayRouter persists set_sidebar_collapsed, rejects removed set_shell_layout with 422, and enforces strict boolean validation', function (): void {
	$react = React::instance();
	$superuser = wire('user');

	$collapseRes = $react->handleWorkspacePrefsAction([
		'_requestMethod' => 'POST',
		'action' => 'set_sidebar_collapsed',
		'collapsed' => true,
	], false, $superuser);
	expect($collapseRes['ok'])->toBeTrue()
		->and($collapseRes['status'])->toBe(200)
		->and($collapseRes['sidebarCollapsed'])->toBeTrue()
		->and(array_key_exists('shellLayout', $collapseRes))->toBeFalse()
		->and(array_key_exists('availableShellLayouts', $collapseRes))->toBeFalse()
		->and($react->resolveSidebarCollapsed($superuser))->toBeTrue();

	$invalidBoolRes = $react->handleWorkspacePrefsAction([
		'_requestMethod' => 'POST',
		'action' => 'set_sidebar_collapsed',
		'collapsed' => 'not-a-bool',
	], false, $superuser);
	expect($invalidBoolRes['ok'])->toBeFalse()
		->and($invalidBoolRes['status'])->toBe(422);

	$removedActionRes = $react->handleWorkspacePrefsAction([
		'_requestMethod' => 'POST',
		'action' => 'set_shell_layout',
		'shellLayout' => 'topbar',
	], false, $superuser);
	expect($removedActionRes['ok'])->toBeFalse()
		->and($removedActionRes['status'])->toBe(422);
});

test('React config omits defaultShellLayout, shared context exposes sidebarCollapsed, and root/admin shells emit canonical sidebar bootstrap attributes', function (): void {
	$react = React::instance();
	$superuser = wire('user');

	$inputfields = new InputfieldWrapper();
	wire($inputfields);
	$react->getModuleConfigInputfields($inputfields);
	expect($inputfields->getChildByName('defaultShellLayout'))->toBeNull()
		->and($inputfields->getChildByName('enableKeyboardShortcuts'))->not->toBeNull();

	$react->workspacePreferences()->setSidebarCollapsed(true, $superuser);
	$shared = $react->buildInertiaSharedContext();
	expect($shared['sidebarCollapsed'])->toBeTrue()
		->and(array_key_exists('shellLayout', $shared))->toBeFalse()
		->and(array_key_exists('availableShellLayouts', $shared))->toBeFalse();

	$rootData = $react->buildInertiaRootViewData('Sidebar Check');
	expect($rootData['sidebarCollapsed'])->toBeTrue()
		->and(array_key_exists('shellLayout', $rootData))->toBeFalse();

	// Standalone views/admin.php emits canonical data-rw-shell-layout="sidebar" and data-rw-sidebar-collapsed="true"
	$inertia = wire('modules')->get('Inertia');
	$html = (string) wire('files')->render(dirname(__DIR__, 2) . '/views/admin.php', [
		'inertia' => $inertia,
		'pageObject' => [
			'component' => 'ReactWorkspace/WorkspaceLauncher',
			'props' => ['workspace' => ['shellMode' => 'workspace']],
			'url' => '/processwire/workspace/',
			'version' => 'test',
		],
		'locale' => 'en',
		'title' => 'Sidebar Check',
		'themeMode' => 'system',
		'sidebarCollapsed' => true,
		'useInputFocus' => false,
		'colorSchemeCss' => '',
		'themeCss' => '',
		'head' => '',
		'styles' => [],
		'scripts' => [],
	]);

	expect($html)->toContain('data-rw-shell-layout="sidebar"')
		->and($html)->toContain('data-rw-sidebar-collapsed="true"')
		->and($html)->not->toContain("|| 'topbar'");

	// EmbeddedAdminPageResponse emits static sidebar layout + dynamic sidebarCollapsed in #rw-admin-shell-bootstrap
	$adminTheme = wire('adminTheme');
	if ($adminTheme instanceof AdminTheme) {
		$proc = new RwShellLayoutTestProcess();
		wire($proc);
		$page = new Page();
		wire($page);
		$resp = new EmbeddedAdminPageResponse($inertia, 'RwShell/Index', [], $page, $proc);
		wire($resp);
		$resp->toOutput();
		$headMarkup = (string) ($adminTheme->getExtraMarkup()['head'] ?? '');
		expect($headMarkup)->toContain('d.setAttribute("data-rw-shell-layout","sidebar")')
			->and($headMarkup)->toContain('d.setAttribute("data-rw-sidebar-collapsed","true")');
	}

	// ___upgrade() prunes stale defaultShellLayout from stored module config while preserving other keys
	$modules = wire('modules');
	$cfgWithStale = array_merge(is_array($modules->getConfig('React')) ? $modules->getConfig('React') : [], [
		'defaultShellLayout' => 'topbar',
	]);
	$modules->saveConfig('React', $cfgWithStale);
	expect(array_key_exists('defaultShellLayout', (array) $modules->getConfig('React')))->toBeTrue();
	$react->___upgrade(38, 39);
	expect(array_key_exists('defaultShellLayout', (array) $modules->getConfig('React')))->toBeFalse();
});
