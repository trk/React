import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import { THEME_PRESETS } from '../../resources/ts/hooks';
import { AppShell } from '../../resources/ts/layout/AppShell';
import { ModuleSwitcher } from '../../resources/ts/layout/ModuleSwitcher';
import { SidebarShellLayout, type SidebarShellLayoutProps } from '../../resources/ts/layout/SidebarShellLayout';
import type {
	AppShellNavItem,
	AppShellNavSection,
	WorkspaceDefinitionDto,
	WorkspaceSharedContext,
} from '../../resources/ts/layout/types';
import { UserAccountMenu } from '../../resources/ts/layout/UserAccountMenu';

function makeWorkspaces(): WorkspaceDefinitionDto[] {
	return [
		{
			id: 'entries',
			title: 'Entries',
			description: 'Structured records and blueprints.',
			icon: 'database',
			category: 'Content',
			url: '/processwire/setup/entries/?ws=1',
			permission: 'entries-manage',
			process: 'ProcessEntries',
			component: 'Entries/Workspace',
			order: 10,
			badge: '12',
			stats: [],
		},
		{
			id: 'seo',
			title: 'SEO',
			description: 'Meta rules, sitemaps, and redirects.',
			icon: 'search',
			category: 'Marketing',
			url: '/processwire/setup/seo/?ws=1',
			permission: 'seo-manage',
			process: 'ProcessSeo',
			component: 'Seo/Workspace',
			order: 20,
			badge: '',
			stats: [],
		},
	];
}

function makeWorkspace(overrides: Partial<WorkspaceSharedContext> = {}): WorkspaceSharedContext {
	const workspaces = makeWorkspaces();
	return {
		appName: 'ProcessWire',
		adminUrl: '/processwire/',
		adminReturnLabel: 'Panel',
		shellMode: 'workspace',
		launcherUrl: '/processwire/workspace/',
		prefsEndpoint: '/_react/workspace-prefs',
		themeMode: 'system',
		themePreset: 'native',
		userThemePreset: '',
		siteDefaultThemePreset: 'native',
		sidebarCollapsed: false,
		enableKeyboardShortcuts: true,
		workspaces,
		activeWorkspace: workspaces[0] ?? null,
		user: {
			id: 41,
			name: 'admin',
			label: 'Admin User',
			email: 'admin@example.test',
			isSuperuser: true,
			viewSiteUrl: '/',
			profileUrl: '/processwire/profile/',
			logoutUrl: '/processwire/login/logout/',
		},
		...overrides,
	};
}

function makeSidebarProps(overrides: Partial<SidebarShellLayoutProps> = {}): SidebarShellLayoutProps {
	const workspace = makeWorkspace();
	const navItems: AppShellNavItem[] = [
		{ key: 'overview', label: 'Overview', icon: 'layout-grid', href: '/processwire/setup/entries/?ws=1' },
		{
			key: 'schema',
			label: 'Schema',
			icon: 'layers',
			children: [
				{ key: 'blueprints', label: 'Blueprints', href: '/processwire/setup/entries/blueprints/?ws=1' },
			],
		},
	];
	const sections: AppShellNavSection[] = [{ id: 'content', label: 'Content', items: navItems }];

	return {
		workspace,
		title: 'Entries',
		subtitle: 'Manage structured entries.',
		icon: 'database',
		pills: ['v1'],
		sections,
		resolvedNavItems: navItems,
		resolvedActiveNav: 'blueprints',
		recordHeader: undefined,
		hasRecordHeader: false,
		hasDirtySchemaForm: false,
		resolvedHeaderActions: undefined,
		activeFeedback: null,
		onDismissFeedback: () => {},
		flash: undefined,
		dismissedFlash: { errors: false, warnings: false, messages: false },
		onDismissFlash: () => {},
		isEmbeddedIsland: false,
		isClassicAdminShell: false,
		showGlobalWorkspaceBar: true,
		enableShortcuts: true,
		openInWorkspaceHref: '',
		MainContainer: 'main',
		returnLabel: 'Panel',
		workspaces: workspace.workspaces,
		activeWorkspace: workspace.activeWorkspace,
		favorites: ['entries'],
		isWorkspaceActive: (ws) => ws.id === 'entries',
		toggleFavoriteWorkspace: () => {},
		mobileDrawerOpen: false,
		setMobileDrawerOpen: () => {},
		onOpenMobileDrawer: () => {},
		onOpenCommandPalette: () => {},
		onOpenShortcuts: () => {},
		themeMode: 'system',
		resolvedDark: false,
		themePreset: 'native',
		userThemePreset: '',
		siteDefaultThemePreset: 'native',
		presetPending: false,
		availableThemePresets: THEME_PRESETS,
		activePresetMeta: THEME_PRESETS[0],
		setThemeMode: () => {},
		setThemePreset: async () => true,
		sidebarCollapsed: false,
		setSidebarCollapsed: async () => true,
		toggleSidebarCollapsed: async () => true,
		children: React.createElement('div', null, 'Workspace Body'),
		...overrides,
	};
}

