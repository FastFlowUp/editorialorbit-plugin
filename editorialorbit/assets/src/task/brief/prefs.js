/**
 * Remembering whether the Brief is open beside the draft (`eorb_task_page_prefs`
 * `brief_panel_open` through `PATCH /me/preferences`, R151; TC-BRF-002j).
 */

/**
 * Save the choice when it changed; the boot copy follows so the next check reads it.
 *
 * @param {Function} api  Fetcher from createApi().
 * @param {Object}   boot Boot data (`task.prefs`).
 * @param {boolean}  open Whether the Brief is open now.
 * @return {Promise<void>} Settles when saved (failures are ignored: it's only a preference).
 */
export function rememberBriefPanel( api, boot, open ) {
	const prefs = boot?.task?.prefs;
	if ( ! api || ( prefs && prefs.brief_panel_open === open ) ) {
		return Promise.resolve();
	}
	if ( prefs ) {
		prefs.brief_panel_open = open;
	}
	return Promise.resolve(
		api( '/me/preferences', {
			method: 'PATCH',
			data: { task_page: { brief_panel_open: open } },
		} )
	).then(
		() => {},
		() => {}
	);
}
