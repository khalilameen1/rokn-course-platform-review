import AsyncStorage from '@react-native-async-storage/async-storage';

let mockPlayerState = {
  savedLessons: [] as string[],
  savedFolderLessons: {} as Record<string, string[]>,
};
let mockAccountBoundary = {epoch: 1, scope: 'user-a'};

jest.mock('../src/constants/api', () => ({
  publicRequest: {
    get: jest.fn(),
    post: jest.fn(),
    delete: jest.fn(),
  },
}));

jest.mock('../src/services/accountStorage', () => ({
  accountScopedStorageKey: jest.fn(
    async (key: string, boundary?: {scope: string}) =>
      `${key}:${boundary?.scope ?? 'user-a'}`,
  ),
  assertAccountSessionBoundary: jest.fn((boundary: {epoch: number}) => {
    if (boundary.epoch !== mockAccountBoundary.epoch) {
      throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
    }
  }),
  captureAccountSessionBoundary: jest.fn(async () => ({
    ...mockAccountBoundary,
  })),
  getCurrentAccountStorageScope: jest.fn(async () => 'user-a'),
}));

jest.mock('../src/services/roknApi', () => ({
  hasSession: jest.fn(),
}));
jest.mock('../src/services/query/savedLibraryInvalidation', () => ({
  applySavedMembershipChange: jest.fn(async () => undefined),
}));

jest.mock('../src/utils/secureRandom', () => ({
  secureRandomUuid: jest.fn(() => '11111111-1111-4111-8111-111111111111'),
}));

jest.mock('../src/services/learningPlayerState', () => ({
  readPlayerState: jest.fn(async () => mockPlayerState),
  updatePlayerStateForScope: jest.fn(
    async (
      _scope: string,
      update: (current: typeof mockPlayerState) => typeof mockPlayerState,
    ) => {
      mockPlayerState = update(mockPlayerState);
      return mockPlayerState;
    },
  ),
}));

import {
  createSavedFolderOption,
  deleteSavedFolderOption,
  getSavedFolderOptions,
  getSavedLessonFolderMembership,
  reconcileServerSavedLessons,
  removeLessonFromSavedFolder,
  saveLessonToFolder,
  toggleWatchLater,
} from '../src/components/VideoPlayer/courseLearning/savedCollections';
import {publicRequest} from '../src/constants/api';
import {hasSession} from '../src/services/roknApi';

const mockPublicRequest = publicRequest as jest.Mocked<typeof publicRequest>;
const mockHasSession = hasSession as jest.MockedFunction<typeof hasSession>;

