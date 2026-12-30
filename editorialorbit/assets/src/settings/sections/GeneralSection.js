/**
 * Settings › General (SCR-SET-01; EO-SET-001, EO-SET-002, EO-SET-004, EO-CORE-011; M1-T16,
 * M1-T17, M1-T19): the `eorb_settings_general` fields that have a screen in M1 and the
 * Statuses fold (StatusesFold.js), saved together with the shell's save bar. Two cards
 * come first (R140): Planning (every task needs a campaign, EO-PLAN-030) and Publishing
 * (the original page address parameters, EO-WF-029). The setup checklist and the other
 * publishing options arrive with their own tasks.
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	Checkbox,
	Fold,
	Input,
	Select,
	SettingsRow,
	SkeletonText,
	Toggle,
} from '@editorialorbit/ui';
import { useSettings } from '../context';
import { useSettingsForm } from '../useSettingsForm';
import { notificationRows, switchNotification } from './notification-labels';
import { FormGroup } from './form-group';
import { StatusesFold } from './StatusesFold';
import { RunSetupAgain } from './RunSetupAgain';
import { SiteFeedCard } from './SiteFeedCard';
import { ArticlesCards } from './ArticlesCards';
import { StartingInstances } from './StartingInstances';

const PARAM_PATTERN = /^[a-z0-9_-]{1,40}$/;

/** How long activity entries are kept (R137): `activity_retention_days`, 0 = Forever. */
const RETENTION_OPTIONS = [
	{ value: '0', label: __( 'Forever', 'editorialorbit' ) },
	{ value: '365', label: __( '1 year', 'editorialorbit' ) },
	{ value: '730', label: __( '2 years', 'editorialorbit' ) },
];

/**
 * Help text, or "Set in wp-config.php" when a constant fixes the value (SET rule 3).
 *
 * @param {Object} locked Key => constant.
 * @param {string} key    Field key.
 * @param {string} help   Normal help text.
 * @return {string} Help text.
 */
function helpFor( locked, key, help ) {
	return locked[ key ]
		? sprintf(
				/* translators: %s: PHP constant name, e.g. EORB_DELETE_DATA_ON_UNINSTALL. */
				__( 'Set in wp-config.php (%s).', 'editorialorbit' ),
				locked[ key ]
		  )
		: help;
}

/**
 * A whole number from an input, or the text as typed so the server can say what's wrong.
 *
 * @param {string} text Typed value.
 * @return {number|string} Value to store.
 */
function toInt( text ) {
	return /^\d+$/.test( text.trim() ) ? parseInt( text, 10 ) : text;
}

/**
 * "Keep these in original page addresses": parameter names as removable tags plus an
 * input. FormField passes its id and ARIA props on to the input.
 *
 * @param {Object}   props
 * @param {string[]} props.value    Parameter names.
 * @param {Function} props.onChange `( names ) => void`.
 */
function ParamsField( { value, onChange, ...field } ) {
	const [ draft, setDraft ] = useState( '' );
	const [ problem, setProblem ] = useState( '' );
	const list = Array.isArray( value ) ? value : [];

	const add = () => {
		const name = draft.trim().toLowerCase();
		if ( ! name ) {
			return;
		}
		if ( ! PARAM_PATTERN.test( name ) ) {
			setProblem(
				__(
					'Use lowercase letters, numbers, - and _ only.',
					'editorialorbit'
				)
			);
			return;
		}
		setProblem( '' );
		setDraft( '' );
		if ( ! list.includes( name ) ) {
			onChange( [ ...list, name ] );
		}
	};

	return (
		<div className="eo-general__params">
			{ list.length > 0 && (
				<ul className="eo-general__tags">
					{ list.map( ( name ) => (
						<li key={ name }>
							<Badge
								variant="tag"
								onRemove={ () =>
									onChange(
										list.filter( ( item ) => item !== name )
									)
								}
							>
								{ name }
							</Badge>
						</li>
					) ) }
				</ul>
			) }
			<div className="eo-general__params-add">
				<Input
					{ ...field }
					value={ draft }
					onChange={ ( text ) => {
						setDraft( text );
						setProblem( '' );
					} }
					onKeyDown={ ( event ) => {
						if ( event.key === 'Enter' ) {
							event.preventDefault();
							add();
						}
					} }
					invalid={ Boolean( problem ) || field[ 'aria-invalid' ] }
					variant="mono"
					placeholder="utm_source"
				/>
				<Button variant="secondary" onClick={ add }>
					{ __( 'Add', 'editorialorbit' ) }
				</Button>
			</div>
			{ problem && (
				<p className="eo-general__field-error" role="alert">
					{ problem }
				</p>
			) }
		</div>
	);
}

