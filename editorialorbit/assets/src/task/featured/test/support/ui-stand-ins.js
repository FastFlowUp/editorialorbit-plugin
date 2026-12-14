/*
 * Stand-ins for the Orbit UI components the featured image uses (jest only).
 */
// eslint-disable-next-line import/no-extraneous-dependencies -- the test renderer's React.
const React = require( 'react' );

const toast = { show: jest.fn() };
const TabsContext = React.createContext( { selected: '', onSelect: () => {} } );

const forward = ( render ) => React.forwardRef( render );

module.exports = {
	IconAI: () => null,
	IconCheck: () => null,
	IconChevronLeft: () => null,
	IconChevronRight: () => null,
	IconExternal: () => null,
	IconPlus: () => null,
	__toast: toast,
	useToast: () => toast,
	Banner: ( { children, actions } ) => (
		<div role="alert">
			{ children }
			{ actions }
		</div>
	),
	Button: ( {
		children,
		onClick,
		disabled,
		disabledReason,
		'aria-label': label,
	} ) => (
		<button
			type="button"
			onClick={ onClick }
			disabled={ disabled }
			aria-label={ label }
			title={ disabledReason }
		>
			{ children }
		</button>
	),
	Checkbox: ( { label, checked, onChange } ) => (
		// eslint-disable-next-line jsx-a11y/label-has-associated-control -- the input is inside.
		<label>
			<input
				type="checkbox"
				checked={ Boolean( checked ) }
				onChange={ ( event ) => onChange( event.target.checked ) }
			/>
			{ label }
		</label>
	),
	Dialog: function Dialog( {
		open,
		title,
		children,
		primaryAction,
		footerStart,
		onOpenChange,
	} ) {
		// eslint-disable-next-line @wordpress/no-unused-vars-before-return -- hooks come first.
		const [ error, setError ] = React.useState( '' );
		if ( ! open ) {
			return null;
		}
		return (
			<div role="dialog" aria-label={ title }>
				{ error && <p data-testid="dialog-error">{ error }</p> }
				{ children }
				{ footerStart }
				{ primaryAction && (
					<>
						<button
							type="button"
							aria-disabled={
								primaryAction.disabledReason
									? 'true'
									: undefined
							}
							onClick={ async () => {
								if ( primaryAction.disabledReason ) {
									return;
								}
								try {
									await primaryAction.onAction();
									onOpenChange?.( false );
								} catch ( reason ) {
									setError( reason.message );
								}
							} }
						>
							{ primaryAction.label }
						</button>
						{ primaryAction.disabledReason && (
							<span data-testid="disabled-reason">
								{ primaryAction.disabledReason }
							</span>
						) }
					</>
				) }
			</div>
		);
	},
	EmptyState: ( { message, action } ) => (
		<div>
			{ message }
			{ action }
		</div>
	),
	FileDrop: ( { onFiles, items } ) => (
		<div>
			<input
				type="file"
				data-testid="file-drop"
				onChange={ ( event ) =>
					onFiles( Array.from( event.target.files ) )
				}
			/>
			{ items.map( ( row ) => (
				<p key={ row.id } data-progress={ row.progress ?? '' }>
					{ row.name } { row.error }
				</p>
			) ) }
		</div>
	),
	Fold: ( { title, summary, children } ) => (
		<section aria-label={ title }>
			<h3>{ title }</h3>
			<div data-testid="fold-summary">{ summary }</div>
			{ children }
		</section>
	),
	FormField: ( { label, error, help, children } ) => (
		<div>
			<span>{ label }</span>
			{ help && <span data-testid="help">{ help }</span> }
			{ error && <span role="alert">{ error }</span> }
			{ React.cloneElement( children, {
				'aria-label': typeof label === 'string' ? label : undefined,
			} ) }
		</div>
	),
	Input: forward(
		(
			{
				value,
				onChange,
				onBlur,
				onKeyDown,
				readOnly,
				disabled,
				type,
				'aria-label': label,
				'aria-describedby': describedBy,
				placeholder,
			},
			ref
		) => (
			<input
				ref={ ref }
				type={ type }
				value={ value }
				readOnly={ readOnly }
				disabled={ disabled }
				aria-label={ label }
				aria-describedby={ describedBy }
				placeholder={ placeholder }
				onChange={ ( event ) => onChange?.( event.target.value ) }
				onBlur={ onBlur }
				onKeyDown={ onKeyDown }
			/>
		)
	),
	IconButton: ( { label, onClick, disabled, pressed } ) => (
		<button
			type="button"
			aria-label={ label }
			aria-pressed={ pressed === undefined ? undefined : pressed }
			disabled={ disabled }
			onClick={ onClick }
		/>
	),
	SegmentedControl: ( { label, options, value, onChange } ) => (
		<div role="radiogroup" aria-label={ label }>
			{ options.map( ( option ) => (
				<button
					key={ option.value }
					type="button"
					role="radio"
					aria-checked={ option.value === value }
					onClick={ () => onChange( option.value ) }
				>
					{ option.label }
				</button>
			) ) }
		</div>
	),
	Skeleton: () => <span data-testid="skeleton" />,
	Spinner: () => <span data-testid="spinner" />,
	Toggle: ( { label, checked, onChange } ) => (
		// eslint-disable-next-line jsx-a11y/label-has-associated-control -- the input is inside.
		<label>
			<input
				type="checkbox"
				role="switch"
				checked={ Boolean( checked ) }
				onChange={ ( event ) => onChange( event.target.checked ) }
			/>
			{ label }
		</label>
	),
	Tabs: ( { selectedId, onSelect, children } ) => (
		<TabsContext.Provider value={ { selected: selectedId, onSelect } }>
			{ children }
		</TabsContext.Provider>
	),
	TabList: ( { children } ) => <div role="tablist">{ children }</div>,
	Tab: function Tab( { id, children } ) {
		const { selected, onSelect } = React.useContext( TabsContext );
		return (
			<button
				type="button"
				role="tab"
				aria-selected={ selected === id }
				onClick={ () => onSelect( id ) }
			>
				{ children }
			</button>
		);
	},
	TabPanel: function TabPanel( { tabId, children } ) {
		const { selected } = React.useContext( TabsContext );
		return selected === tabId ? (
			<div role="tabpanel">{ children }</div>
		) : null;
	},
	Textarea: ( {
		value,
		onChange,
		onBlur,
		readOnly,
		'aria-label': label,
	} ) => (
		<textarea
			value={ value }
			readOnly={ readOnly }
			aria-label={ label }
			onChange={ ( event ) => onChange?.( event.target.value ) }
			onBlur={ onBlur }
		/>
	),
	Tooltip: ( { content, children } ) => (
		<span data-tooltip={ content }>{ children }</span>
	),
};
