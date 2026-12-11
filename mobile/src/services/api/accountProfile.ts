import {
  defaultReminderHour,
  reminderHours,
} from '../../config/learningReminder';
import {isVideoQuality, profileVideoQuality} from '../../config/playbackQuality';
import playbackSpeeds from '../../config/contracts/playback_speeds.json';
import {publicRequest} from '../../constants/api';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../accountStorage';
import {firstBoolean, isApiRecord, payload} from './responseDecoding';
import {invalidateAccountProfile} from '../query/profileInvalidation';
import {withUploadStallTimeout} from '../uploadStallTimeout';

const profileAvatar = (...values: unknown[]): string | undefined => {
  const value = values.find(candidate => {
    const uri = typeof candidate === 'string' ? candidate.trim() : '';
    return uri && !/\/images\/service\.jpg(?:\?|#|$)/i.test(uri);
  });
  return typeof value === 'string' ? value.trim() : undefined;
};

export type Profile = {
  id: string;
  name: string;
  email: string;
  jobTitle: string;
  portfolioHeadline: string;
  portfolioUrl?: string;
  avatar?: string;
  notificationsEnabled?: boolean;
  watchHistoryEnabled: boolean;
  marketingNotificationsEnabled: boolean;
  videoQualityPreference: string;
  playbackSpeed: number;
  learningReminderHour: number;
  learningReminderTimezone: string;
  profileRevision: number;
};

type ProfileFallback = Partial<
  Pick<Profile, 'jobTitle' | 'name' | 'portfolioHeadline' | 'profileRevision'>
>;

const profileFromPayload = (
  value: unknown,
  fallback: ProfileFallback = {},
): Profile => {
  if (!isApiRecord(value) || value.id === null || value.id === undefined) {
    throw new Error('PROFILE_CONTRACT_INVALID');
  }
  const quality = String(
    value.video_quality_preference || 'auto',
  ).toLowerCase();
  const speed = Number(value.playback_speed);
  return {
    id: String(value.id),
    name: String(value.name || fallback.name || 'طالب ركن'),
    email: String(value.email || ''),
    jobTitle: String(
      Object.prototype.hasOwnProperty.call(value, 'job_title')
        ? value.job_title ?? ''
        : fallback.jobTitle ?? '',
    ),
    portfolioHeadline: String(
      Object.prototype.hasOwnProperty.call(value, 'portfolio_headline')
        ? value.portfolio_headline ?? ''
        : fallback.portfolioHeadline ?? '',
    ),
    portfolioUrl: value.portfolio_url ? String(value.portfolio_url) : undefined,
    avatar: profileAvatar(value.profile_image, value.image),
    notificationsEnabled: firstBoolean(value.notifications_status),
    watchHistoryEnabled: firstBoolean(value.watch_history_enabled) ?? true,
    marketingNotificationsEnabled:
      firstBoolean(value.marketing_notifications_enabled) ?? false,
    videoQualityPreference: isVideoQuality(quality) ? quality : 'auto',
    playbackSpeed: playbackSpeeds.includes(speed) ? speed : 1,
    learningReminderHour: reminderHours.includes(
      Number(value.learning_reminder_hour),
    )
      ? Number(value.learning_reminder_hour)
      : defaultReminderHour,
    learningReminderTimezone:
      typeof value.learning_reminder_timezone === 'string'
        ? value.learning_reminder_timezone
        : 'Africa/Cairo',
    profileRevision: Math.max(
      fallback.profileRevision || 0,
      Number(value.profile_revision) || 0,
    ),
  };
};

export const getProfile = async (
  ownerBoundary?: AccountSessionBoundary,
  signal?: AbortSignal,
): Promise<Profile> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  const data = payload<unknown>(
    await publicRequest.get('user/profile', {
      signal,
    }),
  );
  assertAccountSessionBoundary(boundary);
  return profileFromPayload(data);
};

export const updateProfile = async (
  {
    name,
    jobTitle,
    avatar,
    portfolioHeadline,
    clientRequestId,
    expectedProfileRevision,
  }: {
    name: string;
    jobTitle?: string;
    avatar?: {uri: string; type?: string; fileName?: string; size?: number};
    portfolioHeadline?: string;
    clientRequestId: string;
    expectedProfileRevision: number;
  },
  ownerBoundary?: AccountSessionBoundary,
): Promise<Profile> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  const form = new FormData();
  form.append('client_request_id', clientRequestId);
  form.append('expected_profile_revision', String(expectedProfileRevision));
  form.append('name', name);
  if (jobTitle !== undefined) form.append('job_title', jobTitle);
  if (portfolioHeadline !== undefined) {
    form.append('portfolio_headline', portfolioHeadline);
  }
  if (avatar?.uri) {
    form.append('profile_image', {
      uri: avatar.uri,
      type: avatar.type || 'image/jpeg',
      name: avatar.fileName || `profile-${Date.now()}.jpg`,
    } as unknown as Blob);
  }
  assertAccountSessionBoundary(boundary);
  const data = payload<unknown>(
    // The avatar is optional multipart data: time out on a stalled upload,
    // not on a slow uplink that is still sending bytes.
    await withUploadStallTimeout(transport =>
      publicRequest.post('user/profile', form, {
        ...transport,
        headers: {'Idempotency-Key': clientRequestId},
      }),
    ),
  );
  assertAccountSessionBoundary(boundary);
  const updated = profileFromPayload(data, {
    jobTitle,
    name,
    portfolioHeadline,
    profileRevision: expectedProfileRevision,
  });
  if (updated.profileRevision <= expectedProfileRevision) {
    throw new Error('PROFILE_REVISION_NOT_ADVANCED');
  }
  invalidateAccountProfile(boundary.scope);
  return updated;
};

