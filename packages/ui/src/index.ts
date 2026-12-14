/**
 * The `@editorialorbit/ui` entry: Orbit UI public API (named exports only).
 *
 * Importing it also pulls in orbit-ui.css (layers, tokens, reset, base, utilities and,
 * as components are added, each component's own CSS).
 */
// orbit-ui.css, in cascade order: the layer statement, the generated tokens (and text
// utilities), reset, base and utilities; each component imports its own CSS after these.
// The shield is not imported: it ships on its own as orbit-shield.css, unlayered.
import './styles/layers.css';
import '../dist/tokens.css';
import './styles/reset.css';
import './styles/base.css';
import './styles/utilities.css';
import './styles/focus.css';

export * from './provider';
export * from './icons';

// Actions and basic form controls (M1-T121). Each module imports its own CSS.
export * from './primitives/Spinner';
export * from './primitives/Button';
export * from './primitives/IconButton';
export * from './components/FormField';
export * from './primitives/Input';
export * from './primitives/Textarea';
export * from './primitives/Checkbox';
export * from './primitives/Radio';
export * from './primitives/Toggle';
export * from './components/SegmentedControl';

// Display components (M1-T123).
export * from './components/Tooltip';
export * from './primitives/Kbd';
export * from './primitives/IconTile';
export * from './primitives/StatusPill';
export * from './primitives/Badge';
export * from './primitives/Avatar';
export * from './primitives/ProgressBar';
export * from './primitives/Skeleton';
export * from './components/DescriptionList';
export * from './components/Stat';

// Overlays and feedback (M1-T125).
export * from './components/Popover';
export * from './components/Dialog';
export * from './components/Drawer';
export * from './components/Toast';
export * from './components/Banner';

// Containers, lists and layout helpers (M1-T126). DataTable is in the lazy
// `@editorialorbit/ui/table` chunk (R81).
export * from './components/Card';
export * from './components/Fold';
export * from './components/EmptyState';
export * from './components/List';
export * from './components/TreeList';
export * from './patterns/layout';

// Navigation (M1-T124).
export * from './components/Tabs';
export * from './components/Breadcrumb';
export * from './components/SideNav';
export * from './components/PageHeader';
export * from './components/Menu';
// CommandPalette is in the lazy `@editorialorbit/ui/palette` chunk (R81 follow-up).

// Pickers (M1-T122). DatePicker is in the lazy `@editorialorbit/ui/date` chunk.
export * from './components/Select';
export * from './components/Combobox';
export * from './components/ColorPicker';
export * from './components/FileDrop';

// Editorial components (M1-T127). FilterBar and CommentThread are in the lazy
// `@editorialorbit/ui/filters` and `@editorialorbit/ui/comments` chunks (core budget, R85).
export * from './components/StepsList';
export * from './components/Stepper';
export * from './components/Checklist';

// Views (M1-T129). SidePanel is in the core: the task and campaign pages both use it.
// Timeline and EditorToolbar are in the lazy `@editorialorbit/ui/timeline` and
// `@editorialorbit/ui/editor` chunks (R102); the Ariakit toolbar EditorToolbar builds on
// stays here so the editor chunk doesn't carry a second copy of Ariakit.
export * from './views/SidePanel';
export { Toolbar, ToolbarItem } from './views/EditorToolbar/toolbar';
export type {
	ToolbarProps,
	ToolbarItemProps,
} from './views/EditorToolbar/toolbar';
export {
	tokens,
	tokensVersion,
	cssVar,
	cssVarName,
	statusStyle,
	flagStyle,
	statusSlugs,
	flagSlugs,
	campaignColors,
	chartSeries,
	avatarTints,
	breakpoints,
} from './tokens';
export type {
	TokenPath,
	StatusSlug,
	FlagSlug,
	StatusStyle,
	FlagStyle,
	CampaignColorName,
	AvatarTintName,
} from './tokens';
