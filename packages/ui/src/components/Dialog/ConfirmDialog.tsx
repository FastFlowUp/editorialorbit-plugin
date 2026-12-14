/**
 * ConfirmDialog and the reason dialog (dialog.md "Variants and sizes").
 *
 * The title is a question naming the thing; the buttons are "Cancel" and the named
 * action, red when destructive. With `reason`, a required Textarea (10–5,000
 * characters by default) comes first: the action stays `aria-disabled` until the
 * reason is long enough, and pressing it explains why on the field.
 *
 * `ConfirmHost` shows the confirms raised with `useConfirm()`; OrbitRoot and `mount()`
 * render one per root.
 */
import {
	forwardRef,
	useEffect,
	useRef,
	useState,
	useSyncExternalStore,
} from 'react';
import type { ReactNode } from 'react';
import { useOrbit } from '../../provider/OrbitProvider';
import { formatMessage } from '../../provider/messages';
import { FormField } from '../FormField';
import { Textarea } from '../../primitives/Textarea';
import { DialogFrame } from './Dialog';
import type { DialogPrimaryAction, DialogProps } from './Dialog';

export interface ConfirmReason {
	/** "Why are you publishing without approval?" */
	label: string;
	help?: ReactNode;
	/** Default 10. */
	minLength?: number;
	/** Default 5,000. */
	maxLength?: number;
}

export interface ConfirmDialogProps
	extends Omit< DialogProps, 'primaryAction' > {
	primaryAction: Omit< DialogPrimaryAction, 'onAction' > & {
		/** Gets the trimmed reason when `reason` is set. */
		onAction: ( reason: string ) => Promise< void > | void;
	};
	/** Makes it a reason dialog with a required Textarea. */
	reason?: ConfirmReason;
}

export const ConfirmDialog = forwardRef< HTMLDivElement, ConfirmDialogProps >(
	function ConfirmDialog(
		{ primaryAction, reason, children, open, size, ...rest },
		ref
	) {
		const { messages } = useOrbit();
		const [ text, setText ] = useState( '' );
		const [ showError, setShowError ] = useState( false );
		const fieldRef = useRef< HTMLTextAreaElement | null >( null );

		useEffect( () => {
			if ( open ) {
				setText( '' );
				setShowError( false );
			}
		}, [ open ] );

		const min = reason?.minLength ?? 10;
		const max = reason?.maxLength ?? 5000;
		const trimmed = text.trim();
		const tooShort =
			reason && trimmed.length < min
				? formatMessage( messages.reasonTooShort, { count: min } )
				: undefined;
		const disabledReason = primaryAction.disabledReason ?? tooShort;

		return (
			<DialogFrame
				ref={ ref }
				open={ open }
				size={ size }
				{ ...rest }
				primaryAction={ {
					...primaryAction,
					disabledReason,
					onAction: () => primaryAction.onAction( trimmed ),
				} }
				onBlockedPress={
					reason && tooShort && ! primaryAction.disabledReason
						? () => {
								setShowError( true );
								fieldRef.current?.focus();
						  }
						: undefined
				}
			>
				{ children }
				{ reason && (
					<FormField
						label={ reason.label }
						help={ reason.help }
						required
						error={ showError ? tooShort : undefined }
						counter={ { value: trimmed.length, max } }
					>
						<Textarea
							ref={ fieldRef }
							value={ text }
							onChange={ ( value ) => {
								setText( value );
								if ( showError && value.trim().length >= min ) {
									setShowError( false );
								}
							} }
							maxLength={ max }
							rows={ 4 }
						/>
					</FormField>
				) }
			</DialogFrame>
		);
	}
);

/** Shows the confirm raised by `useConfirm()`. One per root. */
export function ConfirmHost() {
	const { confirms } = useOrbit();
	const request = useSyncExternalStore(
		confirms.subscribe,
		confirms.getCurrent,
		confirms.getCurrent
	);
	useEffect( () => confirms.attachHost(), [ confirms ] );

	const [ last, setLast ] = useState( request );
	useEffect( () => {
		if ( request ) {
			setLast( request );
		}
	}, [ request ] );
	const shown = request ?? last;
	if ( ! shown ) {
		return null;
	}
	const { options } = shown;
	return (
		<ConfirmDialog
			open={ request !== null }
			onOpenChange={ ( next ) => {
				if ( ! next ) {
					shown.resolve( false );
				}
			} }
			title={ options.title }
			description={ options.description }
			cancelLabel={ options.cancelLabel }
			size={ options.size }
			primaryAction={ {
				label: options.confirmLabel,
				tone: options.tone,
				onAction: () => shown.resolve( true ),
			} }
		/>
	);
}
