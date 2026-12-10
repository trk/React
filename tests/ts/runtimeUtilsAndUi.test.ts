import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import { evaluateSafeMathFormula } from '../../resources/ts/fields/controls/CalculationField';
import {
	CompactMediaLockedBar,
	formatFocusPoint,
	parseFocusPoint,
	stripAdminCacheBuster,
} from '../../resources/ts/fields/media';
import {
	extractSchemaInitialValues,
	formatInlineSettingSummaryChip,
	getNeutralSettingValue,
} from '../../resources/ts/fields/SchemaForm';
import {
	LINK_INLINE_SETTING_PREFIX,
	applyLinkSettingPatches,
	buildLinkInlineSettingFields,
	createEmptyLinkValue,
	evaluateShowIfCondition,
	getLocalizedLinkText,
	normalizeLinkConfigFlags,
	setLocalizedLinkText,
} from '../../resources/ts/fields/shared';
import { hasTranslation, ingestTranslationPayload, registerTranslations, t, translate } from '../../resources/ts/lib/i18n';
import { getCsrfToken, normalizeIconName, sanitizeHref } from '../../resources/ts/lib/utils';
import { Dialog, Sheet, Switch } from '../../resources/ts/ui';
import {
	clampColSpan,
	colSpanToPercent,
	formatColSpanHint,
	percentToColSpan,
} from '../../resources/ts/ui/column-span-slider';
import { moveArrayItem, projectTreeReorder } from '../../resources/ts/ui/sortable';

