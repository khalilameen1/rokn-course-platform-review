const mockGet = jest.fn();
const mockPut = jest.fn();
const mockPost = jest.fn();
const mockDelete = jest.fn();
jest.mock('../src/constants/api', () => ({
  publicRequest: {
    get: (...args: unknown[]) => mockGet(...args),
    put: (...args: unknown[]) => mockPut(...args),
    post: (...args: unknown[]) => mockPost(...args),
    delete: (...args: unknown[]) => mockDelete(...args),
  },
}));
jest.mock('../src/services/accountStorage', () => ({
  accountScopedStorageKey: async (key: string) => key,
  assertAccountSessionBoundary: () => undefined,
  captureAccountSessionBoundary: async () => ({scope: 'a', epoch: 1}),
  getItem: async () => null,
  saveItem: async () => true,
}));

import {
  mapPortfolioItem,
  mapPortfolioProfile,
  normalizePortfolioChips,
} from '../src/services/api/portfolioContract';
import {
  deletePortfolioMedia,
  getEligibleProjectPage,
  getPortfolioPage,
  portfolioItemPatchBody,
  updatePortfolioItem,
  updatePortfolioProfile,
} from '../src/services/api/portfolio';
import {
  appendPortfolioMediaToProject,
  portfolioProjectShareUrl,
  toPortfolioProject,
} from '../src/screens/Profile/gallery/portfolioModel';
import {portfolioSharingNotice} from '../src/screens/Profile/portfolioState';

const LIVE_URL = 'https://rokn.app/@rokn-aaaaaaaaaaaaaaaaaaaaaaaa';
const PROJECT_ID = '5b8f2d7e-4c1a-4f7e-9a2b-3c4d5e6f7a8b';

const itemDto = (fields: Record<string, unknown> = {}) => ({
  id: 9,
  title: 'هوية',
  description: '',
  media: [
    {
      id: 1,
      file_type: 'image',
      status: 'ready',
      image_url: 'https://cdn/1.jpg',
    },
    {
      id: 2,
      file_type: 'image',
      status: 'ready',
      image_url: 'https://cdn/2.jpg',
    },
  ],
  upload_state: 'ready',
  uploaded_media_count: 2,
  expected_media_count: 2,
  ...fields,
});

