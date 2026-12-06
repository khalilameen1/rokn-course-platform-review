import {defaultReminderHour} from '../config/learningReminder';
import {REMINDER_ENABLED_KEY} from './guestStorageKeys';
import {NativeModules, Platform} from 'react-native';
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
  formatRoknCoins,
} from '../constants/arabicFormatting';
import {
  NotificationKind,
  notificationDefaultAction,
  safeNotificationImageUrl,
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

type ReminderModule = {
  requestPermission: () => Promise<boolean>;
  schedule: (
    id: number,
    title: string,
    body: string,
    triggerAt: number,
    courseId?: string,
    link?: string,
    kind?: NotificationKind,
    imageUrl?: string,
    actionLabel?: string,
  ) => Promise<boolean>;
  reschedulePending: (id: number, triggerAt: number) => Promise<void>;
  preview: (
    title: string,
    body: string,
    link?: string,
    kind?: NotificationKind,
    imageUrl?: string,
    actionLabel?: string,
  ) => Promise<boolean>;
  cancel: (id: number) => Promise<void> | void;
};

const nativeReminders = NativeModules?.RoknReminders as
  | ReminderModule
  | undefined;

const expoReminderId = (id: number) => `rokn-local-${id}`;
const learningReminderId = 8101;
const localReminderIds = [learningReminderId, 8102, 8103];
const reminderMutations = createKeyedAsyncQueue();
const reminderMutationKey = 'device-local-reminders';
let reminderGeneration = 0;
let learningReminderRevision = 0;

type ReminderContent = {
  actionLabel?: string;
  body: string;
  courseId?: string;
  id: number;
  imageUrl?: string;
  kind?: NotificationKind;
  link?: string;
  title: string;
  triggerAt?: number;
};

const scheduleExpoReminder = async ({
  actionLabel,
  body,
  courseId,
  id,
  imageUrl,
  kind,
  link,
  title,
  triggerAt,
}: ReminderContent) => {
  const identifier = expoReminderId(id);
  await cancelReminderIds([id], {dismissDelivered: false});
  await Notifications.scheduleNotificationAsync({
    content: {
      title,
      body,
      data: {
        rokn_reminder_id: identifier,
        ...(actionLabel ? {action_label: actionLabel} : {}),
        ...(courseId ? {course_id: courseId} : {}),
        ...(imageUrl ? {image_url: imageUrl} : {}),
        ...(link ? {link} : {}),
        ...(kind ? {notification_type: kind} : {}),
      },
    },
    trigger: triggerAt
      ? {
          type: Notifications.SchedulableTriggerInputTypes.DATE,
          date: triggerAt,
        }
      : null,
  });
  return true;
};

const movePendingLearningReminder = async (date: number) => {
  if (nativeReminders) return nativeReminders.reschedulePending(learningReminderId, date);
  const requests = await Notifications.getAllScheduledNotificationsAsync();
  const pending = requests.find(
    request => request.content.data?.rokn_reminder_id === expoReminderId(learningReminderId),
  );
  if (!pending) return;
  const {title, body, data} = pending.content;
  await Notifications.scheduleNotificationAsync({
    identifier: pending.identifier,
    content: {title, body, data},
    trigger: {type: Notifications.SchedulableTriggerInputTypes.DATE, date},
  });
};

const deliverReminder = (content: ReminderContent) => {
  if (!nativeReminders) return scheduleExpoReminder(content);
  const {id, title, body, triggerAt, courseId, link, kind, imageUrl, actionLabel} = content;
  if (triggerAt === undefined) {
    return nativeReminders.preview(title, body, link, kind, imageUrl, actionLabel);
  }
  return nativeReminders.schedule(
    id, title, body, triggerAt, courseId, link, kind, imageUrl, actionLabel,
  );
};

const cancelReminderIds = async (
  ids: number[],
  {dismissDelivered = true} = {},
) => {
  const scheduled = nativeReminders
    ? []
    : await Notifications.getAllScheduledNotificationsAsync();
  const identifiers = new Set(ids.map(expoReminderId));
  const cancellations = nativeReminders
    ? ids.map(async id => nativeReminders.cancel(id))
    : scheduled
        .filter(item =>
          identifiers.has(String(item.content.data?.rokn_reminder_id)),
        )
        .map(item =>
          Notifications.cancelScheduledNotificationAsync(item.identifier),
        );
  // A rejection must not release the device queue while another cancellation
  // from this batch can still erase the next account's replacement timer.
  const results = await Promise.allSettled(cancellations);
  if (!nativeReminders && dismissDelivered) {
    // Check the tray after cancelling the timers so a reminder delivered while
    // cancellation was in progress is also removed.
    const delivered = await Notifications.getPresentedNotificationsAsync();
    const dismissals = delivered
      .filter(({request}) =>
        identifiers.has(String(request.content.data?.rokn_reminder_id)),
      )
      .map(({request}) => Notifications.dismissNotificationAsync(request.identifier));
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
  return Number.isInteger(hour) && hour >= 9 && hour <= 21 ? hour : defaultReminderHour;
};

const nextPreferredTime = (hour = 20) => {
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

export const previewSmartReminder = async () => {
  return deliverReminder({
    id: 8191,
    title: 'أكمل من مكانك',
    body: 'افتح ركن\nمقطعك التالي جاهز',
    link: 'rokn://home',
    kind: 'learning_reminder',
    actionLabel: notificationDefaultAction.learning_reminder,
  });
};

export const previewCoinNotification = async ({
  amount = 20,
  offer = false,
}: {amount?: number; offer?: boolean} = {}) => {
  const kind: NotificationKind = offer ? 'coin_offer' : 'coin_reward';
  const title = offer ? 'عملات إضافية لك' : 'وصلت مكافأتك';
  const body = offer
    ? `المكافأة ${formatRoknCoins(amount)}\nافتح المحفظة`
    : `${formatRoknCoins(amount)} في محفظتك`;
  return deliverReminder({
    id: 8192,
    title,
    body,
    link: 'rokn://wallet',
    kind,
    actionLabel: notificationDefaultAction[kind],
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
      if (revision !== learningReminderRevision || generation !== reminderGeneration) return false;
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
  const link = `rokn://course/${encodeURIComponent(destinationCourseId)}/watch${target}`;
  return scheduleForAccount(learningReminderId, boundary, generation, async () => {
    const hour = preferredHour ?? (await getSmartReminderHourFor(boundary));
    if (revision !== learningReminderRevision || generation !== reminderGeneration) return false;
    return deliverReminder({
      id: learningReminderId,
      title,
      body,
      triggerAt: nextPreferredTime(hour),
      courseId: destinationCourseId,
      link,
      kind,
      actionLabel: notificationDefaultAction[kind],
    });
  });
};

export const scheduleProjectReviewResult = async (
  projectTitle: string,
  courseId?: string,
) => {
  const generation = reminderGeneration;
  const boundary = await captureAccountSessionBoundary();
  if (!(await getSmartRemindersEnabledFor(boundary))) return false;
  const destinationCourseId = String(courseId || '').trim();
  if (!destinationCourseId) return false;
  const title = 'تم اعتماد مشروعك';
  const body = `اعتمدنا ${projectTitle}\nالوحدة التالية مفتوحة`;
  const triggerAt = Date.now() + 12_000;
  const link = `rokn://course/${encodeURIComponent(destinationCourseId)}`;
  return scheduleForAccount(8102, boundary, generation, () =>
    deliverReminder({
      id: 8102,
      title,
      body,
      triggerAt,
      courseId: destinationCourseId,
      link,
      kind: 'project_update',
      actionLabel: notificationDefaultAction.project_update,
    }),
  );
};

export const scheduleCoinRewardNotification = async ({
  amount,
  reason,
  delayMs = 2_000,
}: {
  amount: number;
  reason?: string;
  delayMs?: number;
}) => {
  const generation = reminderGeneration;
  const boundary = await captureAccountSessionBoundary();
  if (!(await getSmartRemindersEnabledFor(boundary))) return false;
  const safeAmount = Math.max(0, Math.floor(Number(amount) || 0));
  if (!safeAmount) return false;
  const title = 'وصلت مكافأتك';
  const body = `${
    reason ? `${formatArabicDisplayText(reason)}\n` : ''
  }${formatRoknCoins(safeAmount)} في محفظتك`;
  const triggerAt = Date.now() + Math.max(1_000, delayMs);
  return scheduleForAccount(8103, boundary, generation, () =>
    deliverReminder({
      id: 8103,
      title,
      body,
      triggerAt,
      link: 'rokn://wallet',
      kind: 'coin_reward',
      actionLabel: notificationDefaultAction.coin_reward,
    }),
  );
};

export const previewCourseNotification = async ({
  title,
  courseId,
  imageUrl,
  isNew = false,
}: {
  title: string;
  courseId: string;
  imageUrl?: string;
  isNew?: boolean;
}) => {
  const kind: NotificationKind = isNew ? 'new_course' : 'continue_course';
  const notificationTitle = isNew ? 'كورس جديد' : 'أكمل من مكانك';
  const body = isNew ? title : `${title}\nأكمل من آخر مقطع`;
  const link = `rokn://course/${encodeURIComponent(courseId)}${
    isNew ? '' : '/watch'
  }`;
  const safeImage = safeNotificationImageUrl(imageUrl);
  return deliverReminder({
    id: 8193,
    title: notificationTitle,
    body,
    courseId,
    link,
    kind,
    imageUrl: safeImage,
    actionLabel: notificationDefaultAction[kind],
  });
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
