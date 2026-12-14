/**
 * Reports (SCR-ANA-01…13): mounts into the node Core/Admin/ScreenRegistry prints on
 * `admin.php?page=eorb-reports`. Each tab's code is its own lazy chunk.
 */
import { mount } from '@editorialorbit/ui/wp';
import { readBoot, shortcutsOn } from '../common/boot';
import { createApi } from '../common/api';
import { ReportsApp } from './ReportsApp';
import './reports.scss';

const boot = readBoot();

mount(
	'#eo-app',
	<ReportsApp
		boot={ boot }
		api={ createApi( boot ) }
		reportsBoot={ window.eorbReports || {} }
	/>,
	{
		shortcutsEnabled: shortcutsOn( boot ),
	}
);