describe('Runtime Utilities, Formula Engine, i18n, Sortable Tree & Media Helpers', () => {
	it('sanitizes untrusted hrefs against protocol-relative, control-char, and XSS URI schemes', () => {
		expect(sanitizeHref('/admin/workspace/')).toBe('/admin/workspace/');
		expect(sanitizeHref('#section-2')).toBe('#section-2');
		expect(sanitizeHref('./edit?id=5')).toBe('./edit?id=5');
		expect(sanitizeHref('../parent')).toBe('../parent');
		expect(sanitizeHref('https://processwire.com/docs/')).toBe('https://processwire.com/docs/');
		expect(sanitizeHref('mailto:team@example.com')).toBe('mailto:team@example.com');
		expect(sanitizeHref('tel:+905551112233')).toBe('tel:+905551112233');

		expect(sanitizeHref('javascript:alert(1)')).toBe('');
		expect(sanitizeHref('  JaVaScRiPt:alert(1) ')).toBe('');
		expect(sanitizeHref('data:text/html,<script>alert(1)</script>')).toBe('');
		expect(sanitizeHref('vbscript:msgbox(1)')).toBe('');
		expect(sanitizeHref('//evil.example.com/steal')).toBe('');
		expect(sanitizeHref('/\\evil.example.com')).toBe('');
		expect(sanitizeHref('\\evil.example.com')).toBe('');
		expect(sanitizeHref('http:///evil.example.com')).toBe('');
		expect(sanitizeHref('https://\\evil.example.com')).toBe('');
		expect(sanitizeHref('/valid\x00null')).toBe('');
	});

	it('normalizes FontAwesome, UIkit, and PascalCase icon names cleanly', () => {
		expect(normalizeIconName('fa-CheckCircle')).toBe('check-circle');
		expect(normalizeIconName('uk-icon-folder_open')).toBe('folder-open');
		expect(normalizeIconName('')).toBe('cube');
	});

	it('evaluates arithmetic formulas without eval() and handles precedence, parens, scoping, and zero division', () => {
		expect(evaluateSafeMathFormula('{qty} * ({price} + {tax}) - 5', { qty: 3, price: 10, tax: 2 }, 2)).toBe(
			'31.00'
		);
		expect(evaluateSafeMathFormula('-{discount} + 100', { discount: 15 }, 0)).toBe('85');
		expect(evaluateSafeMathFormula('{items} * 25', { items: ['a', 'b', 'c'] }, 0)).toBe('75');
		expect(evaluateSafeMathFormula('{total} / 0', { total: 50 }, 2)).toBe('0.00');
		expect(evaluateSafeMathFormula('{missing} * 10', {}, 1)).toBe('0.0');
		expect(evaluateSafeMathFormula('{unit} * 4', { row_0_unit: 12.5 }, 1, 'row_0')).toBe('50.0');
		// Scientific notation numbers (1e-7) must never be corrupted into `1 - 7 = -6`
		expect(evaluateSafeMathFormula('{tiny} * 10000000', { tiny: 0.0000001 }, 2)).toBe('1.00');
		// Malicious / unknown function calls fail closed to 0 instead of silently evaluating arguments
		expect(evaluateSafeMathFormula('alert(1) + {qty}', { qty: 9 }, 0)).toBe('0');
	});

	it('manages i18n namespaces, parameter interpolation, fallback resolution, and locale invalidation', () => {
		ingestTranslationPayload({
			i18nLocale: 'en',
			i18n: {
				core: {
					greeting: 'Hello {name}!',
					sharedOnly: 'Core Shared Label',
				},
			},
			'i18n.customMod': {
				nested: {
					title: 'Saved {count} records',
				},
			},
		});

		expect(t('greeting', { name: 'Ada' })).toBe('Hello Ada!');
		expect(translate('customMod', 'nested.title', { count: 4 })).toBe('Saved 4 records');
		expect(translate('customMod', 'sharedOnly')).toBe('Core Shared Label');
		expect(hasTranslation('customMod', 'nested.title')).toBe(true);
		expect(translate('customMod', 'nonExistent', 'Fallback Copy')).toBe('Fallback Copy');

		// Locale switch clears stale cached namespaces
		registerTranslations('core', { greeting: 'Merhaba {name}!' }, 'tr');
		expect(hasTranslation('customMod', 'nested.title')).toBe(false);
		expect(t('greeting', { name: 'Deniz' })).toBe('Merhaba Deniz!');
	});

	it('reorders arrays and hierarchical trees while clamping maxDepth and moving subtrees intact', () => {
		const arr = ['a', 'b', 'c', 'd'];
		expect(moveArrayItem(arr, 1, 3)).toEqual(['a', 'c', 'd', 'b']);
		expect(moveArrayItem(arr, -1, 2)).toEqual(['a', 'b', 'c', 'd']);
		expect(arr).toEqual(['a', 'b', 'c', 'd']); // immutable

		const tree = [
			{ id: 'root1', depth: 0, parentId: null },
			{ id: 'child1', depth: 1, parentId: 'root1' },
			{ id: 'grand1', depth: 2, parentId: 'child1' },
			{ id: 'root2', depth: 0, parentId: null },
		];

		// First root node cannot be indented deeper than depth 0
		const invalidRootIndent = projectTreeReorder(tree, 'root1', 0, 2, 3);
		expect(invalidRootIndent?.newDepth).toBe(0);

		// Move root1 (with child1 + grand1) below root2 and indent under root2 -> maxDepth=3 clamps root1 to depth 0 because subtree height is 2!
		const clampedMove = projectTreeReorder(tree, 'root1', 4, 1, 3);
		expect(clampedMove?.newDepth).toBe(0);
		expect(clampedMove?.items.map((n) => n.id)).toEqual(['root2', 'root1', 'child1', 'grand1']);
	});

	it('converts 12-column spans and percentages and normalizes media focus/cache-buster URLs', () => {
		expect(clampColSpan('sm')).toBe(4);
		expect(clampColSpan('md')).toBe(6);
		expect(clampColSpan('lg')).toBe(8);
		expect(clampColSpan('full')).toBe(12);
		expect(clampColSpan(99)).toBe(12);
		expect(colSpanToPercent(4)).toBe(33);
		expect(percentToColSpan(33)).toBe(4);
		expect(formatColSpanHint(6)).toBe('Half');

		expect(parseFocusPoint('25.44 75.19 15')).toEqual({ top: 25.4, left: 75.2, zoom: 15 });
		expect(parseFocusPoint('')).toEqual({ top: 50, left: 50, zoom: 0 });
		expect(formatFocusPoint({ top: -10, left: 120, zoom: 80 })).toBe('0 100 50');

		expect(stripAdminCacheBuster('/site/assets/files/1/hero.jpg?nc=1700000&v=2#crop')).toBe(
			'/site/assets/files/1/hero.jpg?v=2#crop'
		);
		expect(stripAdminCacheBuster('/site/assets/files/1/hero.jpg?nc=1700000')).toBe(
			'/site/assets/files/1/hero.jpg'
		);
	});

	it('wires accessible label associations on Switch, Dialog, and Sheet primitives automatically', () => {
		const switchHtml = renderToStaticMarkup(
			React.createElement(Switch, {
				checked: true,
				onCheckedChange: () => {},
				label: 'Enable caching',
			})
		);
		const idMatch = switchHtml.match(/<button[^>]*\bid="([^"]+)"/);
		const forMatch = switchHtml.match(/<label[^>]*\bfor="([^"]+)"/);
		expect(idMatch?.[1]).toBeTruthy();
		expect(forMatch?.[1]).toBe(idMatch?.[1]);

		const dialogHtml = renderToStaticMarkup(
			React.createElement(Dialog, {
				open: true,
				onOpenChange: () => {},
				title: 'Import Layout',
				description: 'Select preset JSON.',
			})
		);
		expect(dialogHtml).toContain('aria-labelledby=');
		expect(dialogHtml).toContain('aria-describedby=');

		const sheetHtml = renderToStaticMarkup(
			React.createElement(Sheet, {
				open: true,
				onOpenChange: () => {},
				title: 'Link Records',
				subtitle: 'Attach items',
			})
		);
		expect(sheetHtml).toContain('aria-labelledby=');
		expect(sheetHtml).toContain('aria-describedby=');
	});

	it('blocks unsafe URLs before firing safeRouter.post/delete onStart and rejects prototype-pollution keys in i18n', async () => {
		const { safeRouter } = await import('../../resources/ts/lib/inertia-bridge');
		const { registerTranslations, hasTranslation } = await import('../../resources/ts/lib/i18n');

		let started = false;
		safeRouter.post('javascript:alert(1)', { a: 1 }, { onStart: () => { started = true; } });
		safeRouter.post('https://evil.example.com/steal', { a: 1 }, { onStart: () => { started = true; } });
		safeRouter.delete('http:///evil.example.com', { a: 1 }, { onStart: () => { started = true; } });
		expect(started).toBe(false);

		registerTranslations('sec_test', JSON.parse('{"__proto__":{"polluted":"yes"},"safeKey":"Hello"}'));
		expect(({} as Record<string, unknown>).polluted).toBeUndefined();
		expect(hasTranslation('sec_test', 'safeKey')).toBe(true);
		expect(hasTranslation('sec_test', '__proto__.polluted')).toBe(false);

		const { sanitizeAssetUrl, sanitizeSameOriginUrl } = await import('../../resources/ts/lib/utils');
		expect(sanitizeSameOriginUrl('/_react/viewport')).toBe('/_react/viewport');
		expect(sanitizeSameOriginUrl('https://evil.example.com/_react/viewport')).toBe('');
		expect(sanitizeSameOriginUrl('//evil.example.com/_react/viewport')).toBe('');
		expect(sanitizeSameOriginUrl('mailto:admin@example.com')).toBe('');
		expect(sanitizeAssetUrl('/site/modules/ProcessReactWorkspace/dist/ReactLayout.js')).toBe(
			'/site/modules/ProcessReactWorkspace/dist/ReactLayout.js'
		);
		expect(sanitizeAssetUrl('https://evil.example.com/pwn.js')).toBe('');
		expect(sanitizeAssetUrl('data:text/javascript,alert(1)')).toBe('');

		const { sanitizeSignatureDataUrl } = await import('../../resources/ts/fields/controls/SignatureField');
		expect(sanitizeSignatureDataUrl('data:image/png;base64,iVBORw0KGgo=')).toBe(
			'data:image/png;base64,iVBORw0KGgo='
		);
		expect(sanitizeSignatureDataUrl('data:image/svg+xml;base64,PHN2Zz4=')).toBe('');
		expect(sanitizeSignatureDataUrl('https://evil.example.com/beacon.png')).toBe('');
	});

	it('enforces accessible ARIA roles/labels on field controls and sanitizes media LQIP, hex colors, and dot-path traversal', async () => {
		const { RatingField } = await import('../../resources/ts/fields/controls/RatingField');
		const { CheckboxField } = await import('../../resources/ts/fields/controls/CheckboxField');
		const { AsmSelectField } = await import('../../resources/ts/fields/controls/AsmSelectField');
		const { MultiSelectField } = await import('../../resources/ts/fields/controls/MultiSelectField');
		const { hydrateStudioMediaItems } = await import('../../resources/ts/fields/media');
		const { resolveScopedFieldValue } = await import('../../resources/ts/fields/shared');

		const ratingHtml = renderToStaticMarkup(
			React.createElement(RatingField, {
				controlType: 'rating',
				id: 'Inputfield_score',
				name: 'score',
				label: 'Quality Score',
				value: 3,
				maxStars: 5,
			})
		);
		expect(ratingHtml).toContain('role="radiogroup"');
		expect(ratingHtml).toContain('aria-label="Quality Score"');
		expect(ratingHtml).toContain('role="radio"');
		expect(ratingHtml).toContain('aria-checked="true"');

		const checkboxHtml = renderToStaticMarkup(
			React.createElement(CheckboxField, {
				controlType: 'checkbox',
				id: 'Inputfield_featured',
				name: 'featured',
				label: 'Featured Post',
				checked: true,
			})
		);
		expect(checkboxHtml).toContain('role="switch"');
		expect(checkboxHtml).toContain('aria-label="Featured Post"');

		const asmHtml = renderToStaticMarkup(
			React.createElement(AsmSelectField, {
				controlType: 'asmselect',
				id: 'Inputfield_tags',
				name: 'tags',
				label: 'Assigned Tags',
				value: ['news'],
				options: [
					{ value: 'news', label: 'News' },
					{ value: 'events', label: 'Events' },
				],
			})
		);
		expect(asmHtml).toContain('aria-label="Assigned Tags"');

		const multiHtml = renderToStaticMarkup(
			React.createElement(MultiSelectField, {
				controlType: 'multiselect',
				id: 'Inputfield_cats',
				name: 'cats',
				label: 'Categories',
				value: ['b'],
				options: [
					{ value: 'a', label: 'Alpha' },
					{ value: 'b', label: 'Beta' },
				],
			})
		);
		expect(multiHtml).toContain('aria-pressed="false"');
		expect(multiHtml).toContain('aria-pressed="true"');

		const hydrated = hydrateStudioMediaItems([
			{
				id: 'img_1',
				name: 'hero.webp',
				basename: 'hero.webp',
				ext: 'webp',
				size: 1024,
				url: 'javascript:alert(1)',
				thumbUrl: '/site/assets/files/1/hero.200x0.webp',
				dominantColor: 'red; background:url(//evil.example/x)',
				palette: ['#1a2b3c', 'expression(alert(1))', '#fff'],
				lqip: 'https://evil.example/track);color:red',
			},
			{
				id: 'img_2',
				name: 'safe.webp',
				basename: 'safe.webp',
				ext: 'webp',
				size: 2048,
				url: '/site/assets/files/1/safe.webp',
				dominantColor: '#0f172a',
				lqip: 'data:image/webp;base64,UklGRh4AAABXRUJQVlA4TBEAAAAvAAAAAAfQ//73v/+BiOh/AAA=',
			},
		]);
		expect(hydrated[0]?.url).toBe('');
		expect(hydrated[0]?.thumbUrl).toBe('/site/assets/files/1/hero.200x0.webp');
		expect(hydrated[0]?.dominantColor).toBeUndefined();
		expect(hydrated[0]?.palette).toEqual(['#1a2b3c', '#fff']);
		expect(hydrated[0]?.lqip).toBeUndefined();
		expect(hydrated[1]?.dominantColor).toBe('#0f172a');
		expect(hydrated[1]?.lqip).toContain('data:image/webp;base64,');

		expect(resolveScopedFieldValue({ meta: { title: 'OK' } }, 'meta.title')).toBe('OK');
		expect(resolveScopedFieldValue({ meta: { title: 'OK' } }, 'meta.__proto__.toString')).toBe('');
		expect(resolveScopedFieldValue({ meta: { title: 'OK' } }, 'meta.constructor.name')).toBe('');

		const { Tabs, TabsList, TabsTrigger, TabsContent } = await import('../../resources/ts/ui');
		const tabsHtml = renderToStaticMarkup(
			React.createElement(
				Tabs,
				{ defaultValue: 'general' },
				React.createElement(
					TabsList,
					null,
					React.createElement(TabsTrigger, { value: 'general' }, 'General'),
					React.createElement(TabsTrigger, { value: 'advanced' }, 'Advanced')
				),
				React.createElement(TabsContent, { value: 'general' }, React.createElement('p', null, 'Pane 1')),
				React.createElement(TabsContent, { value: 'advanced' }, React.createElement('p', null, 'Pane 2'))
			)
		);
		expect(tabsHtml).toContain('role="tab"');
		expect(tabsHtml).toContain('aria-selected="true"');
		expect(tabsHtml).toContain('aria-labelledby=');
		expect(tabsHtml).not.toContain('aria-controls="rw-ui-panel-');
		expect(tabsHtml).toContain('tabindex="0"');
		expect(tabsHtml).toContain('tabindex="-1"');

		const { SubmitField } = await import('../../resources/ts/fields/controls/SubmitField');
		const submitHtml = renderToStaticMarkup(
			React.createElement(SubmitField, {
				controlType: 'submit',
				id: 'Inputfield_submit_save',
				name: 'submit_save',
				submit: {
					value: 'Save',
					label: 'Save',
					dropdownItems: [{ value: 'save_exit', label: 'Save + Exit' }],
				},
			})
		);
		expect(submitHtml).toContain('aria-haspopup="menu"');
		expect(submitHtml).toContain('aria-expanded="false"');
	});

	it('renders adaptive single-line vs multi-line cell alignment, column modifiers, copy controls, and cards parity in DataViewport', async () => {
		const { DataViewport, registerViewport } = await import('../../resources/ts/viewports/DataViewport');
		const { DataTableCanvas } = await import('../../resources/ts/viewports/DataTableCanvas');
		const { DataCardsCanvas } = await import('../../resources/ts/viewports/DataCardsCanvas');
		registerViewport('table', DataTableCanvas);
		registerViewport('cards', DataCardsCanvas);

		const baseProps = {
			componentId: 'gateways_vp',
			title: 'Payment Gateways',
			viewMode: 'table',
			columns: {
				title: { label: 'Gateway', sortable: true },
				endpoint: { label: 'Webhook', mono: true, copyable: true, truncate: 18 },
				volume: { label: 'Volume', align: 'right' as const, tabular: true, nowrap: true },
				status: { label: 'Status' },
			},
			records: [
				{
					id: 'gw_single',
					title: 'Single Line Gateway',
					_icon: 'credit-card',
					_editUrl: '/admin/gateways/edit/1',
					endpoint: 'https://api.example.com/v1/webhooks/stripe-live',
					volume: '€48,200',
					status: 'Published',
					_statusVariant: 'success',
					_statusLabel: 'Published',
				},
				{
					id: 'gw_multi',
					title: 'Multi Line Gateway',
					_icon: 'globe',
					_subtitle: '/checkout/global · EUR / USD',
					_badges: [
						{ label: 'Default', variant: 'primary' },
						{ label: '3DS', variant: 'secondary' },
						{ label: 'Recurring', variant: 'outline' },
						{ label: 'Instant', variant: 'outline' },
					],
					_editUrl: '/admin/gateways/edit/2',
					endpoint: {
						icon: 'link',
						label: 'webhooks.example.com/global-checkout-endpoint',
						href: 'https://webhooks.example.com/global-checkout-endpoint',
						external: true,
						copyValue: 'whsec_live_123',
					},
					volume: '€129,000',
					status: 'Published',
					_statusVariant: 'success',
					_statusLabel: 'Published',
				},
			],
		};

		const tableHtml = renderToStaticMarkup(React.createElement(DataViewport, baseProps));

		// Scrollable region semantics + vertical-align middle default
		expect(tableHtml).toContain('role="region"');
		expect(tableHtml).toContain('aria-label="Payment Gateways"');
		expect(tableHtml).toContain('data-rw-viewport-table=""');
		expect(tableHtml).toContain('data-valign="middle"');

		// Single-line icon+text cell centers items without multiline flag, while multi-line cell switches to items-start + mt-0.5
		expect(tableHtml).toContain('data-rw-cell-multiline="true"');
		expect(tableHtml).toContain('items-center justify-start gap-2.5');
		expect(tableHtml).toContain('items-start justify-start gap-2.5');
		expect(tableHtml).toContain('mt-0.5');

		// Truncation + tooltip + copy button live status outside button + badge overflow (+1) + tabular-nums right alignment
		expect(tableHtml).toContain('https://api.exampl…');
		expect(tableHtml).toContain('title="https://api.example.com/v1/webhooks/stripe-live"');
		expect(tableHtml).toContain('data-rw-copy-btn=""');
		expect(tableHtml).toContain('role="status" data-rw-copy-tip=""');
		expect(tableHtml).toContain('+1');
		expect(tableHtml).toContain('tabular-nums whitespace-nowrap');

		// rowValign="top" switches cells to data-valign="top" and align-top
		const topAlignedHtml = renderToStaticMarkup(
			React.createElement(DataViewport, { ...baseProps, rowValign: 'top' })
		);
		expect(topAlignedHtml).toContain('data-valign="top"');
		expect(topAlignedHtml).toContain('align-top');

		// Cards mode renders identical icon, subtitle, badges, and secondary cells cleanly
		const cardsHtml = renderToStaticMarkup(
			React.createElement(DataViewport, { ...baseProps, viewMode: 'cards' })
		);
		expect(cardsHtml).toContain('Single Line Gateway');
		expect(cardsHtml).toContain('Multi Line Gateway');
		expect(cardsHtml).toContain('/checkout/global · EUR / USD');
		expect(cardsHtml).toContain('+1');
	});

	it('adapts AppShell between classic admin mode and full-screen workspace mode from a single component', async () => {
		const { AppShell } = await import('../../resources/ts/layout/AppShell');
		const { withWorkspaceShellUrl } = await import('../../resources/ts/lib/inertia-bridge');

		expect(withWorkspaceShellUrl('/processwire/setup/seo/', true, '/processwire/')).toBe(
			'/processwire/setup/seo/?ws=1'
		);
		expect(withWorkspaceShellUrl('/processwire/setup/seo/edit/?type=redirects#top', true, '/processwire/')).toBe(
			'/processwire/setup/seo/edit/?type=redirects&ws=1#top'
		);
		expect(withWorkspaceShellUrl('/processwire/workspace/', true, '/processwire/')).toBe('/processwire/workspace/');
		expect(withWorkspaceShellUrl('/processwire/', true, '/processwire/')).toBe('/processwire/');
		expect(withWorkspaceShellUrl('/processwire/setup/seo/?export=csv', true, '/processwire/')).toBe(
			'/processwire/setup/seo/?export=csv'
		);
		expect(withWorkspaceShellUrl('/processwire/setup/payments/?ws=1', false, '/processwire/')).toBe(
			'/processwire/setup/payments/'
		);
		expect(withWorkspaceShellUrl('/processwire/setup/payments/?tab=orders&ws=1#top', false, '/processwire/')).toBe(
			'/processwire/setup/payments/?tab=orders#top'
		);
		expect(
			withWorkspaceShellUrl('/61admin/setup/payments/?ws=1', false, '/61admin/', '/61admin/workspace/')
		).toBe('/61admin/setup/payments/');
		expect(withWorkspaceShellUrl('https://external.example/setup/payments/?ws=1', false, '/processwire/')).toBe(
			'https://external.example/setup/payments/?ws=1'
		);
		const prevDoc = (globalThis as { document?: Document }).document;
		try {
			(globalThis as unknown as { document: unknown }).document = {
				documentElement: {
					getAttribute: (name: string) =>
						name === 'data-rw-shell-mode'
							? 'workspace'
							: name === 'data-rw-admin-root'
								? '/processwire/'
								: null,
				},
			};
			expect(withWorkspaceShellUrl('/processwire/setup/blocks/', false)).toBe(
				'/processwire/setup/blocks/'
			);
		} finally {
			if (prevDoc === undefined) {
				delete (globalThis as { document?: Document }).document;
			} else {
				(globalThis as unknown as { document: Document }).document = prevDoc;
			}
		}

		const baseWorkspace = {
			appName: 'ProcessWire',
			adminUrl: '/processwire/',
			adminReturnLabel: 'Panel',
			launcherUrl: '/processwire/workspace/',
			themeMode: 'light' as const,
			user: { id: 41, name: 'admin', email: 'admin@example.com', isSuperuser: true },
			activeWorkspace: {
				id: 'seo',
				title: 'SEO',
				description: 'Search settings',
				icon: 'line-chart',
				category: 'Marketing',
				url: '/processwire/setup/seo/',
				permission: 'seo-admin',
				order: 10,
				badge: '',
				stats: [],
			},
			workspaces: [],
		};

		const adminModeHtml = renderToStaticMarkup(
			React.createElement(
				AppShell,
				{
					workspace: { ...baseWorkspace, shellMode: 'admin' },
					title: 'SEO',
					subtitle: 'Manage search metadata.',
					icon: 'line-chart',
				},
				React.createElement('div', null, 'Module Body')
			)
		);

		expect(adminModeHtml).toContain('data-rw-app-shell="admin"');
		expect(adminModeHtml).not.toContain('data-rw-admin-return');
		expect(adminModeHtml).toContain('data-rw-open-in-workspace');
		expect(adminModeHtml).toContain('href="/processwire/setup/seo/?ws=1"');
		expect(adminModeHtml).toContain('data-rw-app-main=""');

		const standaloneNoHubHtml = renderToStaticMarkup(
			React.createElement(
				AppShell,
				{
					workspace: { ...baseWorkspace, shellMode: 'admin', launcherUrl: '' },
					title: 'SEO',
				},
				React.createElement('div', null, 'Module Body')
			)
		);
		expect(standaloneNoHubHtml).toContain('data-rw-app-shell="admin"');
		expect(standaloneNoHubHtml).not.toContain('data-rw-open-in-workspace');

		const workspaceModeHtml = renderToStaticMarkup(
			React.createElement(
				AppShell,
				{
					workspace: { ...baseWorkspace, shellMode: 'workspace' },
					title: 'SEO',
				},
				React.createElement('div', null, 'Module Body')
			)
		);
		expect(workspaceModeHtml).toContain('data-rw-app-shell=""');
		expect(workspaceModeHtml).toContain('data-rw-sidebar-canvas=""');
		expect(workspaceModeHtml).toContain('data-rw-user-menu-trigger=""');
		expect(workspaceModeHtml).not.toContain('data-rw-open-in-workspace');
		expect(workspaceModeHtml).toContain('<main data-rw-app-main=""');
	});

	it('renders Dialog and ConfirmDialog with uncollided header, body, and footer zones', async () => {
		const { Dialog, ConfirmDialog } = await import('../../resources/ts/ui');

		const contentDialogHtml = renderToStaticMarkup(
			React.createElement(
				Dialog,
				{
					open: true,
					onClose: () => {},
					title: 'Import Dashboard Layout',
					description: 'Paste a workspace preset JSON payload below.',
					icon: 'upload',
					tone: 'primary',
					footer: React.createElement('button', { type: 'button' }, 'Apply'),
				},
				React.createElement('textarea', { 'aria-label': 'JSON' })
			)
		);
		expect(contentDialogHtml).toContain('data-rw-modal-dialog=""');
		expect(contentDialogHtml).toContain('data-rw-dialog-header=""');
		expect(contentDialogHtml).toContain('data-rw-dialog-body=""');
		expect(contentDialogHtml).toContain('data-rw-dialog-footer=""');
		expect(contentDialogHtml).toContain('aria-label="Close"');

		const compactConfirmHtml = renderToStaticMarkup(
			React.createElement(ConfirmDialog, {
				open: true,
				onOpenChange: () => {},
				title: 'Unsaved changes',
				description: 'Leaving or reloading this page will discard the edits you have not saved.',
				confirmLabel: 'Discard & Leave',
				variant: 'danger',
				requireAcknowledge: false,
				onConfirm: () => {},
			})
		);
		expect(compactConfirmHtml).toContain('data-rw-dialog-header=""');
		expect(compactConfirmHtml).not.toContain('data-rw-dialog-body=""');
		expect(compactConfirmHtml).toContain('data-rw-dialog-footer=""');
		expect(compactConfirmHtml).not.toContain('aria-label="Close"');
		expect(compactConfirmHtml).toContain('max-w-[26rem]');
		expect(compactConfirmHtml).toContain('Discard &amp; Leave');

		const ackConfirmHtml = renderToStaticMarkup(
			React.createElement(ConfirmDialog, {
				open: true,
				onOpenChange: () => {},
				title: 'Reset Layout',
				description: 'Restore the default widget grid.',
				variant: 'danger',
				requireAcknowledge: true,
				onConfirm: () => {},
			})
		);
		expect(ackConfirmHtml).toContain('data-rw-dialog-body=""');
		expect(ackConfirmHtml).toContain('max-w-[28rem]');
		expect(ackConfirmHtml).toContain('type="checkbox"');
	});

	it('getCsrfToken resolves top-level csrf, workspace.csrf fallback, and empty fallback', () => {
		expect(getCsrfToken({ csrf: { name: 'TOKEN_A', value: 'val-123' }, workspace: { csrf: { name: 'TOKEN_B', value: 'val-456' } } })).toEqual({
			name: 'TOKEN_A',
			value: 'val-123',
		});

		expect(getCsrfToken({ csrf: null, workspace: { csrf: { name: 'TOKEN_B', value: 'val-456' } } })).toEqual({
			name: 'TOKEN_B',
			value: 'val-456',
		});

		expect(getCsrfToken({ csrf: { name: '', value: 'missing-name' } })).toEqual({
			name: 'TOKEN',
			value: '',
		});
		expect(getCsrfToken(null)).toEqual({
			name: 'TOKEN',
			value: '',
		});
	});

	it('DataViewport expands toolbar search when unfiltered and RecordHeader supports auto-dirty mode', async () => {
		const { DataViewport } = await import('../../resources/ts/viewports/DataViewport');
		const { RecordHeader } = await import('../../resources/ts/layout/AppShell');

		const noFilterHtml = renderToStaticMarkup(
			React.createElement(DataViewport, {
				componentId: 'vp_no_filters',
				title: 'Layouts',
				viewMode: 'table',
				columns: { title: { label: 'Title' } },
				records: [{ id: 'l_1', title: 'Default' }],
			})
		);
		expect(noFilterHtml).toContain('data-rw-viewport-actions="" class="flex w-full flex-wrap items-center gap-2 shrink-0 sm:flex-1"');
		expect(noFilterHtml).toContain('class="relative min-w-0 flex-1 sm:flex-1"');

		const withFiltersHtml = renderToStaticMarkup(
			React.createElement(DataViewport, {
				componentId: 'vp_with_filters',
				title: 'Catalog',
				viewMode: 'cards',
				columns: { title: { label: 'Title' } },
				records: [{ id: 'c_1', title: 'Hero' }],
				filters: {
					category: {
						label: 'Category',
						type: 'select',
						display: 'pills',
						options: { hero: 'Hero' },
					},
				},
			})
		);
		expect(withFiltersHtml).toContain('sm:ml-auto sm:w-auto');
		expect(withFiltersHtml).toContain('sm:w-56 sm:flex-none');

		const autoRecordHeaderHtml = renderToStaticMarkup(
			React.createElement(RecordHeader, {
				title: 'Default',
				backHref: '../layouts/',
				backLabel: 'Layouts',
			})
		);
		expect(autoRecordHeaderHtml).toContain('data-rw-record-header=""');
		expect(autoRecordHeaderHtml).not.toContain('data-rw-record-status="dirty"');

		const dirtyRecordHeaderHtml = renderToStaticMarkup(
			React.createElement(RecordHeader, {
				title: 'Default',
				dirty: true,
			})
		);
		expect(dirtyRecordHeaderHtml).toContain('data-rw-record-status="dirty"');
	});

	it('renders selection-aware Export controls and wide SchemaForm Quick Edit modal with external form submit', async () => {
		const { DataViewport } = await import('../../resources/ts/viewports/DataViewport');
		const { ViewportQuickEditSheet } = await import('../../resources/ts/viewports/ViewportQuickEditSheet');
		const { SchemaForm } = await import('../../resources/ts/fields/SchemaForm');

		const baseViewportProps = {
			componentId: 'vp_export_scope_test',
			title: 'Articles',
			viewMode: 'table' as const,
			columns: { title: { label: 'Title' }, status: { label: 'Status' } },
			records: [
				{ id: 'rec-1', title: 'Alpha', status: 'Published' },
				{ id: 'rec-2', title: 'Beta', status: 'Published' },
			],
			total: 12,
			exportEnabled: true,
			exportFormats: ['csv', 'json'],
			supportsTrash: true,
			trashCount: 4,
			isTrashView: true,
			filters: {
				status: {
					label: 'Status',
					type: 'select' as const,
					options: { published: 'Published', trash: 'Trash' },
				},
			},
			filterValues: { status: 'trash' },
		};

		const filteredExportHtml = renderToStaticMarkup(React.createElement(DataViewport, baseViewportProps));
		expect(filteredExportHtml).toContain('data-rw-viewport-trash-toggle=""');
		expect(filteredExportHtml).toContain('data-rw-viewport-trash-bar=""');
		expect(filteredExportHtml).toContain('Back to Active Items');
		expect(filteredExportHtml).toContain('Empty Trash');
		expect(filteredExportHtml).toContain('data-rw-viewport-export="filtered"');
		expect(filteredExportHtml).toContain('Export Filtered');
		expect(filteredExportHtml).not.toContain('data-rw-viewport-export="selected"');

		const unfilteredAllExportHtml = renderToStaticMarkup(
			React.createElement(DataViewport, {
				...baseViewportProps,
				isTrashView: false,
				filterValues: {},
				searchQuery: '',
				activeView: 'all',
				selectedIds: [],
			})
		);
		expect(unfilteredAllExportHtml).toContain('data-rw-viewport-export="all"');
		expect(unfilteredAllExportHtml).toContain('Export All');

		const selectedExportHtml = renderToStaticMarkup(
			React.createElement(DataViewport, {
				...baseViewportProps,
				selectedIds: ['rec-1', 'rec-2'],
			})
		);
		expect(selectedExportHtml).toContain('data-rw-viewport-export="selected"');
		expect(selectedExportHtml).toContain('Export Selected (2)');
		expect(selectedExportHtml).not.toContain('data-rw-viewport-export="filtered"');

		const quickEditHtml = renderToStaticMarkup(
			React.createElement(ViewportQuickEditSheet, {
				ssrFallback: true,
				busy: false,
				schemaFormComponent: SchemaForm,
				quickEdit: {
					recordId: 'rec-1',
					title: 'English Title',
					editUrl: '/processwire/page/edit/?id=101',
					formSchema: {
						id: 'qe-form-rec-1',
						fields: [
							{
								kind: 'control',
								type: 'text',
								name: 'title',
								id: 'Inputfield_title',
								label: 'Title',
								value: 'English Title',
								useLanguages: true,
								languages: [
									{ id: 1010, name: 'default', title: 'English', isDefault: true, editable: true, inputName: 'title', inputId: 'Inputfield_title', value: 'English Title' },
									{ id: 1011, name: 'tr', title: 'Türkçe', isDefault: false, editable: true, inputName: 'title__1011', inputId: 'Inputfield_title__1011', value: 'Turkce Baslik' },
								],
							},
							{
								kind: 'control',
								type: 'textarea',
								name: 'excerpt',
								id: 'Inputfield_excerpt',
								label: 'Excerpt',
								rows: 6,
								value: "Line 1\nLine 2",
								useLanguages: true,
								languages: [
									{ id: 1010, name: 'default', title: 'English', isDefault: true, editable: true, inputName: 'excerpt', inputId: 'Inputfield_excerpt', value: "Line 1\nLine 2" },
									{ id: 1011, name: 'tr', title: 'Türkçe', isDefault: false, editable: true, inputName: 'excerpt__1011', inputId: 'Inputfield_excerpt__1011', value: "Satir 1\nSatir 2" },
								],
							},
							{
								kind: 'control',
								type: 'select',
								name: 'category',
								id: 'Inputfield_category',
								label: 'Category',
								value: 'a',
								options: [
									{ value: 'a', label: 'Alpha' },
									{ value: 'b', label: 'Beta' },
								],
							},
							{
								kind: 'control',
								type: 'radios',
								name: 'priority',
								id: 'Inputfield_priority',
								label: 'Priority',
								value: 'high',
								options: [
									{ value: 'low', label: 'Low' },
									{ value: 'high', label: 'High' },
								],
							},
							{
								kind: 'control',
								type: 'toggle',
								name: 'active',
								id: 'Inputfield_active',
								label: 'Active',
								value: '1',
								options: [
									{ value: '1', label: 'Yes' },
									{ value: '0', label: 'No' },
								],
							},
							{
								kind: 'control',
								type: 'number',
								inputType: 'number',
								name: 'count',
								id: 'Inputfield_count',
								label: 'Count',
								step: '1',
								value: '5',
							},
							{
								kind: 'control',
								type: 'date',
								inputType: 'date',
								name: 'pub_date',
								id: 'Inputfield_pub_date',
								label: 'Publish Date',
								value: '2026-11-22',
							},
						],
					},
				},
				onClose: () => {},
				onSave: () => {},
			})
		);
		expect(quickEditHtml).toContain('data-rw-modal-dialog=""');
		expect(quickEditHtml).toContain('data-rw-quick-edit-dialog=""');
		expect(quickEditHtml).toContain('max-w-3xl');
		expect(quickEditHtml).toContain('data-rw-lang-tabs=""');
		expect(quickEditHtml).toContain('English');
		expect(quickEditHtml).toContain('Türkçe');
		expect(quickEditHtml).toContain('Quick Edit: English Title');
		expect(quickEditHtml).toContain('data-rw-quick-edit-full-link=""');
		expect(quickEditHtml).toContain('Open Full Editor');
		expect(quickEditHtml).toContain('form="qe-form-rec-1"');
		expect(quickEditHtml).not.toContain('[object Object]');
		expect(quickEditHtml).toContain('<textarea');
		expect(quickEditHtml).toContain('rows="6"');
		expect(quickEditHtml).toContain('Line 1\nLine 2');
		expect(quickEditHtml).toContain('<select');
		expect(quickEditHtml).toContain('role="radiogroup"');
		expect(quickEditHtml).toContain('data-rw-control="toggle"');
		expect(quickEditHtml).toContain('type="number"');
		expect(quickEditHtml).toContain('data-rw-datetime-trigger=""');
		expect(quickEditHtml).toContain('value="2026-11-22"');
	});

	it('preserves media filenames across extractSchemaInitialValues and keeps dependent conditions unlocked', () => {
		const populated = extractSchemaInitialValues({
			values: {
				hero_image: '',
				hover_image: '',
			},
			fields: [
				{
					name: 'hero_image',
					type: 'image',
					isImage: true,
					useLanguages: true,
					value: '',
					files: [
						{
							name: 'modified-fleet-01.jpg',
							basename: 'modified-fleet-01.jpg',
							ext: 'jpg',
							size: 2048,
							url: '/site/assets/files/1/modified-fleet-01.jpg',
						},
					],
					languages: [
						{ id: 1010, name: 'default', title: 'English', isDefault: true, inputName: 'hero_image', value: '' },
						{ id: 1011, name: 'tr', title: 'Türkçe', isDefault: false, inputName: 'hero_image__1011', value: '' },
					],
				},
				{
					name: 'hover_image',
					type: 'image',
					isImage: true,
					enableIf: 'hero_image!=0|',
					value: [],
					files: [],
				},
			],
		});

		expect(populated.hero_image).toEqual(['modified-fleet-01.jpg']);
		expect(evaluateShowIfCondition('hero_image!=0|', populated)).toBe(true);

		const emptyState = extractSchemaInitialValues({
			values: {},
			fields: [
				{
					name: 'hero_image',
					type: 'image',
					isImage: true,
					useLanguages: true,
					value: [],
					files: [],
					languages: [
						{ id: 1010, name: 'default', title: 'English', isDefault: true, inputName: 'hero_image', value: '' },
					],
				},
			],
		});

		expect(emptyState.hero_image).toEqual([]);
		expect(evaluateShowIfCondition('hero_image!=0|', emptyState)).toBe(false);
	});

	it('formats inline settings summary chips and resolves neutral setting reset values cleanly', () => {
		const toggleField = {
			name: 'bordered',
			type: 'toggle',
			label: 'Subtle Frame Border',
			options: [
				{ value: '0', label: 'No' },
				{ value: '1', label: 'Yes' },
			],
		};
		expect(formatInlineSettingSummaryChip(toggleField, '1')).toBe('Subtle Frame…');
		expect(formatInlineSettingSummaryChip(toggleField, '0')).toBeNull();
		expect(getNeutralSettingValue(toggleField)).toBe('0');

		const customToggleField = {
			name: 'loading_mode',
			type: 'toggle',
			label: 'Loading',
			options: [
				{ value: 'lazy', label: 'Lazy' },
				{ value: 'eager', label: 'Eager' },
			],
		};
		expect(formatInlineSettingSummaryChip(customToggleField, 'eager')).toBe('eager');
		expect(getNeutralSettingValue(customToggleField)).toBe('lazy');

		const widthField = {
			name: 'width',
			type: 'integer',
			label: 'Width (px)',
		};
		expect(formatInlineSettingSummaryChip(widthField, '800')).toBe('800px');
		expect(formatInlineSettingSummaryChip(widthField, 'auto')).toBeNull();
		expect(formatInlineSettingSummaryChip(widthField, 'default')).toBeNull();
		expect(getNeutralSettingValue(widthField)).toBe('');

		const radiusField = {
			name: 'rounded',
			type: 'select',
			label: 'Media Corner Radius',
			options: [
				{ value: 'none', label: 'None' },
				{ value: 'full', label: 'Pill / Circle' },
			],
		};
		expect(formatInlineSettingSummaryChip(radiusField, 'full')).toBe('full');
		expect(formatInlineSettingSummaryChip(radiusField, 'none')).toBeNull();
		expect(getNeutralSettingValue(radiusField)).toBe('none');
	});

	it('renders media-specific locked vs read-only states in CompactMediaLockedBar', () => {
		const disabledImageHtml = renderToStaticMarkup(
			React.createElement(CompactMediaLockedBar, { isImage: true, isDisabled: true })
		);
		expect(disabledImageHtml).toContain('data-rw-media-locked="disabled"');
		expect(disabledImageHtml).toContain('aria-disabled="true"');
		expect(disabledImageHtml).toContain('Image upload is locked.');

		const disabledFileHtml = renderToStaticMarkup(
			React.createElement(CompactMediaLockedBar, { isImage: false, isDisabled: true })
		);
		expect(disabledFileHtml).toContain('data-rw-media-locked="disabled"');
		expect(disabledFileHtml).toContain('File upload is locked.');

		const readOnlyHtml = renderToStaticMarkup(
			React.createElement(CompactMediaLockedBar, { isImage: true, isDisabled: false })
		);
		expect(readOnlyHtml).toContain('data-rw-media-locked="readonly"');
		expect(readOnlyHtml).toContain('No items selected.');
	});

	it('builds 4 technical link inline settings and manages multi-language link label/ariaLabel safely', () => {
		const flags = normalizeLinkConfigFlags({
			enableLabel: 0 as unknown as boolean,
			enableAriaLabel: true,
			enableTarget: true,
			enableRel: true,
			enableAnchor: true,
			enableQuery: true,
		});
		expect(flags).toEqual({
			enableLabel: false,
			enableAriaLabel: true,
			enableTarget: true,
			enableRel: true,
			enableAnchor: true,
			enableQuery: true,
		});

		const emptyMeta = buildLinkInlineSettingFields(
			{ enableLabel: true, enableAriaLabel: true },
			createEmptyLinkValue('url'),
			false
		);
		expect(emptyMeta.isTargetEmpty).toBe(true);
		expect(emptyMeta.fields.every((f) => f.disabled === true)).toBe(true);
		expect(emptyMeta.fields.map((f) => f.name)).toEqual([
			`${LINK_INLINE_SETTING_PREFIX}target`,
			`${LINK_INLINE_SETTING_PREFIX}rel`,
			`${LINK_INLINE_SETTING_PREFIX}anchor`,
			`${LINK_INLINE_SETTING_PREFIX}query`,
		]);

		const telMeta = buildLinkInlineSettingFields(
			undefined,
			{ type: 'tel', url: '+905551112233' },
			false
		);
		expect(telMeta.isTargetEmpty).toBe(false);
		expect(telMeta.fields.every((f) => f.disabled === false)).toBe(true);
		expect(telMeta.fields.map((f) => f.name)).toEqual([
			`${LINK_INLINE_SETTING_PREFIX}target`,
			`${LINK_INLINE_SETTING_PREFIX}rel`,
		]);

		const populatedMeta = buildLinkInlineSettingFields(
			undefined,
			{ type: 'url', url: 'https://example.com' },
			false
		);
		const patched = applyLinkSettingPatches(
			populatedMeta.normLink,
			{
				[`${LINK_INLINE_SETTING_PREFIX}target`]: '_blank',
				[`${LINK_INLINE_SETTING_PREFIX}anchor`]: '#hero',
				[`${LINK_INLINE_SETTING_PREFIX}query`]: '?ref=nav',
			},
			populatedMeta.flags
		);
		expect(patched.target).toBe('_blank');
		expect(patched.rel).toBe('noopener noreferrer');
		expect(patched.anchor).toBe('hero');
		expect(patched.query).toBe('ref=nav');

		const targetDef = populatedMeta.fields.find((f) => f.name === `${LINK_INLINE_SETTING_PREFIX}target`)!;
		expect(formatInlineSettingSummaryChip(targetDef, '_self')).toBeNull();
		expect(formatInlineSettingSummaryChip(targetDef, '_blank')).toBe('New tab');

		// Multi-language helpers preserve typing spaces and omit empty secondary maps cleanly
		const defLang = { id: 1010, name: 'default', title: 'English', isDefault: true, editable: true, inputName: 'l', value: '' };
		const trLang = { id: 1025, name: 'tr', title: 'Türkçe', isDefault: false, editable: true, inputName: 'l__1025', value: '' };
		const defStep = setLocalizedLinkText('', undefined, defLang, 'Explore ', true);
		expect(defStep).toEqual({ value: 'Explore ', map: undefined });
		expect(getLocalizedLinkText(defStep.value, defStep.map, trLang)).toBe('');

		const trStep = setLocalizedLinkText(defStep.value, defStep.map, trLang, 'İleri ', true);
		expect(trStep).toEqual({
			value: 'Explore ',
			map: { default: 'Explore ', '1025': 'İleri ' },
		});
		expect(getLocalizedLinkText(trStep.value, trStep.map, trLang)).toBe('İleri ');

		const clearedTr = setLocalizedLinkText(trStep.value, trStep.map, trLang, '', true);
		expect(clearedTr).toEqual({ value: 'Explore ', map: undefined });
	});

	it('separates icon and image visuals from title across Table and Cards while clamping icon size and preserving color', async () => {
		const { DataViewport, registerViewport } = await import('../../resources/ts/viewports/DataViewport');
		const { DataTableCanvas } = await import('../../resources/ts/viewports/DataTableCanvas');
		const { DataCardsCanvas } = await import('../../resources/ts/viewports/DataCardsCanvas');
		registerViewport('table', DataTableCanvas);
		registerViewport('cards', DataCardsCanvas);

		const visualProps = {
			componentId: 'contacts_vp',
			title: 'Directory',
			viewMode: 'table',
			columns: {
				avatar: { label: 'Avatar', type: 'image', shape: 'circle' as const, width: '3.75rem', align: 'center' as const, sortable: false },
				icon: { label: 'Icon', type: 'icon', width: '3.25rem', align: 'center' as const, sortable: false },
				title: { label: 'Name', primary: true, sortable: true },
				role: { label: 'Role' },
			},
			records: [
				{
					id: 'c_1',
					title: 'Ada Lovelace',
					avatar: '/site/assets/files/1/ada.jpg',
					_thumb: '/site/assets/files/1/ada.jpg',
					icon: {
						name: 'star',
						variant: 'filled',
						size: 64,
						color: '#e11d48',
						background: '#fff1f2',
						radius: 'full',
					},
					_icon: {
						name: 'star',
						variant: 'filled',
						size: 64,
						color: '#e11d48',
						background: '#fff1f2',
						radius: 'full',
					},
					_editUrl: '/admin/contacts/edit/c_1',
					role: 'Architect',
					status: 'Published',
				},
				{
					id: 'v_2',
					title: 'Mediterranean Yacht',
					avatar: { src: '/site/assets/files/2/yacht.jpg', alt: 'Yacht Cover', count: 1, aspect: 'video' },
					_thumb: { src: '/site/assets/files/2/yacht.jpg', alt: 'Yacht Cover', count: 1, aspect: 'video' },
					icon: { name: 'anchor', color: '#0284c7', size: 48 },
					_icon: { name: 'anchor', color: '#0284c7', size: 48 },
					_editUrl: '/admin/yachts/edit/v_2',
					role: 'Flagship',
					status: 'Published',
				},
			],
		};

		const tableHtml = renderToStaticMarkup(React.createElement(DataViewport, visualProps));

		// Dedicated icon & image columns render in their own cells with clamped sizes & preserved colors, and primary link stays on Title without duplicating leading visuals
		expect(tableHtml).toContain('data-rw-cell-image=""');
		expect(tableHtml).toContain('rounded-full');
		expect(tableHtml).toContain('data-rw-cell-icon=""');
		expect(tableHtml).toContain('title="star"');
		expect(tableHtml).toContain('width="16"');
		expect(tableHtml).toContain('width="18"');
		expect(tableHtml).not.toContain('width="64"');
		expect(tableHtml).not.toContain('width="48" height="48"');
		expect(tableHtml).toContain('color:#e11d48');
		expect(tableHtml).toContain('background-color:#fff1f2');
		expect(tableHtml).toContain('border-radius:9999px');
		expect(tableHtml).toContain('href="/admin/contacts/edit/c_1"');
		expect(tableHtml).not.toContain('data-rw-cell-media=""');

		// Cards renders separate [data-rw-card-media="thumb|banner"] and [data-rw-card-icon] slots and omits visual-only cols from <dl>
		const cardsHtml = renderToStaticMarkup(
			React.createElement(DataViewport, { ...visualProps, viewMode: 'cards' })
		);
		expect(cardsHtml).toContain('data-rw-card-media="thumb"');
		expect(cardsHtml).toContain('data-rw-card-media="banner"');
		expect(cardsHtml).toContain('data-rw-card-icon=""');
		expect(cardsHtml).toContain('href="/admin/contacts/edit/c_1"');
		expect(cardsHtml).toContain('href="/admin/yachts/edit/v_2"');
		expect(cardsHtml).not.toContain('<dt class="truncate text-[11px] text-muted-foreground">Avatar</dt>');
		expect(cardsHtml).not.toContain('<dt class="truncate text-[11px] text-muted-foreground">Icon</dt>');
	});

	it('renders Combobox initial custom value when allowCustom=true and hides Clear button when readOnly=true', async () => {
		const { Combobox } = await import('../../resources/ts/ui/primitives/Combobox');
		const customHtml = renderToStaticMarkup(
			React.createElement(Combobox, {
				options: [{ value: 'alpha', label: 'Alpha' }],
				value: 'custom_slug',
				allowCustom: true,
				clearable: true,
			})
		);
		expect(customHtml).toContain('value="custom_slug"');
		expect(customHtml).toContain('aria-label="Clear"');

		const readOnlyHtml = renderToStaticMarkup(
			React.createElement(Combobox, {
				options: [{ value: 'alpha', label: 'Alpha' }],
				value: 'alpha',
				readOnly: true,
				clearable: true,
			})
		);
		expect(readOnlyHtml).not.toContain('aria-label="Clear"');
	});

	it('hardens sanitizeImageSrc against URL-encoded control chars and SVG animation/meta payloads', async () => {
		const { sanitizeImageSrc } = await import('../../resources/ts/lib/utils');
		expect(sanitizeImageSrc('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10"/></svg>')).not.toBe('');
		expect(sanitizeImageSrc('data:image/svg+xml;utf8,<svg><animate attributeName="href" values="javascript:alert(1)"/></svg>')).toBe('');
		expect(sanitizeImageSrc('data:image/svg+xml;utf8,<svg><meta http-equiv="refresh"/></svg>')).toBe('');
		expect(sanitizeImageSrc('data:image/svg+xml;utf8,<svg><a href="java%0ascript:alert(1)">x</a></svg>')).toBe('');
	});

	it('retries loadRuntimeScript cleanly after a failed script load even when document.readyState is complete', async () => {
		const originalDocument = globalThis.document;
		const scripts: Array<{
			tagName: string;
			type: string;
			src: string;
			dataset: Record<string, string>;
			listeners: Record<string, Array<() => void>>;
			attributes: Map<string, string>;
			removed: boolean;
			getAttribute: (k: string) => string | null;
			addEventListener: (evt: string, fn: () => void) => void;
			remove: () => void;
			trigger: (evt: 'load' | 'error') => void;
		}> = [];

		const makeScript = (src = '', dataset: Record<string, string> = {}) => {
			const node = {
				tagName: 'SCRIPT',
				type: 'module',
				src,
				dataset: { ...dataset },
				listeners: {} as Record<string, Array<() => void>>,
				attributes: new Map<string, string>(),
				removed: false,
				getAttribute(k: string) {
					return k === 'src' ? node.src : node.attributes.get(k) ?? null;
				},
				addEventListener(evt: string, fn: () => void) {
					node.listeners[evt] = node.listeners[evt] || [];
					node.listeners[evt].push(fn);
				},
				removeEventListener(evt: string, fn: () => void) {
					node.listeners[evt] = (node.listeners[evt] || []).filter((cb) => cb !== fn);
				},
				remove() {
					node.removed = true;
					const idx = scripts.indexOf(node);
					if (idx >= 0) {
						scripts.splice(idx, 1);
					}
				},
				trigger(evt: 'load' | 'error') {
					for (const fn of node.listeners[evt] || []) {
						fn();
					}
				},
			};
			return node;
		};

		try {
			const failedExisting = makeScript('/site/modules/React/dist/MockRetryBundle.js', { rwFailed: '1' });
			scripts.push(failedExisting);

			globalThis.document = {
				readyState: 'complete',
				head: {
					appendChild: (node: ReturnType<typeof makeScript>) => {
						scripts.push(node);
						return node;
					},
				},
				querySelectorAll: (selector: string) => {
					if (selector.startsWith('script')) {
						return [...scripts];
					}
					return [];
				},
				createElement: (tag: string) => makeScript(),
			} as unknown as Document;

			const { loadRuntimeScript } = await import('../../resources/ts/entries/ReactInertia');

			const firstAttempt = loadRuntimeScript('/site/modules/React/dist/MockRetryBundle.js');
			expect(failedExisting.removed).toBe(true);
			expect(scripts).toHaveLength(1);
			scripts[0].trigger('error');
			await firstAttempt;

			// Failed attempt removed itself so a retry creates a fresh <script> even at document.readyState === 'complete'
			expect(scripts).toHaveLength(0);

			const secondAttempt = loadRuntimeScript('/site/modules/React/dist/MockRetryBundle.js');
			expect(scripts).toHaveLength(1);
			scripts[0].trigger('load');
			await secondAttempt;
			expect(scripts[0].dataset.rwLoaded).toBe('1');
		} finally {
			globalThis.document = originalDocument;
		}
	});

	it('rejects spaces in sanitizeHref, blocks named HTML5 entities in sanitizeImageSrc SVGs, and retries loadRuntimeStyle after error', async () => {
		expect(sanitizeHref('https://example.com/hello world')).toBe('');

		const { sanitizeImageSrc } = await import('../../resources/ts/lib/utils');
		expect(sanitizeImageSrc('data:image/svg+xml;utf8,<svg><a href="javascript&colon;alert(1)">x</a></svg>')).toBe('');
		expect(sanitizeImageSrc('data:image/svg+xml;utf8,<svg><a href="java&Tab;script:alert(1)">x</a></svg>')).toBe('');
		expect(sanitizeImageSrc('data:image/svg+xml;utf8,<svg><a href="java&NewLine;script:alert(1)">x</a></svg>')).toBe('');

		const originalDocument = globalThis.document;
		const links: Array<{
			rel: string;
			href: string;
			dataset: Record<string, string>;
			listeners: Record<string, Array<() => void>>;
			getAttribute: (k: string) => string | null;
			addEventListener: (evt: string, fn: () => void) => void;
			remove: () => void;
			trigger: (evt: 'load' | 'error') => void;
		}> = [];
		const makeLink = (href = '') => {
			const node = {
				rel: 'stylesheet',
				href,
				dataset: {} as Record<string, string>,
				listeners: {} as Record<string, Array<() => void>>,
				getAttribute(k: string) {
					return k === 'href' ? node.href : null;
				},
				addEventListener(evt: string, fn: () => void) {
					node.listeners[evt] = node.listeners[evt] || [];
					node.listeners[evt].push(fn);
				},
				removeEventListener(evt: string, fn: () => void) {
					node.listeners[evt] = (node.listeners[evt] || []).filter((cb) => cb !== fn);
				},
				remove() {
					const idx = links.indexOf(node);
					if (idx >= 0) {
						links.splice(idx, 1);
					}
				},
				trigger(evt: 'load' | 'error') {
					for (const fn of node.listeners[evt] || []) {
						fn();
					}
				},
			};
			return node;
		};

		try {
			globalThis.document = {
				readyState: 'complete',
				head: {
					appendChild: (node: ReturnType<typeof makeLink>) => {
						links.push(node);
						return node;
					},
				},
				querySelectorAll: (selector: string) => (selector.startsWith('link') ? [...links] : []),
				createElement: () => makeLink(),
			} as unknown as Document;

			const { loadRuntimeStyle } = await import('../../resources/ts/entries/ReactInertia');
			loadRuntimeStyle('/site/modules/React/dist/MockRetryStyle.css');
			expect(links).toHaveLength(1);
			links[0].trigger('error');
			expect(links).toHaveLength(0);

			loadRuntimeStyle('/site/modules/React/dist/MockRetryStyle.css');
			expect(links).toHaveLength(1);
			links[0].trigger('load');
			expect(links[0].dataset.rwLoaded).toBe('1');
		} finally {
			globalThis.document = originalDocument;
		}
	});

	it('wires CommandDialog aria-controls & matching listbox id, cleans up copyMarkupText textarea on throw, and keeps light select chevron overrides higher specificity', async () => {
		const fs = await import('node:fs');
		const path = await import('node:path');

		const { CommandDialog, CommandInput, CommandList, CommandItem } = await import(
			'../../resources/ts/ui/primitives/Command'
		);
		const commandHtml = renderToStaticMarkup(
			React.createElement(
				CommandDialog,
				{ open: true, onOpenChange: () => {} },
				React.createElement(CommandInput, { placeholder: 'Search...' }),
				React.createElement(
					CommandList,
					null,
					React.createElement(CommandItem, { value: 'one' }, 'First')
				)
			)
		);
		const controlsMatch = commandHtml.match(/aria-controls="([^"]+)"/);
		const listboxMatch = commandHtml.match(/id="([^"]+)"[^>]*role="listbox"|role="listbox"[^>]*id="([^"]+)"/);
		expect(controlsMatch?.[1]).toBeTruthy();
		expect(controlsMatch?.[1]).toBe(listboxMatch?.[1] || listboxMatch?.[2]);
		expect(commandHtml).toContain('role="option"');

		// Verify copyMarkupText removes temporary textarea even if execCommand throws
		const { copyMarkupText } = await import('../../resources/ts/fields/schema/SchemaLayoutNodes');
		const originalDocument = globalThis.document;
		const navDescriptor = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
		let removedCount = 0;
		try {
			Object.defineProperty(globalThis, 'navigator', {
				value: {},
				configurable: true,
			});
			globalThis.document = {
				body: { appendChild: () => {} },
				createElement: () => ({
					value: '',
					style: {},
					setAttribute: () => {},
					select: () => {},
					remove: () => {
						removedCount++;
					},
				}),
				execCommand: () => {
					throw new Error('copy blocked');
				},
			} as unknown as Document;

			const ok = await copyMarkupText('hello');
			expect(ok).toBe(false);
			expect(removedCount).toBe(1);
		} finally {
			globalThis.document = originalDocument;
			if (navDescriptor) {
				Object.defineProperty(globalThis, 'navigator', navDescriptor);
			}
		}

		// Verify ReactInertia.css light override rules include #_rw_shield so dark rules cannot override .light containers
		const cssSrc = fs.readFileSync(
			path.resolve(__dirname, '../../resources/css/entries/ReactInertia.css'),
			'utf8'
		);
		expect(cssSrc).toContain(':is(html.dark, body.dark-theme) :is(.light, .light-theme) :is(.pw-inertia-inputfield-island, [data-rw-app-shell], [data-rw-schema-form], [data-rw-portal-overlay], [data-rw-control], #_rw_shield) [data-rw-select]');
	});

	it('enforces Cycle 5 keyboard/ARIA contracts and keeps custom relation links free of hardcoded domain types', async () => {
		const fs = await import('node:fs');
		const path = await import('node:path');
		const tsRoot = path.resolve(__dirname, '../../resources/ts');

		const { isLinkFieldValueEmpty } = await import('../../resources/ts/fields/schemaRuntimeHelpers');
		expect(isLinkFieldValueEmpty({ type: 'record', resourceType: 'catalog', resourceId: '' })).toBe(true);
		expect(isLinkFieldValueEmpty({ type: 'record', resourceType: 'catalog', resourceId: 'rec_1' })).toBe(false);
		expect(isLinkFieldValueEmpty({ type: 'tel', url: '', resourceType: 'record', resourceId: 'rec_1' })).toBe(true);
		expect(isLinkFieldValueEmpty({ type: 'image', file: '', url: '', resourceType: 'record', resourceId: 'rec_1' })).toBe(true);
		expect(isLinkFieldValueEmpty({ type: 'page', pageId: 0, resourceType: 'record', resourceId: 'rec_1' })).toBe(true);
		expect(isLinkFieldValueEmpty({ type: 'email', url: '', resourceType: 'record', resourceId: 'rec_1' })).toBe(true);
		expect(isLinkFieldValueEmpty({ type: 'image', file: 'hero.jpg' })).toBe(false);

		const inlineMeta = buildLinkInlineSettingFields(
			{ types: ['record', 'tel'], relationTokens: { record: 'tok' }, enableQuery: true },
			{ type: 'record', resourceId: 'rec_1' },
			false,
			'cta_link'
		);
		expect(inlineMeta.fields.some((f) => f.name === `${LINK_INLINE_SETTING_PREFIX}query`)).toBe(true);
		const telWithStaleResMeta = buildLinkInlineSettingFields(
			{ types: ['record', 'tel'], relationTokens: { record: 'tok' }, enableQuery: true },
			{ type: 'tel', url: '+905551112233', resourceType: 'record', resourceId: 'rec_1' },
			false,
			'cta_link'
		);
		expect(telWithStaleResMeta.fields.some((f) => f.name === `${LINK_INLINE_SETTING_PREFIX}query`)).toBe(false);

		const linkSrc = fs.readFileSync(path.join(tsRoot, 'fields/controls/LinkField.tsx'), 'utf8');
		const sharedSrc = fs.readFileSync(path.join(tsRoot, 'fields/shared.tsx'), 'utf8');
		const helpersSrc = fs.readFileSync(path.join(tsRoot, 'fields/schemaRuntimeHelpers.ts'), 'utf8');
		expect(linkSrc).not.toContain("entry: 'Entry'");
		expect(linkSrc).not.toContain("'link.searchEntries'");
		expect(sharedSrc).not.toContain("normLink.type === 'entry'");
		expect(helpersSrc).not.toContain("type === 'entry'");

		const sidebarSrc = fs.readFileSync(path.join(tsRoot, 'layout/SidebarShellLayout.tsx'), 'utf8');
		expect(sidebarSrc).toContain("aria-current={isDirectActive ? 'page' : undefined}");
		expect(sidebarSrc).toContain('aria-expanded={!sidebarCollapsed}');

		const tagsSrc = fs.readFileSync(path.join(tsRoot, 'fields/controls/TagsField.tsx'), 'utf8');
		expect(tagsSrc).toContain("window.addEventListener('keydown', onEscape, true)");

		const cbSrc = fs.readFileSync(path.join(tsRoot, 'fields/controls/ConditionBuilderField.tsx'), 'utf8');
		expect(cbSrc).toContain('aria-controls={isOpen ? dialogId : undefined}');
		expect(cbSrc).toContain('id={dialogId}');
		expect(cbSrc).toContain('aria-expanded={groupedFields.length > 0}');

		const cmdSrc = fs.readFileSync(path.join(tsRoot, 'ui/primitives/Command.tsx'), 'utf8');
		expect(cmdSrc).toContain("ctx?.setActiveId('')");
		expect(cmdSrc).toContain('() => () => setActiveId?.((cur) => (cur === itemId ? \'\' : cur))');
		expect(cmdSrc).toContain('[setActiveId, itemId]');
		expect(cmdSrc).not.toContain('[ctx, itemId]');

		expect(linkSrc).toContain('aria-controls={searchOpen && searchResults.length > 0 ? listboxId : undefined}');
		expect(linkSrc).toContain('id={`${listboxId}-opt-${idx}`}');
		expect(linkSrc).toContain('aria-activedescendant={');

		const inlinePopoverSrc = fs.readFileSync(
			path.join(tsRoot, 'fields/schema/InlineFieldSettingsPopover.tsx'),
			'utf8'
		);
		expect(inlinePopoverSrc).toContain('aria-controls={open ? panelId : undefined}');

		// Ensure generic block prefix handling without hardcoded upper-layer prefixes
		expect(helpersSrc).not.toMatch(/weblock|entriesblock/);
		expect(sharedSrc).not.toMatch(/weblock|entriesblock/);
		const { lookupScopedFieldValue } = await import('../../resources/ts/fields/schemaRuntimeHelpers');
		const { countNestedErrors } = await import('../../resources/ts/fields/shared');
		expect(lookupScopedFieldValue({ customblock_a_title: 'x' }, 'title').found).toBe(false);
		expect(
			countNestedErrors(
				[{ kind: 'control', name: 'blocks', type: 'textarea' }],
				{ customblock_blocks_cta: 'Required' }
			)
		).toBe(1);
	});

	it('renders ViewportToolbar select filters inside a single Popover trigger and omits empty-option select filters', async () => {
		const { ViewportToolbar } = await import('../../resources/ts/viewports/ViewportToolbar');
		const baseState = {
			componentId: 'vp_filter_popover',
			title: 'Catalog',
			viewMode: 'table',
			columns: { title: { label: 'Title' } },
			records: [{ id: '1', title: 'Alpha' }],
		};
		const noopProps = {
			busy: false,
			searchInput: '',
			onSearchInputChange: () => {},
			onSubmitSearch: () => {},
			onResetFilters: () => {},
			dispatch: async () => {},
			onRequestDeleteView: () => {},
			onRequestToolbarConfirm: () => {},
		};

		// Empty-option select filters produce no Popover trigger and no empty <select>
		const emptySelectsHtml = renderToStaticMarkup(
			React.createElement(ViewportToolbar, {
				...noopProps,
				state: {
					...baseState,
					filters: {
						empty_one: { label: 'Empty One', type: 'select', options: {} },
						empty_two: { label: 'Empty Two', type: 'text', options: {} },
					},
				},
			})
		);
		expect(emptySelectsHtml).not.toContain('data-rw-viewport-filter-trigger');
		expect(emptySelectsHtml).not.toContain('<select');

		// Valid select filters collapse behind a single Popover trigger with active count badge (no inline <select>)
		const activeSelectsHtml = renderToStaticMarkup(
			React.createElement(ViewportToolbar, {
				...noopProps,
				state: {
					...baseState,
					filters: {
						status: { label: 'Status', type: 'select', options: { published: 'Published', draft: 'Draft' } },
						featured: { label: 'Featured', type: 'boolean', options: { true: 'Yes', false: 'No' } },
						empty_ignored: { label: 'Ignored', type: 'select', options: {} },
						category: { label: 'Category', type: 'select', display: 'pills', options: { hero: 'Hero' } },
					},
					filterValues: {
						status: 'published',
						featured: 'true',
						empty_ignored: 'stale',
					},
				},
			})
		);
		expect(activeSelectsHtml).toContain('data-rw-viewport-filter-trigger=""');
		expect(activeSelectsHtml).toContain('aria-label="Filters (2)"');
		expect(activeSelectsHtml).toContain('aria-haspopup="dialog"');
		expect(activeSelectsHtml).not.toContain('aria-label="Status"');
		expect(activeSelectsHtml).not.toContain('aria-label="Featured"');
		expect(activeSelectsHtml).not.toContain('aria-label="Ignored"');
		expect(activeSelectsHtml).toContain('Category');
		expect(activeSelectsHtml).toContain('Reset');

		// Multi-layout viewports render a compact Layout dropdown trigger instead of a segmented view bar
		const multiLayoutHtml = renderToStaticMarkup(
			React.createElement(ViewportToolbar, {
				...noopProps,
				state: {
					...baseState,
					viewMode: 'cards',
					allowedViewModes: ['table', 'cards'],
					viewModeMeta: {
						table: { label: 'Table', icon: 'table' },
						cards: { label: 'Cards', icon: 'layout-grid' },
					},
				},
			})
		);
		expect(multiLayoutHtml).toContain('data-rw-viewport-layout-trigger=""');
		expect(multiLayoutHtml).toContain('aria-label="Layout: Cards"');
		expect(multiLayoutHtml).toContain('Layout:');
		expect(multiLayoutHtml).not.toContain('role="group"');

		// Single-layout viewports omit the Layout dropdown trigger
		const singleLayoutHtml = renderToStaticMarkup(
			React.createElement(ViewportToolbar, {
				...noopProps,
				state: {
					...baseState,
					viewMode: 'table',
					allowedViewModes: ['table'],
				},
			})
		);
		expect(singleLayoutHtml).not.toContain('data-rw-viewport-layout-trigger');
	});
});
