/**
 * DatePicker (components/date-picker.md): a date, a date and time, or a range, always
 * in the site's time zone through the provider's `dateAdapter` (values are
 * `YYYY-MM-DD` or `YYYY-MM-DDTHH:mm` wall-clock strings, never browser-local `Date`s).
 *
 * The trigger opens a Popover (`role="dialog"` named by the month) with a `role="grid"`
 * of days: arrows move a day or a week (mirrored in RTL), `Page Up`/`Page Down` a month
 * (`Shift`: a year), `Home`/`End` the week's ends, `T` today, `Enter` chooses (range:
 * start, then end); `Esc` closes and focus returns to the trigger (EO-DS-004,
 * TC-DS-004g). Days outside `min`/`max` stay focusable and say "unavailable".
 *
 * Ships in the lazy `@editorialorbit/ui/date` chunk (R81 follow-up).
 */
import {
	forwardRef,
	useEffect,
	useId,
	useLayoutEffect,
	useMemo,
	useRef,
	useState,
} from 'react';
import type { ButtonHTMLAttributes, KeyboardEvent, RefObject } from 'react';
import { cx } from '../../internal/cx';
import { useHostDir } from '../../internal/useHostDir';
import { useControllableState } from '../../internal/useControllableState';
// The lazy `date` chunk takes the core from the page's one copy (R81).
import {
	IconButton,
	IconCalendar,
	IconChevronLeft,
	IconChevronRight,
	IconClock,
	Input,
	Popover,
	formatMessage,
	iconDefaults,
	useDateAdapter,
	useMessages,
} from '@editorialorbit/ui';
import {
	addDays,
	addMonths,
	formatValue,
	formatYmd,
	isYmd,
	monthGrid,
	parseTime,
	sameMonth,
	startOfMonth,
	startOfWeek,
} from './dates';
import './DatePicker.css';

export interface DateRange {
	start: string;
	end: string;
}

export type DatePickerValue = string | DateRange | null;

export interface DatePickerPreset {
	label: string;
	value: DateRange;
}

export interface DatePickerProps
	extends Omit<
		ButtonHTMLAttributes< HTMLButtonElement >,
		'value' | 'defaultValue' | 'onChange' | 'children'
	> {
	/** `YYYY-MM-DD`, `YYYY-MM-DDTHH:mm` (site time zone) or `{ start; end }`. */
	value?: DatePickerValue;
	defaultValue?: DatePickerValue;
	/** `null` after Clear. */
	onChange?: ( value: DatePickerValue ) => void;
	mode?: 'date' | 'datetime' | 'range';
	/** `YYYY-MM-DD`: earlier days are unavailable. */
	min?: string;
	max?: string;
	/** Range only; defaults to Last 7 days, Last 28 days, This month. */
	presets?: DatePickerPreset[];
	clearable?: boolean;
	/** 0 = Sunday; defaults to the site's `start_of_week` from the adapter. */
	weekStartsOn?: number;
	/** The grid without a trigger (quick create, Move to…). */
	inline?: boolean;
	invalid?: boolean;
	disabled?: boolean;
	size?: 'sm' | 'md';
	/** Appended to `eo-date-picker`; the ref is forwarded to the trigger. */
	className?: string;
}

const DEFAULT_TIME = '09:00';

interface GridProps {
	focused: string;
	setFocused: ( day: string ) => void;
	selected: string | null;
	range: DateRange | null;
	pendingStart: string | null;
	min?: string;
	max?: string;
	weekStartsOn: number;
	today: string;
	rtl: boolean;
	onChoose: ( day: string ) => void;
	focusRef: RefObject< HTMLTableCellElement >;
}

