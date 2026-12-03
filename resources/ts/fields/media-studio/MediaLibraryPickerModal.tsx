import React, { useCallback, useEffect, useRef, useState } from 'react';
import { fetchGatewayJson } from '../../hooks';
import { useTranslations } from '../../lib/i18n';
import { DynamicIcon } from '../../lib/utils';
import { Button, Dialog, Input, Skeleton } from '../../ui';
import type { InputfieldMediaItem } from '../types';

export interface MediaLibraryBrowserItem {
	id: string;
	title: string;
	filename: string;
	extension: string;
	url: string;
	thumbUrl: string;
	width: number;
	height: number;
	filesizeStr: string;
	alt: string;
}

export interface MediaLibraryPickerModalProps {
	open: boolean;
	onOpenChange: (open: boolean) => void;
	isImage: boolean;
	mediaEndpoint: string;
	mediaToken: string;
	onAttached: (item: InputfieldMediaItem) => void;
}

export function MediaLibraryPickerModal({
	open,
	onOpenChange,
	isImage,
	mediaEndpoint,
	mediaToken,
	onAttached,
}: MediaLibraryPickerModalProps): React.ReactElement | null {
	const { t } = useTranslations('core');
	const [query, setQuery] = useState<string>('');
	const [items, setItems] = useState<MediaLibraryBrowserItem[]>([]);
	const [loading, setLoading] = useState<boolean>(false);
	const [attachingId, setAttachingId] = useState<string>('');
	const [error, setError] = useState<string>('');
	const requestSeqRef = useRef<number>(0);
	const debounceRef = useRef<ReturnType<typeof setTimeout> | null>(null);
	const wasOpenRef = useRef<boolean>(false);

	const loadItems = useCallback(
		async (searchQuery: string) => {
			if (!open || !mediaEndpoint || !mediaToken) {
				return;
			}
			const seq = ++requestSeqRef.current;
			setLoading(true);
			setError('');
			try {
				const res = await fetchGatewayJson<{
					ok?: boolean;
					items?: Array<Record<string, unknown>>;
					error?: string;
				}>(mediaEndpoint, {
					method: 'POST',
					payload: {
						action: 'library_browse',
						mediaToken,
						kind: isImage ? 'image' : '',
						q: searchQuery.trim(),
						limit: 36,
					},
				});
				if (seq !== requestSeqRef.current) {
					return;
				}
				const data = res.data;
				if (res.ok && data?.ok && Array.isArray(data.items)) {
					setItems(
						data.items.map((raw: Record<string, unknown>) => ({
							id: typeof raw.id === 'string' ? raw.id : '',
							title: typeof raw.title === 'string' ? raw.title : '',
							filename: typeof raw.filename === 'string' ? raw.filename : '',
							extension: typeof raw.extension === 'string' ? raw.extension : '',
							url: typeof raw.url === 'string' ? raw.url : '',
							thumbUrl:
								typeof raw.thumbUrl === 'string' && raw.thumbUrl
									? raw.thumbUrl
									: typeof raw.url === 'string'
										? raw.url
										: '',
							width: typeof raw.width === 'number' ? raw.width : 0,
							height: typeof raw.height === 'number' ? raw.height : 0,
							filesizeStr: typeof raw.filesizeStr === 'string' ? raw.filesizeStr : '',
							alt: typeof raw.alt === 'string' ? raw.alt : '',
						}))
					);
				} else {
					setError(data?.error || res.error || t('common.noResults', 'No items found.'));
					setItems([]);
				}
			} catch (err) {
				if (seq !== requestSeqRef.current) {
					return;
				}
				setError(err instanceof Error ? err.message : String(err));
				setItems([]);
			} finally {
				if (seq === requestSeqRef.current) {
					setLoading(false);
				}
			}
		},
		[open, mediaEndpoint, mediaToken, isImage, t]
	);

	useEffect(() => {
		if (!open) {
			wasOpenRef.current = false;
			if (debounceRef.current) {
				clearTimeout(debounceRef.current);
				debounceRef.current = null;
			}
			return;
		}
		if (!wasOpenRef.current) {
			wasOpenRef.current = true;
			void loadItems(query);
			return;
		}
		if (debounceRef.current) {
			clearTimeout(debounceRef.current);
		}
		debounceRef.current = setTimeout(() => {
			debounceRef.current = null;
			void loadItems(query);
		}, 220);
		return () => {
			if (debounceRef.current) {
				clearTimeout(debounceRef.current);
				debounceRef.current = null;
			}
		};
	}, [open, query, loadItems]);

	const handleAttach = async (assetId: string) => {
		if (!assetId || attachingId) {
			return;
		}
		setAttachingId(assetId);
		setError('');
		try {
			const res = await fetchGatewayJson<{
				ok?: boolean;
				item?: InputfieldMediaItem;
				error?: string;
			}>(mediaEndpoint, {
				method: 'POST',
				payload: {
					action: 'library_attach',
					mediaToken,
					id: assetId,
				},
			});
			if (res.ok && res.data?.ok && res.data.item) {
				onAttached(res.data.item);
				onOpenChange(false);
			} else {
				setError(res.data?.error || res.error || t('media.uploadFailed', 'Upload failed.'));
			}
		} catch (err) {
			setError(err instanceof Error ? err.message : String(err));
		} finally {
			setAttachingId('');
		}
	};

	if (!open) {
		return null;
	}

	return (
		<Dialog
			open={open}
			onOpenChange={onOpenChange}
			title={t('media.library', 'Library')}
		>
			<div className="space-y-3">
				<form
					onSubmit={(e) => {
						e.preventDefault();
						if (debounceRef.current) {
							clearTimeout(debounceRef.current);
							debounceRef.current = null;
						}
						void loadItems(query);
					}}
					className="flex items-center gap-2"
				>
					<Input
						type="search"
						aria-label={t('common.search', 'Search')}
						value={query}
						onChange={(e) => setQuery(e.target.value)}
						placeholder={t('common.search', 'Search...')}
						className="h-8 text-xs"
					/>
					<Button type="submit" variant="outline" size="sm" disabled={loading}>
						{t('common.search', 'Search')}
					</Button>
				</form>

				{error ? (
					<p className="text-xs text-destructive" role="alert">
						{error}
					</p>
				) : null}

				{loading ? (
					<div
						aria-busy="true"
						aria-label={t('common.loading', 'Loading...')}
						className="grid max-h-80 grid-cols-2 gap-2.5 overflow-y-auto p-0.5 sm:grid-cols-3 md:grid-cols-4"
					>
						{Array.from({ length: 8 }).map((_, idx) => (
							<div
								key={idx}
								className="flex flex-col overflow-hidden rounded-lg border border-border bg-card"
							>
								<Skeleton className="aspect-4/3 w-full rounded-none" />
								<div className="space-y-1.5 p-2">
									<Skeleton className="h-3 w-3/4" />
									<Skeleton className="h-2.5 w-1/2" />
								</div>
							</div>
						))}
					</div>
				) : items.length === 0 ? (
					<p className="py-6 text-center text-xs text-muted-foreground">
						{t('common.noResults', 'No items found.')}
					</p>
				) : (
					<div className="grid max-h-80 grid-cols-2 gap-2.5 overflow-y-auto p-0.5 sm:grid-cols-3 md:grid-cols-4">
						{items.map((item) => (
							<button
								key={item.id}
								type="button"
								disabled={attachingId !== ''}
								onClick={() => void handleAttach(item.id)}
								className="group flex flex-col overflow-hidden rounded-lg border border-border bg-card text-start transition-colors hover:border-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring cursor-pointer disabled:opacity-50"
							>
								<div className="flex aspect-4/3 w-full items-center justify-center overflow-hidden bg-muted/40">
									{item.thumbUrl && isImage ? (
										<img
											src={item.thumbUrl}
											alt={item.alt || item.filename}
											loading="lazy"
											className="max-h-full max-w-full object-contain"
										/>
									) : (
										<DynamicIcon name="file" className="size-6 text-muted-foreground" aria-hidden="true" />
									)}
								</div>
								<div className="min-w-0 space-y-0.5 p-2">
									<p className="truncate text-xs font-medium text-foreground">
										{item.title || item.filename}
									</p>
									<p className="truncate text-[10px] tabular-nums text-muted-foreground">
										{item.width > 0 ? `${item.width}×${item.height}` : item.filesizeStr || item.extension}
									</p>
								</div>
							</button>
						))}
					</div>
				)}
			</div>
		</Dialog>
	);
}
