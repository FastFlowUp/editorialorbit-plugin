/**
 * "Only when…" on a reviewer row or a whole step (SCR-WF-20, EO-WF-037, M1-T117): a link that
 * opens the rule dialog, or, with a rule, its plain sentence with **Edit rule**. The dialog
 * builds up to 5 conditions joined by "all of these" or "any of these"; each picks a field
 * (label type, category, campaign, content type, custom field or Where to publish), an
 * operator and a value from `GET /workflows/rule-schema`.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Combobox,
	Dialog,
	IconButton,
	IconClose,
	IconPlus,
	Input,
	SegmentedControl,
	Select,
} from '@editorialorbit/ui';
import {
	MAX_CONDITIONS,
	blankCondition,
	changeField,
	changeOp,
	choiceOf,
	conditionProblems,
	opLabel,
	opTakes,
	ruleFromServer,
	ruleSentence,
	ruleToServer,
} from './rules';

/**
 * The value control of one condition.
 *
 * @param {Object}   props
 * @param {Object}   props.condition Condition.
 * @param {Object}   props.choice    Its field choice.
 * @param {string}   props.label     Accessible name.
 * @param {boolean}  props.invalid   Whether it needs a fix.
 * @param {Function} props.onChange  `( value ) => void`.
 */
function ValueControl( { condition, choice, label, invalid, onChange } ) {
	const takes = opTakes( condition.op );
	if ( takes === 'none' ) {
		return <span className="eo-wfb__cond-none" aria-hidden="true" />;
	}
	if ( ! choice.values.length ) {
		// A free-text custom field: type the value (several separated by commas).
		const text =
			takes === 'many'
				? ( Array.isArray( condition.value )
						? condition.value
						: []
				  ).join( ', ' )
				: String( condition.value ?? '' );
		return (
			<Input
				size="sm"
				value={ text }
				aria-label={ label }
				invalid={ invalid }
				maxLength={ takes === 'many' ? 2000 : 200 }
				placeholder={
					takes === 'many'
						? __( 'Values, separated by commas', 'editorialorbit' )
						: __( 'Value', 'editorialorbit' )
				}
				onChange={ ( next ) =>
					onChange(
						takes === 'many'
							? next
									.split( ',' )
									.map( ( part ) => part.trim() )
									.filter( Boolean )
							: next
					)
				}
			/>
		);
	}
	if ( takes === 'many' ) {
		return (
			<Combobox
				multiple
				variant="multiple"
				size="sm"
				aria-label={ label }
				options={ choice.values }
				value={ ( Array.isArray( condition.value )
					? condition.value
					: []
				).map( String ) }
				invalid={ invalid }
				placeholder={ __( 'Choose values…', 'editorialorbit' ) }
				onChange={ ( next ) =>
					onChange( Array.isArray( next ) ? next : [ next ] )
				}
			/>
		);
	}
	return (
		<Select
			size="sm"
			aria-label={ label }
			options={ choice.values }
			value={
				condition.value === null || condition.value === undefined
					? ''
					: String( condition.value )
			}
			placeholder={ __( 'Choose…', 'editorialorbit' ) }
			invalid={ invalid }
			onChange={ onChange }
		/>
	);
}

/**
 * The rule dialog ("Legal reviews only when…").
 *
 * @param {Object}      props
 * @param {boolean}     props.open         Whether it's open.
 * @param {Function}    props.onOpenChange Open state.
 * @param {string}      props.title        Dialog title.
 * @param {string}      props.note         What happens when it doesn't match.
 * @param {Object|null} props.rule         Current rule.
 * @param {Array}       props.choices      fieldChoices().
 * @param {Function}    props.onSave       `( rule|null ) => void`.
 */
