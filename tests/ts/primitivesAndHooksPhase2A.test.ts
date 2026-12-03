import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import { DataGrid } from '../../resources/ts/engines/grid/DataGrid';
import { TimePickerPanel } from '../../resources/ts/engines/calendar/TimePicker';
import { AsmSelectField } from '../../resources/ts/fields/controls/AsmSelectField';
import { CheckboxField } from '../../resources/ts/fields/controls/CheckboxField';
import { ConditionBuilderField } from '../../resources/ts/fields/controls/ConditionBuilderField';
import { MultiSelectField } from '../../resources/ts/fields/controls/MultiSelectField';
import { SpacingField } from '../../resources/ts/fields/controls/SpacingField';
import { ToggleField } from '../../resources/ts/fields/controls/ToggleField';
import { DataTableCanvas } from '../../resources/ts/viewports/DataTableCanvas';
import { ViewportPaginationBar } from '../../resources/ts/viewports/ViewportPaginationBar';
import { ViewportQuickEditSheet } from '../../resources/ts/viewports/ViewportQuickEditSheet';
import {
	Accordion,
	AccordionContent,
	AccordionItem,
	AccordionTrigger,
	Alert,
	Checkbox,
	Combobox,
	CommandDialog,
	CommandEmpty,
	CommandGroup,
	CommandInput,
	CommandItem,
	CommandList,
	Drawer,
	DropdownMenu,
	PORTAL_ROOT_ID,
	Popover,
	PopoverContent,
	PopoverTrigger,
	RadioGroup,
	RadioGroupItem,
	ScrollArea,
	Stepper,
	Switch,
	Tabs,
	TabsContent,
	TabsList,
	TabsTrigger,
	Timeline,
	ToastProvider,
	Tooltip,
	TooltipContent,
	TooltipProvider,
	TooltipTrigger,
	CliBox,
	getPortalContainer,
} from '../../resources/ts/ui';
import {
	evaluateShowIfCondition,
	navigateTablistByKey,
	resolveScopedFieldValue,
} from '../../resources/ts/fields/schemaRuntimeHelpers';
import { ensureViewportModeStylesLoaded } from '../../resources/ts/viewports/ViewportRegistry';
import {
	THEME_PRESETS,
	applyThemeCss,
	dispatchDirtyFormState,
	fetchGatewayJson,
	markHostFormDirty,
} from '../../resources/ts/hooks';

