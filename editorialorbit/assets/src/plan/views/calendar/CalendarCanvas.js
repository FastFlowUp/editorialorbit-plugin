/**
 * The month or week grid itself: Orbit UI Calendar from the lazy `calendar` chunk (R100).
 * CalendarView loads this file on its own, so the view and its helpers stay testable
 * without the chunk. Props are Calendar's (components/calendar.md).
 */
import { Calendar } from '@editorialorbit/ui/calendar';

export default function CalendarCanvas( props ) {
	return <Calendar { ...props } />;
}
