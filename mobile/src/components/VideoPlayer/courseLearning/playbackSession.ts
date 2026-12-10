import {LRUCache} from 'lru-cache';
import {payload as decodePayload, isApiRecord} from '../../../services/api/responseDecoding';
import {notifyWalletSettlement} from '../../../services/walletSettlement';
import {currentNetworkType} from '../../../services/query/reactNativeQueryManagers';
import {osMajor} from '../../../utils/osMajor';
import appConfig from '../../../../app.json';
import {Dimensions, Platform} from 'react-native';

import {
  postWatchHistorySample,
  requestPlaybackManifest,
} from '../../../services/api/playback';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../../../services/accountStorage';
import {deadlineFromServerTtl} from '../../../utils/serverClock';
import {
  type PlaybackDiagnostics,
  type PlaybackEndReason,
  type PlaybackLifecycleEventType,
} from '../playbackTelemetry';
import type {CaptionTrack, VideoQuality, VideoQualitySources} from '../types';
import {publishCourseRevisionChange} from './playbackRevision';
import {qualityOptions, qualitySources, valueAsString} from './shared';
import {parseCaptionTracks} from '../video/captions';

export type PlaybackEvidenceContext = {
  playbackSessionId?: string;
  effectiveQuality?: VideoQuality;
  effectiveBitrateKbps?: number;
  playbackRate?: number;
  recoveryCount?: number;
  bufferCount?: number;
  bufferDurationMs?: number;
  startupLatencyMs?: number;
  diagnostics?: PlaybackDiagnostics;
};

export type PlaybackClientPreference = {
  dataSaver?: boolean;
  maxBitrateKbps?: number;
  playbackSessionId?: string;
};

export type PlaybackSessionEvent = PlaybackEvidenceContext & {
  lessonId: string;
  playbackSessionId: string;
  eventType: PlaybackLifecycleEventType;
  positionSeconds: number;
  observedAtMs?: number;
  durationSeconds?: number;
  completed?: boolean;
  endReason?: PlaybackEndReason;
  errorCode?: string;
};

export type PlaybackManifest = {
  playbackSessionId: string;
  sourceUrl: string;
  fallbackUrl?: string;
  posterUrl?: string;
  protocol: 'hls' | 'dash' | 'mp4' | 'unknown';
  expiresAt?: string;
  refreshAfter?: string;
  durationSeconds?: number;
  networkMaxBitrateKbps?: number;
  availableQualities: VideoQuality[];
  qualitySources: VideoQualitySources;
  mediaStatus: 'ready' | 'processing' | 'failed' | 'unknown';
  captionTracks?: CaptionTrack[];
};

type SessionState = {
  sequence: number;
  tail: Promise<unknown>;
  completion?: {epoch: number; courseId: string; sectionId: string};
};

const sessions = new LRUCache<string, SessionState>({max: 256});
let runtimeGeneration = 0;

const assertOwner = (generation: number, boundary: AccountSessionBoundary) => {
  if (generation !== runtimeGeneration) {
    throw new Error('ACCOUNT_SESSION_CHANGED');
  }
  assertAccountSessionBoundary(boundary);
};

const sessionKey = (playbackSessionId: string, accountScope: string) =>
  `${accountScope}:${playbackSessionId}`;

const sessionState = (
  playbackSessionId: string,
  accountScope: string,
): SessionState => {
  const key = sessionKey(playbackSessionId, accountScope);
  const existing = sessions.peek(key);
  if (existing) return existing;
  const created: SessionState = {
    sequence: 0,
    tail: Promise.resolve(),
  };
  sessions.set(key, created);
  return created;
};

export const playbackConfirmsSection = (
  sessionId: string | undefined,
  boundary: AccountSessionBoundary,
  courseId: string,
  sectionId: string,
) => {
  if (!sessionId) return false;
  const receipt = sessions.peek(sessionKey(sessionId, boundary.scope))?.completion;
  return receipt?.epoch === boundary.epoch &&
    receipt.courseId === courseId && receipt.sectionId === sectionId;
};

export const nextPlaybackSequence = (
  playbackSessionId: string,
  accountScope: string,
) => {
  const state = sessionState(playbackSessionId, accountScope);
  state.sequence += 1;
  return state.sequence;
};

/** Restore the last durable sequence before a queued sample is replayed. */
export const restorePlaybackSequence = (
  playbackSessionId: string,
  accountScope: string,
  sequence: number,
) => {
  if (!Number.isSafeInteger(sequence) || sequence <= 0) return;
  const state = sessionState(playbackSessionId, accountScope);
  state.sequence = Math.max(state.sequence, sequence);
};

/**
 * Serialize actual HTTP deliveries only. The durable evidence owner orders
 * lifecycle events before this boundary; a missing request is never an ACK.
 */
