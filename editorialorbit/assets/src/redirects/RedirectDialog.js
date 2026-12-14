/**
 * Add or edit a redirect (SCR-SET-19, EO-CORE-022): where from, where to (a post or page
 * from the picker, or an address), the type, the two matching switches, on/off and a note.
 */
import { useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Banner,
	Checkbox,
	Combobox,
	Dialog,
	FormField,
	Input,
	SegmentedControl,
	Select,
	Toggle,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import {
	bodyFromForm,
	formFromRedirect,
	serverErrors,
	typeLabel,
	validateForm,
} from './utils';

const TYPES = [ '301', '302', '307', '410' ];

/**
 * A loader for the post picker: published posts and pages that match.
 *
 * @return {Function & {known: Map}} Loader with the options it has seen.
 */
function usePostLoader() {
	return useMemo( () => {
		const known = new Map();
		const load = async ( query, signal ) => {
			const results = await apiFetch( {
				path: `/wp/v2/search?type=post&subtype=any&per_page=20&search=${ encodeURIComponent(
					query || ''
				) }`,
				signal,
			} );
			return ( Array.isArray( results ) ? results : [] ).map(
				( item ) => {
					const option = {
						value: String( item.id ),
						label:
							item.title || __( '(no title)', 'editorialorbit' ),
						hint: item.url
							? new URL( item.url, window.location.origin )
									.pathname
							: '',
					};
					known.set( option.value, {
						id: item.id,
						title: option.label,
						url: item.url || '',
					} );
					return option;
				}
			);
		};
		load.known = known;
		return load;
	}, [] );
}

/**
 * The dialog.
 *
 * @param {Object}      props
 * @param {boolean}     props.open     Open.
 * @param {Object|null} props.redirect The redirect to edit, or null to add one.
 * @param {Function}    props.api      REST client.
 * @param {Function}    props.onClose  Called to close.
 * @param {Function}    props.onSaved  Called with the saved redirect.
 */
export default function RedirectDialog( {
	open,
	redirect,
	api,
	onClose,
	onSaved,
} ) {
	const [ form, setForm ] = useState( () => formFromRedirect( redirect ) );
	const [ errors, setErrors ] = useState( {} );
	const [ failure, setFailure ] = useState( '' );
	const loader = usePostLoader();
	const editing = Boolean( redirect?.id );

	const set = ( key, value ) => {
		setForm( ( current ) => ( { ...current, [ key ]: value } ) );
		setErrors( ( current ) => ( { ...current, [ key ]: undefined } ) );
	};

	const save = async () => {
		const found = validateForm( form );
		if ( Object.keys( found ).length ) {
			setErrors( found );
			return false;
		}
		setFailure( '' );
		try {
			const saved = await api(
				editing ? `/redirects/${ redirect.id }` : '/redirects',
				{
					method: editing ? 'PATCH' : 'POST',
					data: bodyFromForm( form ),
				}
			);
			onSaved( saved, editing );
			return undefined;
		} catch ( error ) {
			const fields = serverErrors( error );
			if ( fields ) {
				setErrors( fields );
			}
			setFailure(
				errorMessage(
					error,
					__( 'Couldn’t save the redirect.', 'editorialorbit' )
				)
			);
			return false;
		}
	};

	const gone = form.type === '410';

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			size="md"
			title={
				editing
					? __( 'Edit redirect', 'editorialorbit' )
					: __( 'Add redirect', 'editorialorbit' )
			}
			primaryAction={ {
				label: editing
					? __( 'Save redirect', 'editorialorbit' )
					: __( 'Add redirect', 'editorialorbit' ),
				onAction: save,
			} }
		>
			<div className="eo-redirects__form">
				{ failure && <Banner kind="error">{ failure }</Banner> }
				<FormField
					label={ __( 'Redirect from', 'editorialorbit' ) }
					help={ __(
						'An address on this site, like /old-post/. Paste a full address and only the path is kept.',
						'editorialorbit'
					) }
					error={ errors.source }
					required
				>
					<Input
						value={ form.source }
						onChange={ ( value ) => set( 'source', value ) }
						placeholder="/old-post/"
						spellCheck={ false }
						autoComplete="off"
					/>
				</FormField>
				<div className="eo-redirects__switches">
					<Checkbox
						checked={ form.ignoreSlash }
						onChange={ ( checked ) =>
							set( 'ignoreSlash', checked )
						}
						label={ __(
							'Treat /old-post and /old-post/ the same',
							'editorialorbit'
						) }
					/>
					<Checkbox
						checked={ form.ignoreQuery }
						onChange={ ( checked ) =>
							set( 'ignoreQuery', checked )
						}
						label={ __(
							'Ignore anything after ?',
							'editorialorbit'
						) }
						description={ __(
							'Also redirects /old-post/?ref=mail and passes the ?ref=mail part on.',
							'editorialorbit'
						) }
					/>
				</div>
				<FormField label={ __( 'Type', 'editorialorbit' ) }>
					<Select
						value={ form.type }
						onChange={ ( value ) => set( 'type', value ) }
						options={ TYPES.map( ( value ) => ( {
							value,
							label: typeLabel( value ),
						} ) ) }
					/>
				</FormField>
				{ ! gone && (
					<>
						<SegmentedControl
							label={ __( 'Send people to', 'editorialorbit' ) }
							value={ form.targetKind }
							onChange={ ( value ) => set( 'targetKind', value ) }
							options={ [
								{
									value: 'post',
									label: __(
										'A post or page',
										'editorialorbit'
									),
								},
								{
									value: 'url',
									label: __( 'An address', 'editorialorbit' ),
								},
							] }
						/>
						{ form.targetKind === 'post' ? (
							<FormField
								label={ __( 'Post or page', 'editorialorbit' ) }
								help={
									form.post?.url
										? form.post.url
										: __(
												'Follows the post if its address changes later.',
												'editorialorbit'
										  )
								}
								error={ errors.target_post_id }
							>
								<Combobox
									options={ loader }
									value={
										form.post?.id
											? String( form.post.id )
											: ''
									}
									placeholder={
										form.post?.title ||
										__(
											'Search published posts and pages',
											'editorialorbit'
										)
									}
									invalid={ Boolean( errors.target_post_id ) }
									onChange={ ( value ) => {
										const picked = loader.known.get(
											String( value )
										);
										set( 'post', picked || null );
									} }
								/>
							</FormField>
						) : (
							<FormField
								label={ __( 'Address', 'editorialorbit' ) }
								help={ __(
									'A path on this site, like /new-post/, or a full address on a site an administrator allowed below.',
									'editorialorbit'
								) }
								error={ errors.target_url }
							>
								<Input
									value={ form.url }
									onChange={ ( value ) =>
										set( 'url', value )
									}
									placeholder="/new-post/"
									spellCheck={ false }
									autoComplete="off"
								/>
							</FormField>
						) }
					</>
				) }
				<Toggle
					checked={ form.enabled }
					onChange={ ( checked ) => set( 'enabled', checked ) }
					label={ __( 'On', 'editorialorbit' ) }
					description={ __(
						'Off keeps the redirect without using it.',
						'editorialorbit'
					) }
				/>
				<FormField
					label={ __( 'Note', 'editorialorbit' ) }
					optional
					error={ errors.note }
					counter={ { value: form.note.length, max: 255 } }
				>
					<Input
						value={ form.note }
						onChange={ ( value ) => set( 'note', value ) }
						placeholder={ __(
							'Why it’s here, for your team',
							'editorialorbit'
						) }
					/>
				</FormField>
			</div>
		</Dialog>
	);
}
