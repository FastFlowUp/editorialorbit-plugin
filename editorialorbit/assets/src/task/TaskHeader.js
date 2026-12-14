/**
 * The task page header (task-page.md, SCR-WF-05, R48): campaign breadcrumb, the title
 * (click to rename when the user may edit), one status chip, the reference ID, then Follow,
 * the More menu and at most one primary button, chosen by step and role (ux-guidelines §5.1).
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Avatar,
	AvatarGroup,
	Badge,
	Button,
	IconBell,
	IconCalendar,
	Menu,
	MenuButton,
	PageHeader,
	StatusPill,
	statusSlugs,
	useDateAdapter,
} from '@editorialorbit/ui';
import { shortDate } from '../common/dates';
import { RefChip } from '../common/components/RefChip';
import { WaitingOnBadge } from '../common/components/WaitingOnBadge';
import { WithoutApprovalBadge } from '../common/components/WithoutApprovalBadge';
import { taskStatusSlug } from '../common/components/TaskCard';
import { headerActions, runActions, waitingText } from './model';
import { headerPublish } from './publish/model';
import { missingReason } from './required';

const MAX_TITLE = 200;

/**
 * The people on the task (round 6 header): owner, writer, then followers, once each.
 *
 * @param {Object} task Task.
 * @return {Object[]} `{id, name, avatar, role}`.
 */
export function taskPeople( task ) {
	const seen = new Set();
	const out = [];
	const add = ( who, role ) => {
		if ( ! who?.name ) {
			return;
		}
		const key = who.id ?? who.name;
		if ( seen.has( key ) ) {
			return;
		}
		seen.add( key );
		out.push( { ...who, role } );
	};
	add( task?.assignee, __( 'Owner', 'editorialorbit' ) );
	add( task?.author, __( 'Writer', 'editorialorbit' ) );
	( Array.isArray( task?.watchers ) ? task.watchers : [] ).forEach( ( who ) =>
		add( who, __( 'Following', 'editorialorbit' ) )
	);
	return out;
}

/**
 * "Due 8 Dec" as a chip with a calendar icon; red while overdue.
 *
 * @param {Object} props
 * @param {Object} props.task Task.
 */
function DueChip( { task } ) {
	const dates = useDateAdapter();
	const text = shortDate( dates, task?.due_at );
	if ( ! text ) {
		return null;
	}
	return (
		<span
			className={
				task.is_overdue
					? 'eo-task-page__due eo-task-page__due--over'
					: 'eo-task-page__due'
			}
		>
			<IconCalendar size={ 14 } aria-hidden="true" />
			{ sprintf(
				/* translators: %s: short due date, e.g. "8 Dec". */
				__( 'Due %s', 'editorialorbit' ),
				text
			) }
		</span>
	);
}

/**
 * Button words for the run actions.
 *
 * @param {string} key Action key.
 * @return {string} Label.
 */
export function actionLabel( key ) {
	switch ( key ) {
		case 'submit':
			return __( 'Submit for review', 'editorialorbit' );
		case 'complete':
			return __( 'Complete step', 'editorialorbit' );
		case 'approve':
			return __( 'Approve', 'editorialorbit' );
		case 'request_changes':
			return __( 'Ask for changes', 'editorialorbit' );
		case 'withdraw':
			return __( 'Withdraw from review', 'editorialorbit' );
		default:
			return '';
	}
}

/**
 * @param {Object}   props
 * @param {Object}   props.task              Task.
 * @param {Object[]} props.moreTabs          Tabs under More: `{key, label}`.
 * @param {string}   props.busy              The run action running, or ''.
 * @param {boolean}  props.watchBusy         Follow is saving.
 * @param {Function} props.onAction          Run a step action by key.
 * @param {Function} props.onRename          `( title ) => Promise`.
 * @param {Function} props.onWatch           Toggle Follow.
 * @param {Function} props.onOpenTab         Open a tab by key (More › History).
 * @param {Function} props.onCopyLink        Copy the task link.
 * @param {Function} props.onPreview         `( share ) => void`: Preview, or Share preview link.
 * @param {Object}   [props.publish]         usePublish() result: Schedule, Publish and Unschedule
 *                                           when no step action takes the primary (M1-T95).
 * @param {Object[]} [props.moveItems]       More menu items for Edit in WordPress instead and back
 *                                           (M1-T90): `{id, label, onSelect}`.
 * @param {*}        [props.campaignControl] The campaign picker in place of the campaign
 *                                           link (people who can edit; EO-PLAN-033).
 */
