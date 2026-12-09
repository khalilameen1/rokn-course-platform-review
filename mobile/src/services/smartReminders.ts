import pushChannels from '../config/contracts/notification_channels.json';
import {defaultReminderHour, reminderHours} from '../config/learningReminder';
import {REMINDER_ENABLED_KEY} from './guestStorageKeys';
import {Platform} from 'react-native';
import * as Notifications from 'expo-notifications';
import {createKeyedAsyncQueue} from '../utils/keyedAsyncQueue';
import {
  AsyncKeys,
  accountScopedStorageKey,
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  extractApiToken,
  getItem,
  saveItem,
  type AccountSessionBoundary,
} from './accountStorage';
import {
  formatArabicDisplayText,
  formatAuthoredDisplayText,
} from '../constants/arabicFormatting';
import {
  NotificationKind,
  notificationDefaultAction,
} from './notificationCampaigns';
import {resolveNotificationPermission} from './notificationPresentation';

export {REMINDER_ENABLED_KEY} from './guestStorageKeys';
export const REMINDER_HOUR_KEY = 'PREF_REMINDER_HOUR';

const reminderEnabledStorageKey = (boundary: AccountSessionBoundary) =>
  accountScopedStorageKey(REMINDER_ENABLED_KEY, boundary);
const reminderHourStorageKey = (boundary: AccountSessionBoundary) =>
  accountScopedStorageKey(REMINDER_HOUR_KEY, boundary);

const getSmartRemindersEnabledFor = async (
  boundary: AccountSessionBoundary,
) => {
  const enabled =
    (await getItem(await reminderEnabledStorageKey(boundary))) === true;
  assertAccountSessionBoundary(boundary);
  return enabled;
};

export const getSmartRemindersEnabled = async (
  ownerBoundary?: AccountSessionBoundary,
) => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  return getSmartRemindersEnabledFor(boundary);
};

export const setSmartRemindersEnabled = async (
  enabled: boolean,
  ownerBoundary?: AccountSessionBoundary,
) => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  const saved = await saveItem(
    await reminderEnabledStorageKey(boundary),
    enabled,
  );
  assertAccountSessionBoundary(boundary);
  return saved;
};

const getSmartReminderHourFor = async (boundary: AccountSessionBoundary) => {
  const hour = safeReminderHour(
    await getItem(await reminderHourStorageKey(boundary)),
  );
  assertAccountSessionBoundary(boundary);
  return hour;
};

export const getSmartReminderHour = async (
  ownerBoundary?: AccountSessionBoundary,
) => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  return getSmartReminderHourFor(boundary);
};

export const setSmartReminderHour = async (
  hour: number,
  ownerBoundary?: AccountSessionBoundary,
) => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  const key = await reminderHourStorageKey(boundary);
  const nextHour = safeReminderHour(hour);
  assertAccountSessionBoundary(boundary);
  if (!boundary.scope.startsWith('guest-')) {
    const saved = await saveItem(key, nextHour);
    assertAccountSessionBoundary(boundary);
    return saved;
  }

  return reminderMutations(reminderMutationKey, async () => {
    assertAccountSessionBoundary(boundary);
    const previousHour = await getSmartReminderHourFor(boundary);
    if (!(await saveItem(key, nextHour))) return false;
    assertAccountSessionBoundary(boundary);
    try {
      if (!(await getSmartRemindersEnabledFor(boundary))) return true;
      await movePendingLearningReminder(nextPreferredTime(nextHour));
      assertAccountSessionBoundary(boundary);
      return true;
    } catch (error) {
      assertAccountSessionBoundary(boundary);
      await saveItem(key, previousHour);
      throw error;
    }
  });
};

const expoReminderId = (id: number) => `rokn-local-${id}`;
const learningReminderId = 8101;
const localReminderIds = [learningReminderId];
const reminderMutations = createKeyedAsyncQueue();
const reminderMutationKey = 'device-local-reminders';
let reminderGeneration = 0;
let learningReminderRevision = 0;

type ReminderContent = {
  actionLabel?: string;
  body: string;
  courseId?: string;
  id: number;
  kind?: NotificationKind;
  link?: string;
  title: string;
  triggerAt: number;
};

