/**
 * Orbit UI's built-in strings, translated (EO-DS-013, architecture §2.2).
 *
 * Bundled into the `orbit-ui` entry and registered with `mount()`, so the
 * `editorialorbit-ui` script's translations (wp_set_script_translations) cover them.
 * The keys match `OrbitMessages` in packages/ui/src/provider/messages.ts; a missing key
 * falls back to English. Placeholders in braces ({label}, {count} …) must stay as they are.
 */
import { __ } from '@wordpress/i18n';

export function orbitMessages() {
	return {
		close: __( 'Close', 'editorialorbit' ),
		cancel: __( 'Cancel', 'editorialorbit' ),
		undo: __( 'Undo', 'editorialorbit' ),
		dismiss: __( 'Dismiss', 'editorialorbit' ),
		loading: __( 'Loading…', 'editorialorbit' ),
		moreActions: __( 'More actions', 'editorialorbit' ),
		required: __( '(required)', 'editorialorbit' ),
		errorSummary: __( 'Fix these before you continue:', 'editorialorbit' ),
		addFilter: __( 'Add filter', 'editorialorbit' ),
		clearFilters: __( 'Clear filters', 'editorialorbit' ),
		noResults: __( 'No results', 'editorialorbit' ),
		removeItem: __(
			/* translators: {label} is the name of the selected option. Keep {label} as it is. */
			'Remove {label}',
			'editorialorbit'
		),
		selectedCount: __(
			/* translators: {count} is a number of selected rows. Keep {count} as it is. */
			'{count} selected',
			'editorialorbit'
		),
		previousMonth: __( 'Previous month', 'editorialorbit' ),
		nextMonth: __( 'Next month', 'editorialorbit' ),
		today: __( 'Today', 'editorialorbit' ),
		showAsTable: __( 'Show as table', 'editorialorbit' ),
		showAsChart: __( 'Show as chart', 'editorialorbit' ),
		moveTo: __( 'Move to…', 'editorialorbit' ),
		movedTo: __(
			/* translators: {column} is a column or status name, {position} and {total} are numbers. Keep the words in braces as they are. */
			'Moved to {column}, position {position} of {total}',
			'editorialorbit'
		),
		stepDone: __( 'Done', 'editorialorbit' ),
		stepNeedsChanges: __( 'Needs changes', 'editorialorbit' ),
		expand: __( 'Expand', 'editorialorbit' ),
		collapse: __( 'Collapse', 'editorialorbit' ),
		optional: __( '(optional)', 'editorialorbit' ),
		clearSearch: __( 'Clear search', 'editorialorbit' ),
		copy: __( 'Copy', 'editorialorbit' ),
		copied: __( 'Copied', 'editorialorbit' ),
		unreadCount: __(
			/* translators: {label} is a button name, {count} a number. Keep the words in braces as they are. */
			'{label}, {count} unread',
			'editorialorbit'
		),
		statusDraft: __( 'Draft', 'editorialorbit' ),
		statusInReview: __( 'In review', 'editorialorbit' ),
		statusNeedsChanges: __( 'Needs changes', 'editorialorbit' ),
		statusApproved: __( 'Approved', 'editorialorbit' ),
		statusScheduled: __( 'Scheduled', 'editorialorbit' ),
		statusPublished: __( 'Published', 'editorialorbit' ),
		flagOverdue: __( 'Overdue', 'editorialorbit' ),
		flagAtRisk: __( 'At risk', 'editorialorbit' ),
		flagOffTrack: __( 'Off track', 'editorialorbit' ),
		flagNotScheduled: __( 'Not scheduled yet', 'editorialorbit' ),
		flagChangedOnSite: __( 'Changed on the site', 'editorialorbit' ),
		flagCouldntPublish: __( "Couldn't publish", 'editorialorbit' ),
		flagExpired: __( 'Expired', 'editorialorbit' ),
		flagAi: __( 'AI suggestion', 'editorialorbit' ),
		healthOnTrack: __( 'On track', 'editorialorbit' ),
		cloudBadge: __( 'Cloud', 'editorialorbit' ),
		cloudBadgeLabel: __( 'Needs EditorialOrbit Cloud', 'editorialorbit' ),
		unavailable: __( 'Not available', 'editorialorbit' ),
		unassigned: __( 'Unassigned', 'editorialorbit' ),
		keyCommand: __( 'Command', 'editorialorbit' ),
		keyOption: __( 'Option', 'editorialorbit' ),
		keyShift: __( 'Shift', 'editorialorbit' ),
		keyControl: __( 'Control', 'editorialorbit' ),
		keyLeft: __( 'Left arrow', 'editorialorbit' ),
		keyRight: __( 'Right arrow', 'editorialorbit' ),
		keyUp: __( 'Up arrow', 'editorialorbit' ),
		keyDown: __( 'Down arrow', 'editorialorbit' ),
		notSet: __( 'Not set', 'editorialorbit' ),
		deltaFlat: __( 'no change', 'editorialorbit' ),
		changeStatus: __(
			/* translators: {label} is a status name. Keep the words in braces as they are. */
			'Status: {label}. Change status',
			'editorialorbit'
		),
		copyValue: __(
			/* translators: {value} is an ID such as TSK-123. Keep the words in braces as they are. */
			'Copy {value}',
			'editorialorbit'
		),
		removeLabel: __(
			/* translators: {label} is a label name. Keep the words in braces as they are. */
			'Remove label {label}',
			'editorialorbit'
		),
		avatarTeam: __(
			/* translators: {name} is a team name. Keep the words in braces as they are. */
			'{name} (team)',
			'editorialorbit'
		),
		avatarMore: __(
			/* translators: {count} is a number, {names} a comma-separated list of people. Keep the words in braces as they are. */
			'{count} more: {names}',
			'editorialorbit'
		),
		avatarGroup: __(
			/* translators: {names} is a comma-separated list of people, {count} a number. Keep the words in braces as they are. */
			'{names} and {count} others',
			'editorialorbit'
		),
		progressValue: __(
			/* translators: {value} and {max} are numbers. Keep the words in braces as they are. */
			'{value} of {max}',
			'editorialorbit'
		),
		progressLate: __(
			/* translators: {count} is a number. Keep the words in braces as they are. */
			'{count} late',
			'editorialorbit'
		),
		progressPaused: __(
			/* translators: {value} is a progress phrase such as "340 of 1,200". Keep the words in braces as they are. */
			'Paused · {value}',
			'editorialorbit'
		),
		progressStopped: __(
			/* translators: {value} is a progress phrase such as "340 of 1,200". Keep the words in braces as they are. */
			'Stopped at {value}',
			'editorialorbit'
		),
		deltaUp: __(
			/* translators: {value} is a formatted change such as "12%". Keep the words in braces as they are. */
			'up {value}',
			'editorialorbit'
		),
		deltaDown: __(
			/* translators: {value} is a formatted change such as "12%". Keep the words in braces as they are. */
			'down {value}',
			'editorialorbit'
		),
		notifications: __(
			/* translators: Accessible name of the region that shows short confirmation messages; F6 moves focus into it. */
			'Notifications',
			'editorialorbit'
		),
		undone: __(
			/* translators: Confirmation shown after an action was reverted with Undo. */
			'Undone',
			'editorialorbit'
		),
		undoFailed: __(
			/* translators: Error shown when Undo itself failed. */
			"Couldn't undo. Try again.",
			'editorialorbit'
		),
		discardChanges: __(
			/* translators: Question shown when closing a dialog or panel that has unsaved edits. */
			'Discard changes?',
			'editorialorbit'
		),
		discard: __(
			/* translators: Button: throw away the unsaved edits and close. */
			'Discard',
			'editorialorbit'
		),
		keepEditing: __(
			/* translators: Button: keep the dialog or panel open with the edits. */
			'Keep editing',
			'editorialorbit'
		),
		reasonTooShort: __(
			/* translators: Shown when a required reason is too short. {count} is a number. Keep the words in braces as they are. */
			'Write at least {count} characters.',
			'editorialorbit'
		),
		detailsForSupport: __(
			/* translators: Folded line under an error that holds error codes for support. */
			'Details for support',
			'editorialorbit'
		),
		columns: __(
			/* translators: Button that shows or hides table columns. */
			'Columns',
			'editorialorbit'
		),
		clearSelection: __(
			/* translators: Button: clears the selected table rows. */
			'Clear',
			'editorialorbit'
		),
		selectAllRows: __(
			/* translators: Header checkbox in a table. */
			'Select all rows',
			'editorialorbit'
		),
		selectRow: __(
			/* translators: Row checkbox; {label} is the row's title. Keep the words in braces as they are. */
			'Select {label}',
			'editorialorbit'
		),
		learnMore: __(
			/* translators: Link to help docs under an empty state. */
			'Learn more',
			'editorialorbit'
		),
		noMatches: __(
			/* translators: Shown when filters hide every item. */
			'Nothing matches these filters.',
			'editorialorbit'
		),
		loadFailed: __(
			/* translators: Error when a list's items fail to load. */
			"Couldn't load these items.",
			'editorialorbit'
		),
		tryAgain: __(
			/* translators: Button: retry loading. */
			'Try again',
			'editorialorbit'
		),
		treePickedUp: __(
			/* translators: Screen-reader announcement; {label} is the item name. Keep the words in braces as they are. */
			'{label} picked up. Use the arrow keys to move it, Space to drop, Escape to cancel.',
			'editorialorbit'
		),
		treeMoved: __(
			/* translators: Screen-reader announcement; {label} is the item name, {position} and {total} are numbers. Keep the words in braces as they are. */
			'{label} moved to position {position} of {total}.',
			'editorialorbit'
		),
		treeMoveCancelled: __(
			/* translators: Screen-reader announcement after cancelling a keyboard move. */
			'Move cancelled.',
			'editorialorbit'
		),
		chartLoading: __(
			/* translators: Screen-reader label while a chart loads. */
			'Loading chart',
			'editorialorbit'
		),
		chartEmpty: __(
			/* translators: Default sentence for a chart with no data. */
			'No data in this period.',
			'editorialorbit'
		),
		chartOther: __(
			/* translators: Legend and table name for series folded together from the 7th one onward. */
			'Other',
			'editorialorbit'
		),
		chartDate: __(
			/* translators: First column header of a chart's table view. */
			'Date',
			'editorialorbit'
		),
		chartTotal: __(
			/* translators: Totals row of a chart's table view. */
			'Total',
			'editorialorbit'
		),
		chartPoint: __(
			/* translators: Announced when the keyboard moves along a chart. {x} is a date or label, {values} a list of series values. Keep the words in braces as they are. */
			'{x}: {values}',
			'editorialorbit'
		),
		chartValue: __(
			/* translators: One series value in a chart announcement. {label} is the series name, {value} a formatted number. Keep the words in braces as they are. */
			'{label} {value}',
			'editorialorbit'
		),
		chartSummary: __(
			/* translators: Text description of a chart. {title} is the chart name, {from} and {to} are numbers, {start} and {end} are dates. Keep the words in braces as they are. */
			'{title} went from {from} to {to} between {start} and {end}.',
			'editorialorbit'
		),
		breadcrumb: __( 'Breadcrumb', 'editorialorbit' ),
		breadcrumbHidden: __( 'Show hidden levels', 'editorialorbit' ),
		settingsNav: __( 'Settings', 'editorialorbit' ),
		settingsSection: __( 'Settings section', 'editorialorbit' ),
		renameFailed: __( "Couldn't rename. Try again.", 'editorialorbit' ),
		search: __( 'Search', 'editorialorbit' ),
		searchPlaceholder: __(
			'Search tasks, campaigns, people…',
			'editorialorbit'
		),
		recentlyViewed: __( 'Recently viewed', 'editorialorbit' ),
		actions: __( 'Actions', 'editorialorbit' ),
		searchFailed: __(
			"Couldn't search. Check your connection and try again.",
			'editorialorbit'
		),
		noResultsFor: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'No results for “{query}”.',
			'editorialorbit'
		),
		resultCount: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'{count} results',
			'editorialorbit'
		),
		hintMove: __( 'to move', 'editorialorbit' ),
		hintOpen: __( 'to open', 'editorialorbit' ),
		hintClose: __( 'to close', 'editorialorbit' ),
		searching: __( 'Searching…', 'editorialorbit' ),
		createOption: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Create “{query}”',
			'editorialorbit'
		),
		moreTokens: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'+{count}',
			'editorialorbit'
		),
		removedItem: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Removed {label}',
			'editorialorbit'
		),
		nothingToChoose: __( 'Nothing to choose yet.', 'editorialorbit' ),
		noDate: __( 'No date', 'editorialorbit' ),
		clear: __( 'Clear', 'editorialorbit' ),
		time: __( 'Time', 'editorialorbit' ),
		invalidTime: __( 'Use a time like 09:30.', 'editorialorbit' ),
		siteTimeZone: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Site time zone: {zone}',
			'editorialorbit'
		),
		dateUnavailable: __( 'unavailable', 'editorialorbit' ),
		presetLast7Days: __( 'Last 7 days', 'editorialorbit' ),
		presetLast28Days: __( 'Last 28 days', 'editorialorbit' ),
		presetThisMonth: __( 'This month', 'editorialorbit' ),
		presetCustom: __( 'Custom', 'editorialorbit' ),
		colorViolet: __( 'Violet', 'editorialorbit' ),
		colorBlue: __( 'Blue', 'editorialorbit' ),
		colorSky: __( 'Sky', 'editorialorbit' ),
		colorRose: __( 'Rose', 'editorialorbit' ),
		colorRed: __( 'Red', 'editorialorbit' ),
		colorGreen: __( 'Green', 'editorialorbit' ),
		colorAmber: __( 'Amber', 'editorialorbit' ),
		colorSlate: __( 'Slate', 'editorialorbit' ),
		customColor: __( 'Hex colour', 'editorialorbit' ),
		hexInvalid: __( 'Use a hex colour like #6D3FD6.', 'editorialorbit' ),
		contrastResult: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Text contrast {ratio}:1',
			'editorialorbit'
		),
		contrastWarning: __(
			"Text on this colour is hard to read; we'll use dark text.",
			'editorialorbit'
		),
		colorValue: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Colour: {name}',
			'editorialorbit'
		),
		dropFiles: __( 'Drop files here or', 'editorialorbit' ),
		chooseFiles: __( 'Choose files', 'editorialorbit' ),
		dropFile: __( 'Drop a file here or', 'editorialorbit' ),
		chooseFile: __( 'Choose a file', 'editorialorbit' ),
		dropToUpload: __( 'Drop to upload', 'editorialorbit' ),
		dropToAdd: __( 'Drop files to add them', 'editorialorbit' ),
		fileRules: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'{types}, up to {size}',
			'editorialorbit'
		),
		fileRulesSize: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Up to {size}',
			'editorialorbit'
		),
		fileTooLarge: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'This file is larger than {size}.',
			'editorialorbit'
		),
		fileWrongType: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			"{name} isn't a {types}.",
			'editorialorbit'
		),
		fileUploading: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Uploading {name}…',
			'editorialorbit'
		),
		fileUploaded: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'{name} uploaded.',
			'editorialorbit'
		),
		fileFailed: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			"Couldn't upload {name}.",
			'editorialorbit'
		),
		boardPickedUp: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Picked up {title}. {column}, position {position} of {total}.',
			'editorialorbit'
		),
		boardOver: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Over {column}, position {position} of {total}',
			'editorialorbit'
		),
		noTasks: __( 'No tasks', 'editorialorbit' ),
		boardEmpty: __( 'No tasks yet.', 'editorialorbit' ),
		calendarPickedUp: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Picked up {title}. {date}.',
			'editorialorbit'
		),
		calendarOver: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Over {date}',
			'editorialorbit'
		),
		calendarMovedTo: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Moved to {date}',
			'editorialorbit'
		),
		moveCancelled: __( 'Move cancelled.', 'editorialorbit' ),
		moveFailed: __(
			"Couldn't move the task. Try again.",
			'editorialorbit'
		),
		moveInstructions: __(
			'Press Space to pick up, use the arrow keys to move, Space to drop and Escape to cancel. Press M for Move to….',
			'editorialorbit'
		),
		previousWeek: __( 'Previous week', 'editorialorbit' ),
		nextWeek: __( 'Next week', 'editorialorbit' ),
		previousDay: __( 'Previous day', 'editorialorbit' ),
		nextDay: __( 'Next day', 'editorialorbit' ),
		dateGroup: __( 'Date', 'editorialorbit' ),
		calendarMore: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'+{count} more',
			'editorialorbit'
		),
		addTaskOn: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Add task on {date}',
			'editorialorbit'
		),
		taskCountOne: __( '1 task', 'editorialorbit' ),
		taskCount: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'{count} tasks',
			'editorialorbit'
		),
		calendarEmptyMonth: __( 'No tasks this month.', 'editorialorbit' ),
		calendarEmptyWeek: __( 'No tasks this week.', 'editorialorbit' ),
		stepCurrent: __( 'Current step', 'editorialorbit' ),
		stepCompleted: __( 'Completed', 'editorialorbit' ),
		stepNotStarted: __( 'Not started', 'editorialorbit' ),
		stepError: __( 'Needs attention', 'editorialorbit' ),
		stepSkipped: __( 'Skipped', 'editorialorbit' ),
		stepNotNeeded: __( 'Not needed', 'editorialorbit' ),
		steps: __( 'Steps', 'editorialorbit' ),
		stepsEmpty: __(
			'No steps. This task publishes without approval.',
			'editorialorbit'
		),
		stepNext: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Next: {step}',
			'editorialorbit'
		),
		progress: __( 'Progress', 'editorialorbit' ),
		stepCounter: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Step {current} of {total}',
			'editorialorbit'
		),
		stepGoBack: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Go back to {label}',
			'editorialorbit'
		),
		checklistOpen: __( 'Not done', 'editorialorbit' ),
		checklistMissing: __( 'Missing', 'editorialorbit' ),
		checklistBlocking: __( 'Blocking', 'editorialorbit' ),
		checklistCount: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'{done} of {total} done',
			'editorialorbit'
		),
		checklistChecking: __( 'Checking…', 'editorialorbit' ),
		checklistComplete: __( 'Setup complete.', 'editorialorbit' ),
		checklistMissingCount: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'{count} still missing',
			'editorialorbit'
		),
		goToField: __( 'Go to field', 'editorialorbit' ),
		filters: __( 'Filters', 'editorialorbit' ),
		filtersCount: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Filters ({count})',
			'editorialorbit'
		),
		filterChange: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'{label}: {value}, change',
			'editorialorbit'
		),
		filterRemove: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Remove {label} filter',
			'editorialorbit'
		),
		filterClearGroup: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Clear {label} filters',
			'editorialorbit'
		),
		filtersCleared: __( 'Filters cleared', 'editorialorbit' ),
		filterSearchOptions: __( 'Search options', 'editorialorbit' ),
		filterFrom: __( 'From', 'editorialorbit' ),
		filterTo: __( 'To', 'editorialorbit' ),
		comments: __( 'Comments', 'editorialorbit' ),
		commentReply: __( 'Reply…', 'editorialorbit' ),
		commentReplyAction: __( 'Reply', 'editorialorbit' ),
		commentSend: __( 'Send', 'editorialorbit' ),
		commentSave: __( 'Save', 'editorialorbit' ),
		commentEdit: __( 'Edit', 'editorialorbit' ),
		commentCopyLink: __( 'Copy link', 'editorialorbit' ),
		commentDelete: __( 'Delete', 'editorialorbit' ),
		commentDeleteConfirm: __( 'Delete this comment?', 'editorialorbit' ),
		commentDeleted: __( 'Comment deleted.', 'editorialorbit' ),
		commentDeletedUser: __( 'Deleted user', 'editorialorbit' ),
		commentEdited: __( '(edited)', 'editorialorbit' ),
		commentByAgent: __( 'by agent', 'editorialorbit' ),
		commentSending: __( 'Sending…', 'editorialorbit' ),
		commentSendFailed: __(
			"Couldn't send your comment. Try again.",
			'editorialorbit'
		),
		commentSendFailedShort: __( "Couldn't send.", 'editorialorbit' ),
		commentMention: __( 'Mention someone', 'editorialorbit' ),
		commentRequestPlaceholder: __(
			'What needs to change?',
			'editorialorbit'
		),
		commentResolve: __( 'Resolve', 'editorialorbit' ),
		commentReopen: __( 'Reopen', 'editorialorbit' ),
		commentResolved: __( 'Resolved', 'editorialorbit' ),
		commentResolvedBy: __(
			/* translators: Words in braces are placeholders. Keep the words in braces as they are. */
			'Resolved by {name}',
			'editorialorbit'
		),
		commentShow: __( 'Show', 'editorialorbit' ),
		commentHide: __( 'Hide', 'editorialorbit' ),
		commentNone: __( 'No comments yet.', 'editorialorbit' ),
		commentReadOnly: __( 'Read only', 'editorialorbit' ),
		commentAdded: __( 'New comment', 'editorialorbit' ),
		commentYou: __( 'You', 'editorialorbit' ),
		justNow: __( 'Just now', 'editorialorbit' ),
		timelineName: __( 'Title', 'editorialorbit' ),
		timelineEmpty: __( 'No campaigns in this period.', 'editorialorbit' ),
		timelineNewCampaign: __( 'New campaign', 'editorialorbit' ),
		timelineNoDates: __( 'No dates', 'editorialorbit' ),
		timelineZoom: __( 'Zoom', 'editorialorbit' ),
		timelineWeek: __( 'Week', 'editorialorbit' ),
		timelineMonth: __( 'Month', 'editorialorbit' ),
		timelineQuarter: __( 'Quarter', 'editorialorbit' ),
		previousQuarter: __( 'Previous quarter', 'editorialorbit' ),
		nextQuarter: __( 'Next quarter', 'editorialorbit' ),
		timelineRange: __(
			/* translators: {start} and {end} are dates, e.g. "2 to 27 November". Keep the words in braces as they are. */
			'{start} to {end}',
			'editorialorbit'
		),
		timelinePickedUp: __(
			/* translators: {label} is a campaign or task name, {range} its dates. Keep the words in braces as they are. */
			'Picked up {label}. {range}.',
			'editorialorbit'
		),
		timelineMovedTo: __(
			/* translators: {range} is a date range, e.g. "9 to 30 November". Keep {range} as it is. */
			'Moved to {range}',
			'editorialorbit'
		),
		timelineChanged: __(
			/* translators: {range} is a date range, e.g. "1 to 11 November". Keep {range} as it is. */
			'Dates changed to {range}',
			'editorialorbit'
		),
		changeDates: __( 'Change dates…', 'editorialorbit' ),
		endDateGroup: __( 'End date', 'editorialorbit' ),
		timelineOutsideParent: __(
			"Outside its campaign's dates",
			'editorialorbit'
		),
		collapsePanel: __( 'Collapse panel', 'editorialorbit' ),
		expandPanel: __( 'Expand panel', 'editorialorbit' ),
		formatting: __( 'Formatting', 'editorialorbit' ),
		blockType: __( 'Text style', 'editorialorbit' ),
		editingMode: __( 'Mode', 'editorialorbit' ),
		modeEditing: __( 'Editing', 'editorialorbit' ),
		modeSuggesting: __( 'Suggesting', 'editorialorbit' ),
		saveSaved: __( 'Saved', 'editorialorbit' ),
		saveSaving: __( 'Saving…', 'editorialorbit' ),
		saveError: __( "Couldn't save", 'editorialorbit' ),
		saveOffline: __( 'Offline', 'editorialorbit' ),
		allDay: __( 'All day', 'editorialorbit' ),
	};
}
