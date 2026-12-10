import React from 'react';
import {Alert} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
import AsyncStorage from '@react-native-async-storage/async-storage';

let mockBoundary = {scope: 'saved-completion-1', epoch: 1};
jest.mock('@react-navigation/native', () => ({
  useFocusEffect: (effect: () => void | (() => void)) => {
    require('react').useEffect(effect, [effect]);
  },
}));
jest.mock('react-redux', () => ({
  useSelector: (selector: (state: unknown) => unknown) =>
    selector({auth: {userData: {id: 1}}}),
}));
jest.mock('../src/constants/api', () => ({
  publicRequest: {get: jest.fn(), post: jest.fn(), delete: jest.fn()},
}));
jest.mock('../src/services/accountStorage', () => ({
  accountScopedStorageKey: async (key: string, boundary = mockBoundary) =>
    `${key}:${boundary.scope}`,
  captureAccountSessionBoundary: async () => ({...mockBoundary}),
  assertAccountSessionBoundary: (boundary: typeof mockBoundary) => {
    if (
      boundary.scope !== mockBoundary.scope ||
      boundary.epoch !== mockBoundary.epoch
    )
      throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
  },
  getCurrentAccountStorageScope: async () => mockBoundary.scope,
  sessionIdentityKey: () => mockBoundary.scope,
}));
jest.mock('../src/services/roknApi', () => ({
  ...jest.requireActual('../src/services/api/savedLessons'),
  hasSession: async () => true,
}));
jest.mock('../src/services/courseLearningApi', () =>
  jest.requireActual(
    '../src/components/VideoPlayer/courseLearning/savedCollections',
  ),
);
jest.mock('../src/services/networkExperience', () => ({
  friendlyNetworkMessage: () => 'تعذّر الاتصال',
}));

import {publicRequest} from '../src/constants/api';
import {useSavedLibrary} from '../src/screens/savedLibrary/useSavedLibrary';
import {useSavedPreview} from '../src/screens/myCorner/useSavedPreview';
import {queryClient} from '../src/services/query/queryClient';
import {withQueryClient} from './helpers/queryClient';
import {
  deleteSavedFolderOption,
  saveLessonToFolder,
  toggleWatchLater,
} from '../src/components/VideoPlayer/courseLearning/savedCollections';

const api = jest.mocked(publicRequest);
const originalSet = jest.mocked(AsyncStorage.setItem).getMockImplementation()!;
const originalGet = jest.mocked(AsyncStorage.getItem).getMockImplementation()!;
const originalRemove = jest
  .mocked(AsyncStorage.removeItem)
  .getMockImplementation()!;
const response = (data: unknown) => ({data: {data}});
const folder = {id: 7, name: 'للمراجعة', lessons_count: 1};
const lesson = {
  id: 11,
  title: 'المقطع',
  duration_seconds: 60,
  course: {id: 9, title: 'الكورس'},
  folder_memberships: [folder],
};
const deferred = <T,>() => {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>(done => {
    resolve = done;
  });
  return {promise, resolve};
};
const flush = async () => {
  for (let index = 0; index < 100; index += 1) await Promise.resolve();
};
const observe = <T,>(operation: Promise<T>) => {
  const result: {settled: boolean; value?: T; error?: unknown} = {
    settled: false,
  };
  const promise = operation.then(
    value => {
      result.settled = true;
      result.value = value;
    },
    error => {
      result.settled = true;
      result.error = error;
    },
  );
  return {result, promise};
};

