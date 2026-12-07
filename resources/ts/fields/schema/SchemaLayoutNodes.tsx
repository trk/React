import React, { useCallback, useEffect, useId, useMemo, useRef, useState } from 'react';
import { fetchGatewayJson } from '../../hooks';
import { t } from '../../lib/i18n';
import { cn, DynamicIcon, sanitizeSameOriginUrl } from '../../lib/utils';
import { Alert, Badge, Button, Card, CardContent, ConfirmDialog, ResponsiveTabBar, type ResponsiveTabItem } from '../../ui';
import {
	countNestedErrors,
	resolveFieldState,
	SearchableTabPanel,
} from '../shared';
import type {
	SchemaFieldAdornment,
	SchemaFieldDefinition,
	SchemaFormProps,
	SchemaTabPaneDefinition,
} from '../types';
import { InlineFieldSettingsPopover } from './InlineFieldSettingsPopover';
import { SchemaField, SchemaFieldFooter, SchemaFieldHeader } from './SchemaField';
import { useSchemaFormContext } from './SchemaFormContext';
import { hasVisibleNonInlineFields } from './schemaValueUtils';

export function SchemaIslandNode({
	field,
	errorMessage,
	formValues,
	conditionValues,
	allErrors,
	isDynamicallyRequired,
	isDynamicallyDisabled,
	scopePrefix,
	fieldsByName,
	adornment,
	onSettingFieldChange,
	onNamedSettingChange,
}: {
	field: SchemaFieldDefinition;
	errorMessage?: string;
	formValues?: Record<string, unknown>;
	conditionValues?: Record<string, unknown>;
	allErrors?: Record<string, string>;
	isDynamicallyRequired?: boolean;
	isDynamicallyDisabled?: boolean;
	scopePrefix?: string;
	fieldsByName?: ReadonlyMap<string, SchemaFieldDefinition>;
	adornment?: SchemaFieldAdornment;
	onSettingFieldChange?: (targetField: SchemaFieldDefinition, value: unknown) => void;
	onNamedSettingChange?: (ownerField: SchemaFieldDefinition, targetName: string, value: unknown) => void;
}) {
	const hostRef = useRef<HTMLDivElement | null>(null);
	const schemaCtx = useSchemaFormContext(hostRef);
	const resolvedError = errorMessage || field.error || '';
	const isRequired = isDynamicallyRequired !== undefined ? Boolean(isDynamicallyRequired) : Boolean(field.required);
	const isDisabled = Boolean(field.disabled || field.readonly || field.readOnly || isDynamicallyDisabled);
	const effectiveFieldsByName = fieldsByName ?? schemaCtx?.fieldsByName;
	const serializedProps = useMemo(() => JSON.stringify(field.props || {}), [field.props]);
	const [, setRegistryTick] = useState(0);
	const islandFieldId = field.id || `Inputfield_${field.name}`;
	const islandErrorId = resolvedError ? `${islandFieldId}__err` : undefined;
	const islandNotesId = field.notes ? `${islandFieldId}__notes` : undefined;

	const InlineIslandComponent =
		typeof window !== 'undefined' && field.component
			? window.ReactWorkspaceRuntime?.getIsland?.(field.component)
			: undefined;

	useEffect(() => {
		const rt = typeof window !== 'undefined' ? window.ReactWorkspaceRuntime : undefined;
		if (!rt) {
			return;
		}
		const styles = [
			...(Array.isArray(field.styleAssets) ? field.styleAssets : []),
			...(typeof field.styleAsset === 'string' && field.styleAsset.trim() !== '' ? [field.styleAsset] : []),
		];
		for (const href of styles) {
			if (typeof href === 'string' && href.trim() !== '') {
				rt.loadRuntimeStyle?.(href);
			}
		}
		const scripts = [
			...(Array.isArray(field.scriptAssets) ? field.scriptAssets : []),
			...(typeof field.scriptAsset === 'string' && field.scriptAsset.trim() !== '' ? [field.scriptAsset] : []),
		];
		let unsub: (() => void) | undefined;
		if (rt.subscribeIslands) {
			unsub = rt.subscribeIslands(() => {
				setRegistryTick((t) => t + 1);
			});
			if (field.component && rt.getIsland?.(field.component)) {
				setRegistryTick((t) => t + 1);
			}
		}
		for (const src of scripts) {
			if (typeof src === 'string' && src.trim() !== '') {
				void rt.loadRuntimeScript?.(src);
			}
		}
		return unsub;
	}, [field.component, field.scriptAsset, field.scriptAssets, field.styleAsset, field.styleAssets]);

	const inlineSettingsNode =
		Array.isArray(field.inlineSettings) && field.inlineSettings.length > 0 ? (
			<InlineFieldSettingsPopover
				ownerLabel={field.label || field.name || t('form.fieldLabel', 'Field')}
				settingNames={field.inlineSettings}
				fieldsByName={effectiveFieldsByName}
				formValues={formValues ?? schemaCtx?.values}
				conditionValues={conditionValues}
				allErrors={allErrors ?? schemaCtx?.errors}
				scopePrefix={scopePrefix ?? schemaCtx?.scopePrefix}
				disabled={isDisabled}
				FieldRenderer={SchemaField}
				onUpdateSetting={(targetField, nextVal) => {
					if (onSettingFieldChange) {
						onSettingFieldChange(targetField, nextVal);
					} else if (schemaCtx?.updateFieldValue) {
						schemaCtx.updateFieldValue(
							targetField.name,
							nextVal,
							targetField,
							scopePrefix ?? schemaCtx.scopePrefix
						);
					}
				}}
				onNamedSettingChange={(ownerField, targetName, nextVal) => {
					if (onNamedSettingChange) {
						onNamedSettingChange(ownerField, targetName, nextVal);
					} else if (schemaCtx?.updateFieldValue) {
						schemaCtx.updateFieldValue(
							targetName || ownerField.name,
							nextVal,
							ownerField,
							scopePrefix ?? schemaCtx.scopePrefix
						);
					}
				}}
			/>
		) : null;

	const hasBoundOverlay = Boolean(adornment?.boundOverlay);
	const effectiveRequired = hasBoundOverlay ? false : isRequired;
	const headerRightNode =
		adornment?.labelAction || inlineSettingsNode ? (
			<div className="flex items-center gap-1.5">
				{adornment?.labelAction}
				{inlineSettingsNode}
			</div>
		) : null;

	return (
		<div
			className={field.noWrap ? 'space-y-1.5' : 'space-y-2'}
			data-field-name={field.name}
			data-field-no-wrap={field.noWrap ? '1' : undefined}
			data-field-error={resolvedError ? '1' : undefined}
		>
			{!field.noWrap ? (
				<>
					{field.label || headerRightNode ? (
						<div
							data-rw-field-slot="label"
							className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1"
						>
							{field.label ? (
								<div className="flex items-center gap-1.5 text-xs font-semibold tracking-tight text-foreground">
									{field.icon ? (
										<DynamicIcon name={field.icon} className="size-3.5 text-muted-foreground shrink-0" />
									) : null}
									<span>{field.label}</span>
									{effectiveRequired ? <span className="text-destructive">*</span> : null}
								</div>
							) : (
								<span />
							)}
							{headerRightNode}
						</div>
					) : null}
					{field.description ? (
						<p data-rw-field-slot="description" className="text-xs text-muted-foreground leading-relaxed">
							{field.description}
						</p>
					) : null}
				</>
			) : headerRightNode ? (
				<div data-rw-field-slot="label" className="flex justify-end">{headerRightNode}</div>
			) : null}
			{hasBoundOverlay ? <div data-rw-field-slot="bound-overlay">{adornment?.boundOverlay}</div> : null}
			<div
				data-rw-field-slot="input"
				hidden={hasBoundOverlay || undefined}
				aria-hidden={hasBoundOverlay ? 'true' : undefined}
				className={hasBoundOverlay ? 'hidden' : undefined}
			>
				{InlineIslandComponent ? (
					<InlineIslandComponent {...(field.props || {})} />
				) : (
					<div
						ref={hostRef}
						data-rw-pending-island={field.component}
						data-props={serializedProps}
					/>
				)}
			</div>
			<SchemaFieldFooter
				notes={field.noWrap ? undefined : field.notes}
				notesId={islandNotesId}
				error={resolvedError}
				errorId={islandErrorId}
			/>
		</div>
	);
}

