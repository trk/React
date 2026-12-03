/** @jsxRuntime classic */
/** @jsx React.createElement */
/** @jsxFrag React.Fragment */
import * as TiptapCorePkg from '@tiptap/core';
import * as TiptapReactPkg from '@tiptap/react';
import * as PmStatePkg from '@tiptap/pm/state';
import * as PmViewPkg from '@tiptap/pm/view';
import * as PmModelPkg from '@tiptap/pm/model';
import * as PmTransformPkg from '@tiptap/pm/transform';
import * as PmCommandsPkg from '@tiptap/pm/commands';
import * as PmKeymapPkg from '@tiptap/pm/keymap';
import * as PmSchemaListPkg from '@tiptap/pm/schema-list';
import { getReactWorkspaceRuntime } from '../runtime';
import {
	extractPageIdFromAssetSrc,
	isSafePwImageSrc,
	isSafePwLinkHref,
	mergeBlankTargetRel,
	sanitizeAnchorId,
	sanitizeCssClassTokens,
} from '../tiptap/core/CorePwExtensions';
import { InputfieldTiptap } from '../tiptap/core/TiptapShell';
import {
	fetchTiptapGet,
	postTiptapJson,
	uploadTiptapImages,
} from '../tiptap/core/tiptapGatewayClient';
import {
	hasTiptapCapability,
	installReactTiptapRuntime,
	subscribeTiptapCapabilities,
} from '../tiptap/core/tiptapRuntime';
import { resolveClientRequiredBundles } from '../tiptap/core/toolbarConfig';
import type { TiptapEditorSettings } from '../tiptap/core/tiptapTypes';

const runtime = getReactWorkspaceRuntime();
const { React, registerPages, registerIslands } = runtime;
const { useEffect, useMemo, useState } = React;

const tiptapRuntime = installReactTiptapRuntime({
	TiptapCore: TiptapCorePkg,
	TiptapReact: TiptapReactPkg,
	TiptapPM: {
		state: PmStatePkg,
		view: PmViewPkg,
		model: PmModelPkg,
		transform: PmTransformPkg,
		commands: PmCommandsPkg,
		keymap: PmKeymapPkg,
		schemaList: PmSchemaListPkg,
	},
	gateway: {
		fetchTiptapGet,
		postTiptapJson,
		uploadTiptapImages,
	},
	helpers: {
		extractPageIdFromAssetSrc,
		isSafePwImageSrc,
		isSafePwLinkHref,
		mergeBlankTargetRel,
		sanitizeAnchorId,
		sanitizeCssClassTokens,
	},
});

const TiptapBundleGate: React.FC<Record<string, unknown>> = (rawProps) => {
	const [, setCapTick] = useState(0);
	const [loadError, setLoadError] = useState<string | null>(null);
	const [retryToken, setRetryToken] = useState(0);
	const merged = useMemo(() => {
		const p = rawProps.props && typeof rawProps.props === 'object'
			? { ...rawProps, ...(rawProps.props as Record<string, unknown>) }
			: rawProps;
		return p as Record<string, unknown>;
	}, [rawProps]);

	const cfg = useMemo<TiptapEditorSettings>(() => {
		return merged.tiptapConfig && typeof merged.tiptapConfig === 'object'
			? (merged.tiptapConfig as TiptapEditorSettings)
			: (merged as unknown as TiptapEditorSettings);
	}, [merged]);

	const htmlValues = useMemo<string[]>(() => {
		const vals: string[] = [String(merged.value ?? '')];
		if (Array.isArray(merged.languages)) {
			for (const lang of merged.languages) {
				if (lang && typeof lang === 'object' && 'value' in lang) {
					vals.push(String((lang as { value?: unknown }).value ?? ''));
				}
			}
		}
		return vals;
	}, [merged.value, merged.languages]);

	const requiredBundles = useMemo(
		() => resolveClientRequiredBundles(cfg, htmlValues),
		[cfg, htmlValues]
	);

	const missing = requiredBundles.filter((b) => b !== 'core' && !hasTiptapCapability(b));
	const missingKey = missing.join(',');

	useEffect(() => {
		if (missing.length === 0) {
			setLoadError(null);
			return;
		}
		let cancelled = false;
		setLoadError(null);
		const bump = () => {
			if (!cancelled) {
				setCapTick((tick) => tick + 1);
			}
		};
		const unsub = subscribeTiptapCapabilities(bump);
		void tiptapRuntime
			.ensureBundles(missing)
			.then(bump)
			.catch((err: unknown) => {
				if (cancelled) {
					return;
				}
				const message =
					err instanceof Error && err.message
						? err.message
						: runtime.t('viewport.quickEditLoadFailed', 'Failed to load form assets.');
				setLoadError(message);
			});
		return () => {
			cancelled = true;
			unsub();
		};
	}, [missingKey, retryToken]);

	if (missing.length > 0) {
		if (loadError) {
			return React.createElement(
				'div',
				{
					role: 'alert',
					className:
						'flex flex-col items-start gap-2 rounded-lg border border-destructive/30 bg-destructive/5 p-4 text-sm text-destructive',
					'data-rw-lazy-chunk': 'InputfieldTiptap',
				},
				React.createElement('p', { className: 'm-0 font-medium' }, loadError),
				React.createElement(
					'button',
					{
						type: 'button',
						onClick: () => {
							setLoadError(null);
							setRetryToken((token) => token + 1);
						},
						className:
							'inline-flex h-8 items-center rounded-md border border-border bg-background px-3 text-xs font-medium text-foreground hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
					},
					runtime.t('common.retry', 'Retry')
				)
			);
		}
		return React.createElement('div', {
			className: 'h-32 w-full motion-safe:animate-pulse rounded-lg border border-border bg-muted/20',
			'data-rw-lazy-chunk': 'InputfieldTiptap',
		});
	}

	return React.createElement(InputfieldTiptap as unknown as React.ComponentType<Record<string, unknown>>, rawProps);
};
TiptapBundleGate.displayName = 'TiptapBundleGate';

registerPages({
	InputfieldTiptap: TiptapBundleGate,
	'ReactWorkspace/Tiptap': TiptapBundleGate,
});

registerIslands({
	InputfieldTiptap: TiptapBundleGate,
	'ReactWorkspace/Tiptap': TiptapBundleGate,
});
