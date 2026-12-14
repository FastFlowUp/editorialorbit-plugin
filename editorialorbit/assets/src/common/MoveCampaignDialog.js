/**
 * "Move to…" (SCR-PLAN-07 row menu, SCR-PLAN-08 ⋯ More; EO-PLAN-022, M1-T100): pick a new
 * parent or "Top level". The campaign moves with all its sub-campaigns. The server refuses a
 * move into the campaign itself or one of its sub-campaigns ("A campaign can't be inside
 * itself") and one that would nest anything past 5 levels (naming the deepest one); both
 * show in the dialog's error banner and the dialog stays open.
 *
 *   <MoveCampaignDialog
 *     open={ open } onOpenChange={ setOpen } api={ api }
 *     campaign={ campaign } campaigns={ flatList }
 *     onMoved={ ( moved, parentTitle ) => … }
 *   />
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Dialog, FormField, Select } from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { descendantIds, moveOptions } from './campaigns';

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Open state change.
 * @param {Function} props.api          REST client.
 * @param {Object}   [props.campaign]   The campaign to move.
 * @param {Array}    [props.campaigns]  Every live campaign, flat.
 * @param {Function} [props.onMoved]    Called with the moved campaign and the new parent's title ('' for top level).
 */
export function MoveCampaignDialog( {
	open,
	onOpenChange,
	api,
	campaign,
	campaigns = [],
	onMoved,
} ) {
	const [ target, setTarget ] = useState( '' );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		if ( open ) {
			setTarget( '' );
			setError( '' );
		}
	}, [ open ] );

	const options = useMemo(
		() => moveOptions( campaigns, campaign ),
		[ campaigns, campaign ]
	);
	const subs = useMemo(
		() => descendantIds( campaigns, campaign?.id ).length,
		[ campaigns, campaign ]
	);
	const current = String( campaign?.parent_id || 0 );

	const move = async () => {
		if ( target === '' ) {
			setError( __( 'Choose where to move it.', 'editorialorbit' ) );
			throw new Error(
				__( 'Fix the field marked below.', 'editorialorbit' )
			);
		}
		try {
			const moved = await api( `/campaigns/${ campaign.id }/move`, {
				method: 'POST',
				data: { parent_id: Number( target ) },
			} );
			const parent = campaigns.find(
				( item ) => String( item.id ) === target
			);
			onMoved?.( moved, parent?.title || '' );
		} catch ( failure ) {
			const message = errorMessage(
				failure,
				__( 'Couldn’t move the campaign. Try again.', 'editorialorbit' )
			);
			// Shown once, in the dialog's error banner.
			throw new Error( message );
		}
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ sprintf(
				/* translators: %s: campaign title. */
				__( 'Move “%s”', 'editorialorbit' ),
				campaign?.title || ''
			) }
			size="sm"
			className="eo-campaign-move"
			primaryAction={ {
				label: __( 'Move', 'editorialorbit' ),
				onAction: move,
				disabledReason:
					target !== '' && target === current
						? __( 'It’s already there.', 'editorialorbit' )
						: undefined,
			} }
		>
			<FormField
				label={ __( 'Move to', 'editorialorbit' ) }
				help={
					subs > 0
						? sprintf(
								/* translators: %d: number of sub-campaigns. */
								_n(
									'Its %d sub-campaign moves with it.',
									'Its %d sub-campaigns move with it.',
									subs,
									'editorialorbit'
								),
								subs
						  )
						: undefined
				}
				error={ error }
				required
			>
				<Select
					value={ target }
					onChange={ ( value ) => {
						setTarget( value );
						setError( '' );
					} }
					placeholder={ __( 'Choose a campaign', 'editorialorbit' ) }
					options={ options }
					invalid={ !! error }
				/>
			</FormField>
		</Dialog>
	);
}

export default MoveCampaignDialog;