export function RuleDialog( {
	open,
	onOpenChange,
	title,
	note,
	rule,
	choices,
	onSave,
} ) {
	const start = () =>
		ruleFromServer( rule ) || {
			match: 'all',
			rules: [ blankCondition( choices ) ],
		};
	const [ draft, setDraft ] = useState( start );
	const [ problems, setProblems ] = useState( {} );
	const [ wasOpen, setWasOpen ] = useState( open );

	// Start again from the saved rule each time it opens.
	if ( open !== wasOpen ) {
		setWasOpen( open );
		if ( open ) {
			setDraft( start() );
			setProblems( {} );
		}
	}

	const setCondition = ( index, next ) => {
		setDraft( ( current ) => ( {
			...current,
			rules: current.rules.map( ( item, at ) =>
				at === index ? next : item
			),
		} ) );
		setProblems( ( current ) => {
			const rest = { ...current };
			delete rest[ index ];
			return rest;
		} );
	};

	const save = () => {
		const found = conditionProblems( draft );
		if ( Object.keys( found ).length ) {
			setProblems( found );
			throw new Error(
				__(
					'Fix the marked conditions to save the rule.',
					'editorialorbit'
				)
			);
		}
		onSave( ruleToServer( draft ) );
	};

	const full = draft.rules.length >= MAX_CONDITIONS;

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ title }
			size="lg"
			className="eo-wfb-rule"
			primaryAction={ {
				label: __( 'Save rule', 'editorialorbit' ),
				onAction: save,
			} }
			footerStart={
				ruleFromServer( rule ) ? (
					<Button
						variant="link"
						size="sm"
						onClick={ () => {
							onSave( null );
							onOpenChange( false );
						} }
					>
						{ __( 'Remove rule', 'editorialorbit' ) }
					</Button>
				) : null
			}
		>
			<div className="eo-wfb-rule__body">
				<div className="eo-wfb-rule__match">
					<span className="eo-wfb__muted" aria-hidden="true">
						{ __( 'Match', 'editorialorbit' ) }
					</span>
					<SegmentedControl
						size="sm"
						label={ __( 'Match', 'editorialorbit' ) }
						options={ [
							{
								value: 'all',
								label: __( 'all of these', 'editorialorbit' ),
							},
							{
								value: 'any',
								label: __( 'any of these', 'editorialorbit' ),
							},
						] }
						value={ draft.match }
						onChange={ ( match ) =>
							setDraft( ( current ) => ( { ...current, match } ) )
						}
					/>
				</div>
				<ol
					className="eo-wfb-rule__list"
					aria-label={ __( 'Conditions', 'editorialorbit' ) }
				>
					{ draft.rules.map( ( condition, index ) => {
						const choice = choiceOf( condition, choices );
						const fieldOptions = choices.map( ( item ) => ( {
							value: item.id,
							label: item.label,
						} ) );
						if ( choice.gone ) {
							fieldOptions.push( {
								value: choice.id,
								label: choice.label,
							} );
						}
						const number = index + 1;
						return (
							<li
								key={ index }
								className="eo-wfb-rule__row"
								data-invalid={
									problems[ index ] ? true : undefined
								}
							>
								<div className="eo-wfb-rule__fields">
									<Select
										size="sm"
										aria-label={ sprintf(
											/* translators: %d: condition number. */
											__(
												'Condition %d: field',
												'editorialorbit'
											),
											number
										) }
										options={ fieldOptions }
										value={ choice.id }
										onChange={ ( id ) => {
											const next = choices.find(
												( item ) => item.id === id
											);
											if ( next ) {
												setCondition(
													index,
													changeField(
														condition,
														next
													)
												);
											}
										} }
									/>
									<Select
										size="sm"
										aria-label={ sprintf(
											/* translators: %d: condition number. */
											__(
												'Condition %d: operator',
												'editorialorbit'
											),
											number
										) }
										options={ choice.operators.map(
											( op ) => ( {
												value: op,
												label: opLabel(
													op,
													condition.field
												),
											} )
										) }
										value={ condition.op }
										onChange={ ( op ) =>
											setCondition(
												index,
												changeOp( condition, op )
											)
										}
									/>
									<ValueControl
										condition={ condition }
										choice={ choice }
										label={ sprintf(
											/* translators: %d: condition number. */
											__(
												'Condition %d: value',
												'editorialorbit'
											),
											number
										) }
										invalid={ Boolean( problems[ index ] ) }
										onChange={ ( value ) =>
											setCondition( index, {
												...condition,
												value,
											} )
										}
									/>
									<IconButton
										icon={ IconClose }
										size="sm"
										label={ sprintf(
											/* translators: %d: condition number. */
											__(
												'Remove condition %d',
												'editorialorbit'
											),
											number
										) }
										disabled={ draft.rules.length < 2 }
										onClick={ () => {
											setDraft( ( current ) => ( {
												...current,
												rules: current.rules.filter(
													( item, at ) => at !== index
												),
											} ) );
											setProblems( {} );
										} }
									/>
								</div>
								{ problems[ index ] && (
									<p className="eo-wfb__error">
										{ problems[ index ] }
									</p>
								) }
							</li>
						);
					} ) }
				</ol>
				<div>
					<Button
						variant="secondary"
						size="sm"
						icon={ IconPlus }
						disabled={ full }
						disabledReason={ sprintf(
							/* translators: %d: most conditions in one rule. */
							__(
								'A rule can have up to %d conditions',
								'editorialorbit'
							),
							MAX_CONDITIONS
						) }
						onClick={ () =>
							setDraft( ( current ) => ( {
								...current,
								rules: [
									...current.rules,
									blankCondition( choices ),
								],
							} ) )
						}
					>
						{ __( 'Add condition', 'editorialorbit' ) }
					</Button>
				</div>
				<p className="eo-wfb-rule__note">{ note }</p>
			</div>
		</Dialog>
	);
}

