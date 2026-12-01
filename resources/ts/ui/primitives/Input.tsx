import React from 'react';
import { cn } from '../../lib/utils';

export interface InputProps extends React.InputHTMLAttributes<HTMLInputElement> {
	ref?: React.Ref<HTMLInputElement>;
}

export function Input({ className, type = 'text', ref, ...props }: InputProps): React.ReactElement {
	return (
		<input
			ref={ref}
			type={type}
			data-rw-input=""
			className={cn(
				'flex h-9 w-full rounded-md border border-input bg-input-surface px-3 py-1.5 text-sm text-foreground shadow-2xs transition-colors placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50',
				className
			)}
			{...props}
		/>
	);
}
