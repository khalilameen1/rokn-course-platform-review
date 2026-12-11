import type {PortfolioItem, PortfolioProfile} from '../../services/api/portfolioContract';
import {MAX_PORTFOLIO_MEDIA_COUNT} from '../../services/portfolioMediaPolicy';

type PortfolioMediaState = {
  media: Array<{id: string; status?: 'ready' | 'processing' | 'failed'}>;
  uploadedMediaCount?: number;
  expectedMediaCount?: number;
  // Older offline snapshots have no owner publication state.
  publicationState?: PortfolioItem['publicationState'];
  shareReady: boolean;
};

export const portfolioMediaCount = (
  item: Pick<PortfolioMediaState, 'media' | 'uploadedMediaCount'>,
) => Math.max(item.media.length, Math.max(0, item.uploadedMediaCount || 0));

export const portfolioMediaSlots = (
  item: Pick<PortfolioMediaState, 'media' | 'uploadedMediaCount'>,
) => Math.max(0, MAX_PORTFOLIO_MEDIA_COUNT - portfolioMediaCount(item));

export type PortfolioAction = 'upload' | 'complete' | 'share';

export const portfolioAction = (
  item: Pick<
    PortfolioMediaState,
    'media' | 'uploadedMediaCount' | 'shareReady' | 'publicationState'
  >,
): PortfolioAction | null => {
  const hasUploadedWork = portfolioMediaCount(item) > 0;
  if (item.shareReady && hasUploadedWork) return 'share';
  if (item.publicationState === 'deleting') {
    return null;
  }
  return hasUploadedWork ? 'complete' : 'upload';
};

export const isShareablePortfolioItem = (
  item: Pick<
    PortfolioMediaState,
    'media' | 'uploadedMediaCount' | 'shareReady' | 'publicationState'
  >,
) => portfolioAction(item) === 'share';

export const portfolioPublicationDisposition = (
  item: PortfolioMediaState,
): 'published' | 'retry' | 'incomplete' => {
  if (isShareablePortfolioItem(item)) {
    return 'published';
  }
  return item.media.some(media => media.status === 'processing')
    ? 'retry'
    : 'incomplete';
};

export const portfolioLifecycleAfterMediaRemoval = (
  item: PortfolioMediaState,
  remainingVisibleMediaCount: number,
): Pick<PortfolioMediaState, 'uploadedMediaCount' | 'shareReady' | 'publicationState'> => {
  const uploadedMediaCount = Math.max(
    0,
    remainingVisibleMediaCount,
    portfolioMediaCount(item) - 1,
  );

  return {
    uploadedMediaCount,
    publicationState: uploadedMediaCount > 0 ? item.publicationState : 'draft',
    shareReady: uploadedMediaCount > 0 && item.shareReady,
  };
};

export const portfolioSharingNotice = (profile: PortfolioProfile | null) =>
  profile?.sharingStatus === 'suspended'
    ? 'المشاركة موقوفة مؤقتًا\nأعمالك محفوظة ويمكنك التواصل مع الدعم'
    : '';
