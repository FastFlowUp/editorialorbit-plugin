/**
 * The task page entry (M1-T70, SCR-WF-05). Mounts into the node Core/Admin/ScreenRegistry
 * prints; `window.eorbTaskPageTabs` comes from Modules/Plan/Admin/TaskPageScreen
 * (`eorb_task_page_tabs`).
 */
import { mount } from '@editorialorbit/ui/wp';
import { readBoot, shortcutsOn } from '../common/boot';
import { createApi } from '../common/api';
import { TaskPageApp } from './TaskPageApp';
import './related-posts/register';
import './task-page.scss';

const boot = readBoot();

mount(
	'#eo-app',
	<TaskPageApp
		boot={ boot }
		api={ createApi( boot ) }
		tabs={ window.eorbTaskPageTabs }
	/>,
	{ shortcutsEnabled: shortcutsOn( boot ) }
);