/**
 * The notification defaults grid: an in-app and an email switch per event (EO-SET-004,
 * SCR-SET-01 mockup). Each switch's name includes the event for screen readers.
 *
 * @param {Object}   props
 * @param {Object}   props.value    Current `notifications`.
 * @param {Function} props.onChange `( value ) => void`.
 */
function NotificationsGrid( { value, onChange } ) {
	const rows = notificationRows( value );
	const inAppLabel = __( 'In app', 'editorialorbit' );
	const emailLabel = __( 'Email', 'editorialorbit' );

	const named = ( row, text ) => (
		<>
			<span className="eo-visually-hidden">
				{ sprintf(
					/* translators: %s: notification event, e.g. "A task is assigned to me". */
					__( '%s:', 'editorialorbit' ),
					row.label
				) }{ ' ' }
			</span>
			{ text }
		</>
	);

	return (
		<table className="eo-general__events">
			<thead>
				<tr>
					<th scope="col">{ __( 'When…', 'editorialorbit' ) }</th>
					<th scope="col">
						<span className="eo-visually-hidden">
							{ inAppLabel }
						</span>
					</th>
					<th scope="col">
						<span className="eo-visually-hidden">
							{ emailLabel }
						</span>
					</th>
				</tr>
			</thead>
			<tbody>
				{ rows.map( ( row ) => (
					<tr key={ row.key } data-event={ row.key }>
						<th scope="row">{ row.label }</th>
						<td>
							<Toggle
								size="sm"
								label={ named( row, inAppLabel ) }
								checked={ Boolean( value[ row.key ]?.in_app ) }
								onChange={ ( on ) =>
									onChange(
										switchNotification(
											value,
											row.keys,
											'in_app',
											on
										)
									)
								}
							/>
						</td>
						<td>
							<Toggle
								size="sm"
								label={ named(
									row,
									row.emailLocked
										? __(
												'Email, always sent',
												'editorialorbit'
										  )
										: emailLabel
								) }
								checked={ Boolean( value[ row.key ]?.email ) }
								disabled={ row.emailLocked }
								title={
									row.emailLocked
										? __(
												'This email is always sent.',
												'editorialorbit'
										  )
										: undefined
								}
								onChange={ ( on ) =>
									onChange(
										switchNotification(
											value,
											row.keys,
											'email',
											on
										)
									)
								}
							/>
						</td>
					</tr>
				) ) }
			</tbody>
		</table>
	);
}

/**
 * Admin alerts (notifications.md §4) that apply on this site: always sent in-app and by
 * email, so they are listed, not switched (EO-SET-004). The server sends the list in the
 * Settings boot data (`settings.admin_alerts`).
 *
 * @param {Object}                              props
 * @param {Array<{key: string, label: string}>} props.alerts Alerts.
 */
function AdminAlerts( { alerts } ) {
	if ( ! alerts.length ) {
		return null;
	}

	return (
		<div className="eo-general__alerts">
			<h3 className="eo-general__subhead">
				{ __( 'Alerts for admins', 'editorialorbit' ) }
			</h3>
			<p className="eo-general__lead">
				{ __(
					'Always sent in the app and by email to the people who look after these. They can’t be turned off.',
					'editorialorbit'
				) }
			</p>
			<ul className="eo-general__alert-list">
				{ alerts.map( ( alert ) => (
					<li key={ alert.key } data-alert={ alert.key }>
						<span>{ alert.label }</span>
						<Badge tone="ok">
							{ __( 'Always on', 'editorialorbit' ) }
						</Badge>
					</li>
				) ) }
			</ul>
		</div>
	);
}

/**
 * The section: the general settings and the statuses share one save bar.
 */
export default function GeneralSection() {
	const { boot } = useSettings();
	// A connected site keeps only what readers see around an article (R946); everything else
	// comes from its main site.
	if ( boot?.settings?.connected ) {
		return (
			<>
				<p className="eo-settings__connected-note">
					{ __(
						'This site gets its other settings from its main site.',
						'editorialorbit'
					) }
				</p>
				<ArticlesCards />
			</>
		);
	}
	return (
		<FormGroup>
			<GeneralForm />
		</FormGroup>
	);
}

/**
 * The `eorb_settings_general` fields, with the Statuses fold placed among them.
 */
