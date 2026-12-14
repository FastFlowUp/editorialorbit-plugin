/**
 * Built-in strings of Orbit UI (EO-DS-013, README §9 rule 8).
 *
 * The package never calls a translation function. In WordPress, `assets/src/common/orbit-messages.js`
 * fills these keys with translated strings; the standalone app passes its own.
 * Placeholders use `{name}` and are filled by `formatMessage()`.
 */

export interface OrbitMessages {
	/** Close button of dialogs, drawers, banners and toasts. */
	close: string;
	/** Cancel button of confirm and reason dialogs. */
	cancel: string;
	/** Toast action that reverts the last change (R51e). */
	undo: string;
	/** Dismiss button of a banner or toast. */
	dismiss: string;
	/** Accessible label of a spinner or a loading region. */
	loading: string;
	/** Accessible label of an overflow ("…") menu button. */
	moreActions: string;
	/** Marks a required field in a FormField label. */
	required: string;
	/** Marks an optional field when most fields are required. */
	optional: string;
	/** Input (search): the clear button. */
	clearSearch: string;
	/** Input (readonly): the copy button, and its confirmation. */
	copy: string;
	copied: string;
	/** IconButton with a count badge; `{label}` is the button's name, `{count}` a number. */
	unreadCount: string;
	/** Heading of the form error summary. */
	errorSummary: string;
	/** FilterBar: add a filter. */
	addFilter: string;
	/** FilterBar: remove every filter. */
	clearFilters: string;
	/** Combobox and Select: nothing matches. */
	noResults: string;
	/** Combobox: a removable chip; `{label}` is the option. */
	removeItem: string;
	/** DataTable: selection count announcement; `{count}` is a number. */
	selectedCount: string;
	/** Calendar and DatePicker navigation. */
	previousMonth: string;
	nextMonth: string;
	today: string;
	/** Chart: switch to the table view and back (EO-DS-010). */
	showAsTable: string;
	showAsChart: string;
	/** Chart: the loading region, the default empty sentence, the folded 7th+ series. */
	chartLoading: string;
	chartEmpty: string;
	chartOther: string;
	/** ChartTable: the first column header of a time chart, and the totals row. */
	chartDate: string;
	chartTotal: string;
	/** Chart focus marker, announced: `{x}` is the date or label, `{values}` the list below. */
	chartPoint: string;
	/** One series in that list: `{label}` is the series name, `{value}` its number. */
	chartValue: string;
	/** Chart text alternative when no `summary` is given; `{title}`, `{from}`, `{to}`, `{start}`, `{end}`. */
	chartSummary: string;
	/** Board, Calendar and Timeline single-pointer alternative (EO-DS-009). */
	moveTo: string;
	/** Board move announcement; `{column}`, `{position}`, `{total}`. */
	movedTo: string;
	/** Board keyboard move: picked up (`{title}` too) and each step over a column. */
	boardPickedUp: string;
	boardOver: string;
	/** Board: an empty column, and the whole board empty. */
	noTasks: string;
	boardEmpty: string;
	/** Calendar keyboard move: picked up (`{title}`, `{date}`), each step, the drop. */
	calendarPickedUp: string;
	calendarOver: string;
	calendarMovedTo: string;
	/** Board, Calendar and Timeline: a move put back with Esc, and a refused move. */
	moveCancelled: string;
	moveFailed: string;
	/** Hidden instructions every draggable card and chip is described by. */
	moveInstructions: string;
	/** Calendar week navigation, and the "Move to…" date steps. */
	previousWeek: string;
	nextWeek: string;
	previousDay: string;
	nextDay: string;
	/** Calendar "Move to…": the group of date steps. */
	dateGroup: string;
	/** Calendar day overflow: `{count}` more chips. */
	calendarMore: string;
	/** Calendar "+" on a day; `{date}` is the full date. */
	addTaskOn: string;
	/** Calendar day names and collapsed Board columns: the number of tasks. */
	taskCountOne: string;
	taskCount: string;
	/** Calendar empty sentence above the grid. */
	calendarEmptyMonth: string;
	calendarEmptyWeek: string;
	/** StepsList: a finished step and a step that asked for changes (EO-DS-008). */
	stepDone: string;
	stepNeedsChanges: string;
	/** Fold and TreeList toggles. */
	expand: string;
	collapse: string;
	/** Toast region label (F6 moves focus into it). */
	notifications: string;
	/** Toast shown after Undo ran (R51e). */
	undone: string;
	/** Error toast when Undo itself failed. */
	undoFailed: string;
	/** Dialog and Drawer: Esc or Close with unsaved edits asks this, inline. */
	discardChanges: string;
	discard: string;
	keepEditing: string;
	/** Reason dialog: the action explains why it can't run yet; `{count}` is a number. */
	reasonTooShort: string;
	/** Banner: the folded line with error codes for support. */
	detailsForSupport: string;
	/** StatusPill: the six status words (ux-guidelines §3.1, EO-DS-008). */
	statusDraft: string;
	statusInReview: string;
	statusNeedsChanges: string;
	statusApproved: string;
	statusScheduled: string;
	statusPublished: string;
	/** StatusPill: flag words and campaign health. */
	flagOverdue: string;
	flagAtRisk: string;
	flagOffTrack: string;
	flagNotScheduled: string;
	flagChangedOnSite: string;
	flagCouldntPublish: string;
	flagExpired: string;
	flagAi: string;
	healthOnTrack: string;
	/** StatusPill that opens the status menu; `{label}` is the status word. */
	changeStatus: string;
	/** Badge `cloud`: the visible tag and its spoken name (features that run on EditorialOrbit Cloud). */
	cloudBadge: string;
	cloudBadgeLabel: string;
	/** Stepper and Checklist: a step or item this site can't use. */
	unavailable: string;
	/** Badge `ref`: copy button name; `{value}` is the ID. */
	copyValue: string;
	/** Badge with `onRemove`; `{label}` is the label text. */
	removeLabel: string;
	/** Avatar: a team (`{name}`), an empty assignee, and the AvatarGroup overflow. */
	avatarTeam: string;
	unassigned: string;
	/** AvatarGroup "+N": `{count}` hidden people, `{names}` their names. */
	avatarMore: string;
	/** AvatarGroup label: `{names}` shown, `{count}` the rest. */
	avatarGroup: string;
	/** Kbd: spoken names of glyph keys (⌘ ⌥ ⇧ ⌃ ← → ↑ ↓). */
	keyCommand: string;
	keyOption: string;
	keyShift: string;
	keyControl: string;
	keyLeft: string;
	keyRight: string;
	keyUp: string;
	keyDown: string;
	/** ProgressBar value text: `{value}` of `{max}`, the late part, paused and stopped jobs. */
	progressValue: string;
	progressLate: string;
	progressPaused: string;
	progressStopped: string;
	/** DescriptionList: the spoken name of an empty "—" value. */
	notSet: string;
	/** Stat `Delta`: change in words; `{value}` is the formatted change. */
	deltaUp: string;
	deltaDown: string;
	deltaFlat: string;
	/** DataTable: the column picker button and its popover title. */
	columns: string;
	/** DataTable bulk bar: clears the selection. */
	clearSelection: string;
	/** DataTable: the header checkbox, and a row checkbox (`{label}` is the row's title). */
	selectAllRows: string;
	selectRow: string;
	/** EmptyState: the optional docs link. */
	learnMore: string;
	/** EmptyState `kind="filtered"`: the default sentence. */
	noMatches: string;
	/** TreeList: loading children failed, and the retry button. */
	loadFailed: string;
	tryAgain: string;
	/** TreeList keyboard move: picked up, moved (`{label}`, `{position}`, `{total}`), cancelled. */
	treePickedUp: string;
	treeMoved: string;
	treeMoveCancelled: string;
	/** Breadcrumb: the `nav` name, and the "…" button of collapsed levels (M1-T124). */
	breadcrumb: string;
	breadcrumbHidden: string;
	/** SideNav: the `nav` name, and the label of the Select it collapses to. */
	settingsNav: string;
	settingsSection: string;
	/** PageHeader: an inline title rename failed. */
	renameFailed: string;
	/** CommandPalette: dialog name, placeholder, group names and states. */
	search: string;
	searchPlaceholder: string;
	recentlyViewed: string;
	actions: string;
	searchFailed: string;
	/** CommandPalette: nothing found; `{query}` is what was typed. */
	noResultsFor: string;
	/** CommandPalette and Combobox: announced result count; `{count}` is a number. */
	resultCount: string;
	/** CommandPalette footer hints, each after its keys (↑↓, Enter, Esc). */
	hintMove: string;
	hintOpen: string;
	hintClose: string;
	/** Combobox: remote search in progress, the create row (`{query}`), "+N" tokens. */
	searching: string;
	createOption: string;
	moreTokens: string;
	/** Combobox: announced after a token is removed; `{label}` is the option. */
	removedItem: string;
	/** Select: a list with no options. */
	nothingToChoose: string;
	/** DatePicker: empty trigger, Clear, time field, its error, the zone note (`{zone}`). */
	noDate: string;
	clear: string;
	time: string;
	invalidTime: string;
	siteTimeZone: string;
	/** DatePicker: spoken after a day outside min/max. */
	dateUnavailable: string;
	/** DatePicker range presets. */
	presetLast7Days: string;
	presetLast28Days: string;
	presetThisMonth: string;
	presetCustom: string;
	/** ColorPicker: the campaign palette names (swatches are named, never hex alone). */
	colorViolet: string;
	colorBlue: string;
	colorSky: string;
	colorRose: string;
	colorRed: string;
	colorGreen: string;
	colorAmber: string;
	colorSlate: string;
	/** ColorPicker: hex field label and error, contrast result (`{ratio}`), warning. */
	customColor: string;
	hexInvalid: string;
	contrastResult: string;
	contrastWarning: string;
	/** ColorPicker compact trigger; `{name}` is the colour name. */
	colorValue: string;
	/** FileDrop: zone text, button, drag-over text, page overlay. */
	dropFiles: string;
	chooseFiles: string;
	/** FileDrop with `multiple={ false }`. */
	dropFile: string;
	chooseFile: string;
	dropToUpload: string;
	dropToAdd: string;
	/** FileDrop rules line: `{types}` ("PDF or DOCX") and `{size}` ("10 MB"). */
	fileRules: string;
	fileRulesSize: string;
	/** FileDrop errors: `{size}`, and `{name}` with `{types}`. */
	fileTooLarge: string;
	fileWrongType: string;
	/** FileDrop announcements; `{name}` is the file name. */
	fileUploading: string;
	fileUploaded: string;
	fileFailed: string;
	/** Editorial components (M1-T127): StepsList and Stepper hidden state text. */
	stepCurrent: string;
	stepCompleted: string;
	stepNotStarted: string;
	stepError: string;
	stepSkipped: string;
	stepNotNeeded: string;
	/** StepsList `ol` name, its empty sentence, and the move-on announcement (`{step}`). */
	steps: string;
	stepsEmpty: string;
	stepNext: string;
	/** Stepper: `nav` name, "Step 2 of 4" (`{current}`, `{total}`), completed-step button (`{label}`). */
	progress: string;
	stepCounter: string;
	stepGoBack: string;
	/** Checklist: hidden item states, "2 of 5 done" (`{done}`, `{total}`), states and links. */
	checklistOpen: string;
	checklistMissing: string;
	checklistBlocking: string;
	checklistCount: string;
	checklistChecking: string;
	checklistComplete: string;
	checklistMissingCount: string;
	goToField: string;
	/** FilterBar: the bar's and panel's name, "Filters (3)", chip names (`{label}`, `{value}`). */
	filters: string;
	filtersCount: string;
	filterChange: string;
	filterRemove: string;
	filterClearGroup: string;
	filtersCleared: string;
	filterSearchOptions: string;
	filterFrom: string;
	filterTo: string;
	/** CommentThread: composer, menu, states and announcements (`{name}` who resolved). */
	comments: string;
	commentReply: string;
	commentReplyAction: string;
	commentSend: string;
	commentSave: string;
	commentEdit: string;
	commentCopyLink: string;
	commentDelete: string;
	commentDeleteConfirm: string;
	commentDeleted: string;
	commentDeletedUser: string;
	commentEdited: string;
	commentByAgent: string;
	commentSending: string;
	commentSendFailed: string;
	commentSendFailedShort: string;
	commentMention: string;
	commentRequestPlaceholder: string;
	commentResolve: string;
	commentReopen: string;
	commentResolved: string;
	commentResolvedBy: string;
	commentShow: string;
	commentHide: string;
	commentNone: string;
	commentReadOnly: string;
	commentAdded: string;
	commentYou: string;
	justNow: string;
	/** Timeline (M1-T129): name column, empty sentence and its action, a row without dates. */
	timelineName: string;
	timelineEmpty: string;
	timelineNewCampaign: string;
	timelineNoDates: string;
	/** Timeline: zoom control, its options and quarter paging. */
	timelineZoom: string;
	timelineWeek: string;
	timelineMonth: string;
	timelineQuarter: string;
	previousQuarter: string;
	nextQuarter: string;
	/** Timeline: a date range in words (`{start}`, `{end}`), e.g. "2 to 27 November". */
	timelineRange: string;
	/** Timeline keyboard move: picked up (`{label}`, `{range}`), moved, dates changed. */
	timelinePickedUp: string;
	timelineMovedTo: string;
	timelineChanged: string;
	/** Timeline "Change dates…" menu and its end-date group. */
	changeDates: string;
	endDateGroup: string;
	/** Timeline: a child whose dates fall outside its campaign's (a warning, R32c). */
	timelineOutsideParent: string;
	/** SidePanel (M1-T129): collapse and expand the right panel. */
	collapsePanel: string;
	expandPanel: string;
	/** EditorToolbar (M1-T129): toolbar name, block type, mode and save state. */
	formatting: string;
	blockType: string;
	editingMode: string;
	modeEditing: string;
	modeSuggesting: string;
	saveSaved: string;
	saveSaving: string;
	saveError: string;
	saveOffline: string;
	/** Calendar week view: the row of tasks without a time (EO-PLAN-002). */
	allDay: string;
}

