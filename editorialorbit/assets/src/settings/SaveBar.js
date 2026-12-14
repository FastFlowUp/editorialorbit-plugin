/**
 * The sticky save bar (patterns/settings-page.md "Save"): one sentence, Cancel while there
 * are changes, and Save changes, the only primary button, disabled until something changes.
 */
import { __ } from '@wordpress/i18n';
import { Button } from '@editorialorbit/ui';

/**
 * @param {Object} props      Props.
 * @param {Object} props.form The section's form (context.js SettingsForm).
 */
export function SaveBar( { form } ) {
	return (
		<div className="eo-settings__save-bar">
			<p className="eo-settings__save-note">
				{ __(
					'Saved settings apply to everyone straight away.',
					'editorialorbit'
				) }
			</p>
			<div className="eo-settings__save-actions">
				{ form.dirty && (
					<Button
						variant="tertiary"
						onClick={ form.discard }
						disabled={ form.saving }
					>
						{ __( 'Cancel', 'editorialorbit' ) }
					</Button>
				) }
				<Button
					variant="primary"
					onClick={ () => form.save() }
					loading={ form.saving }
					disabled={ ! form.dirty || ! form.ready }
					disabledReason={ __(
						'No changes to save',
						'editorialorbit'
					) }
				>
					{ __( 'Save changes', 'editorialorbit' ) }
				</Button>
			</div>
		</div>
	);
}
