import schedule from './contracts/learning_reminder.json';

export const defaultReminderHour = schedule.default_hour;
export const reminderHours = schedule.options.map(option => option.hour);
export const reminderTimeChoices = schedule.options.map(({hour, label}) => ({
  key: String(hour),
  label,
}));

export const reminderTimeLabel = (hour: number): string => {
  const selected = reminderHours.includes(hour) ? hour : defaultReminderHour;
  return reminderTimeChoices.find(option => option.key === String(selected))!.label;
};