export async function copyMarkupText(text: string): Promise<boolean> {
	if (!text) {
		return false;
	}
	try {
		if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
			await navigator.clipboard.writeText(text);
			return true;
		}
	} catch {
		// Fall through to execCommand fallback
	}
	if (typeof document === 'undefined' || typeof document.createElement !== 'function') {
		return false;
	}
	let textarea: HTMLTextAreaElement | null = null;
	try {
		textarea = document.createElement('textarea');
		textarea.value = text;
		textarea.setAttribute('readonly', '');
		textarea.style.position = 'fixed';
		textarea.style.opacity = '0';
		textarea.style.pointerEvents = 'none';
		document.body?.appendChild(textarea);
		textarea.select?.();
		const copied = typeof document.execCommand === 'function' ? document.execCommand('copy') : false;
		return Boolean(copied);
	} catch {
		return false;
	} finally {
		textarea?.remove?.();
	}
}

export function applyMarkupCopyFeedback(
	copyTrigger: HTMLElement,
	copiedLabel: string,
	timersMap: Map<HTMLElement, ReturnType<typeof setTimeout>>
): void {
	const existingTimer = timersMap.get(copyTrigger);
	if (existingTimer !== undefined) {
		clearTimeout(existingTimer);
	}
	if (!copyTrigger.hasAttribute('data-rw-orig-title')) {
		copyTrigger.setAttribute('data-rw-orig-title', copyTrigger.getAttribute('title') ?? '');
	}
	copyTrigger.setAttribute('data-copied', '1');
	copyTrigger.setAttribute('title', copiedLabel);

	const labelTarget = copyTrigger.querySelector?.<HTMLElement>('[data-rw-copy-label]') ?? null;
	if (labelTarget) {
		if (!labelTarget.hasAttribute('data-rw-orig-label')) {
			labelTarget.setAttribute('data-rw-orig-label', labelTarget.textContent ?? '');
		}
		labelTarget.textContent = copiedLabel;
	} else if (copyTrigger.childElementCount === 0) {
		if (!copyTrigger.hasAttribute('data-rw-orig-label')) {
			copyTrigger.setAttribute('data-rw-orig-label', copyTrigger.textContent ?? '');
		}
		copyTrigger.textContent = copiedLabel;
	}

	const resetTimer = setTimeout(() => {
		timersMap.delete(copyTrigger);
		if (copyTrigger.isConnected === false) {
			return;
		}
		copyTrigger.removeAttribute('data-copied');
		const origTitle = copyTrigger.getAttribute('data-rw-orig-title') ?? '';
		copyTrigger.removeAttribute('data-rw-orig-title');
		if (origTitle !== '') {
			copyTrigger.setAttribute('title', origTitle);
		} else {
			copyTrigger.removeAttribute('title');
		}
		if (labelTarget && labelTarget.hasAttribute('data-rw-orig-label')) {
			labelTarget.textContent = labelTarget.getAttribute('data-rw-orig-label') ?? '';
			labelTarget.removeAttribute('data-rw-orig-label');
		} else if (copyTrigger.hasAttribute('data-rw-orig-label')) {
			copyTrigger.textContent = copyTrigger.getAttribute('data-rw-orig-label') ?? '';
			copyTrigger.removeAttribute('data-rw-orig-label');
		}
	}, 1500);
	timersMap.set(copyTrigger, resetTimer);
}

