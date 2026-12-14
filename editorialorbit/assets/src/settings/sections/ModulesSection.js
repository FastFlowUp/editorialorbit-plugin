/**
 * Settings › Modules (SCR-SET-04; EO-SET-008, EO-CORE-002, EO-CORE-003; M1-T22).
 *
 * Switches save on change (an instant setting, not in the save bar) with an Undo toast.
 * Turning off a module that others need asks first and lists them; turning one on lists
 * what it switched on with it. Nothing is deleted when a module is off. Turning Storage
 * off while files are only in the bucket asks Copy back first or Turn off anyway (R456).
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	Dialog,
	IconTile,
	SkeletonRows,
	Toggle,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import { moduleTile } from '../../common/module-tiles';
import { useSettings } from '../context';
import { errorMessage } from '../api';
import {
	dependantsTurningOff,
	groupModules,
	namesOf,
	reverseChange,
} from './modules-utils';

/**
 * The confirm for turning off a module that others need.
 *
 * @param {Object}        module     The module.
 * @param {string[]}      dependants Keys that turn off too.
 * @param {Array<Object>} modules    Every module.
 * @return {Object} useConfirm() options.
 */
function confirmOptions( module, dependants, modules ) {
	const count = dependants.length + 1;
	return {
		title: sprintf(
			/* translators: %s: module name, e.g. "Plan". */
			__( 'Turn off %s?', 'editorialorbit' ),
			module.name
		),
		description: (
			<div className="eo-modules-confirm">
				<p className="eo-modules-confirm__text">
					{ _n(
						'This module needs it, so it turns off too:',
						'These modules need it, so they turn off too:',
						dependants.length,
						'editorialorbit'
					) }
				</p>
				<ul className="eo-modules-confirm__list">
					{ dependants.map( ( key ) => (
						<li key={ key }>{ namesOf( [ key ], modules ) }</li>
					) ) }
				</ul>
				<p className="eo-modules-confirm__text">
					{ __(
						'Their screens are hidden. Nothing is deleted: everything comes back when you turn them on again.',
						'editorialorbit'
					) }
				</p>
			</div>
		),
		confirmLabel: sprintf(
			/* translators: %d: number of modules. */
			_n(
				'Turn off %d module',
				'Turn off %d modules',
				count,
				'editorialorbit'
			),
			count
		),
		tone: 'danger',
	};
}

/**
 * One module row.
 *
 * @param {Object}        props
 * @param {Object}        props.module   The module.
 * @param {Array<Object>} props.modules  Every module.
 * @param {Function}      props.onChange `( module, on ) => Promise`.
 */
function ModuleRow( { module, modules, onChange } ) {
	const locked = Boolean( module.locked_reason );
	const needs = ( module.depends || [] ).length
		? sprintf(
				/* translators: %s: module names, e.g. "Plan, Steps". */
				__( 'Needs %s.', 'editorialorbit' ),
				namesOf( module.depends, modules )
		  )
		: '';
	const notRunning =
		module.enabled && ! module.effective && ! locked
			? __( 'On, but not running on this site yet.', 'editorialorbit' )
			: '';
	const description = [ module.description, needs, notRunning ]
		.filter( Boolean )
		.join( ' ' );

	let state = module.enabled
		? __( 'On', 'editorialorbit' )
		: __( 'Off', 'editorialorbit' );
	if ( locked ) {
		state = module.locked_reason;
	}

	return (
		<li className="eo-modules__row" data-module={ module.key }>
			<IconTile
				{ ...moduleTile( module.key ) }
				size="md"
				className="eo-modules__tile"
			/>
			<Toggle
				className="eo-modules__toggle"
				variant="trailing"
				checked={ module.enabled }
				disabled={ locked }
				label={
					<span className="eo-modules__name">{ module.name }</span>
				}
				description={ description || undefined }
				confirm={ ( next ) => {
					if ( next ) {
						return null;
					}
					const dependants = dependantsTurningOff( module, modules );
					return dependants.length
						? confirmOptions( module, dependants, modules )
						: null;
				} }
				onChange={ ( next ) => onChange( module, next ) }
			/>
			<span
				className={
					locked
						? 'eo-modules__state eo-modules__state--locked'
						: 'eo-modules__state'
				}
				aria-hidden={ locked ? undefined : 'true' }
			>
				{ state }
			</span>
			{ module.locked_code === 'eorb_module_conflict' && (
				<Banner
					kind="warning"
					className="eo-modules__warning"
					actions={
						<Button
							variant="secondary"
							size="sm"
							// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
							render={ <a href="plugins.php" /> }
						>
							{ __( 'Go to Plugins', 'editorialorbit' ) }
						</Button>
					}
				>
					{ module.locked_reason }
				</Banner>
			) }
			{ module.key === 'workflows' && ! module.enabled && (
				<Banner kind="warning" className="eo-modules__warning">
					{ __(
						'The approval check is off. Anyone with WordPress publish rights can publish.',
						'editorialorbit'
					) }
				</Banner>
			) }
		</li>
	);
}

/**
 * The section.
 */