function CalendarGrid( {
	focused,
	setFocused,
	selected,
	range,
	pendingStart,
	min,
	max,
	weekStartsOn,
	today,
	rtl,
	onChoose,
	focusRef,
}: GridProps ) {
	const adapter = useDateAdapter();
	const messages = useMessages();
	const locale = adapter.locale;
	const weeks = useMemo(
		() => monthGrid( focused, weekStartsOn ),
		[ focused, weekStartsOn ]
	);
	const moved = useRef( false );
	useEffect( () => {
		if ( moved.current ) {
			moved.current = false;
			focusRef.current?.focus();
		}
	}, [ focused, focusRef ] );

	const unavailable = ( day: string ) =>
		( !! min && day < min ) || ( !! max && day > max );

	const move = ( next: string ) => {
		moved.current = true;
		setFocused( next );
	};

	const onKeyDown = ( event: KeyboardEvent< HTMLTableElement > ) => {
		const forward = rtl ? -1 : 1;
		let next: string | undefined;
		switch ( event.key ) {
			case 'ArrowRight':
				next = addDays( focused, forward );
				break;
			case 'ArrowLeft':
				next = addDays( focused, -forward );
				break;
			case 'ArrowDown':
				next = addDays( focused, 7 );
				break;
			case 'ArrowUp':
				next = addDays( focused, -7 );
				break;
			case 'PageDown':
				next = addMonths( focused, event.shiftKey ? 12 : 1 );
				break;
			case 'PageUp':
				next = addMonths( focused, event.shiftKey ? -12 : -1 );
				break;
			case 'Home':
				next = startOfWeek( focused, weekStartsOn );
				break;
			case 'End':
				next = addDays( startOfWeek( focused, weekStartsOn ), 6 );
				break;
			case 't':
			case 'T':
				next = today;
				break;
			case 'Enter':
			case ' ':
				event.preventDefault();
				if ( ! unavailable( focused ) ) {
					onChoose( focused );
				}
				return;
			default:
				return;
		}
		event.preventDefault();
		move( next );
	};

	const end = range?.end ?? ( pendingStart ? focused : null );
	const start = range?.start ?? pendingStart;
	const [ low, high ] = start && end ? [ start, end ].sort() : [ null, null ];

	return (
		<table
			role="grid"
			className="eo-date-picker__grid"
			onKeyDown={ onKeyDown }
		>
			<thead>
				<tr>
					{ weeks[ 0 ].map( ( day ) => (
						<th
							key={ day }
							scope="col"
							abbr={ formatYmd( day, locale, {
								weekday: 'long',
							} ) }
							className="eo-date-picker__weekday"
						>
							{ formatYmd( day, locale, { weekday: 'short' } ) }
						</th>
					) ) }
				</tr>
			</thead>
			<tbody>
				{ weeks.map( ( week ) => (
					<tr key={ week[ 0 ] }>
						{ week.map( ( day ) => {
							const isFocused = day === focused;
							const off = unavailable( day );
							const isSelected =
								day === selected ||
								day === start ||
								day === range?.end;
							const between =
								!! low && !! high && day > low && day < high;
							const label = formatYmd( day, locale, {
								weekday: 'long',
								day: 'numeric',
								month: 'long',
								year: 'numeric',
							} );
							return (
								<td
									key={ day }
									ref={ isFocused ? focusRef : undefined }
									role="gridcell"
									tabIndex={ isFocused ? 0 : -1 }
									aria-selected={ isSelected }
									aria-disabled={ off || undefined }
									aria-current={
										day === today ? 'date' : undefined
									}
									aria-label={
										off
											? `${ label }, ${ messages.dateUnavailable }`
											: label
									}
									data-outside={
										sameMonth( day, focused )
											? undefined
											: ''
									}
									data-between={ between ? '' : undefined }
									className="eo-date-picker__day"
									onClick={ () => {
										setFocused( day );
										if ( ! off ) {
											onChoose( day );
										}
									} }
								>
									{ Number( day.slice( 8, 10 ) ) }
								</td>
							);
						} ) }
					</tr>
				) ) }
			</tbody>
		</table>
	);
}

