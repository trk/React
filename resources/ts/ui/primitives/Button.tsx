import React from 'react';
import { cva, type VariantProps } from 'class-variance-authority';
import { cn, DynamicIcon } from '../../lib/utils';

const PRIMARY_VARIANT_CLASSES =
	'border border-(--button-border) bg-(--button-bg) text-(--button-fg) shadow-xs hover:border-(--button-hover-border) hover:bg-(--button-hover-bg) hover:text-(--button-hover-fg)';

const DESTRUCTIVE_VARIANT_CLASSES =
	'border border-transparent bg-(--destructive-solid,var(--destructive)) text-destructive-foreground shadow-xs hover:brightness-110';

export const buttonVariants = cva(
	'inline-flex items-center justify-center gap-2 whitespace-nowrap text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-1 disabled:pointer-events-none disabled:opacity-50 cursor-pointer select-none',
	{
		variants: {
			variant: {
				default: PRIMARY_VARIANT_CLASSES,
				primary: PRIMARY_VARIANT_CLASSES,
				destructive: DESTRUCTIVE_VARIANT_CLASSES,
				danger: DESTRUCTIVE_VARIANT_CLASSES,
				warning: 'bg-warning text-warning-foreground shadow-xs hover:opacity-90',
				outline:
					'border border-border bg-card text-foreground shadow-2xs hover:border-primary hover:bg-muted/70 hover:text-foreground',
				secondary:
					'border border-(--pw-button-muted-border,transparent) bg-(--button-muted-bg) text-(--button-muted-fg) hover:bg-(--button-hover-bg) hover:text-(--button-hover-fg)',
				ghost: 'text-foreground hover:bg-muted',
				link: 'text-primary underline-offset-4 hover:underline',
			},
			size: {
				default: 'h-9 rounded-(--radius-button) px-4 py-2',
				xs: 'h-7 rounded-(--radius-button) px-3 text-xs',
				sm: 'h-8 rounded-(--radius-button) px-3.5 text-xs',
				md: 'h-9 rounded-(--radius-button) px-4 py-2 text-sm',
				lg: 'h-10 rounded-(--radius-button) px-5 text-sm',
				icon: 'size-9 rounded-md',
			},
		},
		defaultVariants: {
			variant: 'default',
			size: 'default',
		},
	}
);

function mergeRefs<T>(...refs: Array<React.Ref<T> | undefined>): React.RefCallback<T> | undefined {
	const activeRefs = refs.filter((item): item is React.Ref<T> => Boolean(item));
	if (activeRefs.length === 0) {
		return undefined;
	}
	return (node: T | null) => {
		for (const currentRef of activeRefs) {
			if (typeof currentRef === 'function') {
				currentRef(node);
			} else if (currentRef !== null && typeof currentRef === 'object' && 'current' in currentRef) {
				(currentRef as React.MutableRefObject<T | null>).current = node;
			}
		}
	};
}

export interface ButtonProps
	extends React.ButtonHTMLAttributes<HTMLButtonElement>,
		VariantProps<typeof buttonVariants> {
	icon?: string;
	asChild?: boolean;
	ref?: React.Ref<HTMLButtonElement>;
}

export function Button({
	className,
	variant,
	size,
	icon,
	asChild = false,
	children,
	type = 'button',
	ref,
	...props
}: ButtonProps): React.ReactElement {
	if (asChild && React.isValidElement(children)) {
		const childElement = children as React.ReactElement<
			Record<string, unknown> & {
				children?: React.ReactNode;
				className?: string;
				ref?: React.Ref<HTMLButtonElement>;
			}
		>;
		const innerChildren = icon ? (
			<>
				<DynamicIcon name={icon} className="size-3.5 shrink-0" aria-hidden="true" />
				{childElement.props?.children}
			</>
		) : (
			childElement.props?.children
		);
		const mergedRef = mergeRefs(ref, childElement.props?.ref);
		return React.cloneElement(
			childElement,
			{
				...props,
				...(mergedRef ? { ref: mergedRef } : {}),
				className: cn(buttonVariants({ variant, size, className }), childElement.props?.className),
			},
			innerChildren
		);
	}

	return (
		<button
			ref={ref}
			type={type}
			className={cn(buttonVariants({ variant, size, className }))}
			{...props}
		>
			{icon ? <DynamicIcon name={icon} className="size-3.5 shrink-0" aria-hidden="true" /> : null}
			{children}
		</button>
	);
}
