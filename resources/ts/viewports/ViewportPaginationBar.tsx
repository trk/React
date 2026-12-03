import React from 'react';
import { t } from '../lib/i18n';
import { Button } from '../ui';

export interface ViewportPaginationBarProps {
	page: number;
	totalPages: number;
	total: number;
	busy: boolean;
	onPageChange: (nextPage: number) => void;
}

function buildPageWindow(currentPage: number, totalPages: number): Array<number | 'ellipsis'> {
	if (totalPages <= 7) {
		return Array.from({ length: totalPages }, (_, idx) => idx + 1);
	}
	const pages: Array<number | 'ellipsis'> = [1];
	const start = Math.max(2, currentPage - 1);
	const end = Math.min(totalPages - 1, currentPage + 1);
	if (start > 2) {
		pages.push('ellipsis');
	}
	for (let p = start; p <= end; p++) {
		pages.push(p);
	}
	if (end < totalPages - 1) {
		pages.push('ellipsis');
	}
	pages.push(totalPages);
	return pages;
}

export function ViewportPaginationBar({
	page,
	totalPages,
	total,
	busy,
	onPageChange,
}: ViewportPaginationBarProps): React.ReactElement | null {
	if (totalPages <= 1) {
		return null;
	}

	const pageTokens = totalPages > 2 ? buildPageWindow(page, totalPages) : [];

	return (
		<nav
			aria-label={t('viewport.pagination', 'Pagination')}
			data-rw-viewport-pagination=""
			className="flex flex-wrap items-center justify-between gap-3 pt-1 text-xs text-muted-foreground"
		>
			<div aria-live="polite" className="tabular-nums">
				{t('viewport.pageSummary', { page, totalPages }, 'Page {page} of {totalPages}')}{' '}
				({t('viewport.totalItems', { count: total }, '{count} items')})
			</div>
			<div className="flex items-center gap-1">
				<Button
					variant="outline"
					size="xs"
					disabled={busy || page <= 1}
					onClick={() => onPageChange(page - 1)}
				>
					{t('viewport.previousPage', 'Previous')}
				</Button>
				{pageTokens.map((token, idx) =>
					token === 'ellipsis' ? (
						<span
							key={`ellipsis-${idx}`}
							aria-hidden="true"
							className="hidden sm:inline-flex px-1.5 text-muted-foreground select-none"
						>
							…
						</span>
					) : (
						<Button
							key={token}
							variant={token === page ? 'primary' : 'outline'}
							size="xs"
							disabled={busy}
							aria-current={token === page ? 'page' : undefined}
							onClick={() => {
								if (token !== page) {
									onPageChange(token);
								}
							}}
							className="hidden sm:inline-flex min-w-7 justify-center tabular-nums"
						>
							{token}
						</Button>
					)
				)}
				<Button
					variant="outline"
					size="xs"
					disabled={busy || page >= totalPages}
					onClick={() => onPageChange(page + 1)}
				>
					{t('viewport.nextPage', 'Next')}
				</Button>
			</div>
		</nav>
	);
}
