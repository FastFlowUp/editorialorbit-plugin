// Fixture for tests/unit/check-catalogue.test.ts: `size` is not on widget.md.
export interface WidgetProps {
	variant?: 'plain' | 'loud';
	items?: Array< { value: string; label: string } >;
	size?: 'sm';
	className?: string;
	children?: unknown;
}
export const Widget = ( props: WidgetProps ) => props.children ?? null;
