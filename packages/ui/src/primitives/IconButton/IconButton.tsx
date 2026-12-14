/**
 * IconButton (components/icon-button.md): a square button that shows only an icon.
 *
 * It always has a name: `label` is required in TypeScript, becomes `aria-label` and the
 * tooltip text, and a missing label logs a console error in development (EO-DS-004,
 * TC-DS-004d). The tooltip shows at once on keyboard focus and after 500 ms on hover;
 * `Esc` hides it without moving focus (TC-DS-005d).
 */
import { Button as AriakitButton } from '@ariakit/react';
import { forwardRef, useEffect } from 'react';
import type { ButtonHTMLAttributes } from 'react';
import { cx } from '../../internal/cx';
import { isDevelopment } from '../../internal/dev';
import { iconDefaults } from '../../icons';
import type { OrbitIcon } from '../../icons';
import { useMessages } from '../../provider/OrbitProvider';
import { formatMessage } from '../../provider/messages';
import { Spinner } from '../Spinner';
import { Tooltip } from '../../components/Tooltip';
import './IconButton.css';

export const ICON_BUTTON_LABEL_ERROR =
	'Orbit UI: IconButton needs a `label` prop: it is the accessible name and the tooltip text.';

export interface IconButtonProps
	extends Omit<
		ButtonHTMLAttributes< HTMLButtonElement >,
		'disabled' | 'children'
	> {
	/** Lucide icon. Required. */
	icon: OrbitIcon;
	/** Required: accessible name and tooltip text ("More actions", "Close"). */
	label: string;
	variant?: 'ghost' | 'bordered' | 'danger';
	size?: 'sm' | 'md';
	/** Toggle buttons (Follow, Bold): sets `aria-pressed`. */
	pressed?: boolean;
	/** Count bubble; the count joins the name ("Notifications, 3 unread"). */
	badge?: number;
	/** `false` only inside components that already show the label; a string overrides the text. */
	tooltip?: boolean | string;
	/** Swaps the icon for a Spinner and sets `aria-busy`. */
	loading?: boolean;
	/** Rendered as `aria-disabled`; pass `disabledReason` for the tooltip. */
	disabled?: boolean;
	disabledReason?: string;
	/** Appended to `eo-icon-button`; the ref is forwarded to the `<button>`. */
	className?: string;
}

export const IconButton = forwardRef< HTMLButtonElement, IconButtonProps >(
	function IconButton(
		{
			icon: Icon,
			label,
			variant = 'ghost',
			size = 'md',
			pressed,
			badge,
			tooltip = true,
			loading = false,
			disabled = false,
			disabledReason,
			onClick,
			className,
			type = 'button',
			'aria-describedby': describedBy,
			...rest
		},
		ref
	) {
		const messages = useMessages();

		useEffect( () => {
			if ( ! label && isDevelopment() ) {
				// eslint-disable-next-line no-console
				console.error( ICON_BUTTON_LABEL_ERROR );
			}
		}, [ label ] );

		const hasBadge = typeof badge === 'number' && badge > 0;
		const name = hasBadge
			? formatMessage( messages.unreadCount, { label, count: badge } )
			: label;
		const showReason = disabled && !! disabledReason;
		let hint: string | undefined;
		if ( showReason ) {
			hint = disabledReason;
		} else if ( tooltip !== false ) {
			hint = typeof tooltip === 'string' ? tooltip : label;
		}
		const iconSize = size === 'sm' ? 14 : 16;

		const button = (
			<AriakitButton
				ref={ ref }
				type={ type }
				className={ cx(
					'eo-icon-button',
					`eo-icon-button--${ variant }`,
					`eo-icon-button--${ size }`,
					className
				) }
				aria-label={ name || undefined }
				aria-pressed={ pressed }
				aria-busy={ loading || undefined }
				aria-describedby={ describedBy }
				disabled={ disabled || loading }
				accessibleWhenDisabled
				onClick={ onClick }
				{ ...rest }
			>
				{ loading ? (
					<Spinner
						size={ size === 'sm' ? 'sm' : 'md' }
						aria-hidden="true"
					/>
				) : (
					<Icon
						{ ...iconDefaults }
						size={ iconSize }
						className="eo-icon-button__icon"
					/>
				) }
				{ hasBadge && (
					<span className="eo-icon-button__badge" aria-hidden="true">
						{ badge > 99 ? '99+' : badge }
					</span>
				) }
			</AriakitButton>
		);

		// The label is already the button's name; a disabled reason describes it.
		return (
			<Tooltip
				content={ hint }
				kind={ showReason ? 'description' : 'label' }
			>
				{ button }
			</Tooltip>
		);
	}
);
