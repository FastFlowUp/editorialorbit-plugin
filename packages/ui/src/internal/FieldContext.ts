/**
 * What a FormField tells the control inside it (form-field.md: the child receives
 * `id`, `aria-describedby` and `aria-invalid`). Controls with their own visible label
 * (Checkbox, Toggle) read `layout` so an `inline` FormField's label is the only one shown.
 */
import { createContext, useContext } from 'react';

export interface FieldContextValue {
	layout: 'stacked' | 'inline' | 'settings-row' | 'group';
	labelId: string;
	helpText: boolean;
}

export const FieldContext = createContext< FieldContextValue | null >( null );

export const useFieldContext = () => useContext( FieldContext );
