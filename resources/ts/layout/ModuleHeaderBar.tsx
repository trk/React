import React from 'react';
import { SafeLink as Link } from '../lib/inertia-bridge';
import { cn, DynamicIcon, sanitizeHref } from '../lib/utils';
import { Badge } from '../ui';
import type { AppShellNavItem, AppShellProps } from './types';

export interface ModuleHeaderBarProps {
	title: string;
	subtitle?: string;
	icon?: string;
	pills: NonNullable<AppShellProps['pills']>;
	hasRecordHeader: boolean;
	resolvedHeaderActions?: React.ReactNode;
	resolvedNavItems: AppShellNavItem[];
	resolvedActiveNav?: string;
}

export function ModuleHeaderBar({
	title,
	subtitle,
	icon,
	pills,
	hasRecordHeader,
	resolvedHeaderActions,
	resolvedNavItems,
	resolvedActiveNav,
}: ModuleHeaderBarProps): React.ReactElement {
	return (
		<div data-rw-module-header="" className="border-b border-border bg-card">
			<div className="mx-auto max-w-[1600px] px-4 pt-4 pb-0 sm:px-6 sm:pt-5">
				<div className="flex flex-col gap-3 pb-4 md:flex-row md:items-start md:justify-between">
					<div className="min-w-0 md:flex-1 space-y-1">
						<div className="flex flex-wrap items-center gap-2.5">
							{icon ? (
								<span className="inline-flex size-8 items-center justify-center rounded-lg bg-primary/12 text-primary">
									<DynamicIcon name={icon} className="size-4" />
								</span>
							) : null}
							<h2 className="text-lg font-semibold tracking-tight text-foreground sm:text-xl">
								{title}
							</h2>
							{pills.map((pill, idx) => {
								const label = typeof pill === 'string' ? pill : pill.label;
								const variant = typeof pill === 'string' ? 'secondary' : pill.variant || 'secondary';
								return (
									<Badge key={idx} variant={variant}>
										{label}
									</Badge>
								);
							})}
						</div>
						{subtitle ? (
							<p className="max-w-3xl text-xs text-muted-foreground leading-relaxed">{subtitle}</p>
						) : null}
					</div>

					{!hasRecordHeader && resolvedHeaderActions ? (
						<div
							data-rw-header-actions=""
							className="flex min-w-0 max-w-full flex-wrap items-center gap-2 md:justify-end"
						>
							{resolvedHeaderActions}
						</div>
					) : null}
				</div>

				{resolvedNavItems.length > 0 ? (
					<nav
						aria-label={title}
						data-rw-module-nav=""
						className="-mb-px flex flex-wrap items-center gap-1"
					>
						{resolvedNavItems.map((item) => {
							const itemKey = String(item.key ?? item.id ?? item.label);
							const isActive =
								item.active ?? (resolvedActiveNav !== undefined && itemKey === resolvedActiveNav);
							const safeHref = item.href ? sanitizeHref(item.href) : '';
							const cls = cn(
								'inline-flex items-center gap-1.5 border-b-2 px-3 py-2 text-xs font-medium transition-colors no-underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
								isActive
									? 'border-primary text-foreground'
									: 'border-transparent text-muted-foreground hover:border-border hover:text-foreground'
							);
							const inner = (
								<>
									{item.icon ? <DynamicIcon name={item.icon} className="size-3.5 shrink-0" aria-hidden="true" /> : null}
									<span>{item.label}</span>
									{item.badge !== undefined && item.badge !== null && item.badge !== '' ? (
										<Badge variant={item.badgeVariant || 'secondary'} className="text-[10px]">
											{String(item.badge)}
										</Badge>
									) : null}
								</>
							);

							if (item.onClick) {
								return (
									<button
										key={itemKey}
										type="button"
										onClick={item.onClick}
										aria-current={isActive ? 'page' : undefined}
										className={cn(cls, 'cursor-pointer')}
									>
										{inner}
									</button>
								);
							}
							if (safeHref) {
								return (
									<Link
										key={itemKey}
										href={safeHref}
										aria-current={isActive ? 'page' : undefined}
										className={cls}
									>
										{inner}
									</Link>
								);
							}
							return (
								<span key={itemKey} className={cls}>
									{inner}
								</span>
							);
						})}
					</nav>
				) : null}
			</div>
		</div>
	);
}
