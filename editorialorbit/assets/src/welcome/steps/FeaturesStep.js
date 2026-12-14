/**
 * Features (the `modules` step): which modules the team uses. Saves with `PUT /modules`,
 * the same route, rules and activity as Settings › Modules (EO-SET-008). Plan and Review
 * steps stay on here.
 */
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Banner,
	Checkbox,
	IconModules,
	SkeletonRows,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import { moduleTile } from '../../common/module-tiles';
import { CellTop } from '../../common/ruled-cells';
import { StepHeading } from './StepHeading';
import { moduleChanges } from '../flow';
import {
	categoriesLabelType,
	offersCategories,
} from '../../settings/sections/fields-utils';

/** Modules the wizard keeps on (SCR-CORE-01 "Module cards"). */
const ALWAYS_ON = [ 'plan', 'workflows' ];

/**
 * Image optimisation as an offer, off until ticked (EO-CORE-012, R64c). Beside another
 * optimiser or without image tools it isn't a choice: one line says why.
 *
 * @param {Object}   props
 * @param {Object}   props.module   The `images` module row.
 * @param {boolean}  props.checked  Ticked.
 * @param {Function} props.onChange `( on ) => void`.
 * @param {number}   props.index    1-based position in the list.
 */
function ImagesOffer( { module, checked, onChange, index } ) {
	if ( module.locked_code || module.locked_reason ) {
		return (
			<li
				className="eo-welcome__feature eo-ruled-cell"
				data-module={ module.key }
			>
				<CellTop { ...moduleTile( module.key ) } index={ index } />
				<p className="eo-welcome__feature-note">
					<span className="eo-welcome__feature-name">
						{ module.name }
					</span>{ ' ' }
					{ module.locked_reason }
				</p>
			</li>
		);
	}
	return (
		<li
			className="eo-welcome__feature eo-ruled-cell"
			data-module={ module.key }
		>
			<CellTop { ...moduleTile( module.key ) } index={ index } />
			<p className="eo-welcome__feature-name">{ module.name }</p>
			<p className="eo-welcome__feature-note">
				{ __(
					'Optimise images as they’re uploaded? Resizes huge photos, compresses them and removes location details. Your existing images aren’t changed.',
					'editorialorbit'
				) }
			</p>
			<Checkbox
				label={ __( 'Turn on image optimisation', 'editorialorbit' ) }
				checked={ checked }
				onChange={ onChange }
			/>
		</li>
	);
}

/**
 * @param {Object}   props
 * @param {Function} props.api        REST fetcher.
 * @param {Object}   props.headingRef Heading ref.
 * @param {Object}   props.saveRef    Gets this step's save.
 */
export function FeaturesStep( { api, headingRef, saveRef } ) {
	const toast = useToast();
	const [ modules, setModules ] = useState( null );
	const [ chosen, setChosen ] = useState( {} );
	const [ error, setError ] = useState( '' );
	// "Use WordPress categories" (R954): offered, ticked, while no field uses Categories.
	const [ categories, setCategories ] = useState( null );
	const [ useCategories, setUseCategories ] = useState( true );

	useEffect( () => {
		let live = true;
		api( '/label-types' ).then(
			( types ) =>
				live &&
				setCategories( {
					offer: offersCategories( types ),
					types: Array.isArray( types ) ? types : [],
				} ),
			() => live && setCategories( null )
		);
		return () => {
			live = false;
		};
	}, [ api ] );

	useEffect( () => {
		let live = true;
		api( '/modules' ).then(
			( list ) => {
				if ( ! live ) {
					return;
				}
				setModules( list );
				setChosen(
					Object.fromEntries(
						list.map( ( module ) => [ module.key, module.enabled ] )
					)
				);
			},
			( failure ) => live && setError( errorMessage( failure ) )
		);
		return () => {
			live = false;
		};
	}, [ api ] );

	saveRef.current = async () => {
		const changes = moduleChanges( modules || [], chosen );
		const addCategories = Boolean( categories?.offer && useCategories );
		if ( ! Object.keys( changes ).length && ! addCategories ) {
			return;
		}
		if ( Object.keys( changes ).length ) {
			await api( '/modules', {
				method: 'PUT',
				data: { modules: changes, confirm: true },
			} );
		}
		if ( addCategories ) {
			await api( '/label-types', {
				method: 'POST',
				data: categoriesLabelType( categories.types ),
			} );
			setCategories( { ...categories, offer: false } );
		}
		toast.show( {
			variant: 'success',
			message: __( 'Saved', 'editorialorbit' ),
		} );
	};

	let list;
	if ( error ) {
		list = <Banner kind="error">{ error }</Banner>;
	} else if ( ! modules ) {
		list = (
			<SkeletonRows
				rows={ 6 }
				label={ __( 'Loading features', 'editorialorbit' ) }
			/>
		);
	} else {
		list = (
			<ul className="eo-welcome__features eo-ruled-cells">
				{ modules.map( ( module, position ) => {
					// Image optimisation is an offer, unticked; beside another optimiser or
					// without image tools one line says why (EO-CORE-012, R64c).
					if ( module.key === 'images' ) {
						return (
							<ImagesOffer
								key={ module.key }
								module={ module }
								index={ position + 1 }
								checked={ Boolean( chosen.images ) }
								onChange={ ( on ) =>
									setChosen( ( current ) => ( {
										...current,
										images: on,
									} ) )
								}
							/>
						);
					}
					const fixed = ALWAYS_ON.includes( module.key );
					const locked = Boolean( module.locked_reason );
					let description = module.description;
					if ( fixed ) {
						description = `${ description } ${ __(
							'Always on during setup.',
							'editorialorbit'
						) }`;
					} else if ( locked ) {
						description = `${ description } ${ module.locked_reason }`;
					}
					return (
						<li
							key={ module.key }
							className="eo-welcome__feature eo-ruled-cell"
							data-module={ module.key }
						>
							<CellTop
								{ ...moduleTile( module.key ) }
								index={ position + 1 }
							/>
							<Toggle
								variant="trailing"
								checked={ Boolean( chosen[ module.key ] ) }
								disabled={ fixed || locked }
								label={
									<span className="eo-welcome__feature-name">
										{ module.name }
									</span>
								}
								description={ description }
								onChange={ ( on ) =>
									setChosen( ( current ) => ( {
										...current,
										[ module.key ]: on,
									} ) )
								}
							/>
						</li>
					);
				} ) }
			</ul>
		);
	}

	return (
		<div>
			<StepHeading
				icon={ IconModules }
				tint="sky"
				headingRef={ headingRef }
				title={ __( 'What will your team use?', 'editorialorbit' ) }
				lead={ __(
					'Pick what you need now. You can turn the rest on later in Settings › Modules.',
					'editorialorbit'
				) }
			/>
			{ list }
			{ categories?.offer && (
				<div className="eo-welcome__categories">
					<Checkbox
						label={ __(
							'Show WordPress categories on tasks',
							'editorialorbit'
						) }
						description={ __(
							'People pick a post’s categories on its task. They are your site’s own categories; nothing is copied.',
							'editorialorbit'
						) }
						checked={ useCategories }
						onChange={ setUseCategories }
					/>
				</div>
			) }
		</div>
	);
}