describe('saved collection daily reliability', () => {
  beforeEach(async () => {
    jest.clearAllMocks();
    await AsyncStorage.clear();
    mockHasSession.mockResolvedValue(true);
    mockAccountBoundary = {epoch: 1, scope: 'user-a'};
    mockPlayerState = {savedLessons: [], savedFolderLessons: {}};
    mockPublicRequest.get.mockResolvedValue({data: {data: []}});
    mockPublicRequest.delete.mockResolvedValue({data: {}});
  });

  it.each([
    ['📷', '📷'],
    ['👩‍💻', ''],
    ['بِ', ''],
  ])(
    'saves only whole characters that fit the folder name limit with %s',
    async (suffix, kept) => {
      const prefix = 'م'.repeat(59);
      const name = prefix + kept;
      mockPublicRequest.post.mockResolvedValueOnce({
        data: {data: {id: 7, name, lessons_count: 0}},
      });

      const folder = await createSavedFolderOption(prefix + suffix);
      expect(mockPublicRequest.post).toHaveBeenCalledWith(
        'saved-folders',
        expect.objectContaining({name}),
      );
      expect(folder.name).toBe(name);
    },
  );

  it('coalesces the same folder creation across concurrent surfaces', async () => {
    mockPublicRequest.post.mockResolvedValueOnce({
      data: {data: {id: 7, name: 'للمراجعة', lessons_count: 0}},
    });

    const first = createSavedFolderOption(' للمراجعة ');
    const duplicate = createSavedFolderOption('للمراجعة');
    await expect(Promise.all([first, duplicate])).resolves.toEqual([
      expect.objectContaining({id: '7', name: 'للمراجعة'}),
      expect.objectContaining({id: '7', name: 'للمراجعة'}),
    ]);
    expect(mockPublicRequest.post).toHaveBeenCalledTimes(1);
  });

  it('sends one membership write when the save button is tapped twice', async () => {
    mockPublicRequest.post.mockResolvedValueOnce({
      data: {
        data: {is_saved: true, folder_id: 7, lesson_id: 44},
      },
    });

    const folder = {id: '7', name: 'للمراجعة'};
    const first = saveLessonToFolder('44', folder);
    const duplicate = saveLessonToFolder('44', folder);
    await expect(Promise.all([first, duplicate])).resolves.toEqual([
      true,
      true,
    ]);
    expect(mockPublicRequest.post).toHaveBeenCalledTimes(1);
    expect(mockPublicRequest.post).toHaveBeenCalledWith(
      'saved-folders/7/lessons',
      {lesson_id: '44'},
    );
    expect(mockPlayerState.savedLessons).toEqual(['44']);
    expect(mockPlayerState.savedFolderLessons).toEqual({'7': ['44']});
  });

  it('deleting one folder keeps the lesson saved in its other folder', async () => {
    mockPlayerState = {
      savedLessons: ['44'],
      savedFolderLessons: {'7': ['44'], '8': ['44']},
    };
    await AsyncStorage.setItem(
      '@rokn/saved-folder-options/v1:user-a',
      JSON.stringify([
        {id: '7', name: 'المشاهدة لاحقًا'},
        {id: '8', name: 'للمراجعة'},
      ]),
    );
    await AsyncStorage.setItem('@rokn/watch-later-folder-id/v2:user-a', '7');

    await deleteSavedFolderOption('7');

    expect(mockPublicRequest.delete).toHaveBeenCalledWith('saved-folders/7');
    expect(mockPlayerState.savedLessons).toEqual(['44']);
    expect(mockPlayerState.savedFolderLessons).toEqual({'8': ['44']});
    await expect(
      AsyncStorage.getItem('@rokn/watch-later-folder-id/v2:user-a'),
    ).resolves.toBeNull();
  });

  it('does not create a second device-only library after the session ends', async () => {
    mockHasSession.mockResolvedValue(false);

    await expect(createSavedFolderOption('للمراجعة')).rejects.toThrow(
      'SAVED_COLLECTIONS_AUTH_REQUIRED',
    );
    expect(mockPublicRequest.post).not.toHaveBeenCalled();
    await expect(
      AsyncStorage.getItem('@rokn/saved-folder-options/v1:user-a'),
    ).resolves.toBeNull();
  });

  it('rejects a legacy nested folder envelope instead of caching it', async () => {
    mockPublicRequest.get.mockResolvedValueOnce({
      data: {data: {data: [{id: 7, name: 'قديمة'}]}},
    });

    await expect(getSavedFolderOptions()).rejects.toThrow(
      'INVALID_SAVED_FOLDERS_RESPONSE',
    );
  });

  it('does not join a request owned by an earlier session epoch', async () => {
    const resolvers: Array<(value: unknown) => void> = [];
    mockPublicRequest.post.mockImplementation(
      () =>
        new Promise(resolve => {
          resolvers.push(resolve);
        }),
    );

    const first = createSavedFolderOption('للمراجعة');
    await new Promise(resolve => setImmediate(resolve));
    mockAccountBoundary = {epoch: 2, scope: 'user-a'};
    const second = createSavedFolderOption('للمراجعة');
    await new Promise(resolve => setImmediate(resolve));

    expect(mockPublicRequest.post).toHaveBeenCalledTimes(2);
    resolvers.forEach((resolve, index) =>
      resolve({data: {data: {id: index + 7, name: 'للمراجعة'}}}),
    );
    await expect(Promise.allSettled([first, second])).resolves.toEqual([
      expect.objectContaining({status: 'rejected'}),
      expect.objectContaining({status: 'fulfilled'}),
    ]);
  });

  it('keeps the watch-later folder when the selected lesson is unavailable', async () => {
    const hint = '@rokn/watch-later-folder-id/v2:user-a';
    const refused = {
      response: {status: 404, data: {code: 'lesson_unavailable'}},
    };
    await AsyncStorage.setItem(hint, '7');
    mockPublicRequest.post.mockRejectedValueOnce(refused);

    await expect(toggleWatchLater('44', false)).rejects.toBe(refused);
    expect(mockPublicRequest.post).toHaveBeenCalledTimes(1);
    expect(mockPublicRequest.get).not.toHaveBeenCalled();
    await expect(AsyncStorage.getItem(hint)).resolves.toBe('7');
    expect(mockPlayerState.savedFolderLessons).toEqual({});
  });

  it.each([undefined, 'folder_unavailable'])(
    'recreates a deleted watch-later folder once and completes the save (%s)',
    async code => {
      await AsyncStorage.setItem('@rokn/watch-later-folder-id/v2:user-a', '7');
      mockPublicRequest.get.mockResolvedValueOnce({data: {data: []}});
      mockPublicRequest.post
        .mockRejectedValueOnce({response: {status: 404, data: {code}}})
        .mockResolvedValueOnce({
          data: {data: {id: 9, name: 'المشاهدة لاحقًا'}},
        })
        .mockResolvedValueOnce({
          data: {
            data: {is_saved: true, folder_id: 9, lesson_id: 44},
          },
        });

      await expect(toggleWatchLater('44', false)).resolves.toBe(true);
      expect(mockPublicRequest.post).toHaveBeenNthCalledWith(
        3,
        'saved-folders/9/lessons',
        {lesson_id: '44'},
      );
      expect(mockPlayerState.savedFolderLessons).toEqual({'9': ['44']});
    },
  );

  it('does not clear local icons when saved-state reconciliation is malformed', async () => {
    mockPlayerState = {
      savedLessons: ['44'],
      savedFolderLessons: {'7': ['44']},
    };
    mockPublicRequest.get.mockResolvedValueOnce({
      data: {data: {saved_lesson_ids: {data: [44]}}},
    });

    await expect(reconcileServerSavedLessons(['44'])).rejects.toThrow(
      'SAVED_LESSON_STATE_CONTRACT_INVALID',
    );
    expect(mockPlayerState).toEqual({
      savedLessons: ['44'],
      savedFolderLessons: {'7': ['44']},
    });
  });

  it('reads which lists hold one lesson from the lesson-folders endpoint', async () => {
    mockPublicRequest.get.mockResolvedValueOnce({
      data: {
        data: {
          lesson_id: 44,
          is_saved: true,
          folders: [
            {id: 8, name: 'للمراجعة', lessons_count: 2, contains_lesson: true},
            {id: 7, name: 'المشاهدة لاحقًا', lessons_count: 1, contains_lesson: false},
          ],
        },
      },
    });

    await expect(getSavedLessonFolderMembership('44')).resolves.toEqual({
      folders: [
        {id: '8', name: 'للمراجعة', lessonsCount: 2},
        {id: '7', name: 'المشاهدة لاحقًا', lessonsCount: 1},
      ],
      folderIds: ['8'],
      isSaved: true,
    });
    expect(mockPublicRequest.get).toHaveBeenCalledWith(
      'saved-lessons/44/folders',
    );
  });

  it('rejects a lesson-folders answer without membership flags', async () => {
    mockPublicRequest.get.mockResolvedValueOnce({
      data: {data: {lesson_id: 44, is_saved: true, folders: [{id: 8, name: 'x'}]}},
    });

    await expect(getSavedLessonFolderMembership('44')).rejects.toThrow(
      'SAVED_LESSON_FOLDERS_CONTRACT_INVALID',
    );
  });

  it.each([
    [true, ['44']],
    [false, []],
  ] as const)(
    'trusts the server still_saved=%s after leaving one list',
    async (stillSaved, savedLessons) => {
      // The local map only knows this list; the server knows about the others.
      mockPlayerState = {
        savedLessons: ['44'],
        savedFolderLessons: {'7': ['44']},
      };
      mockPublicRequest.delete.mockResolvedValueOnce({
        data: {data: {already_removed: false, still_saved: stillSaved}},
      });

      await expect(removeLessonFromSavedFolder('44', '7')).resolves.toEqual({
        stillSaved,
      });
      expect(mockPublicRequest.delete).toHaveBeenCalledWith(
        'saved-folders/7/lessons/44',
      );
      expect(mockPlayerState).toEqual({savedLessons, savedFolderLessons: {}});
    },
  );
});
