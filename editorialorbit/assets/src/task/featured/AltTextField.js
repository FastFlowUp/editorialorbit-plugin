/**
 * The required **Alt text** field (EO-WF-039): 1–250 characters, a counter that turns amber
 * above 125 ("Screen readers read about 125 characters comfortably") and the error when
 * it's empty. Used in the Selected panel of Choose featured image and in Details.
 */
import { forwardRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { FormField, Input } from '@editorialorbit/ui';
import { ALT_MAX, altState } from './model';

/**
 * @param {Object}   props
 * @param {string}   props.value      Alt text.
 * @param {Function} props.onChange   `( value ) => void`.
 * @param {Function} [props.onBlur]   Leaving the field.
 * @param {Function} [props.onEnter]  Enter pressed.
 * @param {string}   [props.error]    Error to show (the caller decides when).
 * @param {boolean}  [props.readOnly] Read-only.
 * @param {string}   [props.id]       Input id.
 * @param {Object}   ref              Input ref.
 */
export const AltTextField = forwardRef( function AltTextField(
	{ value, onChange, onBlur, onEnter, error, readOnly = false, id },
	ref
) {
	const { count, amber } = altState( value );
	return (
		<FormField
			className="eo-featured__alt"
			label={ __( 'Alt text', 'editorialorbit' ) }
			required={ ! readOnly }
			error={ error || undefined }
			help={
				readOnly ? undefined : (
					<span
						className="eo-featured__counter"
						data-level={ amber ? 'warn' : undefined }
					>
						{ sprintf(
							/* translators: 1: characters typed, 2: the limit. */
							__( '%1$d / %2$d', 'editorialorbit' ),
							count,
							ALT_MAX
						) }
						{ amber &&
							` · ${ __(
								'Screen readers read about 125 characters comfortably',
								'editorialorbit'
							) }` }
					</span>
				)
			}
		>
			<Input
				ref={ ref }
				id={ id }
				width="full"
				value={ value }
				maxLength={ ALT_MAX }
				readOnly={ readOnly }
				aria-required={ readOnly ? undefined : true }
				onChange={ ( next ) => onChange?.( next ) }
				onBlur={ onBlur }
				onKeyDown={ ( event ) => {
					if ( event.key === 'Enter' && onEnter ) {
						event.preventDefault();
						onEnter();
					}
				} }
			/>
		</FormField>
	);
} );
