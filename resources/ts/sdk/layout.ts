import type {
	ActionFeedbackDto,
	AppShellNavItem,
	AppShellNavSection,
	AppShellProps,
	AppShellRecordHeaderBadge,
	AppShellRecordHeaderProps,
	CommandPaletteItem,
	EditPresenceBannerProps,
	SidebarShellLayoutProps,
	WorkspaceDefinitionDto,
	WorkspacePreferencesDto,
	WorkspaceSharedContext,
	WorkspaceStatItem,
	WorkspaceWidgetActionDto,
	WorkspaceWidgetDto,
	WorkspaceWidgetItemDto,
	WorkspaceWidgetMetricDto,
	WorkspaceWidgetSize,
} from '../layout/AppShell';
import type { UseSidebarCollapsedOptions, UseSidebarCollapsedResult } from '../layout/useSidebarCollapsed';
import {
	useEditPresence,
	type EditPresenceSnapshot,
	type PresenceCoEditor,
	type PresenceLastSaved,
	type UseEditPresenceOptions,
	type UseEditPresenceResult,
} from './hooks';
import { requireReactRuntime } from './optional';

export const Layout = requireReactRuntime().Layout;

export const {
	AppShell,
	RecordHeader,
	EditPresenceBanner,
	postWorkspacePreferenceAction,
	renderNoticeMarkup,
	useSidebarCollapsed,
	ModuleSwitcher,
	UserAccountMenu,
	SidebarShellLayout,
} = Layout;

export {
	useEditPresence,
	type EditPresenceSnapshot,
	type PresenceCoEditor,
	type PresenceLastSaved,
	type UseEditPresenceOptions,
	type UseEditPresenceResult,
};

export type {
	ActionFeedbackDto,
	AppShellNavItem,
	AppShellNavSection,
	AppShellProps,
	AppShellRecordHeaderBadge,
	AppShellRecordHeaderProps,
	CommandPaletteItem,
	EditPresenceBannerProps,
	SidebarShellLayoutProps,
	UseSidebarCollapsedOptions,
	UseSidebarCollapsedResult,
	WorkspaceDefinitionDto,
	WorkspacePreferencesDto,
	WorkspaceSharedContext,
	WorkspaceStatItem,
	WorkspaceWidgetActionDto,
	WorkspaceWidgetDto,
	WorkspaceWidgetItemDto,
	WorkspaceWidgetMetricDto,
	WorkspaceWidgetSize,
};
