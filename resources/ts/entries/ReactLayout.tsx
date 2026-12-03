/** @jsxRuntime classic */
/** @jsx React.createElement */
/** @jsxFrag React.Fragment */
import {
	createInertiaApp,
	Deferred,
	Head,
	Link,
	router,
	usePage,
	usePoll,
	usePrefetch,
	useRemember,
	WhenVisible,
} from '@inertiajs/react';
import { getReactWorkspaceRuntime } from '../runtime';
import {
	AppShell,
	EditPresenceBanner,
	postWorkspacePreferenceAction,
	RecordHeader,
	renderNoticeMarkup,
	useEditPresence,
} from '../layout/AppShell';
import { ModuleSwitcher } from '../layout/ModuleSwitcher';
import { SidebarShellLayout, type SidebarShellLayoutProps } from '../layout/SidebarShellLayout';
import { UserAccountMenu } from '../layout/UserAccountMenu';
import {
	useSidebarCollapsed,
	type UseSidebarCollapsedOptions,
	type UseSidebarCollapsedResult,
} from '../layout/useSidebarCollapsed';

const runtime = getReactWorkspaceRuntime();

runtime.__provideInertiaAdapter({
	createInertiaApp,
	Deferred,
	Head,
	Link,
	router,
	usePage,
	usePoll,
	usePrefetch,
	useRemember,
	WhenVisible,
});

const Layout = {
	AppShell,
	EditPresenceBanner,
	RecordHeader,
	postWorkspacePreferenceAction,
	renderNoticeMarkup,
	useEditPresence,
	useSidebarCollapsed,
	ModuleSwitcher,
	UserAccountMenu,
	SidebarShellLayout,
};

Object.assign(runtime.Layout, Layout);
runtime.__provideLayout(Layout);

export {
	AppShell,
	EditPresenceBanner,
	RecordHeader,
	postWorkspacePreferenceAction,
	renderNoticeMarkup,
	useEditPresence,
	useSidebarCollapsed,
	ModuleSwitcher,
	UserAccountMenu,
	SidebarShellLayout,
};

export type {
	SidebarShellLayoutProps,
	UseSidebarCollapsedOptions,
	UseSidebarCollapsedResult,
};