export type OrbitMessageKey = keyof OrbitMessages;

/** English defaults. Missing keys fall back to these with a development warning. */
export const defaultMessages: Readonly< OrbitMessages > = Object.freeze( {
	close: 'Close',
	cancel: 'Cancel',
	undo: 'Undo',
	dismiss: 'Dismiss',
	loading: 'Loading…',
	moreActions: 'More actions',
	required: '(required)',
	optional: '(optional)',
	clearSearch: 'Clear search',
	copy: 'Copy',
	copied: 'Copied',
	unreadCount: '{label}, {count} unread',
	errorSummary: 'Fix these before you continue:',
	addFilter: 'Add filter',
	clearFilters: 'Clear filters',
	noResults: 'No results',
	removeItem: 'Remove {label}',
	selectedCount: '{count} selected',
	previousMonth: 'Previous month',
	nextMonth: 'Next month',
	today: 'Today',
	showAsTable: 'Show as table',
	showAsChart: 'Show as chart',
	chartLoading: 'Loading chart',
	chartEmpty: 'No data in this period.',
	chartOther: 'Other',
	chartDate: 'Date',
	chartTotal: 'Total',
	chartPoint: '{x}: {values}',
	chartValue: '{label} {value}',
	chartSummary: '{title} went from {from} to {to} between {start} and {end}.',
	moveTo: 'Move to…',
	movedTo: 'Moved to {column}, position {position} of {total}',
	boardPickedUp:
		'Picked up {title}. {column}, position {position} of {total}.',
	boardOver: 'Over {column}, position {position} of {total}',
	noTasks: 'No tasks',
	boardEmpty: 'No tasks yet.',
	calendarPickedUp: 'Picked up {title}. {date}.',
	calendarOver: 'Over {date}',
	calendarMovedTo: 'Moved to {date}',
	moveCancelled: 'Move cancelled.',
	moveFailed: "Couldn't move the task. Try again.",
	moveInstructions:
		'Press Space to pick up, use the arrow keys to move, Space to drop and Escape to cancel. Press M for Move to….',
	previousWeek: 'Previous week',
	nextWeek: 'Next week',
	previousDay: 'Previous day',
	nextDay: 'Next day',
	dateGroup: 'Date',
	calendarMore: '+{count} more',
	addTaskOn: 'Add task on {date}',
	taskCountOne: '1 task',
	taskCount: '{count} tasks',
	calendarEmptyMonth: 'No tasks this month.',
	calendarEmptyWeek: 'No tasks this week.',
	stepDone: 'Done',
	stepNeedsChanges: 'Needs changes',
	expand: 'Expand',
	collapse: 'Collapse',
	notifications: 'Notifications',
	undone: 'Undone',
	undoFailed: "Couldn't undo. Try again.",
	discardChanges: 'Discard changes?',
	discard: 'Discard',
	keepEditing: 'Keep editing',
	reasonTooShort: 'Write at least {count} characters.',
	detailsForSupport: 'Details for support',
	statusDraft: 'Draft',
	statusInReview: 'In review',
	statusNeedsChanges: 'Needs changes',
	statusApproved: 'Approved',
	statusScheduled: 'Scheduled',
	statusPublished: 'Published',
	flagOverdue: 'Overdue',
	flagAtRisk: 'At risk',
	flagOffTrack: 'Off track',
	flagNotScheduled: 'Not scheduled yet',
	flagChangedOnSite: 'Changed on the site',
	flagCouldntPublish: "Couldn't publish",
	flagExpired: 'Expired',
	flagAi: 'AI suggestion',
	healthOnTrack: 'On track',
	changeStatus: 'Status: {label}. Change status',
	cloudBadge: 'Cloud',
	cloudBadgeLabel: 'Needs EditorialOrbit Cloud',
	unavailable: 'Not available',
	copyValue: 'Copy {value}',
	removeLabel: 'Remove label {label}',
	avatarTeam: '{name} (team)',
	unassigned: 'Unassigned',
	avatarMore: '{count} more: {names}',
	avatarGroup: '{names} and {count} others',
	keyCommand: 'Command',
	keyOption: 'Option',
	keyShift: 'Shift',
	keyControl: 'Control',
	keyLeft: 'Left arrow',
	keyRight: 'Right arrow',
	keyUp: 'Up arrow',
	keyDown: 'Down arrow',
	progressValue: '{value} of {max}',
	progressLate: '{count} late',
	progressPaused: 'Paused · {value}',
	progressStopped: 'Stopped at {value}',
	notSet: 'Not set',
	deltaUp: 'up {value}',
	deltaDown: 'down {value}',
	deltaFlat: 'no change',
	columns: 'Columns',
	clearSelection: 'Clear',
	selectAllRows: 'Select all rows',
	selectRow: 'Select {label}',
	learnMore: 'Learn more',
	noMatches: 'Nothing matches these filters.',
	loadFailed: "Couldn't load these items.",
	tryAgain: 'Try again',
	treePickedUp:
		'{label} picked up. Use the arrow keys to move it, Space to drop, Escape to cancel.',
	treeMoved: '{label} moved to position {position} of {total}.',
	treeMoveCancelled: 'Move cancelled.',
	breadcrumb: 'Breadcrumb',
	breadcrumbHidden: 'Show hidden levels',
	settingsNav: 'Settings',
	settingsSection: 'Settings section',
	renameFailed: "Couldn't rename. Try again.",
	search: 'Search',
	searchPlaceholder: 'Search tasks, campaigns, people…',
	recentlyViewed: 'Recently viewed',
	actions: 'Actions',
	searchFailed: "Couldn't search. Check your connection and try again.",
	noResultsFor: 'No results for “{query}”.',
	resultCount: '{count} results',
	hintMove: 'to move',
	hintOpen: 'to open',
	hintClose: 'to close',
	searching: 'Searching…',
	createOption: 'Create “{query}”',
	moreTokens: '+{count}',
	removedItem: 'Removed {label}',
	nothingToChoose: 'Nothing to choose yet.',
	noDate: 'No date',
	clear: 'Clear',
	time: 'Time',
	invalidTime: 'Use a time like 09:30.',
	siteTimeZone: 'Site time zone: {zone}',
	dateUnavailable: 'unavailable',
	presetLast7Days: 'Last 7 days',
	presetLast28Days: 'Last 28 days',
	presetThisMonth: 'This month',
	presetCustom: 'Custom',
	colorViolet: 'Violet',
	colorBlue: 'Blue',
	colorSky: 'Sky',
	colorRose: 'Rose',
	colorRed: 'Red',
	colorGreen: 'Green',
	colorAmber: 'Amber',
	colorSlate: 'Slate',
	customColor: 'Hex colour',
	hexInvalid: 'Use a hex colour like #6D3FD6.',
	contrastResult: 'Text contrast {ratio}:1',
	contrastWarning:
		"Text on this colour is hard to read; we'll use dark text.",
	colorValue: 'Colour: {name}',
	dropFiles: 'Drop files here or',
	chooseFiles: 'Choose files',
	dropFile: 'Drop a file here or',
	chooseFile: 'Choose a file',
	dropToUpload: 'Drop to upload',
	dropToAdd: 'Drop files to add them',
	fileRules: '{types}, up to {size}',
	fileRulesSize: 'Up to {size}',
	fileTooLarge: 'This file is larger than {size}.',
	fileWrongType: "{name} isn't a {types}.",
	fileUploading: 'Uploading {name}…',
	fileUploaded: '{name} uploaded.',
	fileFailed: "Couldn't upload {name}.",
	stepCurrent: 'Current step',
	stepCompleted: 'Completed',
	stepNotStarted: 'Not started',
	stepError: 'Needs attention',
	stepSkipped: 'Skipped',
	stepNotNeeded: 'Not needed',
	steps: 'Steps',
	stepsEmpty: 'No steps. This task publishes without approval.',
	stepNext: 'Next: {step}',
	progress: 'Progress',
	stepCounter: 'Step {current} of {total}',
	stepGoBack: 'Go back to {label}',
	checklistOpen: 'Not done',
	checklistMissing: 'Missing',
	checklistBlocking: 'Blocking',
	checklistCount: '{done} of {total} done',
	checklistChecking: 'Checking…',
	checklistComplete: 'Setup complete.',
	checklistMissingCount: '{count} still missing',
	goToField: 'Go to field',
	filters: 'Filters',
	filtersCount: 'Filters ({count})',
	filterChange: '{label}: {value}, change',
	filterRemove: 'Remove {label} filter',
	filterClearGroup: 'Clear {label} filters',
	filtersCleared: 'Filters cleared',
	filterSearchOptions: 'Search options',
	filterFrom: 'From',
	filterTo: 'To',
	comments: 'Comments',
	commentReply: 'Reply…',
	commentReplyAction: 'Reply',
	commentSend: 'Send',
	commentSave: 'Save',
	commentEdit: 'Edit',
	commentCopyLink: 'Copy link',
	commentDelete: 'Delete',
	commentDeleteConfirm: 'Delete this comment?',
	commentDeleted: 'Comment deleted.',
	commentDeletedUser: 'Deleted user',
	commentEdited: '(edited)',
	commentByAgent: 'by agent',
	commentSending: 'Sending…',
	commentSendFailed: "Couldn't send your comment. Try again.",
	commentSendFailedShort: "Couldn't send.",
	commentMention: 'Mention someone',
	commentRequestPlaceholder: 'What needs to change?',
	commentResolve: 'Resolve',
	commentReopen: 'Reopen',
	commentResolved: 'Resolved',
	commentResolvedBy: 'Resolved by {name}',
	commentShow: 'Show',
	commentHide: 'Hide',
	commentNone: 'No comments yet.',
	commentReadOnly: 'Read only',
	commentAdded: 'New comment',
	commentYou: 'You',
	justNow: 'Just now',
	timelineName: 'Title',
	timelineEmpty: 'No campaigns in this period.',
	timelineNewCampaign: 'New campaign',
	timelineNoDates: 'No dates',
	timelineZoom: 'Zoom',
	timelineWeek: 'Week',
	timelineMonth: 'Month',
	timelineQuarter: 'Quarter',
	previousQuarter: 'Previous quarter',
	nextQuarter: 'Next quarter',
	timelineRange: '{start} to {end}',
	timelinePickedUp: 'Picked up {label}. {range}.',
	timelineMovedTo: 'Moved to {range}',
	timelineChanged: 'Dates changed to {range}',
	changeDates: 'Change dates…',
	endDateGroup: 'End date',
	timelineOutsideParent: "Outside its campaign's dates",
	collapsePanel: 'Collapse panel',
	expandPanel: 'Expand panel',
	formatting: 'Formatting',
	blockType: 'Text style',
	editingMode: 'Mode',
	modeEditing: 'Editing',
	modeSuggesting: 'Suggesting',
	saveSaved: 'Saved',
	saveSaving: 'Saving…',
	saveError: "Couldn't save",
	saveOffline: 'Offline',
	allDay: 'All day',
} );

