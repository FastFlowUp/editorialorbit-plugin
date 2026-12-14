/*
 * Small Orbit UI stand-ins for the featured image extras (jest only).
 */
// eslint-disable-next-line import/no-extraneous-dependencies -- the test renderer's React.
const React = require( 'react' );

const toast = { show: jest.fn() };

module.exports = {
	__toast: toast,
	useToast: () => toast,
	Button: ( { children, onClick, disabled } ) => (
		<button type="button" onClick={ onClick } disabled={ disabled }>
			{ children }
		</button>
	),
	Card: ( { children, className } ) => (
		<div className={ className }>{ children }</div>
	),
	Fold: ( { title, children } ) => (
		<section aria-label={ title }>{ children }</section>
	),
	Skeleton: () => <div data-testid="skeleton" />,
	Select: ( { options, value, onChange, placeholder, ...rest } ) => (
		<select
			aria-labelledby={ rest[ 'aria-labelledby' ] }
			value={ value }
			onChange={ ( event ) => onChange( event.target.value ) }
		>
			<option value="">{ placeholder }</option>
			{ options.map( ( option ) => (
				<option key={ option.value } value={ option.value }>
					{ option.label }
				</option>
			) ) }
		</select>
	),
};