export const DatePicker = forwardRef< HTMLButtonElement, DatePickerProps >(
	function DatePicker(
		{
			value,
			defaultValue,
			onChange,
			mode = 'date',
			min,
			max,
			presets,
			clearable = true,
			weekStartsOn,
			inline = false,
			invalid = false,
			disabled = false,
			size = 'md',
			className,
			onKeyDown,
			...rest
		},
		ref
	) {
		const adapter = useDateAdapter();
		const messages = useMessages();
		const { hostRef, dir } = useHostDir();
		const rtl = dir === 'rtl';
		const weekStart = weekStartsOn ?? adapter.weekStartsOn;
		const today = adapter.today();
		const [ current, setCurrent ] = useControllableState< DatePickerValue >(
			value,
			defaultValue ?? null
		);
		const range = current && typeof current === 'object' ? current : null;
		const single = typeof current === 'string' ? current : null;
		const anchor = ( single ?? range?.start ?? today ).slice( 0, 10 );

		const [ open, setOpen ] = useState( false );
		const [ focused, setFocused ] = useState( anchor );
		const [ pendingStart, setPendingStart ] = useState< string | null >(
			null
		);
		const [ timeText, setTimeText ] = useState(
			single?.slice( 11, 16 ) || DEFAULT_TIME
		);
		const [ timeError, setTimeError ] = useState( false );
		const focusRef = useRef< HTMLTableCellElement | null >( null );
		const timeId = useId();
		const valueId = useId();

		// Opening focuses the selected day (or today).
		useLayoutEffect( () => {
			if ( open ) {
				setFocused( anchor );
				setPendingStart( null );
				setTimeText( single?.slice( 11, 16 ) || DEFAULT_TIME );
				setTimeError( false );
			}
			// Only when it opens.
			// eslint-disable-next-line react-hooks/exhaustive-deps
		}, [ open ] );

		const commit = ( next: DatePickerValue ) => {
			setCurrent( next );
			onChange?.( next );
		};

		const choose = ( day: string ) => {
			if ( mode === 'range' ) {
				if ( ! pendingStart ) {
					setPendingStart( day );
					return;
				}
				const [ start, end ] = [ pendingStart, day ].sort();
				setPendingStart( null );
				commit( { start, end } );
				setOpen( false );
				return;
			}
			if ( mode === 'datetime' ) {
				commit( `${ day }T${ parseTime( timeText ) ?? DEFAULT_TIME }` );
				return;
			}
			commit( day );
			setOpen( false );
		};

		const applyTime = () => {
			const time = parseTime( timeText );
			if ( ! time ) {
				setTimeError( true );
				return;
			}
			setTimeError( false );
			setTimeText( time );
			commit( `${ ( single ?? focused ).slice( 0, 10 ) }T${ time }` );
		};

		const monthLabel = formatYmd( focused, adapter.locale, {
			month: 'long',
			year: 'numeric',
		} );

		const defaultPresets = useMemo< DatePickerPreset[] >(
			() => [
				{
					label: messages.presetLast7Days,
					value: { start: addDays( today, -6 ), end: today },
				},
				{
					label: messages.presetLast28Days,
					value: { start: addDays( today, -27 ), end: today },
				},
				{
					label: messages.presetThisMonth,
					value: { start: startOfMonth( today ), end: today },
				},
			],
			[ today, messages ]
		);

		const zone = adapter.timeZone.split( '/' ).pop()?.replace( /_/g, ' ' );

		const panel = (
			<div
				className={ cx(
					'eo-date-picker__panel',
					mode === 'range' && 'eo-date-picker__panel--range'
				) }
			>
				{ mode === 'range' && (
					<ul className="eo-date-picker__presets">
						{ ( presets ?? defaultPresets ).map( ( preset ) => (
							<li key={ preset.label }>
								<button
									type="button"
									className="eo-date-picker__preset"
									aria-pressed={
										range?.start === preset.value.start &&
										range?.end === preset.value.end
									}
									onClick={ () => {
										commit( preset.value );
										setOpen( false );
									} }
								>
									{ preset.label }
								</button>
							</li>
						) ) }
						<li>
							<button
								type="button"
								className="eo-date-picker__preset"
								onClick={ () => focusRef.current?.focus() }
							>
								{ messages.presetCustom }
							</button>
						</li>
					</ul>
				) }
				<div className="eo-date-picker__calendar">
					<div className="eo-date-picker__header">
						<IconButton
							icon={ rtl ? IconChevronRight : IconChevronLeft }
							label={ messages.previousMonth }
							size="sm"
							tooltip={ false }
							onClick={ () =>
								setFocused( addMonths( focused, -1 ) )
							}
						/>
						<span
							className="eo-date-picker__month"
							aria-live="polite"
						>
							{ monthLabel }
						</span>
						<IconButton
							icon={ rtl ? IconChevronLeft : IconChevronRight }
							label={ messages.nextMonth }
							size="sm"
							tooltip={ false }
							onClick={ () =>
								setFocused( addMonths( focused, 1 ) )
							}
						/>
					</div>
					<CalendarGrid
						focused={ focused }
						setFocused={ setFocused }
						selected={ single ? single.slice( 0, 10 ) : null }
						range={ pendingStart ? null : range }
						pendingStart={ pendingStart }
						min={ min }
						max={ max }
						weekStartsOn={ weekStart }
						today={ today }
						rtl={ rtl }
						onChoose={ choose }
						focusRef={ focusRef }
					/>
					{ mode === 'datetime' && (
						<div className="eo-date-picker__time">
							<label
								className="eo-date-picker__time-label"
								htmlFor={ `${ timeId }time` }
							>
								{ messages.time }
							</label>
							<Input
								id={ `${ timeId }time` }
								size="sm"
								width="auto"
								value={ timeText }
								invalid={ timeError }
								aria-describedby={
									timeError
										? `${ timeId }time-error`
										: undefined
								}
								prefix={
									<IconClock
										{ ...iconDefaults }
										size={ 14 }
									/>
								}
								onChange={ ( text ) => setTimeText( text ) }
								onBlur={ applyTime }
								onKeyDown={ ( event ) => {
									if ( event.key === 'Enter' ) {
										event.preventDefault();
										applyTime();
									}
								} }
							/>
							{ timeError && (
								<span
									id={ `${ timeId }time-error` }
									className="eo-date-picker__error"
								>
									{ messages.invalidTime }
								</span>
							) }
						</div>
					) }
					<div className="eo-date-picker__footer">
						<button
							type="button"
							className="eo-date-picker__link"
							onClick={ () => {
								setFocused( today );
								if ( mode !== 'range' ) {
									choose( today );
								}
							} }
						>
							{ messages.today }
						</button>
						{ clearable && (
							<button
								type="button"
								className="eo-date-picker__link"
								onClick={ () => {
									commit( null );
									setOpen( false );
								} }
							>
								{ messages.clear }
							</button>
						) }
					</div>
					{ mode === 'datetime' && (
						<p className="eo-date-picker__zone">
							{ formatMessage( messages.siteTimeZone, {
								zone: zone ?? adapter.timeZone,
							} ) }
						</p>
					) }
				</div>
			</div>
		);

		if ( inline ) {
			return (
				<div
					className={ cx(
						'eo-date-picker',
						'eo-date-picker--inline',
						className
					) }
					role="group"
					aria-label={ monthLabel }
				>
					<span ref={ hostRef } hidden />
					{ panel }
				</div>
			);
		}

		let text = messages.noDate;
		if ( range ) {
			text = `${ formatValue(
				range.start,
				adapter,
				false
			) } – ${ formatValue( range.end, adapter, false ) }`;
		} else if ( single && isYmd( single ) ) {
			text = formatValue( single, adapter, mode === 'datetime' );
		}
		// A button can't carry `aria-invalid`: FormField's error reaches it through
		// `aria-describedby`; the danger border comes from `data-invalid`.
		const { 'aria-invalid': fieldInvalid, ...buttonProps } = rest;
		const showInvalid = !! fieldInvalid || invalid;
		// The name says the field and then the value the button shows, so the
		// visible words are part of it (WCAG 2.5.3 label in name).
		const labelledBy = buttonProps[ 'aria-labelledby' ];
		if ( labelledBy ) {
			buttonProps[ 'aria-labelledby' ] = `${ labelledBy } ${ valueId }`;
		}

		return (
			<>
				<span ref={ hostRef } hidden />
				<Popover
					open={ open }
					onOpenChange={ setOpen }
					aria-label={ monthLabel }
					size="sm"
					placement="bottom-start"
					initialFocus={ focusRef }
					className={ cx(
						'eo-date-picker__popover',
						mode === 'range' && 'eo-date-picker__popover--range'
					) }
					trigger={
						<button
							ref={ ref }
							type="button"
							disabled={ disabled }
							className={ cx(
								'eo-date-picker',
								`eo-date-picker--${ size }`,
								! current && 'eo-date-picker--empty',
								className
							) }
							onKeyDown={ ( event ) => {
								onKeyDown?.( event );
								if ( event.key === 'ArrowDown' && ! open ) {
									event.preventDefault();
									setOpen( true );
								}
							} }
							{ ...buttonProps }
							data-invalid={ showInvalid ? '' : undefined }
						>
							<IconCalendar
								{ ...iconDefaults }
								className="eo-date-picker__icon"
							/>
							<span
								id={ valueId }
								className="eo-date-picker__value"
							>
								{ text }
							</span>
						</button>
					}
				>
					{ panel }
				</Popover>
			</>
		);
	}
);
