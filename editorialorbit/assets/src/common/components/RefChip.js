/**
 * RefChip (R42, EO-PLAN-032): a task or campaign reference ID (`TSK-42`, `CPN-12`) in mono,
 * copied on click. Built on Orbit UI's Badge `ref` variant.
 *
 *   <RefChip value={ task.ref } />
 */
import { Badge } from '@editorialorbit/ui';

/**
 * @param {Object}    props
 * @param {string}    props.value       The reference ID.
 * @param {'sm'|'md'} [props.size]      Size.
 * @param {string}    [props.className] Extra class.
 */
export function RefChip( { value, size = 'sm', className, ...rest } ) {
	if ( ! value ) {
		return null;
	}
	return (
		<Badge
			variant="ref"
			size={ size }
			copyValue={ value }
			className={ className }
			{ ...rest }
		>
			{ value }
		</Badge>
	);
}

export default RefChip;
