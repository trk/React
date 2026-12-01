---
name: pw-react
description: "Use when building full-page ProcessWire admin workspaces with ProcessReact or InteractWithReact, configuring optional ProcessReactWorkspace hub integration, authoring React Inputfields (InputfieldReact, InputfieldReactIcon, InputfieldReactLink, InputfieldReactKeyValue, InputfieldReactImage, InputfieldReactFile, InputfieldReactM2O/M2M/O2M/M2A, InputfieldTiptap), serializing forms via FormSchemaSerializer, or rendering MarkupReactTable, MarkupReactCards, and MarkupReactTab viewports."
category: admin-ui
risk: safe
source: processwire-boost
date_added: "2026-11-18"
---

# React (`ProcessWire\React` & Optional `ProcessWire\ProcessReactWorkspace`)

Shared React 19 + Inertia v3 + Tailwind CSS v4 UI runtime (`--pw-*` semantic tokens), admin shell (`ProcessReact`), dual-mode form/media/relation/icon/rich-text `Inputfield`s, interactive data viewports, and optional `ProcessReactWorkspace` (`Admin > Workspace`) hub (`site/modules/React/`).

- **Deep Forms, Companion Modules & Client Runtime Reference:** Read `references/forms-controls-and-subsystems.md` when serializing `FormSchemaSerializer` / `rwControl` forms, integrating `MarkupReact*` / `InputfieldReact*` / `InputfieldTiptap` companion modules, or importing `@pw/react/*` SDK & `--pw-*` / `[data-rw-*]` tokens.
- **Module Docs:** `site/modules/React/API.md`, `site/modules/React/docs/ARCHITECTURE.md`, `site/modules/React/AGENTS.md`.

## 1. Execution Workflow & Completion Criteria

1. **Verify active modules and schema:**
   - Run `pw_module_list` and `pw_schema_read` (MCP) or `php vendor/bin/wire module:list --json` to confirm `Inertia` and `React` are installed (`ProcessReactWorkspace` is optional).
   - _Criterion:_ Downstream modules list `'React'` (never `'ProcessReactWorkspace'`) in `requires` so they operate both standalone (`Setup > <Module>`) and inside the optional `Workspace` hub.
2. **Register capabilities lazily:**
   - Keep downstream modules `'autoload' => false` and declare `'reactCapabilities' => [...]` (subset of `['workspace', 'icons', 'commandSearch', 'providers', 'relations', 'linkResolvers', 'media', 'viewportModes']`) in `getModuleInfo()`. Wrap registrations in `React::deferModuleRegistration()`, `deferShellLayoutRegistration()`, `deferCommandSearchRegistration()`, `deferViewportModeRegistration()`, `deferProviderRegistration()`, `deferRelationRegistration()`, `deferMediaHostRegistration()`, or `deferLinkResolverRegistration()`.
   - _Criterion:_ Zero module loading, stat queries, or adapter instantiations run on frontend or unrelated admin requests.
3. **Extend `ProcessReact` for dual-context admin modules:**
   - Extend `Totoglu\React\Inertia\ProcessReact`, return `$this->inertiaRender('Module/Workspace', [...])` wrapped in `<AppShell>`, and expose UI strings from `public function ___translations(): array`.
   - `ProcessReact` adapts one view to both `Setup > <Module>` (`shellMode: 'admin'` via `EmbeddedAdminPageResponse`) and `Admin > Workspace` (`?ws=1`, `shellMode: 'workspace'`).
   - _Criterion:_ Every `POST`/`PUT`/`DELETE` mutation validates `$this->wire()->session->CSRF` and checks `$user->hasPermission(...)` / `$page->editable()`.
4. **Verify types, bundles, and accessibility sequentially:**
   - Run PHPStan Level 8, `npm run build`, Pest (`php vendor/bin/wire test`), and Playwright (`php vendor/bin/wire test:e2e --module=<ModuleName>`).
   - _Criterion:_ Zero runtime console/page errors and zero WCAG 2.1 AA violations.

---

## 2. Canonical Recipes

### Full-Page Admin Workspace (`ProcessReact` + Lazy Registration)

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\React\Inertia\ProcessReact;

class ProcessInventory extends ProcessReact
{
	public static function getModuleInfo(): array
	{
		return [
			'title' => 'Inventory',
			'version' => 10,
			'summary' => 'Inventory management workspace.',
			'permission' => 'inventory-manage',
			'page' => [
				'name' => 'inventory',
				'parent' => 'setup',
				'title' => 'Inventory',
			],
			'requires' => [
				'PHP>=8.4',
				'ProcessWire>=3.0.271',
				'Inertia',
				'React',
			],
		];
	}