export const updateNotificationStatus = async (
  enabled: boolean,
  ownerBoundary?: AccountSessionBoundary,
): Promise<boolean> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  const data = payload<unknown>(
    await publicRequest.put('user/profile', {notifications_status: enabled}),
  );
  assertAccountSessionBoundary(boundary);
  if (!isApiRecord(data)) {
    throw new Error('PROFILE_NOTIFICATION_CONTRACT_INVALID');
  }
  const saved = firstBoolean(data.notifications_status);
  if (saved === undefined) {
    throw new Error('PROFILE_NOTIFICATION_CONTRACT_INVALID');
  }
  return saved;
};

const updateProfilePreferences = async (
  body: Record<string, boolean | number | string>,
  boundary: AccountSessionBoundary,
): Promise<void> => {
  if (!Object.keys(body).length) return;
  assertAccountSessionBoundary(boundary);
  const data = payload<unknown>(await publicRequest.put('user/profile', body));
  assertAccountSessionBoundary(boundary);
  // The durable write can retire only after the profile confirms every field.
  if (
    !isApiRecord(data) ||
    Object.entries(body).some(([field, expected]) =>
      typeof expected === 'boolean'
        ? firstBoolean(data[field]) !== expected
        : data[field] !== expected,
    )
  ) {
    throw new Error('PROFILE_PREFERENCE_NOT_ACKNOWLEDGED');
  }
};

export const updatePrivacyPreferences = async (
  input: {
    watchHistoryEnabled?: boolean;
    marketingNotificationsEnabled?: boolean;
    learningReminderHour?: number;
    learningReminderTimezone?: string;
  },
  ownerBoundary?: AccountSessionBoundary,
): Promise<void> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  const body: Record<string, boolean | number | string> = {};
  if (typeof input.watchHistoryEnabled === 'boolean') {
    body.watch_history_enabled = input.watchHistoryEnabled;
  }
  if (typeof input.marketingNotificationsEnabled === 'boolean') {
    body.marketing_notifications_enabled = input.marketingNotificationsEnabled;
  }
  if (input.learningReminderHour !== undefined) {
    if (
      !reminderHours.includes(input.learningReminderHour) ||
      !input.learningReminderTimezone
    )
      throw new Error('REMINDER_PREFERENCE_INVALID');
    body.learning_reminder_hour = input.learningReminderHour;
    body.learning_reminder_timezone = input.learningReminderTimezone;
  }
  await updateProfilePreferences(body, boundary);
};

export const getWhatsAppPreference = async (
  boundary: AccountSessionBoundary,
) => {
  const data = payload(await publicRequest.get('whatsapp-connection'));
  assertAccountSessionBoundary(boundary);
  return isApiRecord(data) && data.connected === true
    ? {phone: String(data.phone), optIn: data.marketing_opt_in === true}
    : null;
};

export const updateWhatsAppPreference = async (
  optIn: boolean,
  boundary: AccountSessionBoundary,
): Promise<void> => {
  assertAccountSessionBoundary(boundary);
  const result = payload(
    await publicRequest.put('whatsapp-connection/consent', {
      marketing_opt_in: optIn,
    }),
  );
  assertAccountSessionBoundary(boundary);
  if (
    !isApiRecord(result.connection) ||
    result.connection.marketing_opt_in !== optIn
  ) {
    throw new Error('WHATSAPP_CONSENT');
  }
};

export const updatePlaybackPreferences = async (
  input: {
    videoQualityPreference?: string;
    playbackSpeed?: number;
  },
  ownerBoundary?: AccountSessionBoundary,
): Promise<void> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  const body: Record<string, boolean | number | string> = {};
  if (input.videoQualityPreference) {
    body.video_quality_preference = profileVideoQuality(
      input.videoQualityPreference,
    );
  }
  if (typeof input.playbackSpeed === 'number') {
    body.playback_speed = input.playbackSpeed;
  }
  await updateProfilePreferences(body, boundary);
};
