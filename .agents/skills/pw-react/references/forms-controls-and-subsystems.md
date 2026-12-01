# ProcessWire React — Forms, Controls, Subsystems & Client Runtime Reference

Deep reference for `FormSchemaSerializer`, `rwControl` classic field controls, bundled `MarkupReact*`/`InputfieldReact*`/`InputfieldTiptap` companion modules, `@pw/react/*` typed SDK, semantic tokens, central theming, and WCAG 2.1 AA UX standards.

## 1. Serializing Native or Declarative Forms (`FormSchemaSerializer`)

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

$react = React::instance($this);

// Native ProcessWire InputfieldWrapper -> SchemaForm JSON schema (with card surface & native Delete tab)
$form = $this->wire()->modules->get('InputfieldForm');
$schema = $react->serializeForm($form, [
	'action' => './save/',
	'dirtyGuard' => true,
	'surface' => 'card',
	'deleteTab' => !$isNew ? [
		'name' => '_delete_confirm',
		'typeLabel' => $this->_('Item'),
	] : null,
]);

// Declarative array definitions -> SchemaForm JSON schema
// Canonical controls: text, textarea, number, email, url, tel, phone, date, time, datetime,
// daterange, color, tags, combobox (country, countries, timezone, currency_code), unit_number
// (or currency / unitVariant: 'currency'), segmented, spacing, range, range_slider, colspan, otp,
// password, markdown, condition_builder, rating, signature, calculation, select, radios, checkboxes,
// asmselect, multiselect, checkbox, toggle, repeater, keyvalue, link, icon, relation
// (m2o/m2m/o2m/m2a), file, image, tiptap.
$declarativeSchema = $react->serializeFormDefinitions([
	[
		'name' => 'title',
		'type' => 'text',
		'label' => $this->_('Title'),
		'required' => true,
		'width' => 50,
	],
	[
		'name' => 'icon',
		'type' => 'icon',
		'label' => $this->_('Icon'),
		'allowCustomization' => true,
		'width' => 50,
	],
	[
		'name' => 'deposit',
		'type' => 'unit_number',
		'unitVariant' => 'currency',
		'label' => $this->_('Deposit'),
		'units' => ['EUR', 'USD', 'GBP'],
		'defaultUnit' => 'EUR',
		'precision' => 2,
		'width' => 50,
	],
	[
		'name' => 'cta_link',
		'type' => 'link',
		'label' => $this->_('Call to Action'),
		'linkTypes' => ['page', 'url', 'email', 'tel', 'file'],
	],
]);
```

For native ProcessWire `Inputfield`s serialized through `$react->serializeForm($form)` **or rendered directly on classic ProcessWire Page Edit / User Edit / `Setup > Fields` forms**, set `$field->set('rwControl', '<canonical_type>')` (`time`, `date`, `datetime`, `daterange`, `color`, `tags`, `combobox`, `phone`, `country`, `countries`, `timezone`, `currency_code`, `unit_number`, `segmented`, `spacing`, `range`, `range_slider`, `colspan`, `otp`, `password`, `markdown`, `rating`, `signature`, `calculation`, `toggle`, `slug`, `secret`, `condition_builder`) along with extended control props (`swatches`, `allowAlpha`, `suggestions`, `comboboxOptions`, `segmentedOptions`, `defaultCountry`, `preferredCountries`, `phoneCountries`, `only`, `exclude`, `preferred`, `regions`, `includeOffset`, `units`, `currencies`, `defaultUnit`, `unitVariant`, `currency`, `precision`, `locale`, `hourFormat`, `minuteStep`, `showSeconds`, `timezone`, `minTime`, `maxTime`, `multiple`, `secretPrefix`, `secretBytes`, `secretAutoGenerate`) and `Totoglu\React\Support\IntlCatalog` (`countryOptions`, `phoneCountryItems`, `normalizePhoneE164`, `isValidPhoneE164`, `currencyOptions`, `timezoneOptions`). Compatible standard Fieldtypes (`FieldtypeText`, `FieldtypeTextarea`, `FieldtypeInteger`, `FieldtypeFloat`, `FieldtypeDecimal`, `FieldtypeDatetime`, `FieldtypeOptions`) also expose a `React Control` (`rwControlFieldset`) panel directly in `Setup > Fields`; classic renders automatically hydrate via `ReactControlRegistry` (`InputfieldReactCondition.js`, `ReactExtraFields.js`, or `SchemaForm.js`).

## 2. Bundled Companion Modules & Subsystems

| Module / Class | Purpose |
|---|---|
| `MarkupReactTable` / `MarkupReactCards` | HMAC-signed interactive data viewports (`/_react/viewport`) supporting search, filters, saved views, inline editing, quick-edit drawer, bulk actions, and CSV/JSON export (`PagesDataProvider` & `ArrayDataProvider`). Loads `ReactViewports.js` plus only the active canvas bundle (`MarkupReactTable.js` or `MarkupReactCards.js`), fetching alternate mode canvases lazily on demand. |
| `MarkupReactTab` | Accessible WAI-ARIA tabbed container (`line`, `segmented`, `vertical`) with `lazyLoad`, error-count badges, and `showIf`. Loads only its standalone `MarkupReactTab.js` bundle. |
| `InputfieldReactIcon` & `IconManager` | Searchable `6,545`-icon vector picker (`Outline` & `Filled`), `ReactIconValue` formatted output, and non-destructive Admin `Template`/`Field` vector icon overrides. Loads `InputfieldReactIcon.js` + `ReactIcons.js`. |
| `InputfieldReactImage` & `InputfieldReactFile` | AJAX media studio (`/_react/media`) with focal point + zoom, crop/rotate/flip, dominant color & palette inspection, multi-language descriptions, tags, and per-file `fileSchema`. Loads shared `ReactMedia.js` + `ReactMedia.css` alongside the lean `InputfieldReactImage.js` or `InputfieldReactFile.js` bundle. |
| `InputfieldReactLink` | Polymorphic destination & isolated media link field (`page`, custom resolvers via `React::registerLinkResolver()` / `React::deferLinkResolverRegistration()`, `typeLabels`, `url` with `#anchor`, strict `tel`, `email`, and `file`/`image`/`video` profiles). Loads `InputfieldReactLink.js`, enqueues `ReactMedia.css` only when media types are configured, and fetches `ReactMedia.js` lazily when inspecting media files. |
| `InputfieldReactKeyValue` | Associative `Record<string, string>` editor with `minItems`, `maxItems`, ReDoS-safe `keyPattern`, and TSV paste. Loads only `InputfieldReactKeyValue.js`. |
| `InputfieldReactCondition` & `ConditionEvaluator` | Visual 2-level condition rule builder (`source + operator + value/field`, AND/OR/NOT groups, live summary, categorized field picker, optional `allowCustomValue` / `allowRawExpression`, `DynamicBlockOptionsSource`) plus shared PHP `ConditionEvaluator::evaluate()` & TS `@pw/react/fields` `evaluateConditionTree()`, `serializeConditionToExpression()`, `parseConditionStringToObject()`, and `formatConditionSummary()`. Loads only `InputfieldReactCondition.js`. |
| `InputfieldReactM2O` / `M2M` / `O2M` / `M2A` | Relational pickers (`/_react/relation`) over `page`, `template`, `field`, `user`, `role`, `permission`, `language`, `module`, or custom `RelationResourceInterface` adapters via shared `InputfieldReactRelation.js`. |
| `InputfieldTiptap` & `TextformatterTiptapMiniBlocks` | Full-width Tiptap v3 (`ProseMirror`) rich text editor (`core`, `editor`, `canvas`, `blocks` presets) with dynamic bundle loading (`TiptapCore.css` + `TiptapCore.js`, optional `TiptapEditor.js` / `TiptapCanvas.js` / `TiptapBlocks.js`, on-demand `TiptapDialogs.js`, without pulling `SchemaForm.js`), layered `defaultsJSON`/`settingsField`/`settingsJSON`, native `<dialog>` page/file/anchor link & `Pageimage` variation/crop modals (`/_react/tiptap`), `imgUpload`, `imgResize`, `bubbleToolbar`, `blockHandles`, flat `[data-tiptap-block]` mini-blocks, and `TiptapContentPolicy` sanitization. |