function GeneralForm() {
	const { boot } = useSettings();
	const form = useSettingsForm( 'general' );
	const { values, locked, errors, setValue } = form;

	if ( form.status === 'error' ) {
		return (
			<Banner
				kind="error"
				actions={
					<Button variant="secondary" onClick={ form.reload }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ form.loadError }
			</Banner>
		);
	}

	if ( form.status === 'loading' ) {
		return (
			<Card>
				<SkeletonText
					lines={ 5 }
					label={ __( 'Loading settings', 'editorialorbit' ) }
				/>
			</Card>
		);
	}

	const errorCount = Object.keys( errors ).length;
	const notifications = values.notifications || {};
	const emailCount = Object.values( notifications ).filter(
		( toggle ) => toggle?.email
	).length;
	const deleteLocked = Boolean( locked.delete_data_on_uninstall );
	const adminAlerts = Array.isArray( boot.settings?.admin_alerts )
		? boot.settings.admin_alerts
		: [];

	return (
		<div className="eo-general">
			{ errorCount > 0 && (
				<Banner kind="error">
					{ sprintf(
						/* translators: %d: number of settings with an error. */
						_n(
							'Fix %d setting to save. It is marked below.',
							'Fix %d settings to save. Each one is marked below.',
							errorCount,
							'editorialorbit'
						),
						errorCount
					) }
				</Banner>
			) }

			<Card
				as="section"
				title={ __( 'Planning', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<SettingsRow
					label={ __(
						'Every task needs a campaign',
						'editorialorbit'
					) }
					help={ __(
						'People pick a campaign before they can save a task. Default: off.',
						'editorialorbit'
					) }
					error={ errors.require_campaign }
				>
					<Toggle
						label={
							values.require_campaign
								? __( 'On', 'editorialorbit' )
								: __( 'Off', 'editorialorbit' )
						}
						checked={ Boolean( values.require_campaign ) }
						onChange={ ( on ) =>
							setValue( 'require_campaign', on )
						}
					/>
				</SettingsRow>
			</Card>

			<Card
				as="section"
				title={ __( 'Publishing', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<SettingsRow
					label={ __(
						'Keep these in original page addresses',
						'editorialorbit'
					) }
					help={ __(
						'Search engines see one original page. Everything else after “?” is removed.',
						'editorialorbit'
					) }
					error={ errors.canonical_allowed_params }
				>
					<ParamsField
						value={ values.canonical_allowed_params }
						onChange={ ( names ) =>
							setValue( 'canonical_allowed_params', names )
						}
					/>
				</SettingsRow>
			</Card>

			<SiteFeedCard />

			<ArticlesCards />

			<StatusesFold />

			<Fold
				title={ __( 'Notifications', 'editorialorbit' ) }
				summary={ sprintf(
					/* translators: %d: number of events that send email. */
					_n(
						'Emails for %d event · people can change their own',
						'Emails for %d events · people can change their own',
						emailCount,
						'editorialorbit'
					),
					emailCount
				) }
				persistKey="eorb-settings-general-notifications"
				headingLevel={ 2 }
				className="eo-general__fold"
			>
				<p className="eo-general__lead">
					{ __(
						'These are the defaults. People can change their own in their profile.',
						'editorialorbit'
					) }
				</p>
				{ errors.notifications && (
					<p className="eo-general__field-error" role="alert">
						{ errors.notifications }
					</p>
				) }
				<NotificationsGrid
					value={ notifications }
					onChange={ ( next ) => setValue( 'notifications', next ) }
				/>
				<AdminAlerts alerts={ adminAlerts } />
				<div className="eo-general__rows">
					<SettingsRow
						label={ __( 'Emails come from', 'editorialorbit' ) }
						help={ __(
							'The sender name on every EditorialOrbit email. Default: your site’s name.',
							'editorialorbit'
						) }
						error={ errors.email_sender_name }
					>
						<Input
							value={ String( values.email_sender_name ?? '' ) }
							onChange={ ( text ) =>
								setValue( 'email_sender_name', text )
							}
							maxLength={ 100 }
							width="wide"
						/>
					</SettingsRow>
					<SettingsRow
						label={ __( 'Replies go to', 'editorialorbit' ) }
						help={ __(
							'When people reply to an email, it goes to this address. Leave it empty to skip.',
							'editorialorbit'
						) }
						error={ errors.email_reply_to }
					>
						<Input
							type="email"
							value={ String( values.email_reply_to ?? '' ) }
							onChange={ ( text ) =>
								setValue( 'email_reply_to', text )
							}
							placeholder="content@example.com"
							width="wide"
						/>
					</SettingsRow>
					{ boot.settings?.is_copy && (
						<SettingsRow
							label={ __(
								'Send emails from this copy',
								'editorialorbit'
							) }
							help={ __(
								'This site is a copy, so it sends no emails until you switch this on.',
								'editorialorbit'
							) }
							error={ errors.copy_email }
						>
							<Toggle
								label={
									values.copy_email
										? __( 'On', 'editorialorbit' )
										: __( 'Off', 'editorialorbit' )
								}
								checked={ Boolean( values.copy_email ) }
								onChange={ ( on ) =>
									setValue( 'copy_email', on )
								}
							/>
						</SettingsRow>
					) }
					<SettingsRow
						label={ __( 'Group emails within', 'editorialorbit' ) }
						help={ __(
							'Emails about the same task in this time arrive as one. Default: 5 minutes.',
							'editorialorbit'
						) }
						error={ errors.email_grouping_minutes }
					>
						<Input
							type="number"
							min={ 1 }
							max={ 60 }
							value={ String(
								values.email_grouping_minutes ?? ''
							) }
							onChange={ ( text ) =>
								setValue(
									'email_grouping_minutes',
									toInt( text )
								)
							}
							suffix={ __( 'minutes', 'editorialorbit' ) }
						/>
					</SettingsRow>
				</div>
			</Fold>

			<Fold
				title={ __( 'Advanced', 'editorialorbit' ) }
				summary={ __(
					'Setup, colour scheme, versions, instances, uninstall',
					'editorialorbit'
				) }
				persistKey="eorb-settings-general-advanced"
				headingLevel={ 2 }
				className="eo-general__fold"
			>
				<div className="eo-general__rows">
					<RunSetupAgain />
					<SettingsRow
						label={ __(
							'EditorialOrbit colour scheme',
							'editorialorbit'
						) }
						help={ __(
							'A light colour scheme for the whole of wp-admin, for editorial roles that never picked one. Everyone can choose it in their profile. Default: off.',
							'editorialorbit'
						) }
						error={ errors.color_scheme_default }
					>
						<Toggle
							label={
								values.color_scheme_default
									? __( 'On', 'editorialorbit' )
									: __( 'Off', 'editorialorbit' )
							}
							checked={ Boolean( values.color_scheme_default ) }
							onChange={ ( on ) =>
								setValue( 'color_scheme_default', on )
							}
						/>
					</SettingsRow>
					<SettingsRow
						label={ __( 'Keep a version every', 'editorialorbit' ) }
						help={ __(
							'While someone writes, a version is kept this often. Default: 10 minutes.',
							'editorialorbit'
						) }
						error={ errors.editor_version_interval_minutes }
					>
						<Input
							type="number"
							min={ 1 }
							max={ 60 }
							value={ String(
								values.editor_version_interval_minutes ?? ''
							) }
							onChange={ ( text ) =>
								setValue(
									'editor_version_interval_minutes',
									toInt( text )
								)
							}
							suffix={ __( 'minutes', 'editorialorbit' ) }
						/>
					</SettingsRow>
					<SettingsRow
						label={ __(
							'Starting list of instances',
							'editorialorbit'
						) }
						help={ __(
							'Everyone sees these sites under Instances in their account menu. People can add their own, but can’t remove these.',
							'editorialorbit'
						) }
						error={ errors.instances }
					>
						<StartingInstances
							value={ values.instances }
							onChange={ ( rows ) =>
								setValue( 'instances', rows )
							}
						/>
					</SettingsRow>
					<SettingsRow
						label={ __(
							'Keep activity log entries',
							'editorialorbit'
						) }
						help={ __(
							'Older entries are deleted once a day. Default: forever.',
							'editorialorbit'
						) }
						error={ errors.activity_retention_days }
					>
						<Select
							value={ String(
								values.activity_retention_days ?? 0
							) }
							options={ RETENTION_OPTIONS }
							onChange={ ( days ) =>
								setValue(
									'activity_retention_days',
									toInt( days )
								)
							}
						/>
					</SettingsRow>
					<SettingsRow
						label={ __(
							'When EditorialOrbit is deleted',
							'editorialorbit'
						) }
						help={ helpFor(
							locked,
							'delete_data_on_uninstall',
							__(
								'Default: off, so your tasks and history stay in the database.',
								'editorialorbit'
							)
						) }
						error={ errors.delete_data_on_uninstall }
					>
						<Checkbox
							label={ __(
								'Delete all its data',
								'editorialorbit'
							) }
							checked={ Boolean(
								values.delete_data_on_uninstall
							) }
							disabled={ deleteLocked }
							onChange={ ( on ) =>
								setValue( 'delete_data_on_uninstall', on )
							}
						/>
					</SettingsRow>
					{ values.delete_data_on_uninstall && ! deleteLocked && (
						<Banner kind="warning" className="eo-general__warning">
							{ __(
								'Deleting the plugin will then remove every task, brief and history entry. This can’t be undone.',
								'editorialorbit'
							) }
						</Banner>
					) }
				</div>
			</Fold>
		</div>
	);
}
