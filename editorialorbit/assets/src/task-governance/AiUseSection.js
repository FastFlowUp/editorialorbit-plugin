/**
 * Details › **AI use** (SCR-AI-05; EO-AI-015, EO-AI-016): one summary line, the records (who
 * accepted what, when), **Show in the text** (highlights the AI-marked passages in the Write
 * tab) and **Show the AI-use note** (Automatic, Always, Never).
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Fold,
	RadioGroup,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { apiFromBoot, errorMessage } from '../common/api';
import { partLabel } from './model';

/**
 * @param {Object}   props
 * @param {Object}   props.task      Task.
 * @param {Function} props.onChanged Reload the task.
 */
export function AiUseSection( { task, onChanged } ) {
	const toast = useToast();
	const dates = useDateAdapter();
	const [ use, setUse ] = useState( null );
	const [ showing, setShowing ] = useState( false );
	const id = task?.id;

	const load = useCallback( async () => {
		if ( ! id ) {
			return;
		}
		try {
			setUse( await apiFromBoot()( `/tasks/${ id }/ai-use` ) );
		} catch {
			setUse( null );
		}
	}, [ id ] );
	useEffect( () => {
		load();
	}, [ load, task?.updated_at ] );

	if ( ! use ) {
		return null;
	}

	const setNote = async ( disclosure ) => {
		const before = use;
		setUse( { ...use, disclosure } );
		try {
			const state = await apiFromBoot()( `/tasks/${ id }/ai-disclosure`, {
				method: 'PUT',
				data: { disclosure },
			} );
			setUse( { ...before, ...state } );
			onChanged?.();
		} catch ( failure ) {
			setUse( before );
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		}
	};

	const toggleShow = () => {
		const editor = window.editorialOrbit?.write?.editor?.();
		if ( ! editor?.showAiMarks ) {
			toast.show( {
				variant: 'info',
				message: __(
					'Open the Write tab to see the passages.',
					'editorialorbit'
				),
			} );
			return;
		}
		editor.showAiMarks( ! showing );
		setShowing( ! showing );
	};

	return (
		<Fold
			title={ __( 'AI use', 'editorialorbit' ) }
			summary={ use.summary }
			headingLevel={ 2 }
			persistKey="task-details-ai-use"
			className="eo-details__fold eo-ai-use"
		>
			<p className="eo-ai-use__summary">{ use.summary }</p>
			{ use.records.length > 0 && (
				<>
					<ul className="eo-ai-use__records">
						{ use.records.map( ( record ) => (
							<li key={ record.id } className="eo-ai-use__record">
								<span className="eo-ai-use__part">
									{ partLabel( record.part ) }
								</span>
								<span className="eo-ai-use__who">
									{ sprintf(
										/* translators: 1: person, 2: date. */
										__(
											'Accepted by %1$s · %2$s',
											'editorialorbit'
										),
										record.accepted_by?.name ||
											__( 'someone', 'editorialorbit' ),
										dates.format( record.created_at )
									) }
								</span>
							</li>
						) ) }
					</ul>
					{ use.share > 0 && (
						<Button
							variant="secondary"
							size="sm"
							onClick={ toggleShow }
							aria-pressed={ showing }
						>
							{ showing
								? __( 'Hide in the text', 'editorialorbit' )
								: __( 'Show in the text', 'editorialorbit' ) }
						</Button>
					) }
				</>
			) }
			<RadioGroup
				variant="inline"
				label={ __( 'Show the AI-use note', 'editorialorbit' ) }
				value={ use.disclosure || 'auto' }
				onChange={ setNote }
				options={ [
					{
						value: 'auto',
						label: __( 'Automatic', 'editorialorbit' ),
						description: use.note_will_show
							? __(
									'The rule adds the note to this post.',
									'editorialorbit'
							  )
							: __(
									'The rule doesn’t add the note now.',
									'editorialorbit'
							  ),
					},
					{
						value: 'always',
						label: __( 'Always', 'editorialorbit' ),
					},
					{ value: 'never', label: __( 'Never', 'editorialorbit' ) },
				] }
			/>
		</Fold>
	);
}
