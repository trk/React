import fs from 'node:fs';
import path from 'node:path';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import { RUNTIME_EXPORTS } from '../../resources/runtime-exports.mjs';
import * as UIModule from '../../resources/ts/ui';
import * as PortalModule from '../../resources/ts/portal/PortalRoot';
import * as HooksModule from '../../resources/ts/hooks';
import * as UtilsModule from '../../resources/ts/lib/utils';
import * as I18nModule from '../../resources/ts/lib/i18n';
import * as InertiaBridgeModule from '../../resources/ts/lib/inertia-bridge';
import * as MediaModule from '../../resources/ts/fields/media';
import { Button } from '../../resources/ts/ui/primitives/Button';
import { Combobox } from '../../resources/ts/ui/primitives/Combobox';
import { ConfirmDialog } from '../../resources/ts/ui/patterns/ConfirmDialog';

const MODULE_ROOT = path.resolve(__dirname, '../..');

function collectTsFiles(dir: string): string[] {
	const results: string[] = [];
	for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
		const fullPath = path.join(dir, entry.name);
		if (entry.isDirectory()) {
			results.push(...collectTsFiles(fullPath));
		} else if (entry.isFile() && /\.(ts|tsx)$/.test(entry.name)) {
			results.push(fullPath);
		}
	}
	return results;
}

describe('React 19, Runtime Export Manifest & Modernization Contracts', () => {
	it('keeps RUNTIME_EXPORTS synchronized with every backing TypeScript module', () => {
		const groups: Array<[string, readonly string[], Record<string, unknown>]> = [
			['UI', RUNTIME_EXPORTS.UI, UIModule as Record<string, unknown>],
			['Portal', RUNTIME_EXPORTS.Portal, PortalModule as Record<string, unknown>],
			['Hooks', RUNTIME_EXPORTS.Hooks, HooksModule as Record<string, unknown>],
			[
				'Utils',
				RUNTIME_EXPORTS.Utils,
				{
					...(UtilsModule as Record<string, unknown>),
					...(I18nModule as Record<string, unknown>),
					isWorkspaceShellActive: InertiaBridgeModule.isWorkspaceShellActive,
					withWorkspaceShellUrl: InertiaBridgeModule.withWorkspaceShellUrl,
				},
			],
			['I18n', RUNTIME_EXPORTS.I18n, I18nModule as Record<string, unknown>],
			['Inertia', RUNTIME_EXPORTS.Inertia, InertiaBridgeModule as Record<string, unknown>],
			['Media', RUNTIME_EXPORTS.Media, MediaModule as Record<string, unknown>],
		];

		for (const [groupName, exportNames, mod] of groups) {
			const missing = exportNames.filter((name) => !(name in mod));
			expect(missing, `Missing runtime exports in ${groupName}`).toEqual([]);
		}
	});

	it('forwards and merges refs cleanly when Button renders with asChild', () => {
		const receivedParent: Array<unknown> = [];
		const receivedChild: Array<unknown> = [];
		const parentRef = (node: HTMLButtonElement | null) => {
			receivedParent.push(node);
		};
		const childRef = (node: HTMLAnchorElement | null) => {
			receivedChild.push(node);
		};

		const element = Button({
			asChild: true,
			variant: 'primary',
			ref: parentRef,
			children: React.createElement(
				'a',
				{ href: '/docs', ref: childRef as unknown as React.Ref<HTMLAnchorElement> },
				'Docs'
			),
		});

		const clonedRef = (element.props as { ref?: (node: unknown) => void }).ref;
		expect(typeof clonedRef).toBe('function');

		const sentinel = { tagName: 'A' };
		clonedRef?.(sentinel);
		expect(receivedParent).toEqual([sentinel]);
		expect(receivedChild).toEqual([sentinel]);
	});

	it('renders Combobox in readOnly mode cleanly with typographic ellipsis fallback', () => {
		const html = renderToStaticMarkup(
			React.createElement(Combobox, {
				options: [{ value: 'a', label: 'Alpha' }],
				readOnly: true,
			})
		);
		expect(html).toContain('readonly=""');
		expect(html).toContain('aria-readonly="true"');
		expect(html).toContain('Select option…');
	});

	it('renders ConfirmDialog with closedby="closerequest" to prevent accidental backdrop/label light-dismiss', () => {
		const html = renderToStaticMarkup(
			React.createElement(ConfirmDialog, {
				open: true,
				onOpenChange: () => {},
				title: 'Move to Trash',
				description: 'Are you sure?',
				onConfirm: () => {},
			})
		);
		expect(html).toContain('closedby="closerequest"');
		expect(html).not.toContain('closedby="any"');
	});

	it('keeps resources/ts free of legacy forwardRef and Tailwind v3 [var(--...)] syntax', () => {
		const tsRoot = path.join(MODULE_ROOT, 'resources/ts');
		const files = collectTsFiles(tsRoot);
		const forwardRefViolations: string[] = [];
		const varBracketViolations: string[] = [];

		for (const file of files) {
			const content = fs.readFileSync(file, 'utf8');
			const relPath = path.relative(MODULE_ROOT, file);
			if (/\bforwardRef\b/.test(content)) {
				forwardRefViolations.push(relPath);
			}
			if (/\[var\(--/.test(content)) {
				varBracketViolations.push(relPath);
			}
		}

		expect(forwardRefViolations, 'Unexpected forwardRef usage in React 19 sources').toEqual([]);
		expect(varBracketViolations, 'Unexpected Tailwind v3 [var(--...)] syntax').toEqual([]);
	});

	it('enforces compiled dist bundle size and chunk isolation budgets', () => {
		const distDir = path.join(MODULE_ROOT, 'dist');
		const entries = fs.readdirSync(distDir);

		expect(
			entries.filter((name) => /^ReactInertia-.*\.js$/.test(name)),
			'Core runtime must not emit shared ReactInertia-* chunks'
		).toEqual([]);
		expect(
			entries.filter((name) => /\.style\.js$/.test(name)),
			'CSS-only entries must not emit *.style.js leftovers'
		).toEqual([]);

		const reactInertiaBytes = fs.statSync(path.join(distDir, 'ReactInertia.js')).size;
		const schemaFormBytes = fs.statSync(path.join(distDir, 'SchemaForm.js')).size;
		const reactIconsBytes = fs.statSync(path.join(distDir, 'ReactIcons.js')).size;

		expect(reactInertiaBytes).toBeLessThan(700 * 1024);
		expect(schemaFormBytes).toBeLessThan(220 * 1024);
		expect(reactIconsBytes).toBeLessThan(16 * 1024);
	});
});
