/**
 * Groups and roles (EO-SSO-006): ordered rules "group → role, teams". The first rule that matches
 * sets the role; teams of every matching rule are added. Rows move by dragging the handle or with
 * Move up / Move down (keyboard). A rule naming a deleted team says so; a group the provider
 * removed through automatic account updates says so too.
 */
import { useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Combobox,
	IconArrowRight,
	IconButton,
	IconChevronDown,
	IconChevronUp,
	IconClose,
	IconPlus,
	Input,
	Select,
	useAnnounce,
} from '@editorialorbit/ui';
import { moveItem } from './sso-utils';

/**
 * The rule list.
 *
 * @param {Object}   props
 * @param {Array}    props.rules        Rules `{group, role, team_ids[]}`.
 * @param {Function} props.onChange     New rules.
 * @param {Object}   props.context      Context (roles, teams).
 * @param {Array}    [props.scimGroups] Groups from automatic account updates.
 * @param {string}   [props.provider]   Provider name for "Group removed by …".
 * @param {boolean}  [props.readOnly]   Read-only.
 */
export function GroupRules( {
	rules,
	onChange,
	context,
	scimGroups = [],
	provider = '',
	readOnly = false,
} ) {
	const announce = useAnnounce();
	const [ dragging, setDragging ] = useState( -1 );
	const [ over, setOver ] = useState( -1 );
	const keys = useRef( [] );
	const roleOptions = context.roles.map( ( role ) => ( {
		value: role.key,
		label: role.name,
	} ) );
	const teamOptions = context.teams.map( ( team ) => ( {
		value: String( team.id ),
		label: team.name,
	} ) );
	const teamIds = new Set( context.teams.map( ( team ) => team.id ) );
	const scimNames = new Set(
		scimGroups.flatMap( ( group ) => [
			String( group.display_name || '' ).toLowerCase(),
			String( group.external_id || '' ).toLowerCase(),
		] )
	);

	// Stable keys for rows while they move.
	while ( keys.current.length < rules.length ) {
		keys.current.push(
			`rule-${ Math.random().toString( 36 ).slice( 2 ) }`
		);
	}

	const update = ( index, patch ) =>
		onChange(
			rules.map( ( rule, i ) =>
				i === index ? { ...rule, ...patch } : rule
			)
		);

	const move = ( from, to ) => {
		if ( to < 0 || to >= rules.length ) {
			return;
		}
		keys.current = moveItem(
			keys.current.slice( 0, rules.length ),
			from,
			to
		);
		onChange( moveItem( rules, from, to ) );
		announce?.(
			sprintf(
				/* translators: 1: group name, 2: new position, 3: number of rules. */
				__( 'Moved %1$s to position %2$d of %3$d.', 'editorialorbit' ),
				rules[ from ].group || __( 'rule', 'editorialorbit' ),
				to + 1,
				rules.length
			),
			'polite'
		);
	};

	const remove = ( index ) => {
		keys.current.splice( index, 1 );
		onChange( rules.filter( ( rule, i ) => i !== index ) );
	};

	const add = () =>
		onChange( [
			...rules,
			{ group: '', role: 'contributor', team_ids: [] },
		] );

	return (
		<div className="eo-sso-rules">
			<p className="eo-sso__lead">
				{ __(
					'The first rule that matches sets the role. Teams from every matching rule are added.',
					'editorialorbit'
				) }
			</p>
			{ rules.length > 0 && (
				<ol className="eo-sso-rules__list">
					{ rules.map( ( rule, index ) => {
						const deleted = ( rule.team_ids || [] ).filter(
							( id ) => ! teamIds.has( Number( id ) )
						);
						const removedGroup =
							scimNames.size > 0 &&
							rule.group &&
							! scimNames.has(
								String( rule.group ).toLowerCase()
							);
						const label =
							rule.group || __( 'new rule', 'editorialorbit' );
						return (
							<li
								key={ keys.current[ index ] }
								className={ [
									'eo-sso-rules__row',
									dragging === index ? 'is-dragging' : '',
									over === index && dragging !== index
										? 'is-over'
										: '',
								]
									.filter( Boolean )
									.join( ' ' ) }
								onDragOver={ ( event ) => {
									if ( dragging < 0 ) {
										return;
									}
									event.preventDefault();
									setOver( index );
								} }
								onDrop={ ( event ) => {
									event.preventDefault();
									if ( dragging >= 0 ) {
										move( dragging, index );
									}
									setDragging( -1 );
									setOver( -1 );
								} }
							>
								<span
									className="eo-sso-rules__handle"
									draggable={ ! readOnly }
									aria-hidden="true"
									title={ __(
										'Drag to reorder',
										'editorialorbit'
									) }
									onDragStart={ ( event ) => {
										event.dataTransfer.effectAllowed =
											'move';
										event.dataTransfer.setData(
											'text/plain',
											String( index )
										);
										setDragging( index );
									} }
									onDragEnd={ () => {
										setDragging( -1 );
										setOver( -1 );
									} }
								/>
								<span className="eo-sso-rules__order">
									{ index + 1 }
								</span>
								<div className="eo-sso-rules__fields">
									<Input
										aria-label={ __(
											'Group',
											'editorialorbit'
										) }
										placeholder={ __(
											'Group name or ID',
											'editorialorbit'
										) }
										value={ rule.group }
										disabled={ readOnly }
										onChange={ ( text ) =>
											update( index, { group: text } )
										}
									/>
									<span
										className="eo-sso-rules__arrow eo-icon-sep"
										aria-hidden="true"
									>
										<IconArrowRight size={ 16 } />
									</span>
									<Select
										aria-label={ sprintf(
											/* translators: %s: group name. */
											__(
												'Role for %s',
												'editorialorbit'
											),
											label
										) }
										value={ rule.role }
										options={ roleOptions }
										disabled={ readOnly }
										onChange={ ( role ) =>
											update( index, { role } )
										}
									/>
									<Combobox
										aria-label={ sprintf(
											/* translators: %s: group name. */
											__(
												'Teams for %s',
												'editorialorbit'
											),
											label
										) }
										multiple
										placeholder={ __(
											'Teams',
											'editorialorbit'
										) }
										options={ teamOptions }
										value={ ( rule.team_ids || [] )
											.filter( ( id ) =>
												teamIds.has( Number( id ) )
											)
											.map( String ) }
										disabled={ readOnly }
										onChange={ ( value ) =>
											update( index, {
												team_ids: [
													...( Array.isArray( value )
														? value
														: [ value ]
													)
														.map( Number )
														.filter( Boolean ),
													...deleted,
												],
											} )
										}
									/>
									{ ( deleted.length > 0 ||
										removedGroup ) && (
										<span className="eo-sso-rules__flags">
											{ deleted.length > 0 && (
												<Badge tone="warn">
													{ __(
														'Team deleted',
														'editorialorbit'
													) }
												</Badge>
											) }
											{ removedGroup && (
												<Badge tone="warn">
													{ sprintf(
														/* translators: %s: provider name. */
														__(
															'Group removed by %s',
															'editorialorbit'
														),
														provider ||
															__(
																'your provider',
																'editorialorbit'
															)
													) }
												</Badge>
											) }
										</span>
									) }
								</div>
								<span className="eo-sso-rules__actions">
									<IconButton
										icon={ IconChevronUp }
										size="sm"
										label={ sprintf(
											/* translators: %s: group name. */
											__(
												'Move %s up',
												'editorialorbit'
											),
											label
										) }
										disabled={ readOnly || index === 0 }
										onClick={ () =>
											move( index, index - 1 )
										}
									/>
									<IconButton
										icon={ IconChevronDown }
										size="sm"
										label={ sprintf(
											/* translators: %s: group name. */
											__(
												'Move %s down',
												'editorialorbit'
											),
											label
										) }
										disabled={
											readOnly ||
											index === rules.length - 1
										}
										onClick={ () =>
											move( index, index + 1 )
										}
									/>
									<IconButton
										icon={ IconClose }
										size="sm"
										variant="danger"
										label={ sprintf(
											/* translators: %s: group name. */
											__(
												'Remove the rule for %s',
												'editorialorbit'
											),
											label
										) }
										disabled={ readOnly }
										onClick={ () => remove( index ) }
									/>
								</span>
							</li>
						);
					} ) }
				</ol>
			) }
			<Button
				variant="secondary"
				size="sm"
				icon={ IconPlus }
				disabled={ readOnly }
				onClick={ add }
			>
				{ __( 'Add a rule', 'editorialorbit' ) }
			</Button>
		</div>
	);
}