	public function init(): void
	{
		parent::init();

		React::deferModuleRegistration(
			$this,
			function (React $react): void {
				$react->workspaces()->register([
					'id' => 'inventory',
					'title' => $this->_('Inventory'),
					'description' => $this->_('Manage stock levels and warehouses.'),
					'icon' => 'package',
					'process' => 'ProcessInventory',
					'permission' => 'inventory-manage',
					'statsCallback' => function (): array {
						$pages = $this->wire()->pages;
						return [
							[
								'label' => $this->_('Items'),
								'value' => (string) $pages->count('template=inventory-item'),
								'tone' => 'primary',
							],
						];
					},
				]);
			}
		);

		React::deferCommandSearchRegistration(
			$this,
			function (\Totoglu\React\Workspace\CommandSearchRegistry $registry): void {
				$registry->register('inventory-items', function (string $query, User $user, int $limit): array {
					$pages = $this->wire()->pages;
					$sanitizer = $this->wire()->sanitizer;
					$adminUrl = rtrim((string) $this->wire()->config->urls->admin, '/') . '/';
					$matches = $pages->find("template=inventory-item, title%={$sanitizer->selectorValue($query)}, limit={$limit}");
					$items = [];
					foreach ($matches as $item) {
						if ($item->editable()) {
							$items[] = [
								'id' => 'inv-' . $item->id,
								'label' => (string) $item->title,
								'subtitle' => (string) $item->path,
								'badge' => $this->_('Inventory'),
								'group' => $this->_('Inventory Items'),
								'icon' => 'package',
								'href' => $adminUrl . 'inventory/edit/?id=' . (int) $item->id,
								'isInertia' => true,
							];
						}
					}
					return $items;
				}, [
					'permission' => 'inventory-manage',
					'label' => $this->_('Inventory Items'),
					'order' => 100,
				]);
			}
		);
	}

	public function ___execute(): string
	{
		$react = $this->react();

		return (string) $this->inertiaRender('Inventory/Index', [
			'viewport' => $react->configureTable('pages:template=inventory-item, sort=-modified', [
				'title' => $this->_('Inventory Items'),
				'columns' => [
					'title' => $this->_('Title'),
					'sku' => $this->_('SKU'),
					'modified' => $this->_('Updated'),
					'status' => $this->_('Status'),
				],
				'sortableColumns' => ['title', 'modified', 'status'],
				'exportEnabled' => true,
			]),
		]);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function ___translations(): array
	{
		return [
			'inventory' => [
				'heading' => $this->_('Inventory'),
				'empty' => $this->_('No inventory items found.'),
			],
		];
	}
}
```

### Concurrent Co-Editor Presence Notification

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

// After persisting an entity or singleton record in a POST handler:
React::instance($this)->notifyResourceSaved(
	'inventory:item:' . (int) $itemPage->id,
	$this->wire()->user
);
```

---

## 3. Anti-Patterns & Loophole Closing

- ❌ **Marking consumer modules `'autoload' => true` or calling `$react->workspaces()->register()` eagerly inside `init()`:** Loads module files on unrelated frontend requests. Keep downstream modules `'autoload' => false` with `'reactCapabilities' => [...]`, use `React::defer*Registration($this, ...)`, and clean up with `React::forgetSharedWorkspace()`, `React::forgetSharedWidget()`, `React::forgetSharedViewportMode()`, and `React::forgetDeferredRegistrations($this)` inside `___uninstall()`.
- ❌ **Hardcoding raw hex colors or `text-primary` on subtle `bg-primary/10` pills:** Fails WCAG 2.1 AA `4.5:1` contrast. Use semantic tokens (`bg-primary text-primary-foreground`, `bg-primary/12 text-primary-ink`, `bg-[var(--button-bg)] text-[var(--button-fg)]` via `<Button>`).
- ❌ **Rendering user-supplied `href` attributes without `sanitizeHref()` / `UrlSanitizer::sanitizeHref()`:** Allows `javascript:` / `data:` XSS vectors.
- ❌ **Skipping `<?php // __(file-not-translatable)` on line 1 of PHP test files:** Causes `LanguagePorter` to extract test strings into `languages/*.csv`.
