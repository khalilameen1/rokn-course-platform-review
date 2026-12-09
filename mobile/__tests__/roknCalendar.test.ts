import {
  millisecondsToNextRoknDay,
  roknCalendarDay,
} from '../src/constants/roknCalendar';
import {formatRoknDate} from '../src/utils/dateTime';

const evenings = [
  ['2026-06-30T20:30:00Z', '2026-06-30', '2026-07-01'],
  ['2026-12-08T21:30:00Z', '2026-12-08', '2026-12-09'],
] as const;

afterEach(() => jest.restoreAllMocks());

it.each(evenings)(
  'keeps the reward day and next check-in on the same calendar at %s',
  (instant, day, nextDay) => {
    const now = Date.parse(instant);
    expect(roknCalendarDay(new Date(now))).toBe(day);
    expect(millisecondsToNextRoknDay(now)).toBe(30 * 60 * 1000);
    expect(roknCalendarDay(new Date(now + 60 * 60 * 1000))).toBe(nextDay);
  },
);

it.each(evenings)(
  'keeps the same day without native timezone formatting at %s',
  (instant, day) => {
    jest.spyOn(Intl, 'DateTimeFormat').mockImplementation(() => {
      throw new Error('Timezone data unavailable');
    });
    expect(roknCalendarDay(new Date(instant))).toBe(day);
    const arabicDay = day.replace(/\d/g, digit => '٠١٢٣٤٥٦٧٨٩'[Number(digit)]);
    expect(formatRoknDate(instant)).toBe(arabicDay);
  },
);