interface AsyncMarkupPayload {
	ok?: boolean;
	html?: string;
	empty?: boolean;
	count?: number;
	badge?: string;
	error?: string;
}

export function SchemaMarkupNode({
	field,
	errorMessage,
	onAsyncLoaded,
}: {
	field: SchemaFieldDefinition;
	errorMessage?: string;
	onAsyncLoaded?: (fieldName: string, meta: { count?: number; empty: boolean }) => void;
}) {
	const htmlRef = useRef<HTMLDivElement | null>(null);
	const copyTimersRef = useRef<Map<HTMLElement, ReturnType<typeof setTimeout>>>(new Map());
	const announceTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
	const abortRef = useRef<AbortController | null>(null);
	const loadedOnceRef = useRef(false);
	const onAsyncLoadedRef = useRef(onAsyncLoaded);
	onAsyncLoadedRef.current = onAsyncLoaded;

	const [copyAnnouncement, setCopyAnnouncement] = useState('');
	const resolvedError = errorMessage || field.error || '';
	const isCollapsible = Boolean(field.collapsible || field.collapsed);
	const [collapsed, setCollapsed] = useState<boolean>(() => Boolean(field.collapsed));
	const safeAsyncUrl = useMemo(() => (field.asyncUrl ? sanitizeSameOriginUrl(field.asyncUrl) : ''), [field.asyncUrl]);
	const asyncMode = field.asyncMode === 'mount' ? 'mount' : 'expand';
	const bodyId = useId().replace(/:/g, '');

	const [asyncState, setAsyncState] = useState<{
		status: 'idle' | 'loading' | 'loaded' | 'error';
		html: string;
		badge?: string;
		empty?: boolean;
		errorMsg?: string;
	}>(() => ({
		status: safeAsyncUrl ? 'idle' : 'loaded',
		html: field.html || '',
		badge: field.badge,
	}));

	const resetKey = `${field.name}\u0000${safeAsyncUrl}\u0000${field.html || ''}\u0000${field.appendHtml || ''}`;
	const prevResetKeyRef = useRef(resetKey);
	useEffect(() => {
		if (prevResetKeyRef.current === resetKey) {
			return;
		}
		prevResetKeyRef.current = resetKey;
		abortRef.current?.abort();
		loadedOnceRef.current = false;
		setAsyncState({
			status: safeAsyncUrl ? 'idle' : 'loaded',
			html: field.html || '',
			badge: field.badge,
		});
	}, [resetKey, safeAsyncUrl, field.html, field.badge]);

	const loadAsync = useCallback(() => {
		if (!safeAsyncUrl || typeof window === 'undefined') {
			return;
		}
		abortRef.current?.abort();
		const controller = new AbortController();
		abortRef.current = controller;
		setAsyncState((prev) => ({ ...prev, status: 'loading', errorMsg: undefined }));

		void fetchGatewayJson<AsyncMarkupPayload>(safeAsyncUrl, {
			method: 'GET',
			signal: controller.signal,
		})
			.then((res) => {
				if (controller.signal.aborted) {
					return;
				}
				if (!res.ok) {
					throw new Error(res.error || t('common.error', 'Error'));
				}
				const data = res.data;
				const htmlStr = typeof data?.html === 'string' ? data.html : '';
				const countVal = typeof data?.count === 'number' ? data.count : undefined;
				const isEmpty =
					Boolean(data?.empty) || (htmlStr.trim() === '' && !(field.appendHtml || '').trim());
				const badgeStr =
					typeof data?.badge === 'string' && data.badge !== ''
						? data.badge
						: countVal !== undefined && countVal > 0
							? String(countVal)
							: field.badge;

				loadedOnceRef.current = true;
				setAsyncState({
					status: 'loaded',
					html: htmlStr,
					badge: badgeStr,
					empty: isEmpty,
				});
				if (field.name) {
					onAsyncLoadedRef.current?.(field.name, { count: countVal, empty: isEmpty });
				}
			})
			.catch((err: unknown) => {
				if (controller.signal.aborted) {
					return;
				}
				const msg = err instanceof Error && err.message ? err.message : t('common.error', 'Error');
				setAsyncState((prev) => ({
					...prev,
					status: 'error',
					errorMsg: msg,
				}));
			});
	}, [safeAsyncUrl, field.appendHtml, field.badge, field.name]);

	useEffect(() => {
		if (!safeAsyncUrl || loadedOnceRef.current || asyncState.status !== 'idle') {
			return;
		}
		if (asyncMode === 'mount' || !collapsed) {
			loadAsync();
		}
	}, [safeAsyncUrl, asyncMode, collapsed, asyncState.status, loadAsync]);

	useEffect(() => {
		return () => {
			abortRef.current?.abort();
		};
	}, []);

	const baseHtml = safeAsyncUrl ? asyncState.html : (field.html || '');
	const combinedHtml = [baseHtml, field.appendHtml || ''].filter((part) => part.trim() !== '').join('');
	const isExpandedContentVisible = !isCollapsible || !collapsed;

	useEffect(() => {
		if (!isExpandedContentVisible) {
			return;
		}
		const el = htmlRef.current;
		if (el && typeof window !== 'undefined') {
			window.ReactWorkspaceRuntime?.mountIslands(el);
		}
	}, [combinedHtml, isExpandedContentVisible]);

	useEffect(() => {
		const timers = copyTimersRef.current;
		return () => {
			timers.forEach((timerId) => clearTimeout(timerId));
			timers.clear();
			if (announceTimerRef.current !== null) {
				clearTimeout(announceTimerRef.current);
				announceTimerRef.current = null;
			}
		};
	}, []);

	const handleMarkupClick = useCallback((e: React.MouseEvent<HTMLDivElement>) => {
		const copyTrigger = (e.target as HTMLElement | null)?.closest?.<HTMLElement>('[data-copy-text]');
		const copyVal = copyTrigger?.getAttribute('data-copy-text');
		if (!copyTrigger || !copyVal) {
			return;
		}
		void copyMarkupText(copyVal).then((copied) => {
			if (!copied) {
				setCopyAnnouncement(t('common.unavailable', 'Copy unavailable'));
				if (announceTimerRef.current !== null) {
					clearTimeout(announceTimerRef.current);
				}
				announceTimerRef.current = setTimeout(() => {
					setCopyAnnouncement('');
					announceTimerRef.current = null;
				}, 1500);
				return;
			}
			const copiedLabel = copyTrigger.getAttribute('data-rw-copied-label') || t('common.copied', 'Copied');
			applyMarkupCopyFeedback(copyTrigger, copiedLabel, copyTimersRef.current);
			setCopyAnnouncement(copiedLabel);
			if (announceTimerRef.current !== null) {
				clearTimeout(announceTimerRef.current);
			}
			announceTimerRef.current = setTimeout(() => {
				setCopyAnnouncement('');
				announceTimerRef.current = null;
			}, 1500);
		});
	}, []);

	if (field.hideWhenEmpty) {
		if (safeAsyncUrl) {
			if (asyncState.status === 'idle' || asyncState.status === 'loading') {
				return null;
			}
			if (asyncState.status === 'loaded' && (asyncState.empty || combinedHtml.trim() === '')) {
				return null;
			}
		} else if (combinedHtml.trim() === '') {
			return null;
		}
	}

	const resolvedBadge = asyncState.badge ?? field.badge;
	const renderAsyncOrStaticBody = () => {
		if (safeAsyncUrl && asyncState.status === 'loading') {
			return (
				<div className="flex items-center gap-2 py-2 text-xs text-muted-foreground" role="status">
					<DynamicIcon name="loader-2" className="size-3.5 motion-safe:animate-spin shrink-0" aria-hidden="true" />
					<span>{t('common.loading', 'Loading...')}</span>
				</div>
			);
		}
		if (safeAsyncUrl && asyncState.status === 'error') {
			return (
				<div className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-destructive/30 bg-destructive/5 px-3 py-2 text-xs text-destructive">
					<span>{asyncState.errorMsg || t('common.error', 'Error')}</span>
					<Button type="button" variant="outline" size="xs" onClick={loadAsync}>
						{t('common.retry', 'Retry')}
					</Button>
				</div>
			);
		}

		return (
			<div
				ref={htmlRef}
				className="text-xs text-foreground"
				onClick={handleMarkupClick}
				dangerouslySetInnerHTML={{ __html: combinedHtml }}
			/>
		);
	};

	if (field.surface === 'plain') {
		return (
			<div
				className={cn(
					'space-y-2.5 border-t border-border/75 pt-3',
					resolvedError && 'border-destructive/40'
				)}
				data-field-name={field.name}
				data-rw-markup-surface="plain"
				data-field-error={resolvedError ? '1' : undefined}
			>
				{!field.noWrap && field.label ? (
					isCollapsible ? (
						<button
							type="button"
							aria-expanded={!collapsed}
							aria-controls={`rw-markup-body-${bodyId}`}
							data-rw-markup-toggle={field.name}
							onClick={() => setCollapsed((prev) => !prev)}
							className="flex w-full items-center justify-between gap-2 rounded-sm py-0.5 text-left text-xs font-semibold tracking-tight text-foreground transition-colors hover:text-primary-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring cursor-pointer"
						>
							<span className="flex min-w-0 items-center gap-1.5">
								{field.icon ? (
									<DynamicIcon name={field.icon} className="size-3.5 text-muted-foreground shrink-0" aria-hidden="true" />
								) : null}
								<span className="truncate">{field.label}</span>
								{resolvedBadge ? (
									<Badge variant="muted" className="text-[11px] font-medium tabular-nums">
										{resolvedBadge}
									</Badge>
								) : null}
							</span>
							<DynamicIcon
								name={collapsed ? 'chevron-down' : 'chevron-up'}
								className="size-4 text-muted-foreground shrink-0"
								aria-hidden="true"
							/>
						</button>
					) : (
						<div
							data-rw-field-slot="label"
							className="flex items-center gap-1.5 py-0.5 text-xs font-semibold tracking-tight text-foreground"
						>
							{field.icon ? (
								<DynamicIcon name={field.icon} className="size-3.5 text-muted-foreground shrink-0" aria-hidden="true" />
							) : null}
							<span>{field.label}</span>
							{resolvedBadge ? (
								<Badge variant="muted" className="text-[11px] font-medium tabular-nums">
									{resolvedBadge}
								</Badge>
							) : null}
						</div>
					)
				) : null}
				{isExpandedContentVisible ? (
					<div id={`rw-markup-body-${bodyId}`} className="space-y-2">
						{field.description ? (
							<p data-rw-field-slot="description" className="text-xs text-muted-foreground leading-relaxed">
								{field.description}
							</p>
						) : null}
						{renderAsyncOrStaticBody()}
					</div>
				) : null}
				<span role="status" aria-live="polite" className="sr-only">
					{copyAnnouncement}
				</span>
				<SchemaFieldFooter notes={field.notes} error={resolvedError} />
			</div>
		);
	}

	return (
		<div
			className={cn(
				field.noWrap ? 'space-y-2' : 'space-y-2 rounded-lg border border-border/70 bg-muted/15 p-3',
				resolvedError && 'border-destructive/40 bg-destructive/4'
			)}
			data-field-name={field.name}
			data-field-error={resolvedError ? '1' : undefined}
		>
			{!field.noWrap ? <SchemaFieldHeader field={field} className="border-b border-border pb-2" /> : null}
			{renderAsyncOrStaticBody()}
			<span role="status" aria-live="polite" className="sr-only">
				{copyAnnouncement}
			</span>
			<SchemaFieldFooter notes={field.notes} error={resolvedError} />
		</div>
	);
}