export function TaskHeader( {
	task,
	moreTabs,
	busy,
	watchBusy,
	onAction,
	onRename,
	onWatch,
	onOpenTab,
	onCopyLink,
	onPreview,
	publish,
	moveItems = [],
	campaignControl,
} ) {
	const status = taskStatusSlug( task );
	const custom = ! statusSlugs.includes( status );
	const { primary, secondary } = headerActions( task );
	const waiting = waitingText( task );
	const title =
		task.display_title || task.title || __( 'Untitled', 'editorialorbit' );
	const canEdit = Boolean( task.can?.edit );
	const actions = runActions( task );
	const pub = publish ? headerPublish( task ) : null;
	const pubLabels = {
		schedule: __( 'Schedule', 'editorialorbit' ),
		publish: __( 'Publish', 'editorialorbit' ),
	};

	let breadcrumb = task.campaign?.title
		? [
				{
					label: task.campaign.title,
					href: task.campaign.url,
					color: task.campaign.color,
				},
		  ]
		: undefined;
	if ( campaignControl ) {
		breadcrumb = [
			{
				label:
					task.campaign?.title ||
					__( 'No campaign', 'editorialorbit' ),
				control: campaignControl,
			},
		];
	}

	const moreItems = [
		...moreTabs.map( ( tab ) => ( {
			id: tab.key,
			label: tab.label,
			onSelect: () => onOpenTab( tab.key ),
		} ) ),
		'separator',
		...( actions.includes( 'withdraw' )
			? [
					{
						id: 'withdraw',
						label: actionLabel( 'withdraw' ),
						onSelect: () => onAction( 'withdraw' ),
					},
			  ]
			: [] ),
		// SCR-WF-04: administrators, while the Approval check blocks publishing (R19).
		...( actions.includes( 'override' ) && publish?.openOverride
			? [
					{
						id: 'override',
						label: __(
							'Publish without approval…',
							'editorialorbit'
						),
						onSelect: () => publish.openOverride(),
					},
			  ]
			: [] ),
		...( pub?.unschedule
			? [
					{
						id: 'unschedule',
						label: __( 'Unschedule', 'editorialorbit' ),
						onSelect: () => publish.unschedule(),
					},
			  ]
			: [] ),
		...moveItems,
		{
			id: 'copy',
			label: __( 'Copy link', 'editorialorbit' ),
			onSelect: onCopyLink,
		},
	];

	let primaryButton;
	if ( primary ) {
		// Waits until the step's required labels and fields are filled in (EO-WF-020).
		const needs = missingReason( task, primary );
		primaryButton = (
			<Button
				variant="primary"
				loading={ busy === primary }
				disabled={ ( Boolean( busy ) && busy !== primary ) || !! needs }
				disabledReason={ needs || undefined }
				onClick={ () => onAction( primary ) }
			>
				{ actionLabel( primary ) }
			</Button>
		);
	} else if ( pub?.primary ) {
		primaryButton = (
			<Button
				variant="primary"
				loading={ publish.busy === pub.primary }
				disabled={
					Boolean( publish.busy ) && publish.busy !== pub.primary
				}
				onClick={ () => publish[ pub.primary ]() }
			>
				{ pubLabels[ pub.primary ] }
			</Button>
		);
	}

	const watching = Boolean( task.watching );
	const people = taskPeople( task );

	return (
		<PageHeader
			variant="task"
			className="eo-task-page__header"
			breadcrumb={ breadcrumb }
			title={ title }
			editableTitle={
				canEdit
					? {
							value: task.title || title,
							label: __( 'Rename task', 'editorialorbit' ),
							onSave: async ( next ) => {
								if ( next.length > MAX_TITLE ) {
									throw new Error(
										sprintf(
											/* translators: %d: maximum number of characters. */
											__(
												'Titles can be up to %d characters.',
												'editorialorbit'
											),
											MAX_TITLE
										)
									);
								}
								await onRename( next );
							},
					  }
					: undefined
			}
			meta={
				<span className="eo-task-page__meta">
					<StatusPill
						status={ status }
						label={ custom ? task.status_label : undefined }
					/>
					{ task.is_overdue && <StatusPill flag="overdue" /> }
					<DueChip task={ task } />
					<RefChip value={ task.ref } />
					<WaitingOnBadge waiting={ task.waiting_on } />
					<WithoutApprovalBadge task={ task } />
					{ task.detached && (
						<Badge>
							{ __( 'Editing in WordPress', 'editorialorbit' ) }
						</Badge>
					) }
					{ ! canEdit && (
						<Badge>{ __( 'View only', 'editorialorbit' ) }</Badge>
					) }
					{ waiting && (
						<span className="eo-task-page__waiting">
							{ waiting }
						</span>
					) }
					{ people.length > 0 && (
						<AvatarGroup
							max={ 4 }
							size="sm"
							className="eo-task-page__people"
							label={ __( 'People', 'editorialorbit' ) }
						>
							{ people.map( ( who ) => (
								<Avatar
									key={ who.id ?? who.name }
									id={ who.id }
									name={ who.name }
									src={ who.avatar }
									tooltip
								/>
							) ) }
						</AvatarGroup>
					) }
				</span>
			}
			actions={
				<>
					<Button
						variant="tertiary"
						icon={ IconBell }
						aria-pressed={ watching }
						loading={ watchBusy }
						onClick={ onWatch }
						className="eo-task-page__follow eo-task-page__quiet"
					>
						{ watching
							? __( 'Following', 'editorialorbit' )
							: __( 'Follow', 'editorialorbit' ) }
					</Button>
					{ task.post_id && (
						<Menu
							placement="bottom-end"
							trigger={
								<MenuButton
									variant="tertiary"
									className="eo-task-page__preview eo-task-page__quiet"
								>
									{ __( 'Preview', 'editorialorbit' ) }
								</MenuButton>
							}
							items={ [
								{
									id: 'preview',
									label: __(
										'Preview in a new tab',
										'editorialorbit'
									),
									onSelect: () => onPreview( false ),
								},
								{
									id: 'share',
									label: __(
										'Share preview link',
										'editorialorbit'
									),
									onSelect: () => onPreview( true ),
								},
							] }
						/>
					) }
					<Menu
						placement="bottom-end"
						trigger={
							<MenuButton
								variant="tertiary"
								className="eo-task-page__more eo-task-page__quiet"
							>
								{ __( 'More', 'editorialorbit' ) }
							</MenuButton>
						}
						items={ moreItems }
					/>
					{ secondary && (
						<Button
							variant="secondary"
							loading={ busy === secondary }
							disabled={ Boolean( busy ) && busy !== secondary }
							onClick={ () => onAction( secondary ) }
						>
							{ actionLabel( secondary ) }
						</Button>
					) }
					{ pub?.scheduledAt && (
						<span className="eo-task-page__publishes">
							{ sprintf(
								/* translators: %s: date and time it publishes. */
								__( 'Publishes %s', 'editorialorbit' ),
								publish.when( pub.scheduledAt )
							) }
							<Button
								variant="tertiary"
								onClick={ () => onOpenTab( 'publish' ) }
							>
								{ __( 'Change', 'editorialorbit' ) }
							</Button>
						</span>
					) }
					{ pub?.view && publish.permalink && (
						<Button
							variant="tertiary"
							render={
								// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button supplies the text.
								<a
									href={ publish.permalink }
									target="_blank"
									rel="noopener noreferrer"
								/>
							}
						>
							{ __( 'View on site', 'editorialorbit' ) }
						</Button>
					) }
				</>
			}
			primaryAction={ primaryButton }
		/>
	);
}
