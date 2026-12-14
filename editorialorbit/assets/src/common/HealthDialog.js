/**
 * Change a campaign's health (SCR-PLAN-08 "Panel: health and dates", EO-PLAN-027, M1-T104).
 *
 * "Work it out from the tasks" (automatic) or On track / At risk / Off track set by hand with
 * a required note of up to 500 characters. A value set by hand wins until the campaign's
 * tasks next change. Saves with `PATCH /campaigns/{id}` `{health, health_note}`.
 *
 *   <HealthDialog
 *     open={ open } onOpenChange={ setOpen } api={ api }
 *     campaign={ campaign } onSaved={ ( saved, before ) => … }
 *   />
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { ConfirmDialog, RadioGroup } from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import {
	HEALTH_NOTE_MAX,
	HEALTH_VALUES,
	healthLabel,
	healthRequest,
} from './campaigns';

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Open state change.
 * @param {Function} props.api          REST client.
 * @param {Object}   [props.campaign]   The campaign.
 * @param {Function} [props.onSaved]    Called with the saved campaign and the one before.
 */
export function HealthDialog( { open, onOpenChange, api, campaign, onSaved } ) {
	const [ choice, setChoice ] = useState( 'auto' );

	useEffect( () => {
		if ( open ) {
			setChoice(
				campaign?.health_manual &&
					HEALTH_VALUES.includes( campaign.health )
					? campaign.health
					: 'auto'
			);
		}
	}, [ open, campaign ] );

	const save = async ( note ) => {
		try {
			const saved = await api( `/campaigns/${ campaign.id }`, {
				method: 'PATCH',
				data: healthRequest( choice, note ),
			} );
			onSaved?.( saved, campaign );
		} catch ( failure ) {
			throw new Error(
				errorMessage(
					failure,
					__( 'Couldn’t save the health.', 'editorialorbit' )
				)
			);
		}
	};

	const manual = HEALTH_VALUES.includes( choice );

	return (
		<ConfirmDialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ sprintf(
				/* translators: %s: campaign title. */
				__( 'Change the health of “%s”?', 'editorialorbit' ),
				campaign?.title || ''
			) }
			description={ __(
				'Health set by hand shows until the campaign’s tasks next change. Then it’s worked out from the tasks again.',
				'editorialorbit'
			) }
			size="md"
			className="eo-campaign-health-dialog"
			primaryAction={ {
				label: __( 'Save health', 'editorialorbit' ),
				onAction: save,
			} }
			reason={
				manual
					? {
							label: __( 'Why?', 'editorialorbit' ),
							help: __(
								'The owner and followers see this note.',
								'editorialorbit'
							),
							minLength: 1,
							maxLength: HEALTH_NOTE_MAX,
					  }
					: undefined
			}
		>
			<RadioGroup
				label={ __( 'Health', 'editorialorbit' ) }
				value={ choice }
				onChange={ setChoice }
				options={ [
					{
						value: 'auto',
						label: __(
							'Work it out from the tasks',
							'editorialorbit'
						),
						description: __(
							'At risk when a task is late or the end is near; Off track when the end has passed or many tasks are late.',
							'editorialorbit'
						),
					},
					...HEALTH_VALUES.map( ( value ) => ( {
						value,
						label: healthLabel( value ),
					} ) ),
				] }
			/>
		</ConfirmDialog>
	);
}

export default HealthDialog;