export function SchemaDangerZoneNode({
	field,
	referencedCount,
}: {
	field: SchemaFieldDefinition;
	referencedCount?: number;
}) {
	const dz = field.dangerZone;
	const [open, setOpen] = useState(false);
	const hiddenSubmitRef = useRef<HTMLButtonElement | null>(null);

	const handleConfirm = useCallback(() => {
		if (!dz) {
			return;
		}
		const btn = hiddenSubmitRef.current;
		const formEl = btn?.form;
		setOpen(false);
		if (formEl && btn && typeof formEl.requestSubmit === 'function') {
			formEl.requestSubmit(btn);
			return;
		}
		if (formEl) {
			const hidden = document.createElement('input');
			hidden.type = 'hidden';
			hidden.name = dz.confirmInputName;
			hidden.value = dz.confirmInputValue || '1';
			formEl.appendChild(hidden);
			formEl.submit();
		}
	}, [dz]);

	if (!dz) {
		return null;
	}

	const refWarning =
		typeof referencedCount === 'number' && referencedCount > 0 && dz.referenceWarningTemplate
			? dz.referenceWarningTemplate.replace('{count}', String(referencedCount))
			: '';

	return (
		<div
			className="mt-2 rounded-lg border border-destructive/30 bg-destructive/4 px-4 py-3.5"
			data-field-name={field.name}
			data-rw-danger-zone="1"
		>
			<div className="flex flex-wrap items-center justify-between gap-3">
				<div className="flex min-w-0 flex-1 items-start gap-2.5">
					<DynamicIcon
						name={field.icon || 'alert-triangle'}
						className="mt-0.5 size-4 shrink-0 text-destructive"
						aria-hidden="true"
					/>
					<div className="min-w-0 space-y-0.5">
						<div className="text-xs font-semibold text-foreground">{dz.title || field.label}</div>
						{(dz.blocked && dz.blockedMessage) || dz.description ? (
							<p
								className={cn(
									'text-xs leading-relaxed',
									dz.blocked ? 'font-medium text-destructive' : 'text-muted-foreground'
								)}
							>
								{dz.blocked && dz.blockedMessage ? dz.blockedMessage : dz.description}
							</p>
						) : null}
					</div>
				</div>
				<Button
					type="button"
					variant="danger"
					size="sm"
					icon="trash"
					disabled={Boolean(dz.blocked)}
					data-rw-danger-delete="1"
					onClick={() => setOpen(true)}
				>
					{dz.buttonLabel || t('common.delete', 'Delete')}
				</Button>
			</div>

			<button
				ref={hiddenSubmitRef}
				type="submit"
				name={dz.confirmInputName}
				value={dz.confirmInputValue || '1'}
				formNoValidate
				tabIndex={-1}
				aria-hidden="true"
				className="sr-only"
			/>

			<ConfirmDialog
				open={open}
				onOpenChange={setOpen}
				variant="danger"
				icon="alert-triangle"
				title={dz.dialogTitle || dz.title || field.label || t('common.confirm', 'Confirm')}
				description={dz.dialogDescription || dz.description || ''}
				acknowledgeLabel={dz.acknowledgeLabel}
				confirmLabel={dz.confirmLabel || t('common.delete', 'Delete')}
				requireAcknowledge={true}
				onConfirm={handleConfirm}
			>
				{refWarning ? <Alert variant="warning">{refWarning}</Alert> : null}
			</ConfirmDialog>
		</div>
	);
}

