/**
 * Unsaved-changes guard shared by Dialog and Drawer (overlays.md "Esc", principles §3,
 * EO-DS-005, TC-DS-005b).
 *
 * The overlay counts as edited after any `input` or `change` event inside it since it
 * opened; a `submit` makes it clean again. While edited, Esc, the close button and the
 * scrim ask "Discard changes?" inline, with "Keep editing" (focused) and "Discard".
 */
import { useCallback, useEffect, useId, useRef, useState } from 'react';
import { useMessages } from '../provider/OrbitProvider';
import { Button } from '../primitives/Button';
import './DiscardGuard.css';

export function useDiscardGuard( open: boolean ) {
	const [ asking, setAsking ] = useState( false );
	const dirty = useRef( false );

	useEffect( () => {
		dirty.current = false;
		setAsking( false );
	}, [ open ] );

	const markDirty = useCallback( () => {
		dirty.current = true;
	}, [] );
	const markClean = useCallback( () => {
		dirty.current = false;
	}, [] );

	return {
		asking,
		isDirty: () => dirty.current,
		/** Returns true when the overlay may close now; otherwise asks first. */
		requestClose: () => {
			if ( dirty.current ) {
				setAsking( true );
				return false;
			}
			return true;
		},
		cancelAsk: () => setAsking( false ),
		surfaceProps: {
			onInput: markDirty,
			onChange: markDirty,
			onSubmit: markClean,
		},
	};
}

export function DiscardPrompt( {
	onKeep,
	onDiscard,
}: {
	onKeep: () => void;
	onDiscard: () => void;
} ) {
	const messages = useMessages();
	const textId = useId();
	const keep = useRef< HTMLButtonElement | null >( null );

	useEffect( () => {
		keep.current?.focus();
	}, [] );

	return (
		<div className="eo-discard" role="group" aria-labelledby={ textId }>
			<p className="eo-discard__text" id={ textId }>
				{ messages.discardChanges }
			</p>
			<div className="eo-discard__actions">
				<Button ref={ keep } size="sm" onClick={ onKeep }>
					{ messages.keepEditing }
				</Button>
				<Button size="sm" variant="danger" onClick={ onDiscard }>
					{ messages.discard }
				</Button>
			</div>
		</div>
	);
}