describe('Phase 2A Modular Primitives, PortalRoot & Shared Hooks', () => {
	it('renders accessible Base UI Switch, Checkbox, and RadioGroup primitives with label pairings', () => {
		const switchHtml = renderToStaticMarkup(
			React.createElement(Switch, {
				checked: true,
				onCheckedChange: () => {},
				label: 'Live Preview',
			})
		);
		const swId = switchHtml.match(/<button[^>]*\bid="([^"]+)"/)?.[1];
		const swFor = switchHtml.match(/<label[^>]*\bfor="([^"]+)"/)?.[1];
		expect(switchHtml).toContain('role="switch"');
		expect(swId).toBeTruthy();
		expect(swFor).toBe(swId);

		const checkboxHtml = renderToStaticMarkup(
			React.createElement(Checkbox, {
				checked: true,
				indeterminate: true,
				onCheckedChange: () => {},
				label: 'Select all items',
			})
		);
		const cbId = checkboxHtml.match(/<button[^>]*\bid="([^"]+)"/)?.[1];
		const cbFor = checkboxHtml.match(/<label[^>]*\bfor="([^"]+)"/)?.[1];
		expect(checkboxHtml).toContain('role="checkbox"');
		expect(cbId).toBeTruthy();
		expect(cbFor).toBe(cbId);

		const radioHtml = renderToStaticMarkup(
			React.createElement(
				RadioGroup,
				{ defaultValue: 'grid', 'aria-label': 'Layout mode' },
				React.createElement(RadioGroupItem, { value: 'grid', label: 'Grid' }),
				React.createElement(RadioGroupItem, { value: 'list', label: 'List' })
			)
		);
		expect(radioHtml).toContain('role="radiogroup"');
		expect(radioHtml).toContain('role="radio"');
		expect(radioHtml).toContain('Grid');
		expect(radioHtml).toContain('List');
	});

	it('renders compound Tabs across variants and preserves keepMounted / forceMount semantics', () => {
		for (const variant of ['segmented', 'line', 'vertical', 'pw-lang'] as const) {
			const html = renderToStaticMarkup(
				React.createElement(
					Tabs,
					{ defaultValue: 'one', variant },
					React.createElement(
						TabsList,
						null,
						React.createElement(TabsTrigger, { value: 'one', icon: 'layers', badge: 2 }, 'First'),
						React.createElement(TabsTrigger, { value: 'two' }, 'Second')
					),
					React.createElement(TabsContent, { value: 'one' }, 'Panel One'),
					React.createElement(TabsContent, { value: 'two', forceMount: true }, 'Panel Two')
				)
			);
			expect(html).toContain('data-rw-tablist=""');
			expect(html).toContain(`data-variant="${variant}"`);
			expect(html).toContain('role="tablist"');
			expect(html).toContain('role="tab"');
			expect(html).toContain('role="tabpanel"');
			expect(html).toContain('Panel One');
			expect(html).toContain('Panel Two');
		}
	});

	it('renders high-contrast Alert body copy and Drawer / CommandDialog ARIA surfaces', () => {
		for (const variant of ['default', 'success', 'warning', 'danger'] as const) {
			const alertHtml = renderToStaticMarkup(
				React.createElement(Alert, { variant, title: 'Status' }, 'Readable body message')
			);
			expect(alertHtml).toContain('role="alert"');
			expect(alertHtml).toContain('text-foreground');
			expect(alertHtml).toContain('Readable body message');
		}

		const leftDrawerHtml = renderToStaticMarkup(
			React.createElement(
				Drawer,
				{ open: true, onOpenChange: () => {}, title: 'Navigation', subtitle: 'Modules' },
				'Drawer body'
			)
		);
		expect(leftDrawerHtml).toContain('data-rw-drawer-dialog=""');
		expect(leftDrawerHtml).toContain('aria-labelledby=');
		expect(leftDrawerHtml).toContain('aria-describedby=');

		const rightDrawerHtml = renderToStaticMarkup(
			React.createElement(
				Drawer,
				{ open: true, onOpenChange: () => {}, title: 'Details', side: 'right' },
				'Right body'
			)
		);
		expect(rightDrawerHtml).toContain('data-rw-sheet-dialog=""');

		const cmdHtml = renderToStaticMarkup(
			React.createElement(
				CommandDialog,
				{ open: true, onOpenChange: () => {}, label: 'Quick Switcher' },
				React.createElement(CommandInput, { value: '', onChange: () => {}, placeholder: 'Search...' }),
				React.createElement(
					CommandList,
					null,
					React.createElement(
						CommandGroup,
						{ heading: 'Workspaces' },
						React.createElement(CommandItem, { active: true, icon: 'box', shortcut: '⌘K' }, 'Entries')
					),
					React.createElement(CommandEmpty, null, 'None')
				)
			)
		);
		expect(cmdHtml).toContain('data-rw-command-dialog=""');
		expect(cmdHtml).toContain('role="combobox"');
		expect(cmdHtml).toContain('role="listbox"');
		expect(cmdHtml).toContain('role="option"');
	});

	it('renders Accordion, ScrollArea, Combobox, Popover, Tooltip, DropdownMenu, Toast, Stepper, and Timeline cleanly on SSR', () => {
		const html = renderToStaticMarkup(
			React.createElement(
				ToastProvider,
				null,
				React.createElement(
					Accordion,
					{ defaultValue: ['a1'] },
					React.createElement(
						AccordionItem,
						{ value: 'a1' },
						React.createElement(AccordionTrigger, { icon: 'info' }, 'Section A'),
						React.createElement(AccordionContent, null, 'Body A')
					)
				),
				React.createElement(ScrollArea, { className: 'h-32' }, 'Scrollable text'),
				React.createElement(Combobox, {
					options: [{ value: 'one', label: 'Option One' }],
					value: 'one',
					onValueChange: () => {},
				}),
				React.createElement(
					Popover,
					null,
					React.createElement(PopoverTrigger, null, 'Open Popover'),
					React.createElement(PopoverContent, null, 'Popover body')
				),
				React.createElement(
					TooltipProvider,
					null,
					React.createElement(
						Tooltip,
						null,
						React.createElement(TooltipTrigger, null, 'Hover me'),
						React.createElement(TooltipContent, null, 'Tip text')
					)
				),
				React.createElement(DropdownMenu, {
					items: [{ key: 'edit', label: 'Edit', icon: 'pencil' }],
				}),
				React.createElement(Stepper, {
					currentStep: 1,
					steps: [
						{ id: 's1', title: 'Setup' },
						{ id: 's2', title: 'Review' },
					],
				}),
				React.createElement(Timeline, {
					items: [{ id: 't1', title: 'Published', timestamp: '12:00', tone: 'success' }],
				})
			)
		);

		expect(html).toContain('Section A');
		expect(html).toContain('Scrollable text');
		expect(html).toContain('aria-haspopup="menu"');
		expect(html).toContain('aria-current="step"');
		expect(html).toContain('Published');
	});

	it('resolves getPortalContainer safely across SSR, shared portal root, and top-layer ancestor dialogs', () => {
		expect(getPortalContainer()).toBeNull();

		const originalDocument = globalThis.document;
		const appendedNodes: Array<Record<string, unknown>> = [];
		const attrs = new Map<string, string>();
		const mockRoot = {
			id: '',
			attributes: attrs,
			setAttribute: (k: string, v: string) => attrs.set(k, v),
			hasAttribute: (k: string) => attrs.has(k),
		};
		const mockDialog = {} as unknown as HTMLElement;

		try {
			globalThis.document = {
				body: {
					appendChild: (node: Record<string, unknown>) => {
						appendedNodes.push(node);
						return node;
					},
				},
				getElementById: (id: string) =>
					id === PORTAL_ROOT_ID && appendedNodes.length > 0 ? (mockRoot as unknown as HTMLElement) : null,
				createElement: () => mockRoot as unknown as HTMLElement,
			} as unknown as Document;

			const rootEl = getPortalContainer();
			expect(rootEl).toBe(mockRoot);
			expect(mockRoot.id).toBe(PORTAL_ROOT_ID);
			expect(attrs.get('data-rw-portal-overlay')).toBe('1');
			expect(appendedNodes).toHaveLength(1);

			// Calling again reuses the singleton root without appending a second container.
			expect(getPortalContainer()).toBe(mockRoot);
			expect(appendedNodes).toHaveLength(1);

			// Mock HTMLElement so instanceof HTMLElement succeeds in Node SSR environment.
			const originalHtmlEl = globalThis.HTMLElement;
			try {
				class FakeEl {}
				Object.setPrototypeOf(mockDialog, FakeEl.prototype);
				globalThis.HTMLElement = FakeEl as unknown as typeof HTMLElement;
				const mockAnchor = {
					closest: (selector: string) => (selector === 'dialog[open]' ? mockDialog : null),
				} as unknown as Element;
				expect(getPortalContainer(mockAnchor)).toBe(mockDialog);
			} finally {
				globalThis.HTMLElement = originalHtmlEl;
			}
		} finally {
			globalThis.document = originalDocument;
		}
	});

	it('enforces same-origin & CSRF rules in fetchGatewayJson and exposes canonical THEME_PRESETS + applyThemeCss', async () => {
		let fetchCalled = false;
		const originalFetch = globalThis.fetch;
		try {
			globalThis.fetch = (async () => {
				fetchCalled = true;
				return new Response(JSON.stringify({ ok: true, value: 42 }), { status: 200 });
			}) as typeof fetch;

			const crossOrigin = await fetchGatewayJson('https://evil.example.com/_react/prefs', {
				payload: { action: 'set_theme_preset' },
			});
			expect(crossOrigin.ok).toBe(false);
			expect(crossOrigin.status).toBe(0);
			expect(fetchCalled).toBe(false);

			const xssUrl = await fetchGatewayJson('javascript:alert(1)');
			expect(xssUrl.ok).toBe(false);
			expect(fetchCalled).toBe(false);

			let capturedInit: RequestInit | undefined;
			globalThis.fetch = (async (_url: RequestInfo | URL, init?: RequestInit) => {
				capturedInit = init;
				return new Response(JSON.stringify({ ok: true, themePreset: 'ocean' }), { status: 200 });
			}) as typeof fetch;

			const res = await fetchGatewayJson<{ ok: boolean; themePreset: string }>('/_react/workspace-prefs', {
				method: 'POST',
				payload: { action: 'set_theme_preset', themePreset: 'ocean' },
				csrfSource: { csrf: { name: 'TOKEN123', value: 'sec-val' } },
			});
			expect(res.ok).toBe(true);
			expect(res.data?.themePreset).toBe('ocean');
			const headers = capturedInit?.headers as Record<string, string>;
			expect(headers['X-CSRF-Token']).toBe('sec-val');
			const parsedBody = JSON.parse(String(capturedInit?.body));
			expect(parsedBody.TOKEN123).toBe('sec-val');
			expect(parsedBody.action).toBe('set_theme_preset');
		} finally {
			globalThis.fetch = originalFetch;
		}

		expect(THEME_PRESETS.map((p) => p.id)).toEqual([
			'native',
			'neutral',
			'slate',
			'stone',
			'ocean',
			'indigo',
			'teal',
			'custom',
		]);

		const originalDocument = globalThis.document;
		let removed = false;
		const styleNode: { id: string; textContent: string | null; parentNode: unknown; remove: () => void } = {
			id: '',
			textContent: '',
			parentNode: null,
			remove: () => {
				removed = true;
				styleNode.parentNode = null;
			},
		};
		const headChildren: unknown[] = [];
		try {
			globalThis.document = {
				head: {
					appendChild: (node: typeof styleNode) => {
						node.parentNode = globalThis.document.head;
						headChildren.push(node);
						return node;
					},
				},
				getElementById: (id: string) =>
					id === 'rw-theme-tokens' && styleNode.parentNode ? (styleNode as unknown as HTMLElement) : null,
				createElement: () => styleNode as unknown as HTMLElement,
			} as unknown as Document;

			applyThemeCss(':root { --primary: #2563eb; }');
			expect(styleNode.id).toBe('rw-theme-tokens');
			expect(styleNode.textContent).toBe(':root { --primary: #2563eb; }');
			expect(headChildren).toHaveLength(1);

			applyThemeCss('');
			expect(removed).toBe(true);
		} finally {
			globalThis.document = originalDocument;
		}
	});

	it('exports markHostFormDirty and dispatches canonical rw:schema-form-dirty events', () => {
		expect(typeof markHostFormDirty).toBe('function');

		const dispatched: Array<{ type: string; detail: unknown }> = [];
		const originalWindow = globalThis.window;
		const originalCustomEvent = globalThis.CustomEvent;
		try {
			globalThis.CustomEvent = class MockCustomEvent {
				type: string;
				detail: unknown;
				constructor(type: string, init?: { detail?: unknown }) {
					this.type = type;
					this.detail = init?.detail;
				}
			} as unknown as typeof CustomEvent;

			globalThis.window = {
				dispatchEvent: (ev: { type: string; detail: unknown }) => {
					dispatched.push({ type: ev.type, detail: ev.detail });
					return true;
				},
			} as unknown as Window & typeof globalThis;

			dispatchDirtyFormState(true, 'demo-form');
			expect(dispatched).toEqual([
				{ type: 'rw:schema-form-dirty', detail: { isDirty: true, formId: 'demo-form' } },
			]);
		} finally {
			globalThis.window = originalWindow;
			globalThis.CustomEvent = originalCustomEvent;
		}
	});

	it('supports CliBox wrap toggle, schemaRuntimeHelpers exports, and safe viewStyles injection', () => {
		const defaultHtml = renderToStaticMarkup(React.createElement(CliBox, { command: 'php vendor/bin/wire test' }));
		expect(defaultHtml).toContain('truncate');
		expect(defaultHtml).not.toContain('whitespace-normal');

		const wrappedHtml = renderToStaticMarkup(
			React.createElement(CliBox, { command: 'php vendor/bin/wire test --very-long', wrap: true })
		);
		expect(wrappedHtml).toContain('whitespace-normal');
		expect(wrappedHtml).toContain('break-all');

		expect(typeof evaluateShowIfCondition).toBe('function');
		expect(typeof navigateTablistByKey).toBe('function');
		expect(resolveScopedFieldValue({ meta_mode: 'dark' }, 'mode', 'meta_')).toBe('dark');
		expect(evaluateShowIfCondition('mode=dark', { mode: 'dark' })).toBe(true);
		expect(evaluateShowIfCondition('mode=light', { mode: 'dark' })).toBe(false);

		const appendedLinks: Array<{ rel: string; href: string }> = [];
		const originalDocument = globalThis.document;
		try {
			globalThis.document = {
				head: {
					appendChild: (node: { rel: string; href: string }) => {
						appendedLinks.push({ rel: node.rel, href: node.href });
						return node;
					},
				},
				querySelectorAll: () => [],
				createElement: () => ({ rel: '', href: '' }),
			} as unknown as Document;

			ensureViewportModeStylesLoaded('calendar', {
				calendar: ['/site/modules/React/dist/ReactCalendar.css?v=1', 'javascript:alert(1)'],
			});
			ensureViewportModeStylesLoaded('calendar', {
				calendar: ['/site/modules/React/dist/ReactCalendar.css?v=1'],
			});

			expect(appendedLinks).toEqual([
				{ rel: 'stylesheet', href: '/site/modules/React/dist/ReactCalendar.css?v=1' },
			]);
		} finally {
			globalThis.document = originalDocument;
		}
	});

	it('respects WCAG 2.5.3 on DropdownMenu triggerLabel, propagates TabsList variant & custom TabsTrigger id, and preserves CommandInput handleKeyDown', async () => {
		const {
			CommandDialog,
			CommandInput,
			CommandList,
			CommandItem,
			DropdownMenu,
			Tabs,
			TabsList,
			TabsTrigger,
			TabsContent,
		} = await import('../../resources/ts/ui');

		const iconOnlyMenuHtml = renderToStaticMarkup(
			React.createElement(DropdownMenu, {
				items: [{ key: 'edit', label: 'Edit' }],
			})
		);
		expect(iconOnlyMenuHtml).toContain('aria-label="Actions"');

		const labeledMenuHtml = renderToStaticMarkup(
			React.createElement(DropdownMenu, {
				items: [{ key: 'edit', label: 'Edit' }],
				triggerLabel: 'More options',
			})
		);
		expect(labeledMenuHtml).toContain('More options');
		expect(labeledMenuHtml).not.toContain('aria-label="Actions"');

		const customTriggerMenuHtml = renderToStaticMarkup(
			React.createElement(DropdownMenu, {
				items: [{ key: 'edit', label: 'Edit' }],
				trigger: React.createElement('span', null, 'Row menu'),
			})
		);
		expect(customTriggerMenuHtml).toContain('Row menu');
		expect(customTriggerMenuHtml).not.toContain('aria-label="Actions"');

		const customTabsHtml = renderToStaticMarkup(
			React.createElement(
				Tabs,
				{ defaultValue: 'alpha' },
				React.createElement(
					TabsList,
					{ variant: 'line' },
					React.createElement(TabsTrigger, { id: 'custom-alpha-tab', value: 'alpha' }, 'Alpha'),
					React.createElement(TabsTrigger, { value: 'beta' }, 'Beta')
				),
				React.createElement(TabsContent, { value: 'alpha' }, 'Alpha panel'),
				React.createElement(TabsContent, { value: 'beta' }, 'Beta panel')
			)
		);
		expect(customTabsHtml).toContain('data-variant="line"');
		expect(customTabsHtml).toContain('id="custom-alpha-tab"');
		expect(customTabsHtml).toContain('aria-labelledby="custom-alpha-tab"');
		expect(customTabsHtml).toContain('px-1 pb-2 pt-1');

		// CommandInput invokes custom onKeyDown while keeping internal navigation when not defaultPrevented
		const cmdSrc = readFileSync(
			resolve(import.meta.dirname, '../../resources/ts/ui/primitives/Command.tsx'),
			'utf8'
		);
		expect(cmdSrc).toContain('onKeyDown?.(e);');
		expect(cmdSrc).toContain('if (e.defaultPrevented || !ctx?.listRef.current)');
		const customOnKeyDown = vi.fn();
		const cmdInputHtml = renderToStaticMarkup(
			React.createElement(
				CommandDialog,
				{ open: true, onOpenChange: () => {} },
				React.createElement(CommandInput, { onKeyDown: customOnKeyDown }),
				React.createElement(
					CommandList,
					null,
					React.createElement(CommandItem, null, 'Item A')
				)
			)
		);
		expect(cmdInputHtml).toContain('role="combobox"');
		expect(cmdInputHtml).toContain('role="listbox"');
		expect(customOnKeyDown).not.toHaveBeenCalled();

		// SelectAndMultiRelationWidget keeps single active combobox and AutocompleteAndMorphWidget exposes aria-pressed/aria-hidden
		const { SelectAndMultiRelationWidget } = await import(
			'../../resources/ts/fields/controls/relation/SelectAndMultiRelationWidget'
		);
		const { AutocompleteAndMorphWidget } = await import(
			'../../resources/ts/fields/controls/relation/AutocompleteAndMorphWidget'
		);
		const selectClosedHtml = renderToStaticMarkup(
			React.createElement(SelectAndMultiRelationWidget, {
				cardinality: 'm2o',
				multiple: false,
				options: [{ key: '1', value: 1, label: 'One' }],
				loading: false,
				scalarValue: '',
				multiValues: [],
				maxItems: 0,
				allowCustom: false,
				creatable: false,
				editableLink: false,
				disabled: false,
				resourceMeta: { name: 'pages', label: 'Page', icon: 'file' },
				sortable: {
					activeId: null,
					draggingIndex: -1,
					getItemProps: () => ({}),
					getHandleProps: () => ({}),
				} as unknown as Parameters<typeof SelectAndMultiRelationWidget>[0]['sortable'],
				isSortable: false,
				resolveItem: (tok) => ({ key: tok, value: tok, label: tok }),
				onCommitScalar: () => {},
				onCommitMulti: () => {},
				onOpenQuickCreate: () => {},
			})
		);
		expect(selectClosedHtml.match(/role="combobox"/g)).toHaveLength(1);

		const morphHtml = renderToStaticMarkup(
			React.createElement(AutocompleteAndMorphWidget, {
				cardinality: 'm2a',
				multiple: false,
				scalarValue: '',
				multiValues: [],
				maxItems: 0,
				allowCustom: false,
				creatable: false,
				editableLink: false,
				disabled: false,
				resourceMeta: { name: 'items', label: 'Item', icon: 'box' },
				resources: [
					{ name: 'article', label: 'Article', icon: 'file-text' },
					{ name: 'video', label: 'Video', icon: 'video' },
				],
				allowedResources: ['article', 'video'],
				dependsValue: '',
				sortable: {
					activeId: null,
					draggingIndex: -1,
					getItemProps: () => ({}),
					getHandleProps: () => ({}),
				} as unknown as Parameters<typeof AutocompleteAndMorphWidget>[0]['sortable'],
				isSortable: false,
				resolveItem: (tok) => ({ key: tok, value: tok, label: tok }),
				callEndpoint: async () => null,
				onCommitScalar: () => {},
				onCommitMulti: () => {},
				onOpenQuickCreate: () => {},
			})
		);
		expect(morphHtml).toContain('aria-pressed="true"');
		expect(morphHtml).toContain('aria-pressed="false"');
		expect(morphHtml).toContain('aria-hidden="true"');
	});

	it('maintains controlled boolean open state in Combobox across readOnly toggles', () => {
		const comboboxSrc = readFileSync(
			resolve(import.meta.dirname, '../../resources/ts/ui/primitives/Combobox.tsx'),
			'utf8'
		);
		expect(comboboxSrc).toContain('const [openState, setOpenState] = useState(false);');
		expect(comboboxSrc).toContain('open={readOnly ? false : openState}');
		expect(comboboxSrc).toContain('setOpenState(readOnly ? false : nextOpen)');
		expect(comboboxSrc).not.toContain('open={readOnly ? false : undefined}');

		const editableHtml = renderToStaticMarkup(
			React.createElement(Combobox, {
				options: [{ value: 'alpha', label: 'Alpha' }],
				value: 'alpha',
				readOnly: false,
				onValueChange: () => {},
			})
		);
		expect(editableHtml).toContain('value="Alpha"');

		const readOnlyHtml = renderToStaticMarkup(
			React.createElement(Combobox, {
				options: [{ value: 'alpha', label: 'Alpha' }],
				value: 'alpha',
				readOnly: true,
				onValueChange: () => {},
			})
		);
		expect(readOnlyHtml).toContain('value="Alpha"');
		expect(readOnlyHtml).toContain('readonly=""');
	});

	it('uses positionMethod="fixed" for portaled floating primitives, overflow:clip on native dialogs, and PortalRoot on relation/tag dropdowns', () => {
		const read = (rel: string) => readFileSync(resolve(import.meta.dirname, '../../resources', rel), 'utf8');

		for (const file of [
			'ts/ui/primitives/Combobox.tsx',
			'ts/ui/primitives/Popover.tsx',
			'ts/ui/primitives/DropdownMenu.tsx',
			'ts/ui/primitives/Tooltip.tsx',
		]) {
			expect(read(file), `${file} must use positionMethod="fixed"`).toContain('positionMethod="fixed"');
		}

		const inertiaCss = read('css/entries/ReactInertia.css');
		expect(inertiaCss).toMatch(/dialog\[data-rw-modal-dialog\]\s*\{[^}]*overflow:\s*clip;/s);
		expect(inertiaCss).toMatch(/dialog\[data-rw-command-dialog\]\s*\{[^}]*overflow:\s*clip;/s);
		expect(inertiaCss).toMatch(/dialog\[data-rw-sheet-dialog\]\s*\{[^}]*overflow:\s*clip;/s);
		expect(inertiaCss).toMatch(/dialog\[data-rw-drawer-dialog\]\s*\{[^}]*overflow:\s*clip;/s);
		expect(read('css/entries/ReactMedia.css')).toMatch(/dialog\[data-rw-inspector-sheet\]\s*\{[^}]*overflow:\s*clip;/s);
		expect(read('css/entries/TiptapCore.css')).toMatch(/dialog\[data-rw-tiptap-dialog\]\s*\{[^}]*overflow:\s*clip;/s);

		expect(read('ts/fields/controls/relation/SelectAndMultiRelationWidget.tsx')).toContain('<PortalRoot');
		expect(read('ts/fields/controls/relation/AutocompleteAndMorphWidget.tsx')).toContain('<PortalRoot');
		expect(read('ts/fields/controls/TagsField.tsx')).toContain('<PortalRoot');
		expect(read('ts/fields/media-studio/AssetInspectorSheet.tsx')).toContain('e.target !== dialog');

		const tiptapShellSrc = read('ts/tiptap/core/TiptapShell.tsx');
		expect(tiptapShellSrc).toContain('getPortalContainer(surfaceRef.current)');
		expect(tiptapShellSrc).not.toContain('document.body.appendChild(portal)');

		const viewportToolbarSrc = read('ts/viewports/ViewportToolbar.tsx');
		expect(viewportToolbarSrc).toContain('data-rw-viewport-columns-popover=""');
		expect(viewportToolbarSrc).not.toContain('absolute right-0 z-30');
	});

	it('renders accessible pagination windows, partial-select mixed checkbox, QuickEdit saving spinner, and responsive vertical SchemaForm tabs', () => {
		const pagHtml = renderToStaticMarkup(
			React.createElement(ViewportPaginationBar, {
				page: 5,
				totalPages: 12,
				total: 240,
				busy: false,
				onPageChange: () => {},
			})
		);
		expect(pagHtml).toContain('<nav');
		expect(pagHtml).toContain('data-rw-viewport-pagination=""');
		expect(pagHtml).toContain('aria-current="page"');
		expect(pagHtml).toContain('>1</button>');
		expect(pagHtml).toContain('>12</button>');
		expect(pagHtml).toContain('…');

		const tableHtml = renderToStaticMarkup(
			React.createElement(DataTableCanvas, {
				state: {
					componentId: 'demo',
					viewMode: 'table',
					columns: { title: { label: 'Title' } },
					records: [
						{ id: '1', title: 'Alpha' },
						{ id: '2', title: 'Beta' },
					],
					selectedIds: ['1'],
				},
				busy: false,
				dispatch: async () => {},
				resolveRecordActions: () => [],
				onRequestConfirm: () => {},
				renderCellValue: (_rec, _colKey, _colDef) => 'Alpha',
			})
		);
		expect(tableHtml).toContain('aria-checked="mixed"');

		const quickEditHtml = renderToStaticMarkup(
			React.createElement(ViewportQuickEditSheet, {
				quickEdit: {
					recordId: '101',
					title: 'Sample Record',
					formSchema: { id: 'qe-101', fields: [] },
				},
				busy: true,
				ssrFallback: true,
				onClose: () => {},
				onSave: () => {},
			})
		);
		expect(quickEditHtml).toContain('Saving...');
		expect(quickEditHtml).toContain('closedby="none"');

		const schemaFormSrc = readFileSync(
			resolve(import.meta.dirname, '../../resources/ts/fields/SchemaForm.tsx'),
			'utf8'
		);
		expect(schemaFormSrc).toContain('flex min-w-0 flex-col md:flex-row');
		expect(schemaFormSrc).toContain('focusFirstInvalidField');
	});

	it('enforces P0/P1 WCAG, overlay, lazy-calendar, and read-only Tiptap regression invariants', () => {
		const spacingHtml = renderToStaticMarkup(
			React.createElement(SpacingField, {
				id: 'pad_box',
				name: 'pad_box',
				value: { top: '8', right: '8', bottom: '8', left: '8' },
			})
		);
		expect(spacingHtml).toContain('for="pad_box"');
		expect(spacingHtml).toContain('id="pad_box"');

		const asmHtml = renderToStaticMarkup(
			React.createElement(AsmSelectField, {
				id: 'asm_f',
				name: 'asm_f',
				value: ['a'],
				options: [{ value: 'a', label: 'A' }],
			})
		);
		expect(asmHtml).toContain('tabindex="-1"');
		expect(asmHtml).toContain('aria-hidden="true"');

		const multiHtml = renderToStaticMarkup(
			React.createElement(MultiSelectField, {
				id: 'ms_f',
				name: 'ms_f',
				value: ['a'],
				options: [{ value: 'a', label: 'A' }],
			})
		);
		expect(multiHtml).toContain('tabindex="-1"');
		expect(multiHtml).toContain('aria-hidden="true"');

		const checkboxHtml = renderToStaticMarkup(
			React.createElement(CheckboxField, {
				controlType: 'checkbox',
				id: 'cb_f',
				name: 'cb_f',
				checked: true,
			})
		);
		expect(checkboxHtml).toContain('tabindex="-1"');
		expect(checkboxHtml).toContain('aria-hidden="true"');

		const toggleHtml = renderToStaticMarkup(
			React.createElement(ToggleField, {
				id: 'tg_f',
				name: 'tg_f',
				value: 'yes',
				options: [{ value: 'yes', label: 'Yes' }],
			})
		);
		expect(toggleHtml).toContain('has-[:focus-visible]:ring-2');

		const timeHtml = renderToStaticMarkup(
			React.createElement(TimePickerPanel, {
				value: '09:30',
				onChange: () => {},
			})
		);
		expect(timeHtml).toContain('role="group"');
		expect(timeHtml).toContain('aria-labelledby=');

		const gridHtml = renderToStaticMarkup(
			React.createElement(DataGrid, {
				columns: [{ id: 'title', header: 'Title', accessorKey: 'title' }],
				data: [{ id: '1', title: 'Row One' }],
				onRowClick: () => {},
			})
		);
		expect(gridHtml).toContain('tabindex="0"');

		const read = (rel: string) => readFileSync(resolve(import.meta.dirname, '../../resources', rel), 'utf8');
		expect(read('ts/ui/primitives/Toast.tsx')).toContain('w-[calc(100vw-2rem)]');
		expect(read('ts/tiptap/blocks/MiniBlockExtensions.tsx')).toContain('localOpen');
		expect(read('ts/tiptap/canvas/BlockHandleOverlay.tsx')).toContain('node.isAtom');
		expect(read('ts/tiptap/canvas/SlashCommandMenu.tsx')).toContain('tabIndex={-1}');
	});

	it('covers closing audit P0/P1 regressions (ConditionBuilder island props, portal Escape guards, QuickEdit onCancel, TiptapCore error/retry & z-index)', () => {
		// P0-1: ConditionBuilderField unwraps nested props (readOnly/disabled) from InputfieldReactCondition
		// and does not freeze local state when mounted under isIslandHost: true with bridged onChange.
		const lockedConditionHtml = renderToStaticMarkup(
			React.createElement(ConditionBuilderField as unknown as React.ComponentType<Record<string, unknown>>, {
				id: 'cond_locked',
				name: 'cond_locked',
				value: { match: 'all', groups: [] },
				isIslandHost: true,
				onChange: () => {},
				props: {
					readOnly: true,
					fields: [{ name: 'status', label: 'Status', type: 'string' }],
				},
			})
		);
		expect(lockedConditionHtml).toContain('aria-pressed="true" disabled=""');
		expect(lockedConditionHtml).toMatch(/disabled=""[^>]*>[\s\S]*<span>Add group<\/span>/);

		const read = (rel: string) => readFileSync(resolve(import.meta.dirname, '../../resources', rel), 'utf8');

		const condSrc = read('ts/fields/controls/ConditionBuilderField.tsx');
		expect(condSrc).toContain('isIslandHost');
		expect(condSrc).toContain('isExternallyControlled');
		expect(condSrc).toContain('if (!isExternallyControlled)');

		// P0-2: Portal-overlay Escape guards exclude persistent #_rw_portal_root container
		expect(read('ts/tiptap/core/TiptapShell.tsx')).toContain(
			'[data-rw-portal-overlay]:not(#_rw_portal_root):not([data-rw-tiptap-bubble-portal]):not([popover]):not(dialog)'
		);
		expect(read('ts/fields/controls/IconField.tsx')).toContain(
			'[data-rw-portal-overlay]:not(#_rw_portal_root):not([data-rw-tiptap-bubble-portal])'
		);
		expect(read('ts/fields/schema/InlineFieldSettingsPopover.tsx')).toContain(
			'[data-rw-portal-overlay]:not(#_rw_portal_root):not([data-rw-tiptap-bubble-portal])'
		);

		// P0-3: ViewportQuickEditSheet prevents native Escape close when dirty/busy via onCancel + closedby
		const quickEditSrc = read('ts/viewports/ViewportQuickEditSheet.tsx');
		expect(quickEditSrc).toContain("busy ? 'none' : isDirty ? 'closerequest' : 'any'");
		expect(quickEditSrc).toContain('onCancel={(e) => {');
		expect(quickEditSrc).toContain('!busy && !isDirty');

		// P1-2 & P1-3: TiptapCore bundle-load error/retry UI & TiptapShell/menus z-index above AdminThemeUikit
		const tiptapCoreSrc = read('ts/entries/TiptapCore.tsx');
		expect(tiptapCoreSrc).toContain("role: 'alert'");
		expect(tiptapCoreSrc).toContain("runtime.t('common.retry', 'Retry')");
		expect(tiptapCoreSrc).toContain('.catch((err: unknown)');
		expect(read('ts/tiptap/core/TiptapShell.tsx')).toContain('fixed inset-0 z-[1040]');
		expect(read('ts/tiptap/blocks/ToolbarInsertBlockMenu.tsx')).toContain('fixed z-[1055]');
		expect(read('ts/tiptap/canvas/SlashCommandMenu.tsx')).toContain('fixed z-[1055]');
	});
});
