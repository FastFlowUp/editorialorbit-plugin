/**
 * Settings › General › Advanced: **Starting list of instances** (EO-CORE-020, SCR-SET-01):
 * name, address and environment rows that everyone sees under "Your list" in the account
 * menu (`eorb_settings_general.instances`, at most 20). People can add to it, not remove.
 * Saved with the rest of the tab by the shell's save bar.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	IconButton,
	IconClose,
	Input,
	Select,
} from '@editorialorbit/ui';
import {
	environmentOptions,
	MAX_INSTANCES,
	NAME_MAX,
	rowErrors,
} from '../../instances/model';

/**
 * The rows editor.
 *
 * @param {Object}   props          Props.
 * @param {Array}    props.value    Rows `{name, url, environment}`.
 * @param {Function} props.onChange `( rows ) => void`.
 * @return {Element} Editor.
 */
export function StartingInstances( { value, onChange } ) {
	const rows = Array.isArray( value ) ? value : [];
	const update = ( index, key, text ) =>
		onChange(
			rows.map( ( row, i ) =>
				i === index ? { ...row, [ key ]: text } : row
			)
		);

	return (
		<div className="eo-general__instances">
			{ rows.map( ( row, index ) => {
				const errors =
					row.name || row.url !== 'https://' ? rowErrors( row ) : {};
				return (
					<div className="eo-general__instance" key={ index }>
						<Input
							aria-label={ __( 'Name', 'editorialorbit' ) }
							value={ row.name || '' }
							maxLength={ NAME_MAX }
							placeholder={ __( 'Lumen EMEA', 'editorialorbit' ) }
							invalid={ Boolean( row.name && errors.name ) }
							onChange={ ( text ) =>
								update( index, 'name', text )
							}
						/>
						<Input
							type="url"
							aria-label={ __( 'Address', 'editorialorbit' ) }
							value={ row.url || '' }
							placeholder="https://emea.lumen.com"
							invalid={ Boolean( row.url && errors.url ) }
							onChange={ ( text ) =>
								update( index, 'url', text )
							}
						/>
						<Select
							aria-label={ __( 'Environment', 'editorialorbit' ) }
							value={ row.environment || 'production' }
							options={ environmentOptions() }
							onChange={ ( env ) =>
								update( index, 'environment', env )
							}
						/>
						<IconButton
							icon={ IconClose }
							size="sm"
							label={ sprintf(
								/* translators: %s: the instance's name or address. */
								__( 'Remove %s', 'editorialorbit' ),
								row.name ||
									row.url ||
									__( 'this row', 'editorialorbit' )
							) }
							onClick={ () =>
								onChange(
									rows.filter( ( _r, i ) => i !== index )
								)
							}
						/>
					</div>
				);
			} ) }
			<Button
				variant="secondary"
				size="sm"
				disabled={ rows.length >= MAX_INSTANCES }
				onClick={ () =>
					onChange( [
						...rows,
						{
							name: '',
							url: 'https://',
							environment: 'production',
						},
					] )
				}
			>
				{ __( 'Add an instance', 'editorialorbit' ) }
			</Button>
		</div>
	);
}
