import { dateLocale } from './dateLocale.ts';
import type { ScheduleSegment } from '@/types';

export interface ScheduleDay<T> {
    key: string;
    label: string;
    items: (T & { time: string })[];
}

const timeFormat = new Intl.DateTimeFormat(undefined, { hour: 'numeric', minute: '2-digit' });
const dayFormat = new Intl.DateTimeFormat(dateLocale, { weekday: 'long', month: 'long', day: 'numeric' });

/** The server lists a stream without a planned end for as long after its start (TwitchGqlService::OPEN_END_HOURS). */
const OPEN_END_MS = 3 * 3600_000;

const dayKey = (d: Date) => `${d.getFullYear()}-${d.getMonth()}-${d.getDate()}`;

function dayLabel(d: Date, today: Date): string {
    const near = (days: number) => new Date(today.getFullYear(), today.getMonth(), today.getDate() + days);
    if (dayKey(d) === dayKey(near(-1))) return `Yesterday, ${dayFormat.format(d)}`;
    if (dayKey(d) === dayKey(today)) return `Today, ${dayFormat.format(d)}`;
    if (dayKey(d) === dayKey(near(1))) return `Tomorrow, ${dayFormat.format(d)}`;
    return dayFormat.format(d);
}

/** Segments sorted by start, grouped by the day they start on in the viewer's local time. Those that are over by `now` are left out. */
export function scheduleDays<T extends ScheduleSegment>(segments: T[], now = new Date()): ScheduleDay<T>[] {
    const days: ScheduleDay<T>[] = [];
    for (const segment of segments) {
        const start = new Date(segment.start_at);
        // One unreadable time must not keep the whole list from showing.
        if (Number.isNaN(start.getTime())) continue;
        const end = segment.end_at ? new Date(segment.end_at) : null;
        const hasEnd = end !== null && !Number.isNaN(end.getTime());
        if (now.getTime() >= (hasEnd ? end.getTime() : start.getTime() + OPEN_END_MS)) continue;
        const time = hasEnd ? `${timeFormat.format(start)} – ${timeFormat.format(end)}` : timeFormat.format(start);
        const key = dayKey(start);
        let day = days.find((d) => d.key === key);
        if (!day) {
            day = { key, label: dayLabel(start, now), items: [] };
            days.push(day);
        }
        day.items.push({ ...segment, time });
    }
    return days;
}
