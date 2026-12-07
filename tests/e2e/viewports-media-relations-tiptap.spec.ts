import AxeBuilder from '@axe-core/playwright';
import { test, expect, type Page } from '@playwright/test';
import { attachRuntimeErrorTracker, getAdminUrl } from '../../../../../tests/e2e/helpers';
import {
	destroyIsolatedE2EFixture,
	provisionIsolatedE2EFixture,
	type IsolatedE2EFixture,
} from './e2e-fixtures';

async function mountIslandOnWorkspace(
	page: Page,
	hostId: string,
	islandName: string,
	rawProps: Record<string, unknown>
): Promise<void> {
	await page.evaluate(
		({ id, island, props }) => {
			const existing = document.getElementById(id);
			if (existing) {
				existing.remove();
			}
			const rt = (window as any).ReactWorkspaceRuntime;
			const liveCsrf = rt.getCsrfToken();
			const mergedProps = {
				...props,
				csrf: liveCsrf,
			};
			const host = document.createElement('div');
			host.id = id;
			host.style.padding = '24px 24px 96px 24px';
			const islandDiv = document.createElement('div');
			islandDiv.setAttribute('data-inertia-island', island);
			islandDiv.setAttribute('data-react-island', island);
			islandDiv.setAttribute('data-props', JSON.stringify(mergedProps));
			host.appendChild(islandDiv);
			document.body.appendChild(host);
			rt.mountIslands(host);
		},
		{ id: hostId, island: islandName, props: rawProps }
	);
}