## 3. Client Runtime, Typed SDK (`@pw/react/*`), Central Theme & UX Standards

- **Shell Navigation & Typed SDK (`@pw/react/*`):** `TopbarShellLayout` shows up to `5` favorite-sorted inline workspace links alongside a `+N` `"More"` `ModuleSwitcher` popover, whereas `SidebarShellLayout` pins the collapsible rail (`Cmd/Ctrl+B`) and desktop bottom `UserAccountMenu`. Downstream extension modules compile with `defineWireModuleConfig(import.meta.dirname, { jsx: 'automatic', tailwind: true })` and import from typed subpaths: `@pw/react/core`, `@pw/react/ui`, `@pw/react/layout`, `@pw/react/viewports`, `@pw/react/fields`, `@pw/react/hooks`, and optional `@pw/react/{dnd,grid,calendar,optional}` adapters. Shared media lives in `dist/ReactMedia.js` (`window.ReactMediaRuntime`) and `dist/ReactMedia.css`; Tiptap addon resolution lives in `dist/TiptapCore.js` (`window.ReactTiptapRuntime.ensureBundles()`).
- **Semantic Tokens (`ReactInertia.css`), Delta CSS & Central Theme (`ThemeManager`):** Maps ProcessWire `--pw-*` variables into WCAG 2.1 AA semantic tokens (`--background`, `--foreground`, `--card`, `--primary`, `--primary-ink`, `--primary-foreground`, `--muted`, `--border`, `--destructive`, `--success`, `--warning`, `--sidebar*`) plus surface/diff contracts (`[data-rw-card-tabs="above"]`, `[data-rw-meta-grid]`, `[data-rw-ref-list]`, `[data-rw-rev-table]`, `[data-rw-diff-*]`). Site-wide theme (`native`, `neutral`, `slate`, `stone`, `ocean`, `indigo`, `teal`, `custom`) and `defaultShellLayout` (`topbar`, `sidebar`, or custom) live in `React` module config, with per-user `{user-id}.json` overrides via `/_react/workspace-prefs`. Downstream modules import `site/modules/React/resources/css/module-delta.css` so `resources/tailwind-layers.mjs` emits module-only delta utilities into ordered `@layer utilities.*` sub-layers.
- **Zero Layout Shift, UX Copy & WCAG 2.1 AA:** Align side-by-side controls to consistent heights; render drawers/popovers as overlays (`Sheet`/`Dialog`); enforce `>= 4.5:1` contrast, `<label>` bindings, `aria-label` on icon-only buttons, focus trap/restoration, and keyboard shortcuts (`Cmd/Ctrl+K`, `Cmd/Ctrl+B`, `?` / `Cmd/Ctrl+/`, `Alt+1..9`, `Alt+Left`, `mod+s` / `mod+shift+s`, `/` / `n` / `r`, `g w` / `g a`, `Escape`).
- **Signed State & Native `LanguageTranslator` Parity:** Sign client-roundtripped envelopes with domain-separated HMAC (`SignedTokenCodec` + `presenceToken` on `/_react/presence`), reject `guest` users (`403`), declare UI strings in `___translations()` resolved via native `LanguageTranslator`, and keep `languages/{en,tr,de,fr,es,ru}.csv` synchronized.