/**
 * The link, or the rule's sentence with Edit rule, plus a warning when the rule names
 * something deleted.
 *
 * @param {Object}      props
 * @param {Object|null} props.rule     Current rule.
 * @param {Array|null}  props.choices  fieldChoices(), null while the schema loads or failed.
 * @param {string}      props.title    Dialog title.
 * @param {string}      props.note     Dialog note.
 * @param {string}      props.warning  Rule-schema problem for this rule, or ''.
 * @param {string}      props.error    Server or local error, or ''.
 * @param {string}      props.empty    Text after the link without a rule ("always runs now").
 * @param {string}      props.subject  Who or what the rule is for, in the link's name.
 * @param {Function}    props.onChange `( rule|null ) => void`.
 */
export default function OnlyWhen( {
	rule,
	choices,
	title,
	note,
	warning = '',
	error = '',
	empty = '',
	subject,
	onChange,
} ) {
	const [ open, setOpen ] = useState( false );
	const sentence = choices ? ruleSentence( rule, choices ) : '';
	const ready = Array.isArray( choices ) && choices.length > 0;

	return (
		<div className="eo-wfb__only-when">
			{ sentence ? (
				<p className="eo-wfb__rule-text">
					<span>{ sentence }</span>{ ' ' }
					<Button
						variant="link"
						size="sm"
						onClick={ () => setOpen( true ) }
						aria-label={ sprintf(
							/* translators: %s: reviewer or step name. */
							__( 'Edit rule for %s', 'editorialorbit' ),
							subject
						) }
					>
						{ __( 'Edit rule', 'editorialorbit' ) }
					</Button>
				</p>
			) : (
				<p className="eo-wfb__rule-text">
					<Button
						variant="link"
						size="sm"
						onClick={ () => setOpen( true ) }
						disabled={ ! ready }
						disabledReason={ __(
							'Rules couldn’t load. Reload the page to try again.',
							'editorialorbit'
						) }
						aria-label={ sprintf(
							/* translators: %s: reviewer or step name. */
							__( 'Only when… for %s', 'editorialorbit' ),
							subject
						) }
					>
						{ __( 'Only when…', 'editorialorbit' ) }
					</Button>
					{ empty && (
						<span className="eo-wfb__muted"> · { empty }</span>
					) }
				</p>
			) }
			{ warning && (
				<p className="eo-wfb__rule-warning" role="status">
					{ warning }
				</p>
			) }
			{ error && (
				<p className="eo-wfb__error" role="alert">
					{ error }
				</p>
			) }
			{ ready && (
				<RuleDialog
					open={ open }
					onOpenChange={ setOpen }
					title={ title }
					note={ note }
					rule={ rule }
					choices={ choices }
					onSave={ onChange }
				/>
			) }
		</div>
	);
}
