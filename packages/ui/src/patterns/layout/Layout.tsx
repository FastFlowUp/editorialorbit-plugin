/**
 * Layout helpers (design-system README §2 "Patterns", patterns/page-layout.md,
 * patterns/settings-page.md): the only pattern code in Orbit UI.
 *
 * - `Page`: the content frame inside `.eo-root`: 32px padding (40px from 1440, 16px
 *   under 600), 32px between sections; `width="form"` caps settings and forms at 960px.
 * - `PageSection`: a section title (Inter 16/600) on the canvas, 16px above its content;
 *   `surface` wraps the content in one raised surface (settings sections, lists).
 * - `SettingsRow`: one setting in a settings section: label and description in a 288px
 *   column, the control on the right, stacked under 960px; rows are divided by hairlines.
 *   It is a FormField with `layout="settings-row"`, so the control gets its name, help
 *   and error wiring.
 */
import { forwardRef, useId } from 'react';
import type { HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { FormField } from '../../components/FormField';
import type { FormFieldProps } from '../../components/FormField';
import './Layout.css';

export interface PageProps extends HTMLAttributes< HTMLDivElement > {
	/** `full` (Plan, Reports, the task page) or `form` (settings and forms, max 960px). */
	width?: 'full' | 'form';
	className?: string;
	children?: ReactNode;
}

export const Page = forwardRef< HTMLDivElement, PageProps >( function Page(
	{ width = 'full', className, children, ...rest },
	ref
) {
	return (
		<div
			ref={ ref }
			className={ cx( 'eo-page', `eo-page--${ width }`, className ) }
			{ ...rest }
		>
			{ children }
		</div>
	);
} );

export interface PageSectionProps
	extends Omit< HTMLAttributes< HTMLElement >, 'title' > {
	/** Section title on the canvas: a sentence-case noun. */
	title?: ReactNode;
	/** One sentence under the title. */
	description?: ReactNode;
	/** Title row end: a secondary button or link. */
	actions?: ReactNode;
	/** Wraps the content in one raised surface (settings sections). */
	surface?: boolean;
	headingLevel?: 2 | 3;
	className?: string;
	children?: ReactNode;
}

export const PageSection = forwardRef< HTMLElement, PageSectionProps >(
	function PageSection(
		{
			title,
			description,
			actions,
			surface = false,
			headingLevel = 2,
			className,
			children,
			...rest
		},
		ref
	) {
		const titleId = useId();
		const Heading = `h${ headingLevel }` as const;
		return (
			<section
				ref={ ref }
				className={ cx( 'eo-page-section', className ) }
				aria-labelledby={ title ? titleId : undefined }
				{ ...rest }
			>
				{ ( title || actions ) && (
					<div className="eo-page-section__header">
						<div className="eo-page-section__heading">
							{ title && (
								<Heading
									id={ titleId }
									className="eo-page-section__title"
								>
									{ title }
								</Heading>
							) }
							{ description && (
								<p className="eo-page-section__description">
									{ description }
								</p>
							) }
						</div>
						{ actions && (
							<div className="eo-page-section__actions">
								{ actions }
							</div>
						) }
					</div>
				) }
				{ surface ? (
					<div className="eo-page-section__surface">{ children }</div>
				) : (
					children
				) }
			</section>
		);
	}
);

export type SettingsRowProps = Omit< FormFieldProps, 'layout' >;

export const SettingsRow = forwardRef< HTMLElement, SettingsRowProps >(
	function SettingsRow( { className, ...rest }, ref ) {
		return (
			<FormField
				ref={ ref }
				layout="settings-row"
				className={ cx( 'eo-settings-row', className ) }
				{ ...rest }
			/>
		);
	}
);
