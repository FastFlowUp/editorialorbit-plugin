/**
 * The `@editorialorbit/ui/date` entry: the lazy DatePicker chunk (R81 follow-up), built
 * to build/orbit-ui-date.js (handle `editorialorbit-ui-date`, global
 * `window.editorialOrbit.uiDate`), loaded only by screens that pick dates. It takes
 * everything else from `@editorialorbit/ui`.
 */
export { DatePicker } from './DatePicker';
export type {
	DatePickerProps,
	DatePickerValue,
	DatePickerPreset,
	DateRange,
} from './DatePicker';