export default function ModulesSection() {
	const { api } = useSettings();
	const toast = useToast();
	const confirm = useConfirm();
	const [ modules, setModules ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ notice, setNotice ] = useState( '' );
	// Turning Storage off while files are only in the bucket: `{message, resolve}` (R456).
	const [ storageAsk, setStorageAsk ] = useState( null );

	const load = useCallback( async () => {
		setLoadError( '' );
		try {
			setModules( await api( '/modules' ) );
		} catch ( error ) {
			setLoadError( errorMessage( error ) );
		}
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const put = ( changes, confirmed ) =>
		api( '/modules', {
			method: 'PUT',
			data: { modules: changes, confirm: confirmed },
		} );

	const undo = async ( change ) => {
		try {
			const response = await put( reverseChange( change ), true );
			setModules( response.modules );
			setNotice( '' );
		} catch ( error ) {
			toast.show( { variant: 'error', message: errorMessage( error ) } );
		}
	};

	const change = async ( module, on ) => {
		// The Toggle already asked when this turns others off too.
		const asked =
			! on && dependantsTurningOff( module, modules || [] ).length > 0;
		let response;
		try {
			response = await put( { [ module.key ]: on }, asked );
		} catch ( error ) {
			if ( error?.code === 'eorb_storage_local_only' ) {
				// Files only in the bucket: copy them back first, or turn off anyway (R456).
				const choice = await new Promise( ( resolve ) =>
					setStorageAsk( { message: error.message, resolve } )
				);
				setStorageAsk( null );
				if ( ! choice ) {
					return;
				}
				try {
					if ( choice === 'copy' ) {
						const started = await api( '/modules', {
							method: 'PUT',
							data: {
								modules: { [ module.key ]: false },
								copy_back_first: true,
							},
						} );
						toast.show( { message: started?.message || '' } );
						await load();
						return;
					}
					response = await put( { [ module.key ]: false }, true );
				} catch ( retryError ) {
					throw new Error( errorMessage( retryError ) );
				}
			} else {
				if ( error?.code !== 'eorb_confirm_required' ) {
					throw new Error( errorMessage( error ) );
				}
				// The server knows of dependants the screen didn't: ask now.
				const dependants = error?.data?.dependants || [];
				const confirmed = await confirm(
					confirmOptions( module, dependants, modules || [] )
				);
				if ( ! confirmed ) {
					throw new Error( '' );
				}
				try {
					response = await put( { [ module.key ]: on }, true );
				} catch ( retryError ) {
					throw new Error( errorMessage( retryError ) );
				}
			}
		}

		setModules( response.modules );
		const also = ( response.added || [] ).filter(
			( key ) => key !== module.key
		);
		setNotice(
			also.length
				? sprintf(
						/* translators: %s: module names, e.g. "Plan, Steps". */
						__( 'Also turned on: %s', 'editorialorbit' ),
						namesOf( also, response.modules )
				  )
				: ''
		);
		if ( response.added?.length || response.removed?.length ) {
			toast.show( {
				message: __(
					'Modules updated. The menu changes on next page load.',
					'editorialorbit'
				),
				onUndo: () => undo( response ),
			} );
		}
	};

	if ( loadError ) {
		return (
			<Banner
				kind="error"
				actions={
					<Button variant="secondary" onClick={ load }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ loadError }
			</Banner>
		);
	}

	if ( ! modules ) {
		return (
			<Card padding="none" className="eo-modules__group">
				<SkeletonRows
					rows={ 6 }
					rowHeight={ 72 }
					label={ __( 'Loading modules', 'editorialorbit' ) }
				/>
			</Card>
		);
	}

	return (
		<div className="eo-modules">
			{ notice && (
				<Banner
					kind="success"
					dismissible
					onDismiss={ () => setNotice( '' ) }
				>
					{ notice }
				</Banner>
			) }
			{ groupModules( modules ).map( ( group ) => (
				<Card
					key={ group.key }
					as="section"
					padding="none"
					title={ group.label }
					headingLevel={ 2 }
					className="eo-modules__group"
				>
					<ul className="eo-modules__list">
						{ group.items.map( ( module ) => (
							<ModuleRow
								key={ module.key }
								module={ module }
								modules={ modules }
								onChange={ change }
							/>
						) ) }
					</ul>
				</Card>
			) ) }
			<Dialog
				open={ storageAsk !== null }
				onOpenChange={ ( open ) =>
					! open && storageAsk?.resolve( null )
				}
				title={ __( 'Turn off Storage & CDN?', 'editorialorbit' ) }
				description={ storageAsk?.message }
				size="sm"
				primaryAction={ {
					label: __( 'Copy back first', 'editorialorbit' ),
					onAction: () => storageAsk?.resolve( 'copy' ),
				} }
				footerStart={
					<Button
						variant="tertiary"
						onClick={ () => storageAsk?.resolve( 'off' ) }
					>
						{ __( 'Turn off anyway', 'editorialorbit' ) }
					</Button>
				}
			/>
			<p className="eo-modules__footnote">
				{ __(
					'Changes apply straight away, with Undo.',
					'editorialorbit'
				) }
			</p>
		</div>
	);
}
