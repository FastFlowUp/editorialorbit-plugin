/**
 * ColorPicker (components/color-picker.md): pick a campaign or status colour from the
 * palette, or (where allowed) type a hex colour, with a preview of the real chip and its
 * text contrast.
 *
 * The swatches are a `role="radiogroup"` (Ariakit) with one roving tab stop; arrows move
 * and select (mirrored in RTL); each swatch is named by its colour name, never by hex
 * alone. An invalid hex keeps the previous colour. `readableTextOn()` picks white or ink
 * for text on a colour, whichever reaches 4.5:1 (EO-DS-004, EO-DS-008).
 */
import {
	Radio as AriakitRadio,
	RadioGroup as AriakitRadioGroup,
	RadioProvider,
} from '@ariakit/react';
import { forwardRef, useEffect, useId, useRef, useState } from 'react';
import type { HTMLAttributes, KeyboardEvent } from 'react';
import {
	contrastRatio,
	customStatusColors,
	parseHex,
	toHex,
} from '../../internal/color';
import { cx } from '../../internal/cx';
import { useHostDir } from '../../internal/useHostDir';
import { useControllableState } from '../../internal/useControllableState';
import { IconCheck, iconDefaults } from '../../icons';
import { useMessages } from '../../provider/OrbitProvider';
import type { OrbitMessages } from '../../provider/messages';
import { formatMessage } from '../../provider/messages';
import { Input } from '../../primitives/Input';
import { campaignColors, tokens } from '../../tokens';
import { Popover } from '../Popover';
import { Tooltip } from '../Tooltip';
import './ColorPicker.css';

const WHITE = '#FFFFFF';
const DEFAULT_COLOR = '#6D3FD6';

/**
 * White or ink (`--eo-color-ink`) for text on `hex`, whichever passes 4.5:1 (white
 * first); if neither does, the one with more contrast.
 */
export function readableTextOn( hex: string ): string {
	const ink = tokens.color.ink;
	const onWhite = contrastRatio( WHITE, hex );
	if ( onWhite >= 4.5 ) {
		return WHITE;
	}
	return contrastRatio( ink, hex ) >= onWhite ? ink : WHITE;
}

export interface ColorPickerSwatch {
	name: string;
	hex: string;
}

export interface ColorPickerProps
	extends Omit<
		HTMLAttributes< HTMLDivElement >,
		'onChange' | 'defaultValue' | 'children'
	> {
	/** Hex. */
	value?: string;
	defaultValue?: string;
	onChange?: ( hex: string ) => void;
	/** Defaults to the campaign palette from tokens. */
	palette?: ColorPickerSwatch[];
	/** Adds the hex field (custom statuses, Branding). */
	allowCustom?: boolean;
	variant?: 'palette' | 'palette-custom' | 'compact';
	/** Text of the preview chip ("Launch week"); no preview without it. */
	previewLabel?: string;
	/** Appended to `eo-color-picker`; the ref is forwarded to the root. */
	className?: string;
}

const NAME_KEYS: Record< string, keyof OrbitMessages > = {
	violet: 'colorViolet',
	blue: 'colorBlue',
	sky: 'colorSky',
	rose: 'colorRose',
	red: 'colorRed',
	green: 'colorGreen',
	amber: 'colorAmber',
	slate: 'colorSlate',
};

const same = ( a?: string, b?: string ) =>
	!! a && !! b && a.toUpperCase() === b.toUpperCase();

const MOVE_KEYS = [
	'ArrowLeft',
	'ArrowRight',
	'ArrowUp',
	'ArrowDown',
	'Home',
	'End',
];

interface BodyProps {
	current: string;
	select: ( hex: string ) => void;
	swatches: ColorPickerSwatch[];
	custom: boolean;
	previewLabel?: string;
	groupProps: HTMLAttributes< HTMLDivElement >;
}

