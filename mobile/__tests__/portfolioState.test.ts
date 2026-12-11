import {
  isShareablePortfolioItem,
  portfolioMediaSlots,
  portfolioAction,
  portfolioPublicationDisposition,
} from '../src/screens/Profile/portfolioState';

describe('portfolio actions', () => {
  it('retries publication only while uploaded media is genuinely processing', () => {
    expect(
      portfolioPublicationDisposition({
        media: [{id: '7', status: 'processing'}],
        publicationState: 'uploading',
        shareReady: false,
      }),
    ).toBe('retry');
    expect(
      portfolioPublicationDisposition({
        media: [{id: '7', status: 'failed'}],
        publicationState: 'uploading',
        shareReady: false,
      }),
    ).toBe('incomplete');
    expect(
      portfolioPublicationDisposition({
        media: [{id: '7', status: 'ready'}],
        publicationState: 'published',
        shareReady: true,
      }),
    ).toBe('published');
  });

  it('shares only a completed item that contains uploaded work', () => {
    expect(
      isShareablePortfolioItem({
        media: [],
        uploadedMediaCount: 0,
        publicationState: 'published',
        shareReady: true,
      }),
    ).toBe(false);
    expect(
      isShareablePortfolioItem({
        media: [],
        uploadedMediaCount: 1,
        publicationState: 'uploading',
        shareReady: false,
      }),
    ).toBe(false);
    expect(
      isShareablePortfolioItem({
        media: [],
        uploadedMediaCount: 1,
        publicationState: 'published',
        shareReady: true,
      }),
    ).toBe(true);
  });

  it('gives each lifecycle one unambiguous next action', () => {
    expect(
      portfolioAction({
        media: [],
        uploadedMediaCount: 0,
        publicationState: 'uploading',
        shareReady: false,
      }),
    ).toBe('upload');
    expect(
      portfolioAction({
        media: [{id: 'one'}],
        uploadedMediaCount: 1,
        publicationState: 'uploading',
        shareReady: false,
      }),
    ).toBe('complete');
    expect(
      portfolioAction({
        media: [],
        uploadedMediaCount: 1,
        publicationState: 'published',
        shareReady: true,
      }),
    ).toBe('share');
  });

  it('uses the authoritative uploaded count when a summary contains one cover', () => {
    expect(
      portfolioMediaSlots({
        media: [{id: 'cover'}],
        uploadedMediaCount: 12,
      }),
    ).toBe(0);
  });
});