describe('published portfolio contract', () => {
  beforeEach(() => jest.clearAllMocks());

  it('preserves the selected cover on append', () => {
    const item = mapPortfolioItem(
      itemDto({
        cover_media_id: 2,
        media: [
          {
            id: 1,
            file_type: 'image',
            status: 'ready',
            image_url: 'https://cdn/first.webp',
          },
          {
            id: 2,
            file_type: 'image',
            status: 'ready',
            image_url: 'https://cdn/second.webp',
            thumbnail_url: 'https://cdn/small.webp',
          },
        ],
      }),
    );
    const project = toPortfolioProject(item);
    const added = appendPortfolioMediaToProject(project, {
      id: '3',
      type: 'video',
      status: 'ready',
    });
    expect(added.cover).toEqual({uri: 'https://cdn/small.webp'});
  });

  it('takes the cover and visibility after deletion from the project in the receipt', async () => {
    const [remaining] = itemDto().media;
    mockDelete.mockResolvedValueOnce({
      data: {
        data: {
          already_deleted: false,
          item: itemDto({
            cover_media_id: null,
            is_live: false,
            media: [remaining],
            uploaded_media_count: 1,
          }),
        },
      },
    });

    const returned = await deletePortfolioMedia('9', '2');

    expect(mockDelete).toHaveBeenCalledWith('portfolio/9/media/2');
    expect(returned).toMatchObject({coverUri: remaining.image_url, live: false});
    expect(returned?.coverMediaId).toBeUndefined();
    expect(mockGet).not.toHaveBeenCalled();
  });

  it('reads the same project after an older deletion acknowledgment', async () => {
    const [remaining] = itemDto().media;
    mockDelete.mockResolvedValueOnce({data: {data: {already_deleted: true}}});
    mockGet.mockResolvedValueOnce({
      data: {
        data: itemDto({is_live: false, media: [remaining], uploaded_media_count: 1}),
      },
    });

    await expect(deletePortfolioMedia('9', '2')).resolves.toMatchObject({
      id: '9',
      live: false,
      uploadedMediaCount: 1,
    });
    expect(mockGet).toHaveBeenCalledWith('portfolio/9');
  });

  it('uses the thumbnail on the grid and keeps the artwork in the project', () => {
    const item = mapPortfolioItem(
      itemDto({
        media: [
          {
            id: 1,
            file_type: 'image',
            status: 'ready',
            image_url: 'https://cdn/full.webp',
            thumbnail_url: 'https://cdn/cover.webp',
          },
        ],
      }),
    );
    expect(toPortfolioProject(item).cover).toEqual({
      uri: 'https://cdn/cover.webp',
    });
    expect(item.media[0].uri).toBe('https://cdn/full.webp');
  });

  it('requests only one portfolio page and rejects a missing continuation', async () => {
    const boundary = {scope: 'a', epoch: 1};
    const signal = new AbortController().signal;
    const page = {
      data: [itemDto()],
      pagination: {
        has_more_pages: true,
        next_cursor: 'after-9',
        live_project_count: 2,
      },
    };
    mockGet.mockResolvedValueOnce({data: page});
    await expect(
      getPortfolioPage(boundary, null, signal),
    ).resolves.toMatchObject({
      items: [{id: '9'}],
      nextCursor: 'after-9',
      liveProjectCount: 2,
    });
    expect(mockGet).toHaveBeenLastCalledWith('portfolio', {
      signal,
      params: {summary: 1, pagination_mode: 'cursor', per_page: 20},
    });

    mockGet.mockResolvedValueOnce({
      data: {
        ...page,
        pagination: {...page.pagination, next_cursor: null},
      },
    });
    await expect(getPortfolioPage(boundary, 'after-9', signal)).rejects.toThrow(
      'PORTFOLIO_LIST_CONTRACT_INVALID',
    );
    expect(mockGet).toHaveBeenLastCalledWith('portfolio', {
      signal,
      params: {
        summary: 1,
        pagination_mode: 'cursor',
        per_page: 20,
        cursor: 'after-9',
      },
    });
  });

  it('requests the next Laravel page only when the picker asks for it', async () => {
    const items = [{project_id: 81, course: {id: 3}}];
    for (const page of [1, 2]) {
      mockGet.mockResolvedValueOnce({
        data: {
          data: {
            items,
            pagination: {
              current_page: page,
              ...(page === 1 ? {has_more: true} : {last_page: 2}),
            },
          },
        },
      });
      const result = await getEligibleProjectPage(undefined, {page});
      expect(result.nextPage).toBe(page === 1 ? 2 : null);
      expect(result.items[0].projectId).toBe('81');
      expect(mockGet).toHaveBeenLastCalledWith('portfolio/eligible-projects', {
        params: {page, per_page: 50, simple: 1},
      });
    }
  });

  it('accepts a current revision only for a confirmed source lookup', async () => {
    const items = [{project_id: 83, course: {id: 3}}];
    mockGet.mockResolvedValueOnce({data: {data: {items}}});
    await expect(
      getEligibleProjectPage(undefined, {sourceProjectId: '32'}),
    ).resolves.toEqual({items: [], nextPage: null});

    mockGet.mockResolvedValueOnce({
      data: {data: {items, source_project_id: 32}},
    });
    await expect(
      getEligibleProjectPage(undefined, {sourceProjectId: '32'}),
    ).resolves.toMatchObject({
      items: [{projectId: '83', courseId: '3'}],
      nextPage: null,
    });
    expect(mockGet).toHaveBeenLastCalledWith('portfolio/eligible-projects', {
      params: {source_project_id: '32'},
    });
  });

  it('keeps the live link while newer edits wait for review', () => {
    const profile = mapPortfolioProfile({
      slug: 'rokn-aaaaaaaaaaaaaaaaaaaaaaaa',
      sharing_status: 'pending',
      published: true,
      published_at: '2026-10-01T10:00:00+00:00',
      has_unpublished_changes: true,
      public_url: LIVE_URL,
    });
    expect(profile).toMatchObject({
      published: true,
      publicUrl: LIVE_URL,
      hasUnpublishedChanges: true,
      publishedAt: '2026-10-01T10:00:00+00:00',
    });
    expect(portfolioSharingNotice(profile)).toBe('');
  });

  it('has no link before the first approval or while suspended', () => {
    expect(
      mapPortfolioProfile({
        sharing_status: 'pending',
        published: false,
        public_url: null,
      }),
    ).toMatchObject({published: false, publicUrl: ''});
    expect(
      mapPortfolioProfile({
        sharing_status: 'approved',
        sharing_suspended: true,
        published: true,
        public_url: LIVE_URL,
      }),
    ).toMatchObject({published: false, publicUrl: ''});
  });

  it('does not turn account approval into a published profile', () => {
    expect(
      mapPortfolioProfile({sharing_status: 'approved', public_url: LIVE_URL}),
    ).toMatchObject({published: false, publicUrl: ''});
  });

  it('does not carry a previous publication confirmation into a new item response', () => {
    const previous = mapPortfolioItem(itemDto({is_live: true}));
    const current = mapPortfolioItem(itemDto(), previous);
    expect(toPortfolioProject(previous).shareReady).toBe(true);
    expect(toPortfolioProject(current).shareReady).toBe(false);
  });

  it('maps profile skills', () => {
    expect(
      mapPortfolioProfile({
        sharing_status: 'approved',
        published: true,
        public_url: LIVE_URL,
        skills: ['تصميم', ' '],
      }),
    ).toMatchObject({skills: ['تصميم']});
  });

  it('maps project tools (skills alias), cover choice, visibility and order', () => {
    const item = mapPortfolioItem(
      itemDto({
        public_id: PROJECT_ID.toUpperCase(),
        tools: ['Figma', 'فوتوشوب'],
        skills: ['ignored alias'],
        role: 'مصمم',
        external_url: 'https://behance.net/x',
        cover_media_id: 2,
        is_hidden: true,
        is_featured: true,
        sort_order: 3,
      }),
    );
    expect(item).toMatchObject({
      publicId: PROJECT_ID,
      tools: ['Figma', 'فوتوشوب'],
      role: 'مصمم',
      externalUrl: 'https://behance.net/x',
      coverMediaId: '2',
      coverUri: 'https://cdn/2.jpg',
      hidden: true,
      featured: true,
      sortOrder: 3,
    });
    expect(mapPortfolioItem(itemDto({skills: ['Canva']})).tools).toEqual([
      'Canva',
    ]);
  });

  it('sends only the changed project fields', async () => {
    expect(portfolioItemPatchBody({visible: false})).toEqual({
      is_public: false,
    });
    expect(portfolioItemPatchBody({coverMediaId: '12'})).toEqual({
      cover_media_id: 12,
    });
    expect(portfolioItemPatchBody({coverMediaId: null})).toEqual({
      cover_media_id: null,
    });
    expect(portfolioItemPatchBody({sortOrder: 20000, featured: true})).toEqual({
      sort_order: 10000,
      is_featured: true,
    });
    expect(
      portfolioItemPatchBody({
        title: 'هوية',
        summary: 'وصف',
        role: 'مصمم',
        tools: [' Figma ', 'figma', '', 'x'.repeat(90)],
        externalUrl: ' ',
      }),
    ).toEqual({
      title: 'هوية',
      description: 'وصف',
      role: 'مصمم',
      tools: ['Figma', 'x'.repeat(80)],
      external_url: null,
    });
    mockPost.mockResolvedValue({data: {data: itemDto({is_hidden: true})}});
    await updatePortfolioItem('9', {visible: false});
    expect(mockPost).toHaveBeenCalledWith('portfolio/9', {is_public: false});
  });

  it('saves profile skills with the backend field name and no contact links', async () => {
    mockPut.mockResolvedValue({
      data: {
        data: {sharing_status: 'pending', published: false, skills: ['تصميم']},
      },
    });
    await updatePortfolioProfile({
      skills: ['تصميم', 'تصميم'],
    });
    expect(mockPut).toHaveBeenCalledWith('portfolio-profile', {
      portfolio_skills: ['تصميم'],
    });
  });

  it('caps profile chips', () => {
    expect(normalizePortfolioChips(['a', 'b', 'c'], 2)).toEqual(['a', 'b']);
    const prefix = 'م'.repeat(79);
    expect(normalizePortfolioChips([prefix + '🎨'], 1)).toEqual([
      prefix + '🎨',
    ]);
    expect(normalizePortfolioChips([prefix + '👩‍💻'], 1)).toEqual([prefix]);
    expect(normalizePortfolioChips([prefix + 'رُ'], 1)).toEqual([prefix]);
  });

  it('shares one visible published project at /p/<public id>', () => {
    const project = {publicId: PROJECT_ID, hidden: false, shareReady: true};
    expect(portfolioProjectShareUrl(LIVE_URL, project)).toBe(
      `${LIVE_URL}/p/${PROJECT_ID}`,
    );
    expect(portfolioProjectShareUrl('', project)).toBeNull();
    expect(
      portfolioProjectShareUrl(LIVE_URL, {...project, hidden: true}),
    ).toBeNull();
    expect(
      portfolioProjectShareUrl(LIVE_URL, {...project, shareReady: false}),
    ).toBeNull();
    expect(
      portfolioProjectShareUrl(
        'https://evil.example/@rokn-aaaaaaaaaaaaaaaaaaaaaaaa',
        project,
      ),
    ).toBeNull();
  });

  it('does not share a project whose public page waits for review', () => {
    const shareUrl = (fields: Record<string, unknown>) =>
      portfolioProjectShareUrl(
        LIVE_URL,
        toPortfolioProject(
          mapPortfolioItem(itemDto({public_id: PROJECT_ID, ...fields})),
        ),
      );
    expect(shareUrl({is_live: true})).toBe(`${LIVE_URL}/p/${PROJECT_ID}`);
    expect(shareUrl({is_live: false})).toBeNull();
    expect(shareUrl({})).toBeNull();
    expect(shareUrl({is_public: true})).toBeNull();
  });
});
