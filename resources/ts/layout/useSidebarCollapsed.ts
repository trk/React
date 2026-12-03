import { useCallback, useEffect, useRef, useState } from 'react';
import { fetchGatewayJson } from '../hooks';
import { isInertiaAppActive, safeRouter as router } from '../lib/inertia-bridge';
import type { CsrfTokenSource } from '../lib/utils';

const SIDEBAR_COLLAPSED_STORAGE_KEY = 'react-workspace-sidebar-collapsed';

function parseCollapsedAttr(raw?: unknown): boolean | null {
	if (typeof raw === 'boolean') {
		return raw;
	}
	if (typeof raw === 'string') {
		const clean = raw.trim().toLowerCase();
		if (clean === 'true' || clean === '1') {
			return true;
		}
		if (clean === 'false' || clean === '0') {
			return false;
		}
	}
	return null;
}

function readDomSidebarCollapsed(fallback = false): boolean {
	if (typeof document !== 'undefined') {
		const attr = parseCollapsedAttr(document.documentElement.getAttribute('data-rw-sidebar-collapsed'));
		if (attr !== null) {
			return attr;
		}
	}
	if (typeof window !== 'undefined') {
		try {
			const stored = parseCollapsedAttr(window.localStorage?.getItem(SIDEBAR_COLLAPSED_STORAGE_KEY));
			if (stored !== null) {
				return stored;
			}
		} catch {
			// Ignore restricted storage environments
		}
	}
	return fallback;
}

function syncSidebarCollapsedDom(collapsed: boolean, emitEvent: boolean): void {
	if (typeof document !== 'undefined') {
		document.documentElement.setAttribute('data-rw-sidebar-collapsed', collapsed ? 'true' : 'false');
	}
	if (typeof window !== 'undefined') {
		try {
			window.localStorage?.setItem(SIDEBAR_COLLAPSED_STORAGE_KEY, collapsed ? 'true' : 'false');
		} catch {
			// Ignore restricted storage environments
		}
		if (emitEvent && typeof CustomEvent !== 'undefined') {
			window.dispatchEvent(
				new CustomEvent('pw:react-sidebar-change', {
					detail: { sidebarCollapsed: collapsed },
				})
			);
		}
	}
}

export interface UseSidebarCollapsedOptions {
	initialSidebarCollapsed?: boolean | null;
	prefsEndpoint?: string;
	csrfSource?: CsrfTokenSource | null;
	syncToServer?: boolean;
}

export interface UseSidebarCollapsedResult {
	sidebarCollapsed: boolean;
	sidebarPending: boolean;
	setSidebarCollapsed: (collapsed: boolean) => Promise<boolean>;
	toggleSidebarCollapsed: () => Promise<boolean>;
}

/**
 * Synchronized per-user sidebar icon-rail collapse controller with optimistic DOM updates,
 * cross-instance synchronization, and server persistence.
 */
export function useSidebarCollapsed(options: UseSidebarCollapsedOptions = {}): UseSidebarCollapsedResult {
	const {
		initialSidebarCollapsed,
		prefsEndpoint = '/_react/workspace-prefs',
		csrfSource,
		syncToServer = true,
	} = options;

	const [sidebarCollapsed, setSidebarCollapsedState] = useState<boolean>(() => {
		if (typeof initialSidebarCollapsed === 'boolean') {
			return initialSidebarCollapsed;
		}
		return readDomSidebarCollapsed(false);
	});
	const [sidebarPending, setSidebarPending] = useState<boolean>(false);

	const latestCollapsedRef = useRef<boolean>(sidebarCollapsed);
	latestCollapsedRef.current = sidebarCollapsed;
	const pendingRequestIdRef = useRef<number>(0);

	useEffect(() => {
		if (typeof initialSidebarCollapsed === 'boolean' && pendingRequestIdRef.current === 0) {
			setSidebarCollapsedState(initialSidebarCollapsed);
			syncSidebarCollapsedDom(initialSidebarCollapsed, false);
		}
	}, [initialSidebarCollapsed]);

	useEffect(() => {
		if (typeof window === 'undefined') {
			return;
		}
		const onSidebarChange = (ev: Event) => {
			const detail = (ev as CustomEvent<{ sidebarCollapsed?: boolean }>).detail;
			if (detail && typeof detail.sidebarCollapsed === 'boolean') {
				setSidebarCollapsedState(detail.sidebarCollapsed);
			}
		};
		const onStorage = (ev: StorageEvent) => {
			if (ev.key === SIDEBAR_COLLAPSED_STORAGE_KEY) {
				const parsed = parseCollapsedAttr(ev.newValue);
				if (parsed !== null) {
					setSidebarCollapsedState(parsed);
				}
			}
		};
		window.addEventListener('pw:react-sidebar-change', onSidebarChange);
		window.addEventListener('storage', onStorage);
		return () => {
			window.removeEventListener('pw:react-sidebar-change', onSidebarChange);
			window.removeEventListener('storage', onStorage);
		};
	}, []);

	const setSidebarCollapsed = useCallback(
		async (nextCollapsed: boolean): Promise<boolean> => {
			const previousCollapsed = latestCollapsedRef.current;
			const requestId = ++pendingRequestIdRef.current;

			setSidebarCollapsedState(nextCollapsed);
			syncSidebarCollapsedDom(nextCollapsed, true);

			if (!syncToServer || !prefsEndpoint) {
				pendingRequestIdRef.current = 0;
				return true;
			}

			setSidebarPending(true);
			try {
				const res = await fetchGatewayJson<{ ok?: boolean; sidebarCollapsed?: boolean }>(prefsEndpoint, {
					method: 'POST',
					payload: { action: 'set_sidebar_collapsed', collapsed: nextCollapsed },
					csrfSource,
				});
				if (pendingRequestIdRef.current !== requestId) {
					return Boolean(res.ok);
				}
				if (!res.ok) {
					setSidebarCollapsedState(previousCollapsed);
					syncSidebarCollapsedDom(previousCollapsed, true);
					return false;
				}
				const serverCollapsed =
					typeof res.data?.sidebarCollapsed === 'boolean' ? res.data.sidebarCollapsed : nextCollapsed;
				setSidebarCollapsedState(serverCollapsed);
				syncSidebarCollapsedDom(serverCollapsed, false);
				if (isInertiaAppActive()) {
					router.reload({ only: ['workspace'] });
				}
				return true;
			} catch {
				if (pendingRequestIdRef.current === requestId) {
					setSidebarCollapsedState(previousCollapsed);
					syncSidebarCollapsedDom(previousCollapsed, true);
				}
				return false;
			} finally {
				if (pendingRequestIdRef.current === requestId) {
					pendingRequestIdRef.current = 0;
					setSidebarPending(false);
				}
			}
		},
		[prefsEndpoint, csrfSource, syncToServer]
	);

	const toggleSidebarCollapsed = useCallback(
		() => setSidebarCollapsed(!latestCollapsedRef.current),
		[setSidebarCollapsed]
	);

	return {
		sidebarCollapsed,
		sidebarPending,
		setSidebarCollapsed,
		toggleSidebarCollapsed,
	};
}
