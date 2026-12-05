import limits from '../config/contracts/portfolio_media_limits.json';
import {remainingServerMilliseconds} from '../utils/serverClock';

export const MAX_PORTFOLIO_MEDIA_COUNT = limits.per_item;
export const MAX_PORTFOLIO_BATCH_COUNT = Math.min(limits.per_batch, limits.per_item);

const MEBIBYTE = 1024 * 1024;
// Bunny Stream videos use the bounded resumable reader. Images use the
// existing multipart route and retain the existing local staging limit.
export const isPortfolioVideo = (mime?: string | null) =>
  Boolean(mime?.toLowerCase().startsWith('video/'));

export const portfolioMediaByteLimit = (mime?: string | null) =>
  (isPortfolioVideo(mime) ? limits.video_mib : limits.image_mib) * MEBIBYTE;

export const usablePortfolioMediaUrl = (
  value: unknown,
  expiresAt?: unknown,
): string | undefined => {
  const url = typeof value === 'string' ? value.trim() : '';
  if (!url) return undefined;
  const expiry = typeof expiresAt === 'string' ? expiresAt.trim() : '';
  const remaining = remainingServerMilliseconds(expiry || undefined);
  return remaining !== null && remaining <= 0 ? undefined : url;
};

export type PortfolioMediaFailureDisposition =
  | 'discard_project'
  | 'discard_file'
  | 'retry_project';

export const portfolioMediaFailureDisposition = (
  status: number,
): PortfolioMediaFailureDisposition => {
  if (status === 404) return 'discard_project';
  if ([400, 413, 415, 422].includes(status)) return 'discard_file';
  return 'retry_project';
};