describe('accepted saved mutations versus native cache completion', () => {
  let library!: ReturnType<typeof useSavedLibrary>;
  let renderer: TestRenderer.ReactTestRenderer | undefined;
  let folderExists: boolean;
  let membershipExists: boolean;
  const Harness = () => {
    library = useSavedLibrary();
    return null;
  };

  beforeEach(async () => {
    jest.clearAllMocks();
    jest.useFakeTimers();
    mockBoundary = {
      scope: `saved-completion-${mockBoundary.epoch + 1}`,
      epoch: mockBoundary.epoch + 1,
    };
    jest.mocked(AsyncStorage.setItem).mockImplementation(originalSet);
    jest.mocked(AsyncStorage.getItem).mockImplementation(originalGet);
    jest.mocked(AsyncStorage.removeItem).mockImplementation(originalRemove);
    await AsyncStorage.clear();
    folderExists = true;
    membershipExists = true;
    api.get.mockImplementation(async (url: string) => {
      if (url === 'saved-folders')
        return response(folderExists ? [folder] : []);
      return response({
        ...(url.startsWith('saved-folders/') ? {folder} : {}),
        lessons: membershipExists && folderExists ? [lesson] : [],
        pagination: {
          current_page: 1,
          last_page: 1,
          total: membershipExists && folderExists ? 1 : 0,
        },
      });
    });
    api.delete.mockImplementation(async (url: string) => {
      if (url === 'saved-folders/7') folderExists = false;
      else membershipExists = false;
      return response(null);
    });
    api.post.mockResolvedValue(
      response({is_saved: true, folder_id: 7, lesson_id: 11}),
    );
    await AsyncStorage.setItem(
      `@rokn/course-player/v3:${mockBoundary.scope}`,
      JSON.stringify({savedLessons: ['11'], savedFolderLessons: {'7': ['11']}}),
    );
    jest.spyOn(Alert, 'alert').mockImplementation(() => undefined);
    queryClient.clear();
    await act(async () => {
      renderer = TestRenderer.create(withQueryClient(<Harness />, queryClient));
      await flush();
      await jest.advanceTimersByTimeAsync(50);
    });
    expect(library.saved).toHaveLength(1);
  });

  afterEach(async () => {
    await act(async () => renderer?.unmount());
    renderer = undefined;
    queryClient.clear();
    jest.mocked(AsyncStorage.setItem).mockImplementation(originalSet);
    jest.mocked(AsyncStorage.getItem).mockImplementation(originalGet);
    jest.mocked(AsyncStorage.removeItem).mockImplementation(originalRemove);
    jest.useRealTimers();
    jest.restoreAllMocks();
  });

  it.each(['membership', 'folder'])(
    'does not send a queued %s deletion after the learner signs back in',
    async operation => {
      if (operation === 'folder') {
        await act(async () => {
          library.selectFolder('7');
          await flush();
          await jest.advanceTimersByTimeAsync(50);
        });
      }
      const paused = deferred<void>();
      const cancelReads = jest
        .spyOn(queryClient, 'cancelQueries')
        .mockImplementation(() => paused.promise);
      try {
        await act(async () => {
          if (operation === 'membership') {
            void library.removeSaved(library.saved[0]);
          } else {
            library.deleteActiveFolder();
            const buttons = jest.mocked(Alert.alert).mock.calls.at(-1)?.[2];
            buttons?.find(button => button.text === 'حذف')?.onPress?.();
          }
          await flush();
        });
        expect(cancelReads).toHaveBeenCalledTimes(2);
        expect(api.delete).not.toHaveBeenCalled();

        mockBoundary = {...mockBoundary, epoch: mockBoundary.epoch + 1};
        await act(async () => {
          paused.resolve();
          await flush();
          await jest.advanceTimersByTimeAsync(50);
        });
        expect(api.delete).not.toHaveBeenCalled();
        expect(library.visibleSaved.map(row => row.id)).toEqual(['11']);
        expect(library.folderError).toBe('');
        expect(library.actionError).toBe('');
      } finally {
        paused.resolve();
        cancelReads.mockRestore();
      }
    },
  );

  it('discards a folder confirmation left open by the previous learner', async () => {
    await act(async () => {
      library.selectFolder('7');
      await flush();
      await jest.advanceTimersByTimeAsync(50);
    });
    act(() => library.deleteActiveFolder());
    const buttons = jest.mocked(Alert.alert).mock.calls.at(-1)?.[2];
    const confirm = buttons?.find(button => button.text === 'حذف')?.onPress;
    expect(confirm).toBeDefined();

    await act(async () => {
      mockBoundary = {
        scope: 'saved-completion-replacement',
        epoch: mockBoundary.epoch + 1,
      };
      renderer?.update(withQueryClient(<Harness />, queryClient));
      await flush();
      await jest.advanceTimersByTimeAsync(50);
    });

    await act(async () => {
      confirm?.();
      await flush();
      await jest.advanceTimersByTimeAsync(50);
    });
    expect(api.delete).not.toHaveBeenCalled();
    expect(library.activeFolderId).toBe('all');
  });

  it('does not create a list in a replacement account from an older My Corner card', async () => {
    let preview!: ReturnType<typeof useSavedPreview>;
    const Preview = () => {
      preview = useSavedPreview(mockBoundary.scope, true);
      return null;
    };
    let previewRenderer!: TestRenderer.ReactTestRenderer;
    await act(async () => {
      previewRenderer = TestRenderer.create(
        withQueryClient(<Preview />, queryClient),
      );
      await flush();
      await jest.advanceTimersByTimeAsync(50);
    });
    try {
      expect(preview.collections.map(collection => collection.id)).toContain('7');
      const oldCreate = preview.create;
      mockBoundary = {
        scope: 'saved-completion-replacement',
        epoch: mockBoundary.epoch + 1,
      };
      await act(async () => {
        await oldCreate('اسم اختاره صاحب الحساب الأول').catch(() => undefined);
      });
      expect(api.post).not.toHaveBeenCalled();
    } finally {
      await act(async () => previewRenderer.unmount());
    }
  });

  it('reads the new session lists when an earlier optimistic deletion loses its owner', async () => {
    const responseGate = deferred<ReturnType<typeof response>>();
    api.delete.mockReturnValueOnce(
      responseGate.promise as ReturnType<typeof api.delete>,
    );
    await act(async () => {
      library.selectFolder('7');
      await flush();
      await jest.advanceTimersByTimeAsync(50);
    });
    await act(async () => {
      library.deleteActiveFolder();
      const buttons = jest.mocked(Alert.alert).mock.calls.at(-1)?.[2];
      buttons?.find(button => button.text === 'حذف')?.onPress?.();
      await flush();
      await jest.advanceTimersByTimeAsync(50);
    });
    expect(api.delete).toHaveBeenCalledWith('saved-folders/7');
    expect(library.folderOptions.map(option => option.id)).not.toContain('7');

    mockBoundary = {...mockBoundary, epoch: mockBoundary.epoch + 1};
    await act(async () => {
      responseGate.resolve(response(null));
      await flush();
      await jest.advanceTimersByTimeAsync(50);
    });
    expect(library.folderOptions.map(option => option.id)).toContain('7');
    expect(library.folderError).toBe('');
  });

  it.each(['membership', 'folder'])(
    'finishes a confirmed %s deletion while the folder-index write remains stalled',
    async operation => {
      if (operation === 'folder') {
        await act(async () => {
          library.selectFolder('7');
          await flush();
          await jest.advanceTimersByTimeAsync(50);
        });
      }
      const indexKey = `@rokn/saved-folder-options/v1:${mockBoundary.scope}`;
      const gate = deferred<void>();
      let nativeStarted = false;
      jest
        .mocked(AsyncStorage.setItem)
        .mockImplementation(async (key, value) => {
          if (key === indexKey) {
            nativeStarted = true;
            await gate.promise;
          }
          return originalSet(key, value);
        });
      let completion: Promise<void> | undefined;
      try {
        await act(async () => {
          if (operation === 'membership') {
            completion = library.removeSaved(library.saved[0]);
          } else {
            library.deleteActiveFolder();
            const buttons = jest.mocked(Alert.alert).mock.calls.at(-1)?.[2];
            buttons?.find(button => button.text === 'حذف')?.onPress?.();
          }
          await flush();
        });
        expect(api.delete).toHaveBeenCalledTimes(1);
        expect(nativeStarted).toBe(true);
        await act(async () => {
          await jest.advanceTimersByTimeAsync(2000);
        });
        expect({
          removing: library.removingSaved.size,
          deletingFolder: library.deletingFolder,
        }).toEqual({removing: 0, deletingFolder: false});
        expect(library.actionError).toBe('');
        expect(library.folderError).toBe('');
        expect(library.saved).toEqual([]);
        const player = JSON.parse(
          (await AsyncStorage.getItem(
            `@rokn/course-player/v3:${mockBoundary.scope}`,
          )) || '{}',
        );
        expect(player.savedLessons).toEqual([]);
        if (operation === 'folder') {
          expect(library.activeFolderId).toBe('all');
          expect(library.folderOptions).toEqual([]);
        }
      } finally {
        await act(async () => {
          gate.resolve();
          await completion;
          await flush();
        });
      }
    },
  );

  it.each(['save', 'unsave'])(
    'settles a confirmed %s without letting its late player write overtake the next action',
    async operation => {
      const playerKey = `@rokn/course-player/v3:${mockBoundary.scope}`;
      const gate = deferred<void>();
      let writeCount = 0;
      jest
        .mocked(AsyncStorage.setItem)
        .mockImplementation(async (key, value) => {
          if (key === playerKey) {
            writeCount += 1;
            if (writeCount === 1) await gate.promise;
          }
          return originalSet(key, value);
        });
      const pending = observe(
        operation === 'save'
          ? saveLessonToFolder('11', {id: '7', name: folder.name})
          : toggleWatchLater('11', true),
      );
      try {
        await flush();
        expect(writeCount).toBe(1);
        await jest.advanceTimersByTimeAsync(2000);
        expect(pending.result).toEqual({
          settled: true,
          value: operation === 'save',
        });
        expect(
          operation === 'save' ? api.post : api.delete,
        ).toHaveBeenCalledTimes(1);
        const next = observe(
          operation === 'save'
            ? toggleWatchLater('11', true)
            : saveLessonToFolder('11', {id: '7', name: folder.name}),
        );
        await flush();
        await jest.advanceTimersByTimeAsync(2000);
        expect(next.result).toEqual({
          settled: true,
          value: operation !== 'save',
        });
        expect(writeCount).toBe(1);
        gate.resolve();
        await next.promise;
        await flush();
        expect(writeCount).toBe(2);
        const player = JSON.parse(
          (await AsyncStorage.getItem(playerKey)) || '{}',
        );
        expect(player.savedLessons).toEqual(operation === 'save' ? [] : ['11']);
      } finally {
        gate.resolve();
        await pending.promise;
        await flush();
      }
    },
  );

  it('cancels an older list read when a deletion is confirmed and reads the list again', async () => {
    const oldRead = deferred<ReturnType<typeof response>>();
    const normalRead = api.get.getMockImplementation()!;
    const lessonReads = jest.fn();
    api.get.mockImplementation((...args) => {
      if (args[0] === 'saved-lessons') {
        lessonReads();
        if (lessonReads.mock.calls.length === 1) return oldRead.promise;
      }
      return normalRead(...args);
    });
    await act(async () => {
      library.retry();
      await flush();
      await jest.advanceTimersByTimeAsync(50);
    });
    expect(library.loading).toBe(true);
    expect(lessonReads).toHaveBeenCalledTimes(1);
    let completion!: Promise<void>;
    try {
      await act(async () => {
        completion = library.removeSaved(library.saved[0]);
        await flush();
        await jest.advanceTimersByTimeAsync(2000);
      });
      expect(library.removingSaved.size).toBe(0);
      expect(api.delete).toHaveBeenCalledTimes(1);
      // The confirmed write marked the lists stale: the mounted library read
      // the server's answer again instead of waiting on the older GET.
      expect(lessonReads.mock.calls.length).toBeGreaterThan(1);
      expect(library.saved).toEqual([]);
      await act(async () => {
        oldRead.resolve(
          response({
            lessons: [lesson],
            pagination: {current_page: 1, last_page: 1, total: 1},
          }),
        );
        await flush();
      });
      expect(library.saved).toEqual([]);
    } finally {
      oldRead.resolve(
        response({
          lessons: [],
          pagination: {current_page: 1, last_page: 1, total: 0},
        }),
      );
      await completion;
      await flush();
    }
  });

  it('retains the row and count when DELETE fails before acknowledgement', async () => {
    api.delete.mockRejectedValueOnce(new Error('NETWORK_ERROR'));
    const writesBefore = jest.mocked(AsyncStorage.setItem).mock.calls.length;
    await act(async () => {
      await library.removeSaved(library.saved[0]);
    });
    expect(library.saved.map(value => value.id)).toEqual(['11']);
    expect(library.folderCounts.get('7')).toBe(1);
    expect(library.removingSaved.size).toBe(0);
    expect(library.actionError).not.toBe('');
    expect(jest.mocked(AsyncStorage.setItem).mock.calls.length).toBe(
      writesBefore,
    );
  });

  it('rejects the original account after an ACK while the player repair is still pending', async () => {
    const originalOwner = {...mockBoundary};
    const gate = deferred<void>();
    jest.mocked(AsyncStorage.setItem).mockImplementation(async (key, value) => {
      if (key === `@rokn/course-player/v3:${originalOwner.scope}`)
        await gate.promise;
      return originalSet(key, value);
    });
    const pending = observe(
      saveLessonToFolder('11', {id: '7', name: folder.name}),
    );
    try {
      await flush();
      expect(api.post).toHaveBeenCalledTimes(1);
      mockBoundary = {...originalOwner, epoch: originalOwner.epoch + 1};
      await jest.advanceTimersByTimeAsync(2000);
      expect(pending.result.settled).toBe(true);
      expect(pending.result.error).toEqual(
        new Error('ACCOUNT_CHANGED_DURING_REQUEST'),
      );
      expect(pending.result.value).toBeUndefined();
    } finally {
      gate.resolve();
      await pending.promise;
      await flush();
    }
  });

  it.each(['read', 'remove'])(
    'keeps a newly created watch-later hint when the prior folder cleanup %s finishes late',
    async phase => {
      const hintKey = `@rokn/watch-later-folder-id/v2:${mockBoundary.scope}`;
      await AsyncStorage.setItem(hintKey, '7');
      const gate = deferred<void>();
      let blocked = false;
      if (phase === 'read') {
        jest.mocked(AsyncStorage.getItem).mockImplementation(async key => {
          const value = await originalGet(key);
          if (key === hintKey && !blocked) {
            blocked = true;
            await gate.promise;
          }
          return value;
        });
      } else {
        jest.mocked(AsyncStorage.removeItem).mockImplementation(async key => {
          if (key === hintKey && !blocked) {
            blocked = true;
            await gate.promise;
          }
          return originalRemove(key);
        });
      }
      let newFolderCreated = false;
      api.get.mockImplementation(async () =>
        response(newFolderCreated ? [{id: 8, name: 'المشاهدة لاحقًا'}] : []),
      );
      api.post.mockImplementation(async (url: string) => {
        if (url === 'saved-folders/7/lessons') throw {response: {status: 404}};
        if (url === 'saved-folders') {
          newFolderCreated = true;
          return response({id: 8, name: 'المشاهدة لاحقًا'});
        }
        return response({is_saved: true, folder_id: 8, lesson_id: 11});
      });
      const deleting = observe(deleteSavedFolderOption('7'));
      let saving: ReturnType<typeof observe<boolean>> | undefined;
      try {
        await flush();
        expect(blocked).toBe(true);
        await jest.advanceTimersByTimeAsync(1000);
        expect(deleting.result).toEqual({settled: true, value: undefined});
        saving = observe(toggleWatchLater('11', false));
        await flush();
        await jest.advanceTimersByTimeAsync(3000);
        expect(saving.result).toEqual({settled: true, value: true});
        expect(api.post).toHaveBeenCalledWith('saved-folders/8/lessons', {
          lesson_id: '11',
        });
        const requestsBeforeCleanup = api.post.mock.calls.length;
        gate.resolve();
        await deleting.promise;
        await saving.promise;
        await flush();
        expect(await AsyncStorage.getItem(hintKey)).toBe('8');
        expect(api.delete).toHaveBeenCalledTimes(1);
        expect(api.post).toHaveBeenCalledTimes(requestsBeforeCleanup);
      } finally {
        gate.resolve();
        await deleting.promise;
        await saving?.promise;
        await flush();
      }
    },
  );

  it('keeps another account independent from a stalled watch-later hint cleanup', async () => {
    const oldOwner = {...mockBoundary};
    const oldKey = `@rokn/watch-later-folder-id/v2:${oldOwner.scope}`;
    await AsyncStorage.setItem(oldKey, '7');
    const gate = deferred<void>();
    jest.mocked(AsyncStorage.getItem).mockImplementation(async key => {
      const value = await originalGet(key);
      if (key === oldKey) await gate.promise;
      return value;
    });
    const deleting = observe(deleteSavedFolderOption('7'));
    let saving: ReturnType<typeof observe<boolean>> | undefined;
    try {
      await flush();
      await jest.advanceTimersByTimeAsync(1000);
      expect(deleting.result.settled).toBe(true);
      mockBoundary = {
        scope: `${oldOwner.scope}-other`,
        epoch: oldOwner.epoch + 1,
      };
      api.get.mockResolvedValue(response([{id: 8, name: 'المشاهدة لاحقًا'}]));
      api.post.mockResolvedValue(
        response({is_saved: true, folder_id: 8, lesson_id: 11}),
      );
      saving = observe(toggleWatchLater('11', false));
      await flush();
      expect(saving.result).toEqual({settled: true, value: true});
      gate.resolve();
      await deleting.promise;
      await saving.promise;
      await flush();
      expect(
        await AsyncStorage.getItem(
          `@rokn/watch-later-folder-id/v2:${mockBoundary.scope}`,
        ),
      ).toBe('8');
      expect(await AsyncStorage.getItem(oldKey)).toBe('7');
    } finally {
      gate.resolve();
      await deleting.promise;
      await saving?.promise;
      await flush();
    }
  });
});
