/**
 * Settings › Brand rules › Disclosures › AI-use note (SCR-SET-18; EO-AI-016, M3-T47). Saves
 * `ai_note` of `eorb_settings_brand_rules` through the Settings shell's save bar.
 */
import { __ } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	FormField,
	Input,
	RadioGroup,
	SegmentedControl,
	SkeletonText,
	Textarea,
	Toggle,
} from '@editorialorbit/ui';
import { aiNoteErrors, AI_NOTE_MAX } from './ai-note';

const NO_FORM = () => ( { status: 'error', loadError: '' } );

export function AiNoteCard() {
	const useForm = window.editorialOrbit?.settings?.useSettingsForm || NO_FORM;
	const form = useForm( 'brand-rules', {
		savedMessage: __( 'Saved.', 'editorialorbit' ),
	} );

	if ( form.status === 'loading' ) {
		return (
			<Card
				as="section"
				title={ __( 'AI-use note', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<SkeletonText lines={ 4 } />
			</Card>
		);
	}
	if ( form.status === 'error' ) {
		return form.loadError ? (
			<Banner
				kind="error"
				actions={
					<Button variant="secondary" onClick={ form.reload }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ form.loadError }
			</Banner>
		) : null;
	}

	const note = form.values.ai_note || {};
	const local = aiNoteErrors( note );
	const error = form.errors?.ai_note;
	const set = ( key, value ) =>
		form.setValue( 'ai_note', { ...note, [ key ]: value } );

	return (
		<Card
			as="section"
			title={ __( 'AI-use note', 'editorialorbit' ) }
			headingLevel={ 2 }
			className="eo-disclosures__ai-note"
		>
			<Toggle
				variant="trailing"
				label={ __( 'Show readers when AI helped', 'editorialorbit' ) }
				description={ __(
					'Adds a short note to the post. Off by default. Each task can say Always or Never in Details › AI use.',
					'editorialorbit'
				) }
				checked={ Boolean( note.enabled ) }
				onChange={ ( checked ) => set( 'enabled', checked ) }
			/>
			{ note.enabled && (
				<div className="eo-disclosures__ai-fields">
					{ error && <Banner kind="error">{ error }</Banner> }
					<FormField
						label={ __( 'Note', 'editorialorbit' ) }
						error={ local.text }
						counter={ {
							value: ( note.text || '' ).length,
							max: AI_NOTE_MAX,
						} }
					>
						<Textarea
							rows={ 2 }
							value={ note.text || '' }
							onChange={ ( value ) => set( 'text', value ) }
						/>
					</FormField>
					<RadioGroup
						label={ __( 'When to show it', 'editorialorbit' ) }
						value={ note.when || 'share' }
						onChange={ ( value ) => set( 'when', value ) }
						options={ [
							{
								value: 'share',
								label: __(
									'When AI wrote at least this share of the text',
									'editorialorbit'
								),
							},
							{
								value: 'any',
								label: __(
									'When any AI help was accepted',
									'editorialorbit'
								),
							},
						] }
					/>
					{ ( note.when || 'share' ) === 'share' && (
						<FormField
							label={ __(
								'Share of the text',
								'editorialorbit'
							) }
							error={ local.min_share_pct }
						>
							<Input
								type="number"
								inputMode="numeric"
								min={ 1 }
								max={ 100 }
								width="auto"
								suffix="%"
								value={ String( note.min_share_pct ?? '' ) }
								onChange={ ( value ) =>
									set(
										'min_share_pct',
										/^\d+$/.test( value )
											? Number( value )
											: value
									)
								}
							/>
						</FormField>
					) }
					<FormField label={ __( 'Where', 'editorialorbit' ) }>
						<SegmentedControl
							label={ __( 'Where', 'editorialorbit' ) }
							value={ note.position || 'end' }
							onChange={ ( value ) => set( 'position', value ) }
							options={ [
								{
									value: 'end',
									label: __( 'End', 'editorialorbit' ),
								},
								{
									value: 'start',
									label: __( 'Start', 'editorialorbit' ),
								},
							] }
						/>
					</FormField>
				</div>
			) }
		</Card>
	);
}
