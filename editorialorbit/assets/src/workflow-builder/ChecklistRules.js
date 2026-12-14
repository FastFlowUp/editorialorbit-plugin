/**
 * Settings card › Checklist (SCR-WF-01, EO-WF-015, M1-T45): the checks this set runs before
 * approval or before publishing. Each is Blocking (stops it) or Warning only (lets it through
 * and notes it in the activity log). Saved with the steps as a new version, so tasks already
 * running keep their checks.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Button, Checkbox, FormField, Input, Select } from '@editorialorbit/ui';
import { newRule, ruleSummary } from './checklist';

const MODES = () => [
	{ value: 'blocking', label: __( 'Blocking', 'editorialorbit' ) },
	{ value: 'advisory', label: __( 'Warning only', 'editorialorbit' ) },
];
const WHENS = () => [
	{
		value: 'before_approval',
		label: __( 'Before approval', 'editorialorbit' ),
	},
	{
		value: 'before_publish',
		label: __( 'Before publishing', 'editorialorbit' ),
	},
];

/**
 * A whole-number field that may be empty.
 *
 * @param {any} text Typed text.
 * @return {number|string} Number, or ''.
 */
function wholeNumber( text ) {
	const value = String( text ?? '' ).trim();
	return value === '' ? '' : Math.max( 0, parseInt( value, 10 ) || 0 );
}

/**
 * One rule's settings.
 *
 * @param {Object}   props
 * @param {Object}   props.row        Row.
 * @param {Object}   props.catalog    Its catalogue entry.
 * @param {Object[]} props.labelTypes `{slug, name}`.
 * @param {Object[]} props.fields     `{key, label}`.
 * @param {string}   props.problem    What's wrong, or ''.
 * @param {Function} props.onChange   `( patch ) => void`.
 * @param {Function} props.onRemove   Remove it.
 * @return {Element} Row.
 */
function RuleRow( {
	row,
	catalog,
	labelTypes,
	fields,
	problem,
	onChange,
	onRemove,
} ) {
	const name = ruleSummary( row, catalog );
	const args = row.args || {};
	const toggle = ( key, value, on ) =>
		onChange( {
			args: {
				...args,
				[ key ]: on
					? [ ...( args[ key ] || [] ), value ]
					: ( args[ key ] || [] ).filter(
							( item ) => item !== value
					  ),
			},
		} );
	return (
		<li className="eo-wfb__rule" data-rule={ row.rule }>
			<div className="eo-wfb__rule-head">
				<span className="eo-wfb__rule-name">{ name }</span>
				<Button
					variant="link"
					size="sm"
					onClick={ onRemove }
					aria-label={ sprintf(
						/* translators: %s: check name. */
						__( 'Remove %s', 'editorialorbit' ),
						name
					) }
				>
					{ __( 'Remove', 'editorialorbit' ) }
				</Button>
			</div>
			{ catalog && ! catalog.available && (
				<p className="eo-wfb__muted">
					{ __(
						'Not available on this site right now, so it never blocks.',
						'editorialorbit'
					) }
				</p>
			) }
			<div className="eo-wfb__rule-fields">
				<Select
					size="sm"
					aria-label={ sprintf(
						/* translators: %s: check name. */
						__( 'What %s does when it fails', 'editorialorbit' ),
						name
					) }
					value={ row.mode }
					options={ MODES() }
					onChange={ ( mode ) => onChange( { mode } ) }
				/>
				<Select
					size="sm"
					aria-label={ sprintf(
						/* translators: %s: check name. */
						__( 'When %s runs', 'editorialorbit' ),
						name
					) }
					value={ row.when }
					options={ WHENS() }
					onChange={ ( when ) => onChange( { when } ) }
				/>
			</div>
			{ catalog?.args === 'range' && (
				<div className="eo-wfb__rule-fields">
					<FormField label={ __( 'Fewest words', 'editorialorbit' ) }>
						<Input
							type="number"
							min={ 0 }
							value={ args.min ?? '' }
							onChange={ ( text ) =>
								onChange( {
									args: { ...args, min: wholeNumber( text ) },
								} )
							}
						/>
					</FormField>
					<FormField label={ __( 'Most words', 'editorialorbit' ) }>
						<Input
							type="number"
							min={ 0 }
							value={ args.max ?? '' }
							onChange={ ( text ) =>
								onChange( {
									args: { ...args, max: wholeNumber( text ) },
								} )
							}
						/>
					</FormField>
				</div>
			) }
			{ catalog?.args === 'score' && (
				<div className="eo-wfb__rule-fields">
					<FormField
						label={ __( 'Lowest score (0–100)', 'editorialorbit' ) }
						help={ __( '50 is OK, 80 is Good.', 'editorialorbit' ) }
					>
						<Input
							type="number"
							min={ 0 }
							max={ 100 }
							value={ args.min ?? '' }
							onChange={ ( text ) =>
								onChange( {
									args: { ...args, min: wholeNumber( text ) },
								} )
							}
						/>
					</FormField>
				</div>
			) }
			{ catalog?.args === 'label_types' && (
				<div className="eo-wfb__checks">
					{ labelTypes.length ? (
						labelTypes.map( ( type ) => (
							<Checkbox
								key={ type.slug }
								label={ type.name }
								checked={ ( args.types || [] ).includes(
									type.slug
								) }
								onChange={ ( on ) =>
									toggle( 'types', type.slug, on )
								}
							/>
						) )
					) : (
						<p className="eo-wfb__muted">
							{ __(
								'There are no label types yet.',
								'editorialorbit'
							) }
						</p>
					) }
				</div>
			) }
			{ catalog?.args === 'fields' && (
				<div className="eo-wfb__checks">
					{ fields.length ? (
						fields.map( ( field ) => (
							<Checkbox
								key={ field.key }
								label={ field.label }
								checked={ ( args.fields || [] ).includes(
									field.key
								) }
								onChange={ ( on ) =>
									toggle( 'fields', field.key, on )
								}
							/>
						) )
					) : (
						<p className="eo-wfb__muted">
							{ __(
								'There are no custom fields yet.',
								'editorialorbit'
							) }
						</p>
					) }
				</div>
			) }
			{ problem && (
				<p className="eo-wfb__rule-problem" role="alert">
					{ problem }
				</p>
			) }
		</li>
	);
}