describe('Canonical Sidebar Shell Architecture', () => {
	it('renders full-screen Workspace SidebarShellLayout with ModuleSwitcher, grouped SidebarNavTree, breadcrumbs, and UserAccountMenu', () => {
		const html = renderToStaticMarkup(React.createElement(SidebarShellLayout, makeSidebarProps()));

		expect(html).toContain('data-rw-sidebar=""');
		expect(html).toContain('data-rw-sidebar-canvas=""');
		expect(html).toContain('data-rw-sidebar-header=""');
		expect(html).toContain('data-rw-sidebar-toggle=""');
		expect(html).toContain('data-rw-module-switcher=""');
		expect(html).toContain('data-rw-user-menu-trigger=""');
		expect(html).toContain('Blueprints');
		expect(html).toContain('Workspace Body');
		expect(html).not.toContain('data-rw-shell-layout-option=');
		expect(html).not.toContain('data-rw-layout-section=');
	});

	it('renders classic ProcessWire Admin shell with Open in Workspace link and omits sidebar on standalone screens with no nav or workspaces', () => {
		const classicHtml = renderToStaticMarkup(
			React.createElement(
				SidebarShellLayout,
				makeSidebarProps({
					isClassicAdminShell: true,
					showGlobalWorkspaceBar: false,
					openInWorkspaceHref: '/processwire/setup/entries/?ws=1',
				})
			)
		);
		expect(classicHtml).toContain('data-rw-sidebar=""');
		expect(classicHtml).toContain('data-rw-open-in-workspace=""');
		expect(classicHtml).toContain('data-rw-theme-toggle=""');
		expect(classicHtml).toContain('data-rw-shortcuts-trigger=""');
		expect(classicHtml).not.toContain('data-rw-shell-layout-option="topbar"');

		const standaloneHtml = renderToStaticMarkup(
			React.createElement(
				SidebarShellLayout,
				makeSidebarProps({
					isClassicAdminShell: true,
					showGlobalWorkspaceBar: false,
					sections: [],
					resolvedNavItems: [],
					workspaces: [],
					openInWorkspaceHref: '',
				})
			)
		);
		expect(standaloneHtml).not.toContain('data-rw-sidebar=""');
		expect(standaloneHtml).not.toContain('data-rw-sidebar-toggle=""');
		expect(standaloneHtml).toContain('data-rw-sidebar-header=""');
		expect(standaloneHtml).toContain('Workspace Body');
	});

	it('renders embedded islands cleanly with compact ModuleHeaderBar and horizontal nav tabs', () => {
		const islandHtml = renderToStaticMarkup(
			React.createElement(
				SidebarShellLayout,
				makeSidebarProps({
					isEmbeddedIsland: true,
					showGlobalWorkspaceBar: false,
					MainContainer: 'div',
				})
			)
		);
		expect(islandHtml).toContain('data-rw-module-header=""');
		expect(islandHtml).toContain('data-rw-module-nav=""');
		expect(islandHtml).not.toContain('data-rw-sidebar=""');
		expect(islandHtml).toContain('Workspace Body');
	});

	it('renders AppShell directly in canonical sidebar layout and collapses icon-rail when sidebarCollapsed is true', () => {
		const html = renderToStaticMarkup(
			React.createElement(
				AppShell,
				{
					workspace: makeWorkspace({ sidebarCollapsed: true }),
					title: 'Entries',
					icon: 'database',
					navItems: [{ key: 'overview', label: 'Overview', href: '/processwire/setup/entries/?ws=1' }],
					activeNav: 'overview',
				},
				React.createElement('p', null, 'Content')
			)
		);
		expect(html).toContain('data-rw-app-shell=""');
		expect(html).toContain('data-rw-shell-layout="sidebar"');
		expect(html).toContain('data-rw-sidebar-collapsed="true"');
		expect(html).toContain('width:60px');

		const collapsedTreeHtml = renderToStaticMarkup(
			React.createElement(
				SidebarShellLayout,
				makeSidebarProps({
					sidebarCollapsed: true,
					sections: [
						{
							id: 'content',
							label: 'Content',
							items: [
								{
									key: 'collections',
									label: 'Collections',
									icon: 'layers',
									href: '/processwire/setup/entries/collections/?ws=1',
									children: [
										{ key: 'posts', label: 'Posts', href: '/processwire/setup/entries/posts/?ws=1' },
									],
								},
							],
						},
					],
				})
			)
		);
		expect(collapsedTreeHtml).toContain('data-rw-sidebar-flyout-trigger="collections"');
	});

	it('renders ModuleSwitcher and UserAccountMenu without Panel Layout switcher controls', () => {
		const workspace = makeWorkspace();
		const switcherHtml = renderToStaticMarkup(
			React.createElement(ModuleSwitcher, {
				workspace,
				workspaces: workspace.workspaces,
				activeWorkspace: workspace.activeWorkspace,
				favorites: ['entries'],
				isWorkspaceActive: (ws) => ws.id === 'entries',
				toggleFavoriteWorkspace: () => {},
				shellMode: 'workspace',
				returnLabel: 'Panel',
				collapsed: false,
				title: 'Entries',
				icon: 'database',
			})
		);
		expect(switcherHtml).toContain('data-rw-module-switcher=""');
		expect(switcherHtml).toContain('Entries');

		const accountHtml = renderToStaticMarkup(
			React.createElement(UserAccountMenu, {
				workspace,
				variant: 'sidebar',
				inSidebar: true,
				themeMode: 'system',
				resolvedDark: false,
				themePreset: 'native',
				userThemePreset: '',
				siteDefaultThemePreset: 'native',
				presetPending: false,
				availableThemePresets: THEME_PRESETS,
				activePresetMeta: THEME_PRESETS[0],
				setThemeMode: () => {},
				setThemePreset: async () => true,
			})
		);
		expect(accountHtml).toContain('data-rw-user-menu-trigger=""');
		expect(accountHtml).toContain('Admin User');
		expect(accountHtml).not.toContain('data-rw-layout-section=');
	});
});