const scheduleExpoReminder = async ({
  actionLabel,
  body,
  courseId,
  id,
  kind,
  link,
  title,
  triggerAt,
}: ReminderContent) => {
  const identifier = expoReminderId(id);
  await cancelReminderIds([id], {dismissDelivered: false});
  await Notifications.setNotificationCategoryAsync('rokn-learning', [
    {
      identifier: 'open-course',
      buttonTitle: actionLabel || 'متابعة المشاهدة',
      options: {opensAppToForeground: true},
    },
  ]);
  await Notifications.scheduleNotificationAsync({
    identifier,
    content: {
      title,
      body,
      categoryIdentifier: 'rokn-learning',
      sound: false,
      data: {
        rokn_reminder_id: identifier,
        ...(actionLabel ? {action_label: actionLabel} : {}),
        ...(courseId ? {course_id: courseId} : {}),
        ...(link ? {link} : {}),
        ...(kind ? {notification_type: kind} : {}),
      },
    },
    trigger: {
      type: Notifications.SchedulableTriggerInputTypes.DATE,
      date: triggerAt,
      channelId: pushChannels.learning,
    },
  });
  return true;
};

const movePendingLearningReminder = async (date: number) => {
  const requests = await Notifications.getAllScheduledNotificationsAsync();
  const pending = requests.find(
    request =>
      request.content.data?.rokn_reminder_id ===
      expoReminderId(learningReminderId),
  );
  if (!pending) return;
  const {title, body, data, categoryIdentifier} = pending.content;
  await Notifications.scheduleNotificationAsync({
    identifier: pending.identifier,
    content: {
      title,
      body,
      data,
      categoryIdentifier: categoryIdentifier ?? undefined,
      sound: false,
    },
    trigger: {
      type: Notifications.SchedulableTriggerInputTypes.DATE,
      date,
      channelId: pushChannels.learning,
    },
  });
};

const cancelReminderIds = async (
  ids: number[],
  {dismissDelivered = true} = {},
) => {
  const scheduled = await Notifications.getAllScheduledNotificationsAsync();
  const identifiers = new Set(ids.map(expoReminderId));
  const cancellations = scheduled
    .filter(item =>
      identifiers.has(String(item.content.data?.rokn_reminder_id)),
    )
    .map(item =>
      Notifications.cancelScheduledNotificationAsync(item.identifier),
    );
  // A rejection must not release the device queue while another cancellation
  // from this batch can still erase the next account's replacement timer.
  const results = await Promise.allSettled(cancellations);
  if (dismissDelivered) {
    // Check the tray after cancelling the timers so a reminder delivered while
    // cancellation was in progress is also removed.
    const delivered = await Notifications.getPresentedNotificationsAsync();
    const dismissals = delivered
      .filter(({request}) =>
        identifiers.has(String(request.content.data?.rokn_reminder_id)),
      )
      .map(({request}) =>
        Notifications.dismissNotificationAsync(request.identifier),
      );
    results.push(...(await Promise.allSettled(dismissals)));
  }
  for (const result of results) {
    if (result.status === 'rejected') throw result.reason;
  }
};

/**
 * These IDs belong to the device, not to an account. Serialize OS mutations
 * across accounts and retire preparation synchronously on cancellation. Any
 * postflight cleanup stays in the same slot so it cannot erase a newer timer.
 */
const scheduleForAccount = async (
  id: number,
  boundary: AccountSessionBoundary,
  generation: number,
  operation: () => Promise<boolean>,
) =>
  reminderMutations(reminderMutationKey, async () => {
    assertAccountSessionBoundary(boundary);
    if (generation !== reminderGeneration) return false;
    if (!(await getSmartRemindersEnabledFor(boundary))) return false;
    if (generation !== reminderGeneration) return false;
    const scheduled = await operation();
    try {
      assertAccountSessionBoundary(boundary);
    } catch (error) {
      await cancelReminderIds([id]);
      throw error;
    }
    if (generation !== reminderGeneration) {
      await cancelReminderIds([id]);
      return false;
    }
    return scheduled;
  });

/**
 * A read-only capability check for permission primers. It never asks for an
 * OS permission and keeps unsupported platforms from showing a dead action.
 */
export const areSmartRemindersSupported = () =>
  Platform.OS === 'android' || Platform.OS === 'ios';

const safeReminderHour = (value: unknown) => {
  const hour = Number(value);
  return reminderHours.includes(hour) ? hour : defaultReminderHour;
};

