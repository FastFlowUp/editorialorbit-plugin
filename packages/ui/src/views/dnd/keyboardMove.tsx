/**
 * Keyboard move helpers for Calendar, Board, Timeline and reorderable lists (EO-DS-009,
 * WCAG 2.1.1 and 2.5.7).
 *
 * dnd kit's `KeyboardSensor` runs the pick-up: `Space` picks up, `Space` drops, `Esc`
 * (or `Tab`) cancels, and its listeners live on the document while an item is held. Its
 * default coordinate getter moves the item by pixels; ours turns each arrow key into a
 * logical step (`left`, `down` …) that the view applies to its own model (a day, a
 * column and position), so the move is the same at any zoom, in RTL and in jsdom. The
 * view shows the target and announces it; nothing moves on screen until the drop.
 *
 * dnd kit's own announcements are switched off: views announce plain messages through
 * Orbit UI's `announce()` ("Moved to In review, position 2 of 5"). Its hidden
 * instructions and live region render in the Orbit UI portal root.
 */
import {
	DndContext,
	KeyboardCode,
	KeyboardSensor,
	PointerSensor,
	useSensor,
	useSensors,
} from '@dnd-kit/core';
import type {
	Announcements,
	DndContextProps,
	KeyboardCodes,
	KeyboardCoordinateGetter,
	KeyboardSensorProps,
	SensorInstance,
} from '@dnd-kit/core';
import { useCallback, useMemo, useRef } from 'react';
import { usePortal } from '@editorialorbit/ui';

/** A logical step of a keyboard move. */
export type MoveKey =
	| 'left'
	| 'right'
	| 'up'
	| 'down'
	| 'home'
	| 'end'
	| 'pageUp'
	| 'pageDown';

/** `event.code` → step. `Home`, `End`, `Page Up` and `Page Down` are for Calendar. */
const CODES: Record< string, MoveKey > = {
	[ KeyboardCode.Left ]: 'left',
	[ KeyboardCode.Right ]: 'right',
	[ KeyboardCode.Up ]: 'up',
	[ KeyboardCode.Down ]: 'down',
	Home: 'home',
	End: 'end',
	PageUp: 'pageUp',
	PageDown: 'pageDown',
};

/**
 * `Space` picks up and drops (`Enter` stays free to open the item); `Esc` and `Tab`
 * cancel, so focus never leaves a held item behind.
 */
export const MOVE_KEYBOARD_CODES: KeyboardCodes = {
	start: [ KeyboardCode.Space ],
	end: [ KeyboardCode.Space ],
	cancel: [ KeyboardCode.Esc, KeyboardCode.Tab ],
};

/** The parts of dnd kit's `KeyboardSensor` (6.x) a logical sensor reuses. */
interface KeyboardSensorInternals {
	handleStart: () => void;
	handleKeyDown: ( event: Event ) => void;
	handleCancel: ( event: Event ) => void;
	listeners: {
		add: ( name: string, handler: ( event: Event ) => void ) => void;
	};
	windowListeners: {
		add: ( name: string, handler: ( event: Event ) => void ) => void;
	};
}

/**
 * `KeyboardSensor` without the cancel on window resize. dnd kit drops a held item when
 * the window resizes because its pixel coordinates go stale; our moves are logical, so
 * zooming or a full-page screenshot mustn't put the item back. Switching tabs still
 * cancels.
 */
export class LogicalKeyboardSensor extends ( KeyboardSensor as unknown as new (
	props: KeyboardSensorProps
) => SensorInstance ) {
	static activators = KeyboardSensor.activators;
}
Object.defineProperty( LogicalKeyboardSensor.prototype, 'attach', {
	value( this: KeyboardSensorInternals ) {
		this.handleStart();
		this.windowListeners.add( 'visibilitychange', this.handleCancel );
		setTimeout( () => this.listeners.add( 'keydown', this.handleKeyDown ) );
	},
} );

/** Pointer drags start after 4px, so a click still opens the item. */
export const POINTER_DISTANCE = 4;

/**
 * Pointer and keyboard sensors. `onKeyboardMove` gets each arrow step while an item is
 * held with the keyboard; the latest function is always called.
 */
export function useMoveSensors(
	onKeyboardMove: ( key: MoveKey, event: KeyboardEvent ) => void
) {
	const handler = useRef( onKeyboardMove );
	handler.current = onKeyboardMove;
	const coordinateGetter = useCallback< KeyboardCoordinateGetter >(
		( event ) => {
			const key = CODES[ event.code ];
			if ( key ) {
				event.preventDefault();
				handler.current( key, event );
			}
			// No pixel movement: the view shows the logical target instead.
			return undefined;
		},
		[]
	);
	return useSensors(
		useSensor( PointerSensor, {
			activationConstraint: { distance: POINTER_DISTANCE },
		} ),
		useSensor( LogicalKeyboardSensor, {
			keyboardCodes: MOVE_KEYBOARD_CODES,
			coordinateGetter,
		} )
	);
}

const SILENT: Announcements = {
	onDragStart: () => undefined,
	onDragMove: () => undefined,
	onDragOver: () => undefined,
	onDragEnd: () => undefined,
	onDragCancel: () => undefined,
};

export interface MoveContextProps
	extends Omit< DndContextProps, 'sensors' | 'accessibility' > {
	/** Each arrow step while an item is held with the keyboard. */
	onKeyboardMove: ( key: MoveKey, event: KeyboardEvent ) => void;
	/** Hidden instructions every draggable item is described by. */
	instructions: string;
}

/**
 * `DndContext` with Orbit UI's sensors, silent dnd kit announcements and the portal
 * root as the container of its hidden text.
 */
export function MoveContext( {
	onKeyboardMove,
	instructions,
	children,
	...rest
}: MoveContextProps ) {
	const sensors = useMoveSensors( onKeyboardMove );
	const portal = usePortal();
	const accessibility = useMemo(
		() => ( {
			announcements: SILENT,
			screenReaderInstructions: { draggable: instructions },
			container: portal ?? undefined,
		} ),
		[ instructions, portal ]
	);
	return (
		<DndContext
			sensors={ sensors }
			accessibility={ accessibility }
			{ ...rest }
		>
			{ children }
		</DndContext>
	);
}

/** True when a drag was started from the keyboard. */
export const isKeyboardStart = ( event: { activatorEvent: Event | null } ) =>
	typeof KeyboardEvent !== 'undefined' &&
	event.activatorEvent instanceof KeyboardEvent;

/**
 * Mirrors left and right in RTL, so arrows follow the visual direction (EO-DS-003).
 */
export const visualKey = ( key: MoveKey, rtl: boolean ): MoveKey => {
	if ( ! rtl ) {
		return key;
	}
	if ( key === 'left' ) {
		return 'right';
	}
	return key === 'right' ? 'left' : key;
};