export const messageKeys = Object.keys( defaultMessages ) as OrbitMessageKey[];

type Warn = ( message: string ) => void;

/**
 * Completes a partial message set. Each missing or empty key falls back to English;
 * in strict (development) mode a warning names the keys once.
 */
export function resolveMessages(
	messages: Partial< OrbitMessages > | undefined,
	{
		strict = false,
		warn = defaultWarn,
	}: { strict?: boolean; warn?: Warn } = {}
): OrbitMessages {
	const given = messages ?? {};
	const missing = messageKeys.filter(
		( key ) => typeof given[ key ] !== 'string' || given[ key ] === ''
	);
	if ( strict && messages !== undefined && missing.length ) {
		warn(
			`Orbit UI: missing messages fall back to English: ${ missing.join(
				', '
			) }.`
		);
	}
	const resolved = { ...defaultMessages };
	for ( const key of messageKeys ) {
		if ( ! missing.includes( key ) ) {
			resolved[ key ] = given[ key ] as string;
		}
	}
	return resolved;
}

/**
 * Fills `{name}` placeholders: `formatMessage( 'Remove {label}', { label: 'Pillar' } )`.
 */
export function formatMessage(
	template: string,
	values: Record< string, string | number > = {}
): string {
	return template.replace( /\{(\w+)\}/g, ( match, name: string ) =>
		Object.prototype.hasOwnProperty.call( values, name )
			? String( values[ name ] )
			: match
	);
}

function defaultWarn( message: string ): void {
	// eslint-disable-next-line no-console
	console.warn( message );
}