export function SchemaSectionNode({
	field,
	renderFieldsGrid,
	errors,
}: {
	field: SchemaFieldDefinition;
	renderFieldsGrid: (items: SchemaFieldDefinition[]) => React.ReactNode;
	errors: Record<string, string>;
}) {
	const childFields = Array.isArray(field.fields)
		? field.fields
		: field.fields && typeof field.fields === 'object'
			? Object.entries(field.fields).map(([name, def]) => ({ ...def, name: def.name || name }))
			: Array.isArray(field.children)
				? field.children
				: [];
	const errorCount = useMemo(() => countNestedErrors(childFields, errors), [childFields, errors]);
	const [collapsed, setCollapsed] = useState<boolean>(() =>
		errorCount > 0 ? false : Boolean(field.collapsed)
	);
	const sectionBodyId = useId().replace(/:/g, '');

	// Automatically expand collapsed section when a nested field fails validation
	useEffect(() => {
		if (errorCount > 0 && collapsed) {
			setCollapsed(false);
		}
	}, [errorCount, collapsed]);

	if (field.hideWrap) {
		return <div className="min-w-0 col-span-12">{renderFieldsGrid(childFields)}</div>;
	}

	return (
		<Card className="overflow-hidden border-border shadow-2xs" data-field-name={field.name}>
			{field.label ? (
				<button
					type="button"
					aria-expanded={!collapsed}
					aria-controls={`rw-sec-body-${sectionBodyId}`}
					onClick={() => setCollapsed((prev) => !prev)}
					className="flex w-full items-center justify-between gap-3 border-b border-border bg-muted/30 px-4 py-3 text-left transition-colors hover:bg-muted/50 cursor-pointer"
				>
					<div className="min-w-0">
						<div className="flex items-center gap-2 text-sm font-semibold text-foreground">
							{field.icon ? (
								<DynamicIcon name={field.icon} className="size-4 text-muted-foreground shrink-0" aria-hidden="true" />
							) : null}
							<span>{field.label}</span>
							{errorCount > 0 ? <Badge variant="destructive">{errorCount}</Badge> : null}
						</div>
						{field.description ? (
							<p className="mt-0.5 text-xs text-muted-foreground">{field.description}</p>
						) : null}
					</div>
					<DynamicIcon
						name={collapsed ? 'chevron-down' : 'chevron-up'}
						className="size-4 text-muted-foreground shrink-0"
						aria-hidden="true"
					/>
				</button>
			) : null}
			<CardContent id={`rw-sec-body-${sectionBodyId}`} className={cn('p-4', collapsed && 'hidden')}>
				{renderFieldsGrid(childFields)}
			</CardContent>
		</Card>
	);
}