test.describe('ProcessReactWorkspace Comprehensive Subsystems E2E (Viewports, Media, Link, Relations, Tiptap MiniBlocks & SchemaForm)', () => {
	test.describe.configure({ timeout: 60_000 });
	let fixture: IsolatedE2EFixture;

	test.beforeAll(() => {
		fixture = provisionIsolatedE2EFixture();
	});

	test.afterAll(() => {
		destroyIsolatedE2EFixture(fixture?.suffix);
	});

	test('executes MarkupReactTable & MarkupReactCards live /_react/viewport search, inline editing, saved views, column toggles, and view switching', async ({
		page,
	}) => {
		const tracker = attachRuntimeErrorTracker(page);
		await page.goto(getAdminUrl('workspace/'), { waitUntil: 'networkidle' });

		await mountIslandOnWorkspace(page, 'e2e-vp-host', 'MarkupReactTable', fixture.viewportProps);

		const vp = page.locator('#e2e-vp-host [data-viewport-id]');
		await expect(vp).toBeVisible();
		await expect(vp).toHaveAttribute('data-viewport-mode', 'table');
		await expect(vp).toContainText('Alpha Vessel');
		await expect(vp).toContainText('Beta Cruiser');
		await expect(vp).toContainText('Gamma Explorer');

		// 1. Live /_react/viewport search filters down to Beta Cruiser, then Reset restores all 3
		const searchInput = vp.locator('input[placeholder*="Search"]');
		await searchInput.fill('Beta');
		await searchInput.press('Enter');
		await expect(vp).toContainText('Beta Cruiser');
		await expect(vp).not.toContainText('Alpha Vessel');

		await vp.getByRole('button', { name: 'Reset' }).click();
		await expect(vp).toContainText('Alpha Vessel');
		await expect(vp).toContainText('Gamma Explorer');

		// 1b. Select filters live inside Popover trigger (no inline dropdowns), support live filtering, Reset, Escape, and WCAG 2.1 AA
		await expect(vp.locator('[data-rw-viewport-filters] select')).toHaveCount(0);
		const filterTrigger = vp.locator('[data-rw-viewport-filter-trigger]');
		await expect(filterTrigger).toBeVisible();
		await filterTrigger.click();

		const filterPopover = page.locator('[data-rw-viewport-filter-popover]');
		await expect(filterPopover).toBeVisible();
		const statusSelect = filterPopover.getByLabel('Status');
		await expect(statusSelect).toBeVisible();

		const axeFilterPopover = await new AxeBuilder({ page })
			.include('#e2e-vp-host')
			.include('[data-rw-viewport-filter-popover]')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(axeFilterPopover.violations).toEqual([]);

		await statusSelect.selectOption('unpublished');
		await expect(vp).not.toContainText('Alpha Vessel');
		await expect(filterTrigger).toContainText('1');
		const popoverReset = filterPopover.locator('[data-rw-viewport-filter-reset]');
		await expect(popoverReset).toBeVisible();
		await popoverReset.click();
		await expect(filterPopover).toHaveCount(0);
		await expect(vp).toContainText('Alpha Vessel');
		await expect(vp).toContainText('Gamma Explorer');

		await filterTrigger.click();
		await expect(filterPopover).toBeVisible();
		await page.keyboard.press('Escape');
		await expect(filterPopover).toHaveCount(0);
		await expect(filterTrigger).toBeFocused();

		// 2. Live inline cell editing (`update_field` on PagesDataProvider) persists new Page title
		const inlineBtn = vp.locator('button[title="Click to edit inline"]', { hasText: 'Alpha Vessel' }).first();
		await inlineBtn.click();
		const inlineInput = vp.locator('table input:not([type="checkbox"])').first();
		await expect(inlineInput).toBeVisible();
		await inlineInput.fill('Alpha Flagship');
		await inlineInput.press('Enter');
		await expect(vp).toContainText('Alpha Flagship');

		// 3. Switch Table -> Cards (`MarkupReactCards` canvas) -> Table via `/_react/viewport`
		await vp.locator('[data-rw-viewport-layout-trigger]').click();
		await page.locator('[data-rw-viewport-layout-option="cards"]').click();
		await expect(vp).toHaveAttribute('data-viewport-mode', 'cards');
		await expect(vp).toContainText('Alpha Flagship');

		const axeCards = await new AxeBuilder({ page })
			.include('#e2e-vp-host')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(axeCards.violations).toEqual([]);

		await vp.locator('[data-rw-viewport-layout-trigger]').click();
		await page.locator('[data-rw-viewport-layout-option="table"]').click();
		await expect(vp).toHaveAttribute('data-viewport-mode', 'table');

		// 4. Save named preset view (`save_view`) and delete it (`delete_view`)
		await vp.getByRole('button', { name: 'Save View' }).click();
		const presetInput = vp.locator('input[placeholder="Preset name..."]');
		await presetInput.fill('Flagship Preset');
		await vp.getByRole('button', { name: 'Save', exact: true }).click();
		await expect(vp.getByRole('button', { name: 'Flagship Preset' })).toBeVisible();

		await vp.locator('button[title="Delete saved view"]').first().click();
		await page.locator('[data-rw-confirm-accept]').click();
		await expect(vp.getByRole('button', { name: 'Flagship Preset' })).toHaveCount(0);

		// 5. Column picker opens in a portaled Popover and toggles column visibility cleanly
		const columnsTrigger = vp.locator('[data-rw-viewport-columns-trigger]');
		await columnsTrigger.click();
		const columnsPopover = page.locator('[data-rw-viewport-columns-popover]');
		await expect(columnsPopover).toBeVisible();
		await expect(columnsPopover.getByText('Toggle Columns')).toBeVisible();
		await page.keyboard.press('Escape');
		await expect(columnsPopover).toHaveCount(0);
		await expect(columnsTrigger).toBeFocused();

		tracker.assertNoErrors();
	});

	test('uploads, inspects, and validates InputfieldReactImage & InputfieldReactFile against live /_react/media gateway', async ({
		page,
	}) => {
		const tracker = attachRuntimeErrorTracker(page);
		await page.goto(getAdminUrl('workspace/'), { waitUntil: 'networkidle' });

		await mountIslandOnWorkspace(
			page,
			'e2e-media-host',
			'ReactWorkspace/SchemaForm',
			fixture.mediaSchemaFormProps
		);

		const host = page.locator('#e2e-media-host');
		const imageControl = host.locator('[data-rw-media-field="image"]');
		const fileControl = host.locator('[data-rw-media-field="file"]');
		await expect(imageControl).toBeVisible();
		await expect(fileControl).toBeVisible();

		// 1. Reject XSS SVG upload on InputfieldReactImage (not in allowed png/jpg/webp extensions)
		const imgFileInput = imageControl.locator('input[type="file"]').first();
		await imgFileInput.setInputFiles({
			name: 'malicious.svg',
			mimeType: 'image/svg+xml',
			buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'),
		});
		await expect(imageControl.locator('[data-rw-field-slot="status"]')).toBeVisible();

		// 2. Upload valid PNG image via live /_react/media XHR
		const mediaUploadResPromise = page.waitForResponse(
			(res) => res.url().includes('/_react/media') && res.request().method() === 'POST'
		);
		const pngBuffer = Buffer.from(fixture.validPngBase64, 'base64');
		await imgFileInput.setInputFiles({
			name: 'deck-plan.png',
			mimeType: 'image/png',
			buffer: pngBuffer,
		});
		const mediaRes = await mediaUploadResPromise;
		expect(mediaRes.status()).toBe(200);
		await expect(imageControl.locator('[data-rw-media-card], [data-rw-media-row]').first()).toBeVisible();
		await expect(imageControl).toContainText('deck-plan');

		// Open Media Studio inspector dialog and run full WCAG 2.1 AA Axe audit
		await imageControl.locator('[data-rw-media-card] button, [data-rw-media-row] button').first().click();
		const mediaStudioDialog = page.locator('dialog[data-rw-inspector-sheet][open]');
		await expect(mediaStudioDialog).toBeVisible();
		const axeMediaStudio = await new AxeBuilder({ page })
			.include('dialog[data-rw-inspector-sheet]')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(axeMediaStudio.violations).toEqual([]);
		await page.keyboard.press('Escape');
		await expect(mediaStudioDialog).toHaveCount(0);

		// 3. Upload valid TXT specification document in InputfieldReactFile via live /_react/media
		const docFileInput = fileControl.locator('input[type="file"]').first();
		const fileUploadPromise = page.waitForResponse(
			(res) => res.url().includes('/_react/media') && res.request().method() === 'POST'
		);
		await docFileInput.setInputFiles({
			name: 'charter-terms.txt',
			mimeType: 'text/plain',
			buffer: Buffer.from('Charter specification document v1.0'),
		});
		const docRes = await fileUploadPromise;
		expect(docRes.status()).toBe(200);
		await expect(fileControl).toContainText('charter-terms.txt');

		tracker.assertNoErrors();
	});

	test('switches InputfieldReactLink modes (URL, Email, Phone, Page, Image) and uploads isolated link media via PageLinkMediaHostAdapter', async ({
		page,
	}) => {
		const tracker = attachRuntimeErrorTracker(page);
		await page.goto(getAdminUrl('workspace/'), { waitUntil: 'networkidle' });

		await mountIslandOnWorkspace(
			page,
			'e2e-link-host',
			'ReactWorkspace/SchemaForm',
			fixture.linkSchemaFormProps
		);

		const linkControl = page.locator('#e2e-link-host [data-rw-control="link"]');
		await expect(linkControl).toBeVisible();

		// Sub-row link texts must stay hidden while target is empty
		await expect(linkControl.locator('[data-rw-link-texts]')).toHaveCount(0);

		// Header inline settings trigger stays visible when link is empty and locks popover technical options
		const headerSettingsTrigger = page.locator('#e2e-link-host [data-rw-inline-settings-trigger]');
		await expect(headerSettingsTrigger).toBeVisible();
		await expect(linkControl.locator('[data-rw-inline-settings-trigger]')).toHaveCount(0);

		await headerSettingsTrigger.click();
		const popover = page.locator('[data-rw-inline-settings-popover]');
		await expect(popover).toBeVisible();
		await expect(popover.locator('[data-rw-inline-settings-locked]')).toBeVisible();
		// Popover strictly holds language-agnostic technical controls (zero text fields)
		await expect(popover.locator('input[name="__rw_link_opt__label"]')).toHaveCount(0);
		await expect(popover.locator('input[name="__rw_link_opt__ariaLabel"]')).toHaveCount(0);
		await expect(popover.locator('input[name="__rw_link_opt__title"]')).toHaveCount(0);
		await headerSettingsTrigger.click();
		await expect(popover).toHaveCount(0);

		const typeSelect = linkControl.locator('select[aria-label="Link type"]');
		await expect(typeSelect).toBeVisible();

		// 1. URL mode reveals multi-language link texts below input row & unlocks header settings popover
		await typeSelect.selectOption('url');
		const urlInput = linkControl.locator('input[type="url"], input[type="text"]').first();
		await urlInput.fill('https://processwire.com/about/');
		const hiddenJsonInput = page.locator(`#e2e-link-host input[type="hidden"][name="${fixture.linkFieldName}"]`);
		await expect(hiddenJsonInput).toHaveValue(/"url":"https:\/\/processwire\.com\/about\/"/);

		const linkTexts = linkControl.locator('[data-rw-link-texts]');
		await expect(linkTexts).toBeVisible();
		await linkTexts.locator('[data-rw-link-text-input="label"]').fill('Explore ProcessWire');
		await linkTexts.locator('[data-rw-link-text-input="ariaLabel"]').fill('Read more about ProcessWire');
		await expect(hiddenJsonInput).toHaveValue(/"label":"Explore ProcessWire"/);
		await expect(hiddenJsonInput).toHaveValue(/"ariaLabel":"Read more about ProcessWire"/);

		const langTabs = linkTexts.locator('[data-rw-lang-tabs] [role="tab"]');
		if ((await langTabs.count()) >= 2) {
			await langTabs.nth(1).click();
			await linkTexts.locator('[data-rw-link-text-input="ariaLabel"]').fill('ProcessWire Hakkında');
			await expect(hiddenJsonInput).toHaveValue(/"ariaLabels":\{.*"ProcessWire Hakkında"/);
		}

		await headerSettingsTrigger.click();
		await expect(popover).toBeVisible();
		await expect(popover.locator('[data-rw-inline-settings-locked]')).toHaveCount(0);
		await popover.getByLabel('Open Target').selectOption('_blank');
		await expect(hiddenJsonInput).toHaveValue(/"target":"_blank"/);
		await expect(hiddenJsonInput).toHaveValue(/"rel":"noopener noreferrer"/);
		await headerSettingsTrigger.click();
		await expect(popover).toHaveCount(0);
		await expect(headerSettingsTrigger).toContainText('New tab');

		// 2. Email mode formats email destination
		await typeSelect.selectOption('email');
		const emailInput = linkControl.locator('input[type="email"], input[type="text"]').first();
		await emailInput.fill('captain@fleet.example');
		await expect(hiddenJsonInput).toHaveValue(/"type":"email"/);
		await expect(hiddenJsonInput).toHaveValue(/captain@fleet\.example/);

		// 3. Image media profile uploads PNG via PageLinkMediaHostAdapter (`/_react/media`) without crashing!
		await typeSelect.selectOption('image');
		const linkMediaInput = linkControl.locator('input[type="file"]');
		const linkUploadPromise = page.waitForResponse(
			(res) => res.url().includes('/_react/media') && res.request().method() === 'POST'
		);
		const pngBuffer = Buffer.from(fixture.validPngBase64, 'base64');
		await linkMediaInput.setInputFiles({
			name: 'brochure-cover.png',
			mimeType: 'image/png',
			buffer: pngBuffer,
		});
		const linkUploadRes = await linkUploadPromise;
		expect(linkUploadRes.status()).toBe(200);
		await expect(hiddenJsonInput).toHaveValue(/brochure-cover\.png/);

		const axeLink = await new AxeBuilder({ page })
			.include('#e2e-link-host')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(axeLink.violations).toEqual([]);

		tracker.assertNoErrors();
	});

	test('queries and mutates InputfieldReactM2O, M2M, O2M, and M2A against live /_react/relation endpoint', async ({
		page,
	}) => {
		const tracker = attachRuntimeErrorTracker(page);
		await page.goto(getAdminUrl('workspace/'), { waitUntil: 'networkidle' });

		await mountIslandOnWorkspace(
			page,
			'e2e-rel-host',
			'ReactWorkspace/SchemaForm',
			fixture.relationSchemaFormProps
		);

		const host = page.locator('#e2e-rel-host');

		// 1. M2O remote search via `/_react/relation`
		const m2oField = host.locator('[data-field-name="rel_m2o_vessel"]');
		await expect(m2oField).toBeVisible();
		const m2oSearchInput = m2oField.locator('input[type="text"]').first();
		const relSearchPromise = page.waitForResponse(
			(res) => res.url().includes('/_react/relation') && res.request().method() === 'POST'
		);
		await m2oSearchInput.click();
		await m2oSearchInput.fill('Gamma');
		const relSearchRes = await relSearchPromise;
		expect(relSearchRes.status()).toBe(200);
		const gammaOption = page.getByText('Gamma Explorer').first();
		await expect(gammaOption).toBeVisible();
		await gammaOption.click();
		await expect(m2oField).toContainText('Gamma Explorer');

		// 2. M2M hydrated initial items & keyboard/sortable support
		const m2mField = host.locator('[data-field-name="rel_m2m_vessels"]');
		await expect(m2mField).toBeVisible();
		await expect(m2mField).toContainText('Beta Cruiser');

		// 3. O2M displays foreign-key linked child record hydrated from server
		const o2mField = host.locator('[data-field-name="rel_o2m_children"]');
		await expect(o2mField).toBeVisible();
		await expect(o2mField).toContainText(/Alpha/);

		// 4. M2A polymorphic relation control renders resource switcher (`page` / `template`)
		const m2aField = host.locator('[data-field-name="rel_m2a_refs"]');
		await expect(m2aField).toBeVisible();

		const axeRelations = await new AxeBuilder({ page })
			.include('#e2e-rel-host')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(axeRelations.violations).toEqual([]);

		tracker.assertNoErrors();
	});

	test('triggers InputfieldTiptap SlashCommandMenu (/), inserts MiniBlock, and sanitizes malicious HTML on browser paste', async ({
		page,
	}) => {
		const tracker = attachRuntimeErrorTracker(page);
		await page.goto(getAdminUrl('workspace/'), { waitUntil: 'networkidle' });

		await mountIslandOnWorkspace(
			page,
			'e2e-tiptap-slash-host',
			'ReactWorkspace/SchemaForm',
			fixture.tiptapSlashSchemaFormProps
		);

		const tiptapField = page.locator('#e2e-tiptap-slash-host [data-rw-tiptap-field="editorial_story"]');
		await expect(tiptapField).toBeVisible();

		const prose = tiptapField.locator('.ProseMirror');
		await expect(prose).toBeVisible();
		await prose.click();
		await page.keyboard.type('/callout');

		// Slash command menu opens with editorial mini-blocks
		const slashMenu = page.locator('[data-rw-tiptap-slash-menu]');
		await expect(slashMenu).toBeVisible();
		const firstOption = slashMenu.locator('[data-rw-slash-idx="0"]');
		await expect(firstOption).toBeVisible();
		await page.keyboard.press('Enter');

		await expect(prose.locator('[data-tiptap-block="callout"]')).toBeVisible();
		await page.keyboard.type('Safety notice inside callout');

		const hiddenTextarea = tiptapField.locator('textarea[name="editorial_story"]');
		await expect(hiddenTextarea).toHaveValue(/data-tiptap-block="callout"/);
		await expect(hiddenTextarea).toHaveValue(/Safety notice inside callout/);

		// Simulate real browser ClipboardEvent('paste') with malicious XSS payload + clean rich HTML
		await prose.focus();
		await prose.evaluate((el) => {
			const dt = new DataTransfer();
			dt.setData(
				'text/html',
				'<script>window.__tiptapXssExecuted = true;</script><img src="x" onerror="window.__tiptapXssExecuted = true"><p><strong>Sanitized Paste</strong> Ready</p>'
			);
			const pasteEvt = new ClipboardEvent('paste', {
				clipboardData: dt,
				bubbles: true,
				cancelable: true,
			});
			el.dispatchEvent(pasteEvt);
		});

		await expect(hiddenTextarea).toContainText('Sanitized Paste');
		const hiddenVal = await hiddenTextarea.inputValue();
		expect(hiddenVal.toLowerCase()).not.toContain('<script');
		expect(hiddenVal.toLowerCase()).not.toContain('onerror');
		const xssExecuted = await page.evaluate(() => Boolean((window as any).__tiptapXssExecuted));
		expect(xssExecuted).toBe(false);

		tracker.assertNoErrors();
	});

	test('renders full-width InputfieldTiptap prose and drives ProcessWire pwlink, anchor, and pwimage -is variation <dialog> modals with WCAG 2.1 AA', async ({
		page,
	}) => {
		const tracker = attachRuntimeErrorTracker(page);
		await page.setViewportSize({ width: 1440, height: 900 });
		await page.goto(getAdminUrl('workspace/'), { waitUntil: 'networkidle' });

		await mountIslandOnWorkspace(
			page,
			'e2e-tiptap-pw-host',
			'ReactWorkspace/SchemaForm',
			fixture.tiptapSlashSchemaFormProps
		);

		const tiptapField = page.locator('#e2e-tiptap-pw-host [data-rw-tiptap-field="editorial_story"]');
		await expect(tiptapField).toBeVisible();

		const surface = tiptapField.locator('[data-rw-tiptap-surface]');
		const prose = tiptapField.locator('.ProseMirror');
		await expect(prose).toBeVisible();

		// 1. Verify 100% full-width prose (not capped at 50% / 75ch on wide 1440px viewport)
		const surfaceBox = await surface.boundingBox();
		const proseBox = await prose.boundingBox();
		expect(surfaceBox).not.toBeNull();
		expect(proseBox).not.toBeNull();
		expect(proseBox!.width).toBeGreaterThan(surfaceBox!.width * 0.92);

		// 2. Named Anchor modal (`<dialog data-rw-tiptap-dialog="anchor">`)
		await prose.click();
		await tiptapField.locator('[data-rw-tiptap-tool="anchor"]').click();
		const anchorDialog = page.locator('dialog[data-rw-tiptap-dialog="anchor"]');
		await expect(anchorDialog).toBeVisible();
		await anchorDialog.locator('[data-rw-pw-anchor-input]').fill('fleet-specs');
		await anchorDialog.locator('[data-rw-pw-anchor-submit]').click();
		await expect(anchorDialog).toBeHidden();
		await expect(prose.locator('[data-rw-tiptap-anchor="fleet-specs"]')).toBeVisible();

		// 3. ProcessWire Link modal (`<dialog data-rw-tiptap-dialog="link">`) + WCAG 2.1 AA + Page Search
		await tiptapField.locator('[data-rw-tiptap-tool="link"]').click();
		const linkDialog = page.locator('dialog[data-rw-tiptap-dialog="link"]');
		await expect(linkDialog).toBeVisible();

		const axeLinkDialog = await new AxeBuilder({ page })
			.include('dialog[data-rw-tiptap-dialog="link"]')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(axeLinkDialog.violations).toEqual([]);

		const pagesSearchRes = page.waitForResponse(
			(res) => res.url().includes('/_react/tiptap') && res.url().includes('q=Gamma')
		);
		// `Gamma Explorer` stays unmodified across earlier specs (`Alpha Vessel` is renamed inline above)
		await linkDialog.locator('[data-rw-pw-link-href]').fill('Gamma Explorer');
		await pagesSearchRes;

		const gammaOption = linkDialog.locator('[data-rw-pw-link-autocomplete] [role="option"]').first();
		await expect(gammaOption).toBeVisible();
		// Keyboard combobox: ArrowDown highlights the first match, Enter picks it
		const hrefInput = linkDialog.locator('[data-rw-pw-link-href]');
		await hrefInput.press('ArrowDown');
		await expect(gammaOption).toHaveAttribute('aria-selected', 'true');
		await hrefInput.press('Enter');
		await expect(linkDialog).toBeVisible();
		await expect(hrefInput).toHaveValue(/rw-e2e-pw-gamma-/);
		await expect(linkDialog.locator('[data-rw-pw-link-autocomplete]')).toHaveCount(0);

		// Browse sections are collapsed accordions on the Link pane; Select Page lists the page tree
		await linkDialog.locator('[data-rw-pw-link-section$="-pages"] button[aria-expanded]').click();
		await expect(linkDialog.locator('[data-rw-pw-page-tree] [data-rw-pw-tree-page]').first()).toBeVisible();

		// Target / Title / Rel live on the Attributes pane
		await linkDialog.locator('[data-rw-pw-link-pane="attributes"]').click();
		const axeAttributesPane = await new AxeBuilder({ page })
			.include('dialog[data-rw-tiptap-dialog="link"]')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(axeAttributesPane.violations).toEqual([]);
		await linkDialog.locator('[data-rw-pw-link-target]').selectOption('_blank');
		await linkDialog.locator('[data-rw-pw-link-submit]').click();
		await expect(linkDialog).toBeHidden();

		const hiddenTextarea = tiptapField.locator('textarea[name="editorial_story"]');
		await expect(hiddenTextarea).toHaveValue(/id="fleet-specs"/);
		await expect(hiddenTextarea).toHaveValue(/Gamma Explorer/);
		await expect(hiddenTextarea).toHaveValue(/target="_blank"/);
		await expect(hiddenTextarea).toHaveValue(/noopener/);

		// 4. ProcessWire Image modal (`<dialog data-rw-tiptap-dialog="image">`) + Upload + `-is` Variation + Caption + WCAG 2.1 AA
		await tiptapField.locator('[data-rw-tiptap-tool="image"]').click();
		const imageDialog = page.locator('dialog[data-rw-tiptap-dialog="image"]');
		await expect(imageDialog).toBeVisible();

		const axeImageLibrary = await new AxeBuilder({ page })
			.include('dialog[data-rw-tiptap-dialog="image"]')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(axeImageLibrary.violations).toEqual([]);

		const uploadResPromise = page.waitForResponse(
			(res) => res.url().includes('/_react/tiptap') && res.request().method() === 'POST'
		);
		const pngBuffer = Buffer.from(fixture.validPngBase64, 'base64');
		await imageDialog.locator('[data-rw-pw-image-upload-input]').setInputFiles({
			name: 'deck-plan.png',
			mimeType: 'image/png',
			buffer: pngBuffer,
		});
		const uploadRes = await uploadResPromise;
		expect(uploadRes.status()).toBe(200);

		// Uploaded single image opens Variation & Placement Studio automatically
		await expect(imageDialog.locator('[data-rw-pw-image-width]')).toBeVisible();
		const axeImageStudio = await new AxeBuilder({ page })
			.include('dialog[data-rw-tiptap-dialog="image"]')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(axeImageStudio.violations).toEqual([]);

		// Fixture PNG is 120px wide; HiDPI caps logical width at 60px, so 40px forces a real `-is` variation
		await imageDialog.locator('[data-rw-pw-image-width]').fill('40');
		await imageDialog.locator('[data-rw-pw-image-hidpi]').check();
		await imageDialog.locator('[data-rw-pw-image-align="align_left"]').click();
		await imageDialog.locator('[data-rw-pw-image-alt]').fill('Main deck diagram');
		await imageDialog.locator('[data-rw-pw-image-caption-toggle]').check();
		await imageDialog.locator('[data-rw-pw-image-caption-input]').fill('Figure 1: Main deck');

		const resizeResPromise = page.waitForResponse(
			(res) => res.url().includes('/_react/tiptap') && res.request().method() === 'POST'
		);
		await imageDialog.locator('[data-rw-pw-image-confirm]').click();
		const resizeRes = await resizeResPromise;
		expect(resizeRes.status()).toBe(200);
		await expect(imageDialog).toBeHidden();

		await expect(hiddenTextarea).toHaveValue(/<figure class="align_left">/);
		// HiDPI stores 2x physical pixels (80px file) while keeping the 40px display width attribute
		await expect(hiddenTextarea).toHaveValue(/\.80x\d+-is-hidpi\.(?:png|webp|avif)"/);
		await expect(hiddenTextarea).toHaveValue(/width="40"/);
		await expect(hiddenTextarea).not.toHaveValue(/<span><\/span>/);
		await expect(hiddenTextarea).toHaveValue(/class="hidpi"/);
		await expect(hiddenTextarea).toHaveValue(/<figcaption>Figure 1: Main deck<\/figcaption>/);

		// 5. `Select File` lists the page's files (regression: the list must finish loading, not spin forever)
		await tiptapField.locator('[data-rw-tiptap-tool="link"]').click();
		await expect(linkDialog).toBeVisible();
		const filesResPromise = page.waitForResponse(
			(res) => res.url().includes('/_react/tiptap') && res.url().includes('action=files')
		);
		await linkDialog.locator('[data-rw-pw-link-section$="-files"] button[aria-expanded]').click();
		await filesResPromise;
		const fileRows = linkDialog.locator('[data-rw-pw-link-files] button');
		await expect(fileRows.first()).toBeVisible();
		await expect(linkDialog.locator('[data-rw-pw-link-files]')).toContainText('deck-plan');
		await expect(linkDialog.getByRole('status')).toHaveCount(0);
		await linkDialog.getByRole('button', { name: 'Cancel', exact: true }).click();
		await expect(linkDialog).toBeHidden();

		tracker.assertNoErrors();
	});

	test('core preset loads only TiptapCore assets on mount and lazily fetches TiptapDialogs on demand', async ({
		page,
	}) => {
		const tracker = attachRuntimeErrorTracker(page);
		await page.goto(getAdminUrl('workspace/'), { waitUntil: 'networkidle' });

		const requestedAssets: string[] = [];
		const onRequest = (req: { url: () => string }) => {
			const url = req.url();
			if (url.includes('/Tiptap')) {
				requestedAssets.push(url);
			}
		};
		page.on('request', onRequest);

		try {
			await mountIslandOnWorkspace(page, 'e2e-tiptap-core-host', 'InputfieldTiptap', {
				id: 'Inputfield_core_notes',
				name: 'core_notes',
				label: 'Core Notes',
				value: '<p>Minimal rich text entry</p>',
				tiptapConfig: {
					preset: 'core',
					toolbar: 'styles | bold italic underline | bullist numlist blockquote | link | undo redo',
					bubbleToolbar: '',
					headlines: ['h2', 'h3', 'h4'],
					features: ['toolbar', 'stickybars', 'statusbar', 'purifier', 'pasteFilter'],
					toggles: [],
					height: 160,
					maxHeight: 0,
					inlineMode: 0,
					slashMenu: false,
					miniBlocks: [],
					bundles: ['core'],
				},
			});

			const fieldRoot = page.locator('#e2e-tiptap-core-host [data-rw-tiptap-field="core_notes"]');
			await expect(fieldRoot).toBeVisible();
			await expect(fieldRoot.locator('.ProseMirror')).toContainText('Minimal rich text entry');
			await expect(fieldRoot.locator('[data-rw-tiptap-tool="table"]')).toHaveCount(0);
			await expect(fieldRoot.locator('[data-rw-tiptap-block-gutter]')).toHaveCount(0);

			expect(requestedAssets.some((u) => u.includes('TiptapCore.js'))).toBe(true);
			expect(requestedAssets.some((u) => u.includes('TiptapEditor.js'))).toBe(false);
			expect(requestedAssets.some((u) => u.includes('TiptapCanvas.js'))).toBe(false);
			expect(requestedAssets.some((u) => u.includes('TiptapBlocks.js'))).toBe(false);
			expect(requestedAssets.some((u) => u.includes('TiptapDialogs.js'))).toBe(false);

			// Clicking Link fetches TiptapDialogs.js lazily on demand and opens the dialog
			await fieldRoot.locator('.ProseMirror').click();
			await fieldRoot.locator('[data-rw-tiptap-tool="link"]').click();
			const linkDialog = page.locator('dialog[data-rw-tiptap-dialog="link"]');
			await expect(linkDialog).toBeVisible();
			expect(requestedAssets.some((u) => u.includes('TiptapDialogs.js'))).toBe(true);

			await page.keyboard.press('Escape');
			await expect(linkDialog).toBeHidden();

			const axeCore = await new AxeBuilder({ page })
				.include('#e2e-tiptap-core-host')
				.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
				.analyze();
			expect(axeCore.violations).toEqual([]);
			tracker.assertNoErrors();
		} finally {
			page.off('request', onRequest);
		}
	});

	test('loads strictly isolated submodule bundles per island and defers unused canvases and media assets', async ({
		page,
	}) => {
		const tracker = attachRuntimeErrorTracker(page);
		await page.goto(getAdminUrl('workspace/'), { waitUntil: 'networkidle' });

		const requestedDistUrls: string[] = [];
		const onRequest = (req: { url: () => string }) => {
			const url = req.url();
			if (url.includes('/site/modules/React/dist/')) {
				requestedDistUrls.push(url);
			}
		};
		page.on('request', onRequest);

		try {
			// 1. KeyValue island loads only InputfieldReactKeyValue.js (never SchemaForm.js, Media, Tab, Icon, Link, Relation, Viewports, or Tiptap)
			await mountIslandOnWorkspace(page, 'e2e-iso-kv-host', 'InputfieldReactKeyValue', {
				id: 'Inputfield_iso_kv',
				name: 'iso_kv',
				label: 'Attributes',
				value: { Length: '42m' },
				keyLabel: 'Attribute',
				valueLabel: 'Value',
				addLabel: 'Add Row',
			});
			await expect(page.locator('#e2e-iso-kv-host button', { hasText: 'Add Row' })).toBeVisible();
			expect(requestedDistUrls.some((u) => u.includes('InputfieldReactKeyValue.js'))).toBe(true);
			expect(requestedDistUrls.some((u) => u.includes('SchemaForm.js'))).toBe(false);
			expect(requestedDistUrls.some((u) => u.includes('MarkupReactTab.js'))).toBe(false);
			expect(requestedDistUrls.some((u) => u.includes('ReactMedia.'))).toBe(false);
			expect(requestedDistUrls.some((u) => u.includes('ReactViewports.js'))).toBe(false);
			expect(requestedDistUrls.some((u) => u.includes('Tiptap'))).toBe(false);

			// 2. MarkupReactTab island loads MarkupReactTab.js without pulling SchemaForm.js
			await mountIslandOnWorkspace(page, 'e2e-iso-tab-host', 'MarkupReactTab', {
				groupId: 'e2e_iso_tabs',
				label: 'Sections',
				variant: 'line',
				activeTab: 'overview',
				panes: [
					{
						key: 'overview',
						domId: 'e2e_iso_tabs__overview',
						label: 'Overview',
						active: true,
						contentHtml: '<p>Isolated tab body</p>',
					},
					{
						key: 'details',
						domId: 'e2e_iso_tabs__details',
						label: 'Details',
						contentHtml: '<p>Secondary pane</p>',
					},
				],
			});
			await expect(page.locator('#e2e-iso-tab-host [role="tablist"]')).toBeVisible();
			expect(requestedDistUrls.some((u) => u.includes('MarkupReactTab.js'))).toBe(true);
			expect(requestedDistUrls.some((u) => u.includes('SchemaForm.js'))).toBe(false);

			// 3. URL/Page-only InputfieldReactLink loads InputfieldReactLink.js without ReactMedia.js or ReactMedia.css
			await mountIslandOnWorkspace(page, 'e2e-iso-link-host', 'InputfieldReactLink', {
				id: 'Inputfield_iso_link',
				name: 'iso_link',
				label: 'External Link',
				linkConfig: {
					types: ['url', 'page'],
					defaultType: 'url',
				},
				value: { type: 'url', url: 'https://example.com' },
			});
			await expect(page.locator('#e2e-iso-link-host #Inputfield_iso_link')).toBeVisible();
			expect(requestedDistUrls.some((u) => u.includes('InputfieldReactLink.js'))).toBe(true);
			expect(requestedDistUrls.some((u) => u.includes('ReactMedia.js'))).toBe(false);
			expect(requestedDistUrls.some((u) => u.includes('ReactMedia.css'))).toBe(false);

			// 4. MarkupReactTable loads ReactViewports.js + MarkupReactTable.js and defers MarkupReactCards.js until switching mode
			await mountIslandOnWorkspace(page, 'e2e-iso-vp-host', 'MarkupReactTable', fixture.viewportProps);
			const isoVp = page.locator('#e2e-iso-vp-host [data-viewport-id]');
			await expect(isoVp.locator('[data-rw-viewport-table]')).toBeVisible();
			expect(requestedDistUrls.some((u) => u.includes('ReactViewports.js'))).toBe(true);
			expect(requestedDistUrls.some((u) => u.includes('MarkupReactTable.js'))).toBe(true);
			expect(requestedDistUrls.some((u) => u.includes('MarkupReactCards.js'))).toBe(false);

			await isoVp.locator('[data-rw-viewport-layout-trigger]').click();
			await page.locator('[data-rw-viewport-layout-option="cards"]').click();
			await expect(isoVp).toHaveAttribute('data-viewport-mode', 'cards');
			await expect(isoVp.locator('[data-rw-viewport-table]')).toHaveCount(0);
			await expect(isoVp).toContainText('Beta Cruiser');
			expect(requestedDistUrls.some((u) => u.includes('MarkupReactCards.js'))).toBe(true);

			for (const selector of ['#e2e-iso-kv-host', '#e2e-iso-tab-host', '#e2e-iso-link-host', '#e2e-iso-vp-host']) {
				const axe = await new AxeBuilder({ page })
					.include(selector)
					.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
					.analyze();
				expect(axe.violations).toEqual([]);
			}
			tracker.assertNoErrors();
		} finally {
			page.off('request', onRequest);
		}
	});

	test('canvas preset drives left-gutter block handles (+ insert, popover Block Actions, Turn into, Duplicate, Delete, Alt+Shift+ArrowDown) with WCAG 2.1 AA', async ({
		page,
	}) => {
		const tracker = attachRuntimeErrorTracker(page);
		await page.setViewportSize({ width: 1280, height: 800 });
		await page.goto(getAdminUrl('workspace/'), { waitUntil: 'networkidle' });

		const requestedAssets: string[] = [];
		const onRequest = (req: { url: () => string }) => {
			const url = req.url();
			if (url.includes('/Tiptap')) {
				requestedAssets.push(url);
			}
		};
		page.on('request', onRequest);

		try {
			await mountIslandOnWorkspace(page, 'e2e-tiptap-canvas-host', 'InputfieldTiptap', {
				id: 'Inputfield_canvas_doc',
				name: 'canvas_doc',
				label: 'Canvas Document',
				value: '<p>Alpha block</p><p>Beta block</p>',
				tiptapConfig: {
					preset: 'canvas',
					toolbar: '',
					bubbleToolbar: 'bold italic underline strike code | link removeformat',
					headlines: ['h2', 'h3', 'h4'],
					features: ['bubbleMenu', 'statusbar', 'spellcheck', 'purifier', 'pasteFilter', 'slashMenu', 'blockHandles'],
					toggles: [],
					height: 240,
					maxHeight: 0,
					inlineMode: 1,
					slashMenu: true,
					miniBlocks: [],
					bundles: ['core', 'canvas'],
				},
			});

			const fieldRoot = page.locator('#e2e-tiptap-canvas-host [data-rw-tiptap-field="canvas_doc"]');
			const surface = fieldRoot.locator('[data-rw-tiptap-surface][data-rw-tiptap-handles="1"]');
			const prose = fieldRoot.locator('.ProseMirror');
			const hiddenTextarea = fieldRoot.locator('textarea[name="canvas_doc"]');
			await expect(surface).toBeVisible();
			await expect(prose).toContainText('Alpha block');

			expect(requestedAssets.some((u) => u.includes('TiptapCore.js'))).toBe(true);
			expect(requestedAssets.some((u) => u.includes('TiptapCanvas.js'))).toBe(true);
			expect(requestedAssets.some((u) => u.includes('TiptapEditor.js'))).toBe(false);
			expect(requestedAssets.some((u) => u.includes('TiptapBlocks.js'))).toBe(false);
			expect(requestedAssets.some((u) => u.includes('TiptapDialogs.js'))).toBe(false);

			// Click first block so block gutter activates and click `+` to add a block with `/` menu
			await prose.locator('p', { hasText: 'Alpha block' }).click();
			const addHandle = fieldRoot.locator('[data-rw-tiptap-block-handle="add"]');
			await expect(addHandle).toBeVisible();
			await addHandle.click();

			const slashMenu = page.locator('[data-rw-tiptap-slash-menu]');
			await expect(slashMenu).toBeVisible();
			await page.keyboard.press('Escape');
			await expect(slashMenu).toBeHidden();
			await page.keyboard.type('Middle block');
			await expect(hiddenTextarea).toHaveValue(/<p>Alpha block<\/p><p>\/Middle block<\/p><p>Beta block<\/p>/);

			// Select first block again, open Block Actions popover menu, audit Axe, and Turn into H2
			await prose.locator('p', { hasText: 'Alpha block' }).click();
			const dragTrigger = fieldRoot.locator('[data-rw-tiptap-block-handle="drag"]');
			const blockMenu = fieldRoot.locator('[data-rw-tiptap-block-menu]');
			await dragTrigger.click();
			await expect(blockMenu).toBeVisible();

			const axeCanvasMenu = await new AxeBuilder({ page })
				.include('#e2e-tiptap-canvas-host')
				.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
				.analyze();
			expect(axeCanvasMenu.violations).toEqual([]);

			await blockMenu.locator('[data-rw-tiptap-block-action="turn-h2"]').click();
			await expect(blockMenu).toBeHidden();
			await expect(prose.locator('h2', { hasText: 'Alpha block' })).toBeVisible();

			// Keyboard reorder via Alt+Shift+ArrowDown moves H2 down after Middle block
			await prose.locator('h2', { hasText: 'Alpha block' }).click();
			await page.keyboard.press('Alt+Shift+ArrowDown');
			await expect(hiddenTextarea).toHaveValue(/<p>\/Middle block<\/p><h2>Alpha block<\/h2><p>Beta block<\/p>/);

			// Duplicate then delete via Block Actions menu
			await dragTrigger.click();
			await expect(blockMenu).toBeVisible();
			await blockMenu.locator('[data-rw-tiptap-block-action="duplicate"]').click();
			await expect(prose.locator('h2', { hasText: 'Alpha block' })).toHaveCount(2);

			await dragTrigger.click();
			await expect(blockMenu).toBeVisible();
			await blockMenu.locator('[data-rw-tiptap-block-action="delete"]').click();
			await expect(prose.locator('h2', { hasText: 'Alpha block' })).toHaveCount(1);

			tracker.assertNoErrors();
		} finally {
			page.off('request', onRequest);
		}
	});

	test('validates nested SchemaForm tabs with Valibot auto-tab switching and drives Repeater, Signature canvas, and Rating controls', async ({
		page,
	}) => {
		const tracker = attachRuntimeErrorTracker(page);
		await page.goto(getAdminUrl('workspace/'), { waitUntil: 'networkidle' });

		await mountIslandOnWorkspace(page, 'e2e-advanced-form-host', 'ReactWorkspace/SchemaForm', {
			id: 'e2e_advanced_schema_form',
			name: 'e2e_advanced_schema_form',
			action: '#advanced-submit',
			method: 'post',
			isFragment: false,
			dirtyGuard: false,
			values: {
				crew_list: [{ member_name: 'Ada', role: 'Captain' }],
				vessel_rating: '4',
				captain_signature: '',
				compliance_code: '',
			},
			tabs: [
				{
					id: 'tab_Interactive',
					label: 'Interactive Controls',
					fields: [
						{
							kind: 'control',
							type: 'repeater',
							id: 'Inputfield_crew_list',
							name: 'crew_list',
							label: 'Crew Manifest',
							colSpan: 12,
							addLabel: 'Add Crew Member',
							subfields: [
								{ name: 'member_name', label: 'Name', type: 'text', width: 50, required: true },
								{ name: 'role', label: 'Role', type: 'text', width: 50 },
							],
						},
						{
							kind: 'control',
							type: 'rating',
							id: 'Inputfield_vessel_rating',
							name: 'vessel_rating',
							label: 'Vessel Rating',
							max: 5,
							colSpan: 6,
						},
						{
							kind: 'control',
							type: 'signature',
							id: 'Inputfield_captain_signature',
							name: 'captain_signature',
							label: 'Captain Signature',
							colSpan: 6,
						},
					],
				},
				{
					id: 'tab_Compliance',
					label: 'Compliance & Audit',
					fields: [
						{
							kind: 'section',
							id: 'sec_imo',
							name: 'sec_imo',
							label: 'IMO Registration Section',
							collapsed: true,
							fields: [
								{
									kind: 'control',
									type: 'text',
									id: 'Inputfield_compliance_code',
									name: 'compliance_code',
									label: 'IMO Code',
									required: true,
									pattern: '/^IMO-[0-9]{4}$/',
									colSpan: 12,
								},
							],
						},
					],
				},
			],
			fields: [],
			submits: [{ id: 'submit_save', name: 'submit_save', label: 'Validate & Save', header: false }],
		});

		const formHost = page.locator('#e2e-advanced-form-host');

		// 1. RepeaterField: add a second crew row and populate it
		const repeater = formHost.locator('[data-rw-control="repeater"]');
		await expect(repeater).toBeVisible();
		await expect(repeater.locator('input[name="crew_list[0][member_name]"]')).toHaveValue('Ada');
		await repeater.getByRole('button', { name: 'Add Row' }).click();
		await repeater.locator('input[name="crew_list[1][member_name]"]').fill('Deniz');

		// 2. RatingField: click 5th star button and verify hidden value = 5
		const rating = formHost.locator('[data-rw-control="rating"]');
		await expect(rating).toBeVisible();
		await rating.locator('button').nth(4).click();
		await expect(rating.locator('input[name="vessel_rating"]')).toHaveValue('5');

		// 3. SignatureField: draw stroke across HTML5 <canvas>, verify PNG dataURL, then Clear and re-sign
		const sig = formHost.locator('[data-rw-control="signature"]');
		const canvas = sig.locator('canvas');
		await canvas.scrollIntoViewIfNeeded();
		const cBox = await canvas.boundingBox();
		expect(cBox).not.toBeNull();
		await page.mouse.move(cBox!.x + 20, cBox!.y + 30);
		await page.mouse.down();
		await page.mouse.move(cBox!.x + 120, cBox!.y + 70, { steps: 5 });
		await page.mouse.up();

		const sigHidden = sig.locator('input[name="captain_signature"]');
		await expect(sigHidden).toHaveValue(/^data:image\/png;base64,/);

		await sig.getByRole('button', { name: 'Clear' }).click();
		await expect(sigHidden).toHaveValue('');

		// 4. Submit form while required `compliance_code` on inactive Tab 2 (`tab_Compliance`) is empty:
		// Valibot blocks submit AND automatically switches active tab to `Compliance & Audit`!
		await page.evaluate(() => {
			const f = document.getElementById('e2e_advanced_schema_form');
			f?.addEventListener('submit', (ev) => {
				ev.preventDefault();
				(window as any).__advancedFormSubmitted = true;
			});
		});

		await formHost.getByRole('button', { name: 'Validate & Save' }).click();

		const complianceInput = formHost.locator('input[name="compliance_code"]');
		await expect(complianceInput).toBeVisible();

		// Enter invalid pattern first (`BAD`), then valid PCRE-delimited pattern (`IMO-2026`)
		await complianceInput.fill('BAD');
		await formHost.getByRole('button', { name: 'Validate & Save' }).click();
		await expect(formHost).toContainText(/invalid/i);

		await complianceInput.fill('IMO-2026');
		await formHost.getByRole('button', { name: 'Validate & Save' }).click();
		const didSubmit = await page.evaluate(() => Boolean((window as any).__advancedFormSubmitted));
		expect(didSubmit).toBe(true);

		tracker.assertNoErrors();
	});

	test('searches 6,500+ vector icons in anchored popover with Category and Style selects, customizes Appearance tab with zero form layout shift, and non-destructively toggles ProcessField core icon via showIf', async ({
		page,
	}) => {
		const tracker = attachRuntimeErrorTracker(page);
		await page.goto(getAdminUrl('workspace/'), { waitUntil: 'networkidle' });

		// 1. Test InputfieldReactIcon with Popover + [ Icons | Appearance ] tabs + WCAG 2.1 AA
		await mountIslandOnWorkspace(
			page,
			'e2e-icon-host',
			'ReactWorkspace/SchemaForm',
			fixture.iconSchemaFormProps
		);

		const iconControl = page.locator('#e2e-icon-host [data-rw-control="icon"]');
		await expect(iconControl).toBeVisible();

		const initialBox = await iconControl.boundingBox();
		expect(initialBox).not.toBeNull();

		await iconControl.locator('button[aria-haspopup="dialog"]').click();
		const popover = page.locator('[data-rw-icon-popover="true"]');
		await expect(popover).toBeVisible();

		// Ensure zero library brand names ("Lucide" / "Tabler") appear anywhere in popover or trigger
		await expect(popover).not.toContainText(/lucide|tabler/i);
		await expect(iconControl).not.toContainText(/lucide|tabler/i);

		// Verify Category and Style <select> controls are rendered and populated via /_react/icons
		const categorySelect = popover.locator('select[data-rw-icon-category="true"]');
		const styleSelect = popover.locator('select[data-rw-icon-style="true"]');
		await expect(categorySelect).toBeVisible();
		await expect(styleSelect).toBeVisible();
		await expect
			.poll(async () => await categorySelect.locator('option').count())
			.toBeGreaterThan(35);

		// Audit WCAG 2.1 AA while popover is open on the Icons tab
		const axeIconsTab = await new AxeBuilder({ page })
			.include('[data-rw-icon-popover="true"]')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(axeIconsTab.violations).toEqual([]);

		// Search "heart" and select it, then switch to the Appearance tab inside the popover
		const searchInput = popover.locator('input[type="search"]');
		await searchInput.fill('heart');
		const heartBtn = popover.locator('button[aria-label="Heart"]').first();
		await expect(heartBtn).toBeVisible();
		await heartBtn.click();

		await popover.locator('button[data-rw-icon-tab="appearance"]').click();
		const studio = popover.locator('[data-rw-icon-studio="true"]');
		await expect(studio).toBeVisible();

		await studio.getByRole('button', { name: 'Filled', exact: true }).click();
		await studio.getByRole('button', { name: '32', exact: true }).click();
		await studio.locator('button[aria-label="#16a34a"]').click();
		await studio.locator('button[aria-label="#dcfce7"]').click();
		await studio.getByRole('button', { name: 'Circle', exact: true }).click();

		// Audit WCAG 2.1 AA on the Appearance tab as well
		const axeAppearanceTab = await new AxeBuilder({ page })
			.include('[data-rw-icon-popover="true"]')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(axeAppearanceTab.violations).toEqual([]);

		await studio.getByRole('button', { name: 'Done', exact: true }).click();
		await expect(popover).toBeHidden();

		// Verify zero form layout shift: trigger height remains identical before and after selection/customization
		const afterBox = await iconControl.boundingBox();
		expect(afterBox).not.toBeNull();
		expect(Math.round(afterBox!.height)).toBe(Math.round(initialBox!.height));

		const hiddenInput = page.locator(`#e2e-icon-host input[type="hidden"][name="${fixture.iconFieldName}"]`);
		await expect(hiddenInput).toHaveValue(/"name":"heart"/);
		await expect(hiddenInput).toHaveValue(/"variant":"filled"/);
		await expect(hiddenInput).toHaveValue(/"size":32/);
		await expect(hiddenInput).toHaveValue(/"color":"#16a34a"/);
		await expect(hiddenInput).toHaveValue(/"background":"#dcfce7"/);
		await expect(hiddenInput).toHaveValue(/"radius":"full"/);

		const axeTrigger = await new AxeBuilder({ page })
			.include('#e2e-icon-host')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(axeTrigger.violations).toEqual([]);

		// 2. Test non-destructive Vector Icon hook on live ProcessWire Setup > Fields > Edit!
		await page.goto(getAdminUrl(`setup/field/edit?id=${fixture.iconFieldId}`), {
			waitUntil: 'networkidle',
		});

		const coreIconWrap = page.locator('#wrap_Inputfield_icon');
		const vectorIconWrap = page.locator('#wrap_Inputfield_vectorIcon');
		await expect(vectorIconWrap).toBeVisible();
		await expect(vectorIconWrap).toContainText('Vector Icon');
		await expect(vectorIconWrap).not.toContainText(/lucide|tabler/i);
		await expect(coreIconWrap).not.toHaveClass(/InputfieldStateHidden/);

		// Expand collapsedBlank `Vector Icon` field header, open picker, and select `compass`
		await vectorIconWrap.locator('> .InputfieldHeader').click();
		const adminTrigger = vectorIconWrap.locator('button[aria-haspopup="dialog"]');
		await expect(adminTrigger).toBeVisible();
		await adminTrigger.click();

		const adminPopover = page.locator('[data-rw-icon-popover="true"]');
		await expect(adminPopover).toBeVisible();
		await adminPopover.locator('input[type="search"]').fill('compass');
		await adminPopover.locator('button[aria-label="Compass"]').first().click();

		await expect(page.locator('#Inputfield_vectorIcon')).toHaveValue('rwv--compass');
		// ProcessWire showIf="vectorIcon=''" hides the native Icon field immediately!
		await expect(coreIconWrap).toHaveClass(/InputfieldStateHidden/);

		// Clearing Vector Icon reveals ProcessWire's native Icon field again!
		await vectorIconWrap.locator('button[aria-label="Clear icon"]').click();
		await expect(page.locator('#Inputfield_vectorIcon')).toHaveValue('');
		await expect(coreIconWrap).not.toHaveClass(/InputfieldStateHidden/);

		tracker.assertNoErrors();
	});

	test('drives all control types, conditional rules (showIf, hideIf, enableIf, disableIf, requiredIf), multi-language values, FormData mirror sync, and 2-level nested SchemaForm inside [data-rw-inline-settings-popover]', async ({
		page,
	}) => {
		const tracker = attachRuntimeErrorTracker(page);
		await page.goto(getAdminUrl('workspace/'), { waitUntil: 'networkidle' });

		await page.evaluate(async () => {
			(window as any).__inlinePopoverSubmits = 0;
			const host = document.createElement('div');
			host.id = 'e2e-inline-popover-host';
			host.style.padding = '24px 24px 120px 24px';
			document.body.appendChild(host);

			const schema = {
				id: 'e2e_popover_form',
				name: 'e2e_popover_form',
				action: './',
				method: 'post',
				isFragment: false,
				dirtyGuard: false,
				submits: [
					{
						kind: 'control',
						type: 'submit',
						id: 'submit_inline_pop',
						name: 'submit_inline_pop',
						label: 'Validate Popover Settings',
					},
				],
				fields: [
					{
						kind: 'control',
						type: 'select',
						id: 'Inputfield_hero_variant',
						name: 'hero_variant',
						label: 'Hero Mode',
						value: 'standard',
						defaultValue: 'standard',
						options: [
							{ value: 'standard', label: 'Standard' },
							{ value: 'split', label: 'Split Layout' },
							{ value: 'minimal', label: 'Minimal' },
						],
						inlineSettings: [
							'media_align',
							'media_width',
							'split_ratio',
							'standard_note',
							'lock_style',
							'locked_preset',
							'require_alt',
							'alt_caption',
							'show_badge',
							'rounded_corners',
							'alignment_choice',
							'feature_flags',
							'tag_multi',
							'ordered_items',
							'publish_date',
							'opacity_pct',
							'star_score',
							'seo_subtitle',
						],
					},
					{
						kind: 'control',
						type: 'select',
						name: 'media_align',
						label: 'Media Align',
						inlineHidden: true,
						value: 'top',
						defaultValue: 'top',
						options: [
							{ value: 'top', label: 'Top' },
							{ value: 'left', label: 'Left Split' },
							{ value: 'right', label: 'Right Split' },
						],
					},
					{
						kind: 'control',
						type: 'select',
						name: 'media_width',
						label: 'Media Width',
						inlineHidden: true,
						value: '2/5',
						defaultValue: '2/5',
						enableIf: 'media_align=left|right',
						options: [
							{ value: '1/3', label: 'One Third' },
							{ value: '2/5', label: 'Balanced' },
							{ value: '1/2', label: 'Half' },
						],
					},
					{
						kind: 'control',
						type: 'select',
						name: 'split_ratio',
						label: 'Split Ratio',
						inlineHidden: true,
						value: '50-50',
						defaultValue: '50-50',
						showIf: 'hero_variant=split',
						options: [
							{ value: '50-50', label: '50 / 50' },
							{ value: '60-40', label: '60 / 40' },
						],
					},
					{
						kind: 'control',
						type: 'text',
						name: 'standard_note',
						label: 'Standard Note',
						inlineHidden: true,
						value: '',
						hideIf: 'hero_variant=split|minimal',
					},
					{
						kind: 'control',
						type: 'toggle',
						name: 'lock_style',
						label: 'Lock Style Preset',
						inlineHidden: true,
						value: '0',
						defaultValue: '0',
						options: [
							{ value: '0', label: 'No' },
							{ value: '1', label: 'Yes' },
						],
					},
					{
						kind: 'control',
						type: 'select',
						name: 'locked_preset',
						label: 'Locked Preset',
						inlineHidden: true,
						value: 'alpha',
						defaultValue: 'alpha',
						disableIf: 'lock_style=1',
						options: [
							{ value: 'alpha', label: 'Alpha' },
							{ value: 'beta', label: 'Beta' },
						],
					},
					{
						kind: 'control',
						type: 'toggle',
						name: 'require_alt',
						label: 'Require Alt Caption',
						inlineHidden: true,
						value: '0',
						defaultValue: '0',
						options: [
							{ value: '0', label: 'No' },
							{ value: '1', label: 'Yes' },
						],
					},
					{
						kind: 'control',
						type: 'text',
						name: 'alt_caption',
						label: 'Alt Caption',
						inlineHidden: true,
						required: true,
						requiredIf: 'require_alt=1',
						value: '',
					},
					{
						kind: 'control',
						type: 'checkbox',
						name: 'show_badge',
						label: 'Badge Visibility',
						checkboxLabel: 'Show Badge',
						inlineHidden: true,
						checked: false,
						value: '',
						checkedValue: '1',
					},
					{
						kind: 'control',
						type: 'toggle',
						name: 'rounded_corners',
						label: 'Rounded Corners',
						inlineHidden: true,
						value: '0',
						defaultValue: '0',
						options: [
							{ value: '0', label: 'Off' },
							{ value: '1', label: 'On' },
						],
					},
					{
						kind: 'control',
						type: 'radios',
						name: 'alignment_choice',
						label: 'Alignment Choice',
						inlineHidden: true,
						value: 'start',
						options: [
							{ value: 'start', label: 'Align Start' },
							{ value: 'center', label: 'Align Center' },
						],
					},
					{
						kind: 'control',
						type: 'checkboxes',
						name: 'feature_flags',
						label: 'Feature Flags',
						inlineHidden: true,
						multiple: true,
						value: [],
						options: [
							{ value: 'lazy', label: 'Lazy Load' },
							{ value: 'prefetch', label: 'Prefetch' },
						],
					},
					{
						kind: 'control',
						type: 'multiselect',
						name: 'tag_multi',
						label: 'Tag Filter',
						inlineHidden: true,
						multiple: true,
						value: [],
						options: [
							{ value: 'news', label: 'News Tag' },
							{ value: 'guide', label: 'Guide Tag' },
						],
					},
					{
						kind: 'control',
						type: 'asmselect',
						name: 'ordered_items',
						label: 'Ordered Items',
						inlineHidden: true,
						multiple: true,
						value: [],
						options: [
							{ value: 'slot_a', label: 'Slot Alpha' },
							{ value: 'slot_b', label: 'Slot Beta' },
						],
					},
					{
						kind: 'control',
						type: 'datetime',
						name: 'publish_date',
						label: 'Publish Date',
						inlineHidden: true,
						value: '',
					},
					{
						kind: 'control',
						type: 'range',
						name: 'opacity_pct',
						label: 'Opacity %',
						inlineHidden: true,
						min: 0,
						max: 100,
						step: 5,
						value: '50',
					},
					{
						kind: 'control',
						type: 'rating',
						name: 'star_score',
						label: 'Star Rating',
						inlineHidden: true,
						maxStars: 5,
						value: 0,
					},
					{
						kind: 'control',
						type: 'text',
						name: 'seo_subtitle',
						label: 'SEO Subtitle',
						inlineHidden: true,
						useLanguages: true,
						value: '',
						languages: [
							{ id: 1010, name: 'default', title: 'EN', isDefault: true, editable: true, inputName: 'seo_subtitle', value: '' },
							{ id: 1020, name: 'tr', title: 'TR', isDefault: false, editable: true, inputName: 'seo_subtitle__1020', value: '' },
						],
					},
				],
			};

			const rt = (window as any).ReactWorkspaceRuntime;
			await rt.ensureFieldsLoaded();
			const rootMount = document.createElement('div');
			host.appendChild(rootMount);
			rt.ReactDOMClient.createRoot(rootMount).render(
				rt.React.createElement(rt.Fields.SchemaForm, {
					schema,
					csrf: rt.getCsrfToken(),
					onSubmit: () => {
						(window as any).__inlinePopoverSubmits += 1;
					},
				})
			);

			const mountCheck = window.setInterval(() => {
				const form = host.querySelector('form[data-rw-schema-form]') as HTMLFormElement | null;
				if (!form) {
					return;
				}
				window.clearInterval(mountCheck);

				// Also append a 2-level nested SchemaForm (Row fragment -> Card fragment) inside the root <form>
				const rowDiv = document.createElement('div');
				rowDiv.id = 'e2e-nested-row';
				const rowIsland = document.createElement('div');
				rowIsland.setAttribute('data-inertia-island', 'ReactWorkspace/SchemaForm');
				rowIsland.setAttribute('data-react-island', 'ReactWorkspace/SchemaForm');
				rowIsland.setAttribute(
					'data-props',
					JSON.stringify({
						scopePrefix: 'row1',
						schema: {
							id: 'row1_frag',
							name: 'row1_frag',
							isFragment: true,
							fields: [
								{ kind: 'control', type: 'text', name: 'row1_gap', label: 'Row Gap', value: 'md' },
							],
						},
					})
				);
				rowDiv.appendChild(rowIsland);
				form.appendChild(rowDiv);
				rt.mountIslands(rowDiv);

				window.setTimeout(() => {
					const rowFrag = rowDiv.querySelector('[data-rw-schema-fragment]');
					if (!rowFrag) {
						return;
					}
					const cardDiv = document.createElement('div');
					cardDiv.id = 'e2e-nested-card';
					const cardIsland = document.createElement('div');
					cardIsland.setAttribute('data-inertia-island', 'ReactWorkspace/SchemaForm');
					cardIsland.setAttribute('data-react-island', 'ReactWorkspace/SchemaForm');
					cardIsland.setAttribute(
						'data-props',
						JSON.stringify({
							scopePrefix: 'crd1',
							schema: {
								id: 'crd1_frag',
								name: 'crd1_frag',
								isFragment: true,
								fields: [
									{
										kind: 'control',
										type: 'select',
										name: 'crd1_media_kind',
										label: 'Card Media',
										value: 'image',
										inlineSettings: ['crd1_nested_align', 'crd1_nested_width'],
										options: [{ value: 'image', label: 'Image' }],
									},
									{
										kind: 'control',
										type: 'select',
										name: 'crd1_nested_align',
										label: 'Nested Align',
										inlineHidden: true,
										value: 'top',
										options: [
											{ value: 'top', label: 'Top' },
											{ value: 'left', label: 'Left' },
										],
									},
									{
										kind: 'control',
										type: 'select',
										name: 'crd1_nested_width',
										label: 'Nested Width',
										inlineHidden: true,
										value: '2/5',
										enableIf: 'crd1_nested_align=left',
										options: [
											{ value: '2/5', label: 'Balanced' },
											{ value: '1/2', label: 'Half' },
										],
									},
								],
							},
						})
					);
					cardDiv.appendChild(cardIsland);
					rowFrag.appendChild(cardDiv);
					rt.mountIslands(cardDiv);
				}, 50);
			}, 30);
		});

		const host = page.locator('#e2e-inline-popover-host');
		const mainTrigger = host.locator('[data-field-name="hero_variant"] [data-rw-inline-settings-trigger]').first();
		await expect(mainTrigger).toBeVisible();
		await expect(host.locator('#e2e-nested-card [data-rw-inline-settings-trigger]')).toBeVisible();

		// Open inline settings popover
		await mainTrigger.click();
		const popover = page.locator('[data-rw-inline-settings-popover]').first();
		await expect(popover).toBeVisible();

		// 1. Verify requiredIf=false does NOT render '*' even though field.required=true
		const altFieldInPop = popover.locator('[data-field-name="alt_caption"]');
		await expect(altFieldInPop).toBeVisible();
		await expect(altFieldInPop.locator('[data-rw-field-slot="label"] .text-destructive')).toHaveCount(0);

		// 2. Verify showIf / hideIf initial state (hero_variant=standard -> split_ratio hidden, standard_note visible)
		await expect(popover.locator('[data-field-name="split_ratio"]')).toHaveCount(0);
		await expect(popover.locator('[data-field-name="standard_note"]')).toBeVisible();

		// 3. Test enableIf: media_width initially disabled; changing media_align -> left unlocks it without reverting or stealing focus
		const mediaAlignSelect = popover.locator('select[name="media_align"]');
		const mediaWidthSelect = popover.locator('select[name="media_width"]');
		await expect(mediaWidthSelect).toBeDisabled();
		await mediaAlignSelect.focus();
		await mediaAlignSelect.selectOption('left');
		await page.waitForTimeout(150);
		await expect(mediaAlignSelect).toHaveValue('left');
		await expect(mediaWidthSelect).toBeEnabled();
		await mediaWidthSelect.focus();
		await mediaWidthSelect.selectOption('1/2');
		await page.waitForTimeout(150);
		await expect(mediaWidthSelect).toHaveValue('1/2');
		expect(await page.evaluate(() => document.activeElement?.getAttribute('name'))).toBe('media_width');

		// 4. Test disableIf: lock_style toggle disables locked_preset, then toggling back enables & selects beta
		const lockedPresetSelect = popover.locator('select[name="locked_preset"]');
		await expect(lockedPresetSelect).toBeEnabled();
		await popover.locator('[data-field-name="lock_style"]').getByText('Yes', { exact: true }).click();
		await expect(lockedPresetSelect).toBeDisabled();
		await popover.locator('[data-field-name="lock_style"]').getByText('No', { exact: true }).click();
		await expect(lockedPresetSelect).toBeEnabled();
		await lockedPresetSelect.selectOption('beta');
		await expect(lockedPresetSelect).toHaveValue('beta');

		// 5. Drive all other controls inside popover
		await popover.locator('[data-field-name="show_badge"] button[role="switch"]').click();
		await popover.locator('[data-field-name="rounded_corners"]').getByText('On', { exact: true }).click();
		await popover.locator('[data-field-name="alignment_choice"]').getByText('Align Center', { exact: true }).click();
		await popover.locator('[data-field-name="feature_flags"]').getByText('Prefetch', { exact: true }).click();
		await popover.locator('[data-field-name="tag_multi"]').getByRole('button', { name: 'Guide Tag' }).click();
		await popover.locator('[data-field-name="ordered_items"] [data-rw-field-slot="input"] select').selectOption('slot_b');
		await popover.locator('[data-field-name="publish_date"] input[type="text"]').fill('2026-12-25');
		await popover.locator('[data-field-name="opacity_pct"] input[type="range"]').fill('80');
		await popover.locator('[data-field-name="star_score"] button[aria-label="Rate 4 out of 5"]').click();

		// 6. Test multi-language inline text field (default EN + secondary TR)
		const seoSubInPop = popover.locator('[data-field-name="seo_subtitle"]');
		await seoSubInPop.locator('input[type="text"]:not([type="hidden"])').first().fill('English Subtitle');
		await seoSubInPop.locator('[data-rw-lang-tabs] button[role="tab"]', { hasText: 'TR' }).click();
		await seoSubInPop.locator('input[name="seo_subtitle__1020"]').fill('Turkce Alt Baslik');
		// Confirm EN wasn't clobbered when typing TR
		await seoSubInPop.locator('[data-rw-lang-tabs] button[role="tab"]', { hasText: 'EN' }).click();
		await expect(seoSubInPop.locator('input[name="seo_subtitle"]')).toHaveValue('English Subtitle');

		// 7. Close popover temporarily to switch hero_variant -> split (showIf reveals split_ratio, hideIf hides standard_note)
		await page.keyboard.press('Escape');
		await expect(popover).toBeHidden();
		await host.locator('select[name="hero_variant"]').selectOption('split');
		await mainTrigger.click();
		await expect(popover).toBeVisible();
		await expect(popover.locator('[data-field-name="split_ratio"]')).toBeVisible();
		await expect(popover.locator('[data-field-name="standard_note"]')).toHaveCount(0);
		await popover.locator('select[name="split_ratio"]').selectOption('60-40');
		await expect(popover.locator('select[name="split_ratio"]')).toHaveValue('60-40');

		// 8. Test requiredIf validation toggling:
		// First submit with require_alt=0 -> valid submit succeeds even though alt_caption is empty
		await page.keyboard.press('Escape');
		await host.getByRole('button', { name: 'Validate Popover Settings' }).click();
		expect(await page.evaluate(() => (window as any).__inlinePopoverSubmits)).toBe(1);

		// Toggle require_alt=1 -> '*' appears; submitting with empty alt_caption fails validation
		await mainTrigger.click();
		await expect(popover).toBeVisible();
		await popover.locator('[data-field-name="require_alt"]').getByText('Yes', { exact: true }).click();
		await expect(popover.locator('[data-field-name="alt_caption"] [data-rw-field-slot="label"] .text-destructive')).toHaveCount(1);
		await page.keyboard.press('Escape');
		await host.getByRole('button', { name: 'Validate Popover Settings' }).click();
		expect(await page.evaluate(() => (window as any).__inlinePopoverSubmits)).toBe(1);

		// Fill alt_caption inside popover and verify submit now passes + hidden FormData mirrors match every control
		await mainTrigger.click();
		await expect(popover).toBeVisible();
		await popover.locator('input[name="alt_caption"]').fill('Verified Hero Caption');
		await page.keyboard.press('Escape');
		await host.getByRole('button', { name: 'Validate Popover Settings' }).click();
		expect(await page.evaluate(() => (window as any).__inlinePopoverSubmits)).toBe(2);

		const formDataSnapshot = await page.evaluate(() => {
			const form = document.querySelector('#e2e-inline-popover-host form[data-rw-schema-form]') as HTMLFormElement;
			const fd = new FormData(form);
			return {
				hero_variant: fd.get('hero_variant'),
				media_align: fd.get('media_align'),
				media_width: fd.get('media_width'),
				split_ratio: fd.get('split_ratio'),
				locked_preset: fd.get('locked_preset'),
				show_badge: fd.get('show_badge'),
				rounded_corners: fd.get('rounded_corners'),
				alignment_choice: fd.get('alignment_choice'),
				feature_flags: fd.getAll('feature_flags[]'),
				tag_multi: fd.getAll('tag_multi[]'),
				ordered_items: fd.getAll('ordered_items[]'),
				publish_date: fd.get('publish_date'),
				opacity_pct: fd.get('opacity_pct'),
				star_score: fd.get('star_score'),
				seo_subtitle: fd.get('seo_subtitle'),
				seo_subtitle_tr: fd.get('seo_subtitle__1020'),
				alt_caption: fd.get('alt_caption'),
			};
		});
		expect(formDataSnapshot).toEqual({
			hero_variant: 'split',
			media_align: 'left',
			media_width: '1/2',
			split_ratio: '60-40',
			locked_preset: 'beta',
			show_badge: '1',
			rounded_corners: '1',
			alignment_choice: 'center',
			feature_flags: ['prefetch'],
			tag_multi: ['guide'],
			ordered_items: ['slot_b'],
			publish_date: '2026-12-25',
			opacity_pct: '80',
			star_score: '4',
			seo_subtitle: 'English Subtitle',
			seo_subtitle_tr: 'Turkce Alt Baslik',
			alt_caption: 'Verified Hero Caption',
		});

		// 9. Verify 2-level nested SchemaForm (root -> row1 -> crd1) popover select + enableIf without reset
		const nestedTrigger = host.locator('#e2e-nested-card [data-rw-inline-settings-trigger]').first();
		await nestedTrigger.click();
		const nestedPopover = page.locator('[data-rw-inline-settings-popover]').first();
		await expect(nestedPopover).toBeVisible();
		const nestedAlign = nestedPopover.locator('select[name="crd1_nested_align"]');
		const nestedWidth = nestedPopover.locator('select[name="crd1_nested_width"]');
		await expect(nestedWidth).toBeDisabled();
		await nestedAlign.selectOption('left');
		await page.waitForTimeout(150);
		await expect(nestedAlign).toHaveValue('left');
		await expect(nestedWidth).toBeEnabled();
		await nestedWidth.selectOption('1/2');
		await page.waitForTimeout(150);
		await expect(nestedWidth).toHaveValue('1/2');
		await page.keyboard.press('Escape');

		tracker.assertNoErrors();
	});

	test('InputfieldReactCondition field picker keyboard accessibility, SchemaForm presenceToken roundtrip, and WCAG AA compliance', async ({ page }) => {
		const tracker = attachRuntimeErrorTracker(page);
		const capturedPresenceBodies: Array<Record<string, unknown>> = [];

		await page.route('**/_react/presence', async (route) => {
			try {
				const raw = route.request().postData() || '{}';
				capturedPresenceBodies.push(JSON.parse(raw) as Record<string, unknown>);
			} catch {
				// ignore parse failure
			}
			await route.fulfill({
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify({
					ok: true,
					presence: { resourceKey: 'e2e:cond:1', coEditors: [], lastSaved: null },
				}),
			});
		});

		await page.goto(getAdminUrl('workspace/'));
		await page.waitForFunction(() => Boolean((window as any).ReactWorkspaceRuntime?.mountIslands));

		await page.evaluate(async () => {
			const rt = (window as any).ReactWorkspaceRuntime;
			await rt.ensureFieldsLoaded();
			await rt.ensureConditionFieldLoaded();
			const existing = document.getElementById('e2e-cond-presence-host');
			if (existing) {
				existing.remove();
			}
			const host = document.createElement('div');
			host.id = 'e2e-cond-presence-host';
			host.style.padding = '24px 24px 120px 24px';
			document.body.appendChild(host);

			const mountRoot = document.createElement('div');
			host.appendChild(mountRoot);

			rt.ReactDOMClient.createRoot(mountRoot).render(
				rt.React.createElement(rt.Fields.SchemaForm, {
					csrf: rt.getCsrfToken(),
					schema: {
						id: 'e2e_cond_form',
						name: 'e2e_cond_form',
						presenceKey: 'e2e:cond:1',
						presenceToken: 'e2e_signed_token_payload',
						fields: [
							{
								kind: 'control',
								type: 'condition_builder',
								name: 'visibility_rules',
								label: 'Visibility Rules',
								allowRawExpression: true,
								allowNegate: true,
								conditionFields: [
									{ key: 'status', label: 'Status', type: 'select', options: [{ value: 'active', label: 'Active' }, { value: 'draft', label: 'Draft' }] },
									{ key: 'score', label: 'Score', type: 'number' },
									{ key: 'country', label: 'Country', type: 'text' },
								],
								value: {
									match: 'all',
									groups: [
										{
											id: 'g_e2e',
											match: 'all',
											rules: [
												{ id: 'r_e2e', field: 'status', operator: 'eq', value: 'active' },
											],
										},
									],
								},
							},
						],
					},
				})
			);
		});

		const host = page.locator('#e2e-cond-presence-host');
		await expect(host.locator('form[data-rw-schema-form]')).toBeVisible();

		// 1. Wait for presenceToken to be transmitted on heartbeat
		await expect.poll(() => capturedPresenceBodies.length).toBeGreaterThanOrEqual(1);
		expect(capturedPresenceBodies[0]?.resourceKey).toBe('e2e:cond:1');
		expect(capturedPresenceBodies[0]?.presenceToken).toBe('e2e_signed_token_payload');

		// 2. Verify segmented toggles use role="group" + aria-pressed
		const modeToggle = host.locator('[data-rw-condition-mode-toggle="1"]');
		await expect(modeToggle).toHaveAttribute('role', 'group');
		await expect(modeToggle.getByRole('button', { name: 'Visual' })).toHaveAttribute('aria-pressed', 'true');
		await expect(modeToggle.getByRole('button', { name: 'Expression' })).toHaveAttribute('aria-pressed', 'false');

		// 3. Open ConditionFieldPicker dialog, verify search input sits outside role="listbox", keyboard navigate + select + focus restore
		const pickerTrigger = host.locator('button[aria-haspopup="dialog"]').first();
		await expect(pickerTrigger).toBeVisible();
		await pickerTrigger.click();

		const pickerDialog = page.locator('[role="dialog"][data-rw-portal-overlay]');
		await expect(pickerDialog).toBeVisible();
		const searchInput = pickerDialog.locator('input[type="search"]');
		await expect(searchInput).toBeVisible();
		await expect(searchInput).toHaveAttribute('role', 'combobox');
		await expect(pickerDialog.locator('[role="listbox"] input[type="search"]')).toHaveCount(0);

		const axePicker = await new AxeBuilder({ page })
			.include('[role="dialog"][data-rw-portal-overlay]')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(axePicker.violations).toEqual([]);

		await page.keyboard.press('ArrowDown');
		await page.keyboard.press('Enter');
		await expect(pickerDialog).toHaveCount(0);
		await expect(pickerTrigger).toBeFocused();
		await expect(pickerTrigger).toContainText('Score');

		// 4. Open again and press Escape -> restores focus cleanly to trigger button
		await pickerTrigger.click();
		await expect(pickerDialog).toBeVisible();
		await page.keyboard.press('Escape');
		await expect(pickerDialog).toHaveCount(0);
		await expect(pickerTrigger).toBeFocused();

		// 5. Run WCAG 2.1 AA Axe audit on rendered ConditionBuilder host
		const axe = await new AxeBuilder({ page })
			.include('#e2e-cond-presence-host')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(axe.violations).toEqual([]);

		tracker.assertNoErrors();
	});
});