/**
 * @param {Object}   props
 * @param {Object[]} props.value    Rows.
 * @param {Function} props.onChange `( rows ) => void`.
 * @param {Object}   props.data     checklistData().
 * @param {Object}   props.problems uid → message.
 * @param {string}   [props.error]  Server message for the whole list.
 * @return {Element} Block.
 */
export default function ChecklistRules( {
	value,
	onChange,
	data,
	problems = {},
	error = '',
} ) {
	const rows = value || [];
	const byKey = Object.fromEntries(
		data.rules.map( ( rule ) => [ rule.key, rule ] )
	);
	const full = rows.length >= data.max;
	return (
		<div className="eo-wfb__side-block eo-wfb__checklist">
			<h4 className="eo-wfb__side-label">
				{ __( 'Checklist', 'editorialorbit' ) }
			</h4>
			<p className="eo-wfb__muted">
				{ __(
					'Checks on the text before approval or publishing. Blocking checks stop it until they pass; warnings only note it.',
					'editorialorbit'
				) }
			</p>
			{ rows.length > 0 && (
				<ul className="eo-wfb__rules">
					{ rows.map( ( row ) => (
						<RuleRow
							key={ row.uid }
							row={ row }
							catalog={ byKey[ row.rule ] }
							labelTypes={ data.labelTypes }
							fields={ data.fields }
							problem={ problems[ row.uid ] || '' }
							onChange={ ( patch ) =>
								onChange(
									rows.map( ( item ) =>
										item.uid === row.uid
											? { ...item, ...patch }
											: item
									)
								)
							}
							onRemove={ () =>
								onChange(
									rows.filter(
										( item ) => item.uid !== row.uid
									)
								)
							}
						/>
					) ) }
				</ul>
			) }
			{ error && (
				<p className="eo-wfb__rule-problem" role="alert">
					{ error }
				</p>
			) }
			<Select
				size="sm"
				value=""
				placeholder={ __( 'Add a check…', 'editorialorbit' ) }
				aria-label={ __( 'Add a check', 'editorialorbit' ) }
				disabled={ full || ! data.rules.length }
				options={ data.rules.map( ( rule ) => ( {
					value: rule.key,
					label: rule.name,
					description: rule.available
						? undefined
						: __( 'Not available on this site', 'editorialorbit' ),
				} ) ) }
				onChange={ ( key ) => {
					const rule = byKey[ key ];
					if ( rule ) {
						onChange( [ ...rows, newRule( rule ) ] );
					}
				} }
			/>
		</div>
	);
}