export function resolveTabPaneSlot(
	tabSlots: SchemaFormProps['tabSlots'],
	pane: SchemaTabPaneDefinition
): { before?: React.ReactNode; after?: React.ReactNode } | undefined {
	if (!tabSlots) {
		return undefined;
	}
	if (pane.id && tabSlots[pane.id]) {
		return tabSlots[pane.id];
	}
	if (pane.name && tabSlots[pane.name]) {
		return tabSlots[pane.name];
	}
	const tailMatch = pane.id?.match(/(?:^|_)tab_([a-z0-9_]+)$/i);
	if (tailMatch && tailMatch[1]) {
		const slug = tailMatch[1].toLowerCase();
		if (tabSlots[slug]) {
			return tabSlots[slug];
		}
	}
	const labelSlug = (pane.label || '')
		.trim()
		.toLowerCase()
		.replace(/[^a-z0-9]+/g, '_')
		.replace(/^_+|_+$/g, '');
	if (labelSlug && tabSlots[labelSlug]) {
		return tabSlots[labelSlug];
	}
	return undefined;
}

export function SchemaTabsGroupNode({
	field,
	values,
	errors,
	scopePrefix,
	tabSlots,
	renderFieldsGrid,
}: {
	field: SchemaFieldDefinition;
	values: Record<string, unknown>;
	errors: Record<string, string>;
	scopePrefix?: string;
	tabSlots?: SchemaFormProps['tabSlots'];
	renderFieldsGrid: (items: SchemaFieldDefinition[]) => React.ReactNode;
}) {
	const allPanes = useMemo(() => field.tabs ?? [], [field.tabs]);
	const visiblePanes = useMemo(
		() =>
			allPanes.filter((pane) => {
				if (!resolveFieldState(pane, values, scopePrefix).visible) {
					return false;
				}
				const slot = resolveTabPaneSlot(tabSlots, pane);
				if (slot?.before || slot?.after) {
					return true;
				}
				return (
					(pane.fields || []).length === 0 ||
					hasVisibleNonInlineFields(pane.fields, values, errors, scopePrefix)
				);
			}),
		[allPanes, values, errors, scopePrefix, tabSlots]
	);

	const tabStorageKey = useMemo(() => {
		if (typeof window === 'undefined') {
			return '';
		}
		return `rw_tab_group:${window.location.pathname}${window.location.search}:${scopePrefix || ''}:${field.id || field.name || 'tabs'}`;
	}, [scopePrefix, field.id, field.name]);

	const [activeTabId, setActiveTabId] = useState<string>(() => {
		if (tabStorageKey && typeof window !== 'undefined') {
			try {
				const saved = window.sessionStorage.getItem(tabStorageKey);
				const savedPane = saved ? allPanes.find((p) => p.id === saved) : undefined;
				if (savedPane && !savedPane.confirmDelete) {
					return savedPane.id;
				}
			} catch {
				// Ignore storage access errors
			}
		}
		return field.activeTab || visiblePanes[0]?.id || allPanes[0]?.id || '';
	});

	const updateActiveTab = useCallback(
		(nextTabId: string, skipPersist = false) => {
			setActiveTabId(nextTabId);
			if (!skipPersist && tabStorageKey && typeof window !== 'undefined') {
				try {
					window.sessionStorage.setItem(tabStorageKey, nextTabId);
				} catch {
					// Ignore storage access errors
				}
			}
		},
		[tabStorageKey]
	);

	const resolvedActiveId = useMemo(() => {
		if (visiblePanes.some((p) => p.id === activeTabId)) {
			return activeTabId;
		}
		return visiblePanes[0]?.id || '';
	}, [visiblePanes, activeTabId]);

	// Automatically switch to the first visible pane containing validation errors only when errors change
	const errorSig = useMemo(() => JSON.stringify(errors || {}), [errors]);
	const lastErrorSigRef = useRef<string>('');
	useEffect(() => {
		if (errorSig === lastErrorSigRef.current) {
			return;
		}
		lastErrorSigRef.current = errorSig;
		if (visiblePanes.length <= 1 || Object.keys(errors || {}).length === 0) {
			return;
		}
		const activePane = visiblePanes.find((p) => p.id === resolvedActiveId);
		const activeErrors = activePane ? countNestedErrors(activePane.fields || [], errors) : 0;
		if (activeErrors > 0) {
			return;
		}
		const firstErrorPane = visiblePanes.find(
			(p) => countNestedErrors(p.fields || [], errors) > 0
		);
		if (firstErrorPane && firstErrorPane.id !== activeTabId) {
			updateActiveTab(firstErrorPane.id);
		}
	}, [errorSig, errors, visiblePanes, resolvedActiveId, activeTabId, updateActiveTab]);

	const rawVariant = String(field.variant || 'line').toLowerCase();
	const isSegmented = rawVariant === 'segmented' || rawVariant === 'pills';
	const isVertical = rawVariant === 'vertical';
	const groupDomId = useId().replace(/:/g, '');
	const resolvedVariant = isVertical ? 'vertical' : isSegmented ? 'segmented' : 'line';

	return (
		<div className="@container/rw-tabs min-w-0 space-y-3" data-field-name={field.name}>
			{field.label ? (
				<div className="text-xs font-semibold text-foreground">{field.label}</div>
			) : null}

			<div
				className={cn(
					isVertical ? 'grid grid-cols-1 gap-6 @xl/rw-tabs:grid-cols-12' : 'space-y-3.5'
				)}
				data-variant={resolvedVariant}
			>
				<ResponsiveTabBar
					items={visiblePanes.map<ResponsiveTabItem>((pane) => ({
						id: pane.id,
						btnId: `rw-tab-${groupDomId}-${pane.id}`,
						controlsId: `rw-panel-${groupDomId}-${pane.id}`,
						label: pane.label,
						icon: pane.icon,
						badge: pane.badge,
						errorCount: countNestedErrors(pane.fields || [], errors),
						confirmDelete: Boolean(pane.confirmDelete),
					}))}
					activeId={resolvedActiveId}
					ariaLabel={field.label || t('form.sections', 'Sections')}
					variant={isVertical ? 'vertical' : isSegmented ? 'segmented' : 'line'}
					compact={!isVertical}
					className={
						isVertical
							? 'border-border @xl/rw-tabs:col-span-3 @xl/rw-tabs:border-r @xl/rw-tabs:pr-4'
							: undefined
					}
					onSelect={(id, item) => updateActiveTab(id, Boolean(item.confirmDelete))}
				/>

				<div className={cn('min-w-0', isVertical && '@xl/rw-tabs:col-span-9')}>
					{allPanes.map((pane) => {
						const isVisible = resolveFieldState(pane, values, scopePrefix).visible;
						const isActive = isVisible && pane.id === resolvedActiveId;
						const tabBtnId = `rw-tab-${groupDomId}-${pane.id}`;
						const tabPanelId = `rw-panel-${groupDomId}-${pane.id}`;
						const paneSlot = resolveTabPaneSlot(tabSlots, pane);
						return (
							<SearchableTabPanel
								key={pane.id}
								id={tabPanelId}
								labelledBy={tabBtnId}
								isActive={isActive}
								searchableWhenHidden={isVisible}
								onRevealMatch={() => updateActiveTab(pane.id)}
							>
								<div className="space-y-3.5">
									{paneSlot?.before}
									{pane.description ? (
										<p className="text-xs text-muted-foreground">{pane.description}</p>
									) : null}
									{renderFieldsGrid(pane.fields || [])}
									{paneSlot?.after}
									{pane.notes ? (
										<p className="text-[11px] text-muted-foreground">{pane.notes}</p>
									) : null}
								</div>
							</SearchableTabPanel>
						);
					})}
				</div>
			</div>
		</div>
	);
}