const nextPreferredTime = (hour = defaultReminderHour) => {
  const now = new Date();
  const next = new Date(now);
  next.setHours(safeReminderHour(hour), 0, 0, 0);
  if (next.getTime() <= now.getTime() + 60 * 60 * 1_000) {
    next.setDate(next.getDate() + 1);
  }
  return next.getTime();
};

export const enableSmartReminders = async (
  ownerBoundary?: AccountSessionBoundary,
  assertPreparation?: () => void,
) => {
  if (!areSmartRemindersSupported()) return false;
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  assertPreparation?.();
  return resolveNotificationPermission({
    requestPermission: true,
    // The view can retire preparation before the OS prompt. After launch the
    // answer belongs to the captured account even if the learner leaves.
    assertPreparation,
    ownsRequest: () => {
      assertAccountSessionBoundary(boundary);
      return true;
    },
  });
};

export const scheduleNextLearningReminder = async (
  {
    nextReelTitle,
    lessonId,
    finishedPreview = false,
    courseTitle,
    streakDays = 0,
    courseId,
    preferredHour,
  }: {
    nextReelTitle?: string;
    lessonId?: string;
    finishedPreview?: boolean;
    courseTitle?: string;
    streakDays?: number;
    courseId?: string;
    preferredHour?: number;
  },
  ownerBoundary?: AccountSessionBoundary,
) => {
  const revision = ++learningReminderRevision;
  const generation = reminderGeneration;
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  if (!(await getSmartRemindersEnabledFor(boundary))) return false;
  // Authenticated learners are scheduled centrally by the backend, which owns
  // cooldowns and course completion. A second local timer would produce the
  // exact duplicate reminder users complain about. Guests keep the local path.
  const session = await getItem(AsyncKeys.USER_DATA);
  assertAccountSessionBoundary(boundary);
  if (extractApiToken(session)) return false;
  const destinationCourseId = String(courseId || '').trim();
  // A preference change has no learning destination yet. Wait for a real
  // course progress event rather than scheduling a notification that opens a
  // synthetic or stale course identifier in a distributed build.
  if (!destinationCourseId) return false;
  if (finishedPreview) {
    return reminderMutations(reminderMutationKey, async () => {
      assertAccountSessionBoundary(boundary);
      if (
        revision !== learningReminderRevision ||
        generation !== reminderGeneration
      )
        return false;
      await cancelReminderIds([learningReminderId]);
      return true;
    });
  }
  const kind: NotificationKind =
    streakDays > 1 ? 'streak_reminder' : 'learning_reminder';
  const body = nextReelTitle
    ? `${
        courseTitle ? `${formatAuthoredDisplayText(courseTitle)}\n` : ''
      }توقفت عند ${formatAuthoredDisplayText(nextReelTitle)}\nأكمل عندما يناسبك`
    : formatArabicDisplayText(
        streakDays > 1
          ? `مقطع واحد يحافظ على استمرارية ${streakDays} أيام`
          : 'مقطعك التالي جاهز',
      );
  const title = formatArabicDisplayText(
    streakDays > 1 ? 'حافظ على استمراريتك اليوم' : 'أكمل من مكانك',
  );
  if (revision !== learningReminderRevision) return false;
  const target = lessonId ? `?lessonId=${encodeURIComponent(lessonId)}` : '';
  const link = `rokn://course/${encodeURIComponent(
    destinationCourseId,
  )}/watch${target}`;
  return scheduleForAccount(
    learningReminderId,
    boundary,
    generation,
    async () => {
      const hour = preferredHour ?? (await getSmartReminderHourFor(boundary));
      if (
        revision !== learningReminderRevision ||
        generation !== reminderGeneration
      )
        return false;
      return scheduleExpoReminder({
        id: learningReminderId,
        title,
        body,
        triggerAt: nextPreferredTime(hour),
        courseId: destinationCourseId,
        link,
        kind,
        actionLabel: notificationDefaultAction[kind],
      });
    },
  );
};

export const cancelLearningReminders = () => {
  reminderGeneration += 1;
  const cancellation = reminderMutations(reminderMutationKey, async () => {
    await cancelReminderIds(localReminderIds);
  });
  // Existing logout callers can retire work without waiting; callers which
  // need an OS completion barrier can await the original rejecting promise.
  void cancellation.catch(() => undefined);
  return cancellation;
};
