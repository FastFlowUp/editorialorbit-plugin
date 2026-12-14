/**
 * Banner (components/banner.md): a message that stays until the situation changes.
 *
 * `info`, `success` and `warning` are `role="status"`; `error` is `role="alert"`. Every
 * kind shows a round glyph plus words, so meaning never rests on colour (EO-DS-006,
 * TC-DS-006e). `page` placement is a full-width strip in a labelled region
 * (notifications-toasts.md). `details` folds error codes into "Details for support"
 * with Copy (ux-guidelines §9).
 */
import { forwardRef, useId, useRef } from 'react';
import type { HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { StatusGlyph } from '../../internal/StatusGlyph';
import {
	IconChevronRight,
	IconClose,
	IconCopy,
	iconDefaults,
} from '../../icons';
import { useMessages } from '../../provider/OrbitProvider';
import { useToast } from '../../provider/feedback';
import { IconButton } from '../../primitives/IconButton';
import './Banner.css';

export type BannerKind = 'info' | 'success' | 'warning' | 'error';

export interface BannerProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'title' | 'role' > {
	kind?: BannerKind;
	/** `inline` (default) inside content; `page` for site-wide states. */
	placement?: 'inline' | 'page';
	/** Optional bold first line. */
	title?: ReactNode;
	/** One or two sentences: what happened, then how to fix it. */
	children?: ReactNode;
	/** Secondary buttons only (up to two), or one link. */
	actions?: ReactNode;
	/** Shows a Dismiss button; the screen remembers the dismissal. */
	dismissible?: boolean;
	onDismiss?: () => void;
	/** Folded "Details for support" (error codes) with a Copy button. */
	details?: ReactNode;
	/** Appended to `eo-banner`; the ref is forwarded to the root `div`. */
	className?: string;
}

export const Banner = forwardRef< HTMLDivElement, BannerProps >(
	function Banner(
		{
			kind = 'info',
			placement = 'inline',
			title,
			children,
			actions,
			dismissible = false,
			onDismiss,
			details,
			className,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const toast = useToast();
		const bodyId = useId();
		const detailsRef = useRef< HTMLElement | null >( null );

		const copyDetails = async () => {
			const text = detailsRef.current?.textContent ?? '';
			try {
				await detailsRef.current?.ownerDocument.defaultView?.navigator.clipboard?.writeText(
					text
				);
			} catch {
				return;
			}
			toast.show( { message: messages.copied } );
		};

		const banner = (
			<div
				ref={ ref }
				className={ cx(
					'eo-banner',
					`eo-banner--${ kind }`,
					`eo-banner--${ placement }`,
					className
				) }
				role={ kind === 'error' ? 'alert' : 'status' }
				{ ...rest }
			>
				<StatusGlyph kind={ kind } className="eo-banner__glyph" />
				<div className="eo-banner__body" id={ bodyId }>
					{ title && <p className="eo-banner__title">{ title }</p> }
					{ children && (
						<div className="eo-banner__text">{ children }</div>
					) }
					{ details && (
						<details className="eo-banner__details">
							<summary className="eo-banner__summary">
								<IconChevronRight
									{ ...iconDefaults }
									size={ 14 }
									className="eo-banner__chevron"
								/>
								{ messages.detailsForSupport }
							</summary>
							<div className="eo-banner__details-row">
								<code
									className="eo-banner__code"
									ref={ detailsRef }
								>
									{ details }
								</code>
								<IconButton
									icon={ IconCopy }
									label={ messages.copy }
									size="sm"
									onClick={ copyDetails }
								/>
							</div>
						</details>
					) }
				</div>
				{ actions && (
					<div className="eo-banner__actions">{ actions }</div>
				) }
				{ dismissible && (
					<IconButton
						icon={ IconClose }
						label={ messages.dismiss }
						size="sm"
						className="eo-banner__dismiss"
						onClick={ onDismiss }
					/>
				) }
			</div>
		);

		if ( placement !== 'page' ) {
			return banner;
		}
		// Page banners are a labelled region so screen-reader users can find them.
		return (
			<section className="eo-banner-region" aria-labelledby={ bodyId }>
				{ banner }
			</section>
		);
	}
);