export const postPlaybackSample = (
  playbackSessionId: string | undefined,
  payload: Record<string, unknown>,
  boundary: AccountSessionBoundary,
): Promise<unknown> => {
  const generation = runtimeGeneration;
  const sourceLessonId = String(payload.lesson_id || '').trim() || undefined;
  const send = async () => {
    assertOwner(generation, boundary);
    try {
      const response = await postWatchHistorySample(payload);
      assertOwner(generation, boundary);
      const data = decodePayload(response);
      const completion = data?.section_completion;
      if (playbackSessionId && isApiRecord(completion) && completion.success === true &&
          isApiRecord(completion.data) && isApiRecord(completion.data.section) &&
          completion.data.section.is_completed === true && data?.course_id && completion.data.section.id) {
        sessionState(playbackSessionId, boundary.scope).completion = {
          epoch: boundary.epoch, courseId: String(data.course_id), sectionId: String(completion.data.section.id),
        };
      }
      const reward = data?.reward;
      if (isApiRecord(reward) && Number(reward.awarded) > 0) {
        notifyWalletSettlement(boundary);
      }
      publishCourseRevisionChange(response, sourceLessonId);
      return response;
    } catch (error) {
      const candidate = error as {response?: {data?: {code?: unknown}}};
      if (
        String(candidate.response?.data?.code || '').toLowerCase() !==
        'course_revision_changed'
      ) {
        throw error;
      }
      assertOwner(generation, boundary);
      publishCourseRevisionChange(error, sourceLessonId);
      return candidate.response;
    }
  };

  if (!playbackSessionId) return send();
  const state = sessionState(playbackSessionId, boundary.scope);

  const request = state.tail.catch(() => undefined).then(send);
  // The caller receives the real failure so durable evidence can stay queued.
  // The serialized tail must settle, otherwise the final rejected promise is
  // left unobserved when there is no following sample to consume it.
  const settled = request.catch(() => undefined);
  state.tail = settled;
  return request;
};

const playbackClientCapabilities = (preference: PlaybackClientPreference) => {
  const screen = Dimensions.get('screen');
  const maxBitrate = Number(preference.maxBitrateKbps);
  const os =
    Platform.OS === 'android' || Platform.OS === 'ios' ? Platform.OS : 'other';
  const longestSide = Math.max(screen.width, screen.height) * (screen.scale || 1);
  const maxHeight =
    [1080, 720, 480, 360].find(value => longestSide >= value) || 360;
  return {
    app_version: appConfig.expo.version,
    os,
    os_version: String(osMajor() ?? '0'),
    supports_hls: Platform.OS === 'android' || Platform.OS === 'ios',
    supports_dash: Platform.OS === 'android',
    supports_mp4: true,
    max_height: maxHeight,
    data_saver: preference.dataSaver === true,
    connection: currentNetworkType(),
    ...(Number.isFinite(maxBitrate) && maxBitrate > 0
      ? {
          max_bitrate_kbps: Math.max(
            200,
            Math.min(25_000, Math.round(maxBitrate)),
          ),
        }
      : {}),
    screen_width: Math.max(1, Math.round(screen.width)),
    screen_height: Math.max(1, Math.round(screen.height)),
  };
};

export const openPlaybackSession = async (
  lessonId: string,
  preference: PlaybackClientPreference = {},
): Promise<PlaybackManifest | null> => {
  const numericLessonId = Number(lessonId);
  if (!Number.isFinite(numericLessonId)) return null;

  const generation = runtimeGeneration;
  const boundary = await captureAccountSessionBoundary();
  assertOwner(generation, boundary);
  const response = await requestPlaybackManifest(numericLessonId, {
    client: Platform.OS,
    capability_version: 2,
    ...(preference.playbackSessionId
      ? {playback_session_id: preference.playbackSessionId}
      : {}),
    client_capabilities: playbackClientCapabilities(preference),
  });
  assertOwner(generation, boundary);
  const raw = response?.data?.data || response?.data;
  const sourceUrl = valueAsString(raw?.source_url || raw?.url);
  const playbackSessionId = valueAsString(raw?.playback_session_id);
  if (!sourceUrl || !playbackSessionId) return null;

  sessionState(playbackSessionId, boundary.scope);
  const sources = qualitySources(raw);
  const captionTracks = parseCaptionTracks(raw);
  const policyHeight = Number(raw.network_policy?.max_height);
  const policyBitrate = Number(raw.network_policy?.max_bitrate_kbps);
  return {
    playbackSessionId,
    sourceUrl,
    fallbackUrl: valueAsString(raw?.fallback_url) || undefined,
    posterUrl: valueAsString(raw?.poster_url) || undefined,
    protocol: ['hls', 'dash', 'mp4'].includes(raw?.protocol)
      ? raw.protocol
      : 'unknown',
    expiresAt:
      deadlineFromServerTtl(raw?.expires_in_seconds) ||
      valueAsString(raw?.expires_at) ||
      undefined,
    refreshAfter:
      deadlineFromServerTtl(raw?.refresh_in_seconds) ||
      valueAsString(raw?.refresh_after) ||
      undefined,
    durationSeconds: Number(raw?.duration_seconds) || undefined,
    networkMaxBitrateKbps: Number.isFinite(policyBitrate) && policyBitrate > 0 ? policyBitrate : undefined,
    availableQualities: qualityOptions(raw, sourceUrl, sources).filter(quality =>
      quality === 'auto' || !(policyHeight > 0) || parseInt(quality, 10) <= policyHeight,
    ),
    qualitySources: sources,
    mediaStatus: ['ready', 'processing', 'failed'].includes(raw?.media_status)
      ? raw.media_status
      : 'unknown',
    ...(captionTracks.length ? {captionTracks} : {}),
  };
};

export const resetPlaybackSessionRuntime = () => {
  runtimeGeneration += 1;
  sessions.clear();
};
