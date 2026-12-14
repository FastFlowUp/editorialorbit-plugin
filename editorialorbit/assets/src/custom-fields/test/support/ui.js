/*
 * Small Orbit UI stand-ins for the custom fields screens (jest only).
 */
// eslint-disable-next-line import/no-extraneous-dependencies -- the test renderer's React.
const React = require( 'react' );

const ListContext = React.createContext( null );

module.exports = {
	Badge: ( { children } ) => <span>{ children }</span>,
	Banner: ( { title, children } ) => (
		<div role="status">
			{ title && <strong>{ title }</strong> }
			{ children }
		</div>
	),
	Button: ( { children, onClick, disabled, ...rest } ) => (
		<button
			type="button"
			onClick={ onClick }
			disabled={ disabled }
			aria-label={ rest[ 'aria-label' ] }
		>
			{ children }
		</button>
	),
	Checkbox: ( { label } ) => <span>{ label }</span>,
	CheckboxGroup: ( { label, children } ) => (
		<fieldset>
			<legend>{ label }</legend>
			{ children }
		</fieldset>
	),
	Dialog: ( { title, description, children } ) => (
		<div role="dialog" aria-label={ title }>
			<p>{ description }</p>
			{ children }
		</div>
	),
	EmptyState: ( { message } ) => <p>{ message }</p>,
	Input: ( { value, onChange, ...rest } ) => (
		<input
			aria-label={ rest[ 'aria-label' ] }
			value={ value }
			onChange={ ( event ) => onChange( event.target.value ) }
		/>
	),
	List: ( { items, renderItem, busy, empty, children } ) => {
		if ( busy ) {
			return <div data-testid="busy" />;
		}
		if ( items && ! items.length ) {
			return empty || null;
		}
		return (
			<ListContext.Provider value>
				<ul>{ items ? items.map( renderItem ) : children }</ul>
			</ListContext.Provider>
		);
	},
	ListGroup: ( { label, children } ) => (
		<section>
			<h3>{ label }</h3>
			{ children }
		</section>
	),
	ListItem: ( { title, secondary, meta, actions } ) => (
		<li>
			{ title } { secondary } { meta } { actions }
		</li>
	),
	SegmentedControl: ( { options, value, onChange } ) => (
		<div role="radiogroup">
			{ options.map( ( option ) => (
				<button
					type="button"
					role="radio"
					aria-checked={ option.value === value }
					key={ option.value }
					onClick={ () => onChange( option.value ) }
				>
					{ option.label }
				</button>
			) ) }
		</div>
	),
};
