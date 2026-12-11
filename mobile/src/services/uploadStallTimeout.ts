import {Subject, switchMap, timer} from 'rxjs';
import type {AxiosProgressEvent} from 'axios';

export const createUploadWatchdog = (onTimeout: () => void) => {
  const deadlines = new Subject<number>();
  const subscription = deadlines
    .pipe(switchMap(ms => timer(ms)))
    .subscribe(onTimeout);
  return {
    arm: (ms: number) => deadlines.next(ms),
    stop: () => subscription.unsubscribe(),
  };
};

export const UPLOAD_STALL_TIMEOUT_MS = 30_000;
export const UPLOAD_RESPONSE_TIMEOUT_MS = 60_000;

export type UploadTransport = {
  signal: AbortSignal;
  /** Axios applies no total deadline; the stall guard owns cancellation. */
  timeout: 0;
  onUploadProgress: (event: AxiosProgressEvent) => void;
};

export const withUploadStallTimeout = async <T>(
  send: (transport: UploadTransport) => Promise<T>,
  {
    signal,
    onUploadProgress,
    stallMs = UPLOAD_STALL_TIMEOUT_MS,
    responseMs = UPLOAD_RESPONSE_TIMEOUT_MS,
  }: {
    signal?: AbortSignal;
    onUploadProgress?: (event: AxiosProgressEvent) => void;
    stallMs?: number;
    responseMs?: number;
  } = {},
): Promise<T> => {
  const controller = new AbortController();
  let stalled = false;
  let settled = false;
  const watchdog = createUploadWatchdog(() => {
    stalled = true;
    controller.abort();
  });
  // The caller's pause/cancel stays authoritative and is never reported as a
  // stall, so existing pause and retry classification is unchanged.
  const forwardAbort = () => controller.abort();
  if (signal?.aborted) controller.abort();
  else signal?.addEventListener?.('abort', forwardAbort, {once: true});
  watchdog.arm(stallMs);
  try {
    return await send({
      signal: controller.signal,
      timeout: 0,
      onUploadProgress: event => {
        if (settled || controller.signal.aborted) return;
        const total = Number(event.total);
        const sent =
          Number.isFinite(total) && total > 0 && Number(event.loaded) >= total;
        watchdog.arm(sent ? responseMs : stallMs);
        try {
          onUploadProgress?.(event);
        } catch {
          // Progress is presentation; it can never fail the transfer.
        }
      },
    });
  } catch (error) {
    if (stalled && !signal?.aborted) {
      // Same shape as an Axios timeout so retry policies treat it as one.
      throw Object.assign(new Error('timeout'), {
        code: 'ECONNABORTED',
        uploadStalled: true,
        cause: error,
      });
    }
    throw error;
  } finally {
    settled = true;
    watchdog.stop();
    signal?.removeEventListener?.('abort', forwardAbort);
  }
};