function PickerBody( {
	current,
	select,
	swatches,
	custom,
	previewLabel,
	groupProps,
}: BodyProps ) {
	const messages = useMessages();
	const { hostRef, dir } = useHostDir();
	const hexId = useId();
	const [ text, setText ] = useState( current );
	const [ error, setError ] = useState( false );
	useEffect( () => setText( current ), [ current ] );
	const keyboardMove = useRef( false );
	const checked = swatches.find( ( swatch ) => same( swatch.hex, current ) );

	const applyHex = () => {
		const rgb = parseHex( text );
		if ( ! rgb || ! /^#?[0-9a-f]{6}$/i.test( text.trim() ) ) {
			setError( true );
			return;
		}
		setError( false );
		select( toHex( rgb ) );
	};

	const colors = customStatusColors( current );
	const ratio = colors ? contrastRatio( colors.text, colors.bg ) : 1;
	const whiteFails = contrastRatio( WHITE, current ) < 4.5;

	return (
		<div className="eo-color-picker__body">
			<span ref={ hostRef } hidden />
			<RadioProvider
				value={ checked?.hex ?? null }
				setValue={ ( next ) => {
					if ( typeof next === 'string' ) {
						select( next );
					}
				} }
				rtl={ dir === 'rtl' }
				orientation="horizontal"
			>
				<AriakitRadioGroup
					className="eo-color-picker__swatches"
					onKeyDown={ ( event: KeyboardEvent< HTMLDivElement > ) => {
						keyboardMove.current = MOVE_KEYS.includes( event.key );
					} }
					{ ...groupProps }
				>
					{ swatches.map( ( swatch ) => (
						<Tooltip key={ swatch.hex } content={ swatch.name }>
							<AriakitRadio
								value={ swatch.hex }
								render={ <button type="button" /> }
								aria-label={ swatch.name }
								className="eo-color-picker__swatch"
								style={ { background: swatch.hex } }
								onFocus={ () => {
									if ( keyboardMove.current ) {
										keyboardMove.current = false;
										select( swatch.hex );
									}
								} }
							>
								{ same( swatch.hex, current ) && (
									<IconCheck
										{ ...iconDefaults }
										size={ 14 }
										strokeWidth={ 2.5 }
										color={ readableTextOn( swatch.hex ) }
									/>
								) }
							</AriakitRadio>
						</Tooltip>
					) ) }
				</AriakitRadioGroup>
			</RadioProvider>
			{ checked && (
				<span className="eo-color-picker__name" aria-hidden="true">
					{ checked.name }
				</span>
			) }
			{ custom && (
				<div className="eo-color-picker__custom">
					<label
						htmlFor={ hexId }
						className="eo-color-picker__hex-label"
					>
						{ messages.customColor }
					</label>
					<Input
						id={ hexId }
						variant="mono"
						size="sm"
						maxLength={ 7 }
						value={ text }
						invalid={ error }
						aria-describedby={
							error ? `${ hexId }-error` : undefined
						}
						prefix={
							<span
								className="eo-color-picker__hex-dot"
								style={ { background: current } }
								aria-hidden="true"
							/>
						}
						onChange={ ( next ) => {
							setText( next );
							const rgb = /^#?[0-9a-f]{6}$/i.test( next.trim() )
								? parseHex( next )
								: undefined;
							if ( rgb ) {
								setError( false );
								select( toHex( rgb ) );
							}
						} }
						onBlur={ applyHex }
						onKeyDown={ ( event ) => {
							if ( event.key === 'Enter' ) {
								event.preventDefault();
								applyHex();
							}
						} }
					/>
					{ error && (
						<span
							id={ `${ hexId }-error` }
							className="eo-color-picker__error"
						>
							{ messages.hexInvalid }
						</span>
					) }
				</div>
			) }
			{ previewLabel && colors && (
				<div className="eo-color-picker__preview">
					<span
						className="eo-color-picker__chip"
						style={ { background: colors.bg, color: colors.text } }
					>
						<span
							className="eo-color-picker__chip-dot"
							style={ { background: colors.dot } }
							aria-hidden="true"
						/>
						{ previewLabel }
					</span>
					<span className="eo-color-picker__contrast">
						{ formatMessage( messages.contrastResult, {
							ratio: ratio.toFixed( 1 ),
						} ) }
					</span>
					{ custom && whiteFails && (
						<span className="eo-color-picker__warning">
							{ messages.contrastWarning }
						</span>
					) }
				</div>
			) }
		</div>
	);
}

export const ColorPicker = forwardRef< HTMLDivElement, ColorPickerProps >(
	function ColorPicker(
		{
			value,
			defaultValue,
			onChange,
			palette,
			allowCustom = false,
			variant = 'palette',
			previewLabel,
			className,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const [ current, setCurrent ] = useControllableState< string >(
			value,
			defaultValue ?? DEFAULT_COLOR
		);
		const swatches =
			palette ??
			campaignColors.map( ( color ) => ( {
				name: messages[ NAME_KEYS[ color.name ] ],
				hex: color.value,
			} ) );
		const select = ( hex: string ) => {
			if ( same( hex, current ) ) {
				return;
			}
			setCurrent( hex );
			onChange?.( hex );
		};
		const custom = allowCustom || variant === 'palette-custom';
		const name =
			swatches.find( ( swatch ) => same( swatch.hex, current ) )?.name ??
			current;

		if ( variant === 'compact' ) {
			const { id, ...groupProps } = rest;
			return (
				<div
					ref={ ref }
					className={ cx(
						'eo-color-picker',
						'eo-color-picker--compact',
						className
					) }
				>
					<Popover
						size="sm"
						aria-label={ formatMessage( messages.colorValue, {
							name,
						} ) }
						trigger={
							<button
								type="button"
								id={ id }
								className="eo-color-picker__trigger"
								aria-label={ formatMessage(
									messages.colorValue,
									{ name }
								) }
							>
								<span
									className="eo-color-picker__trigger-dot"
									style={ { background: current } }
								/>
							</button>
						}
					>
						<PickerBody
							current={ current }
							select={ select }
							swatches={ swatches }
							custom={ custom }
							previewLabel={ previewLabel }
							groupProps={ {
								'aria-label': formatMessage(
									messages.colorValue,
									{ name }
								),
								...groupProps,
							} }
						/>
					</Popover>
				</div>
			);
		}

		return (
			<div
				ref={ ref }
				className={ cx(
					'eo-color-picker',
					`eo-color-picker--${ variant }`,
					className
				) }
			>
				<PickerBody
					current={ current }
					select={ select }
					swatches={ swatches }
					custom={ custom }
					previewLabel={ previewLabel }
					groupProps={ rest }
				/>
			</div>
		);
	}
);
