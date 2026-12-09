import calendar from '../config/contracts/business_calendar.json';

export const ROKN_TIME_ZONE = calendar.timezone;

export const shiftRoknCalendarDay = (day: string, offset: number): string => {
  const matched = /^(\d{4})-(\d{2})-(\d{2})$/.exec(day);
  if (!matched) return day;
  const instant = new Date(
    Date.UTC(
      Number(matched[1]),
      Number(matched[2]) - 1,
      Number(matched[3]) + offset,
      12,
    ),
  );
  return instant.toISOString().slice(0, 10);
};

/** The backend awards streaks and daily rewards on the Cairo calendar. */
export const roknCalendarDay = (date = new Date()): string => {
  try {
    const parts = new Intl.DateTimeFormat('en', {
      timeZone: ROKN_TIME_ZONE,
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
    }).formatToParts(date);
    const values = Object.fromEntries(
      parts.map(part => [part.type, part.value]),
    );
    if (values.year && values.month && values.day) {
      return `${values.year}-${values.month}-${values.day}`;
    }
  } catch {
    // A phone without Cairo time-zone data still follows the rewards calendar.
  }
  const moment: typeof import('moment-timezone') = require('moment-timezone');
  return moment.tz(date, ROKN_TIME_ZONE).locale('en').format('YYYY-MM-DD');
};

export const millisecondsToNextRoknDay = (now: number): number => {
  const moment: typeof import('moment-timezone') = require('moment-timezone');
  return (
    moment.tz(now, ROKN_TIME_ZONE).add(1, 'day').startOf('day').valueOf() - now
  );
};
