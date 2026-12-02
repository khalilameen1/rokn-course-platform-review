import {withQueryClient} from './helpers/queryClient';
import React from 'react';
import {Alert} from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import TestRenderer, {act} from 'react-test-renderer';

const mockPicker = jest.fn();
const mockUploadAccess = jest.fn(async () => undefined);
const mockCacheFile = jest.fn();
const mockCreate = jest.fn();
const mockStage = jest.fn();
const mockUpload = jest.fn();
const mockFinalize = jest.fn();
const mockRemoveFile = jest.fn(
  async (..._args: unknown[]): Promise<void> => undefined,
);
let mockBoundary = {epoch: 1, scope: 'portfolio-picker-owner'};
const mockCaptureBoundary = jest.fn(async () => mockBoundary);
let mockUuid = 0;

jest.mock('../src/services/accountStorage', () => ({
  ...jest.requireActual('../src/services/accountStorage'),
  assertAccountSessionBoundary: (boundary: typeof mockBoundary) => {
    if (boundary !== mockBoundary)
      throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
  },
  accountScopedStorageKey: async (key: string, boundary: typeof mockBoundary) =>
    `${key}:${boundary.scope}`,
}));
jest.mock('../src/services/learnerDraftFiles', () => ({
  learnerDraftFileIsReadable: async () => true,
  retainLearnerDraftFiles: async () => undefined,
  removeLearnerDraftFile: (...args: unknown[]) => mockRemoveFile(...args),
  cacheLearnerDraftFile: (...args: unknown[]) => mockCacheFile(...args),
}));
jest.mock('../src/utils/secureRandom', () => ({
  secureRandomUuid: () =>
    `22222222-2222-4222-8222-${String(++mockUuid).padStart(12, '0')}`,
}));
jest.mock('react-native-image-picker', () => ({
  launchImageLibrary: (...args: unknown[]) => mockPicker(...args),
}));
jest.mock('react-native-video', () => 'Video');
jest.mock('react-native-linear-gradient', () => 'LinearGradient');
jest.mock('@react-navigation/native', () => {
  // Native re-exports these core primitives. Keep the real root ref rather
  // than replacing the upload-session import graph with a fake controller.
  const core = jest.requireActual('@react-navigation/core');
  return {
    CommonActions: core.CommonActions,
    createNavigationContainerRef: core.createNavigationContainerRef,
    useNavigation: () => ({}),
  };
});
jest.mock('react-native-safe-area-context', () => ({
  useSafeAreaInsets: () => ({top: 0, bottom: 0, left: 0, right: 0}),
}));
jest.mock('../src/hooks/useReducedMotion', () => ({
  useReducedMotion: () => true,
}));
jest.mock('../src/services/roknApi', () => ({
  assertPortfolioUploadAccess: () => mockUploadAccess(),
  getEligibleProjectPage: async () => ({items: [], nextPage: null}),
  createPortfolioItem: (...args: unknown[]) => mockCreate(...args),
}));
jest.mock('../src/services/portfolioMediaUpload', () => ({
  stagePortfolioMediaFiles: (...args: unknown[]) => mockStage(...args),
  uploadPortfolioMediaFiles: (...args: unknown[]) => mockUpload(...args),
}));

import {usePortfolioCreateFlow} from '../src/screens/Profile/gallery/usePortfolioCreateFlow';
import {PortfolioGalleryView} from '../src/screens/Profile/gallery/PortfolioGalleryView';
import type {PortfolioGalleryController} from '../src/screens/Profile/gallery/usePortfolioGalleryController';
import Button from '../src/components/touchables/Button';
import {writePortfolioEditorDraft} from '../src/services/portfolioDraft';

const previousMedia = {uri: 'file:///draft/old.jpg', type: 'image/jpeg'};
const selectedMedia = {uri: 'file:///draft/new.jpg', type: 'image/jpeg'};
const sourceProject = {
  projectId: '32',
  courseId: '3',
  title: 'مشروع الكورس',
  summary: 'متطلبات المشروع',
  courseName: 'الكورس',
};
const deferred = <T,>() => {
  let resolve!: (value: T) => void;
  let reject!: (error: Error) => void;
  const promise = new Promise<T>((done, fail) => {
    resolve = done;
    reject = fail;
  });
  return {promise, resolve, reject};
};
const flush = async () => {
  for (let index = 0; index < 40; index += 1) await Promise.resolve();
};
const captureBoundary = () => mockCaptureBoundary();

describe('portfolio picker versus create submission', () => {
  let flow!: ReturnType<typeof usePortfolioCreateFlow>;
  let renderer: TestRenderer.ReactTestRenderer | undefined;
  const mountedRef = {current: true};
  const busyRef = {current: false};
  const Harness = () => {
    flow = usePortfolioCreateFlow({
      appActive: true,
      busyRef,
      mountedRef,
      captureBoundary,
      cancelLibraryLoad: jest.fn(),
      finalizeAfterUpload: mockFinalize,
      isDetailBusy: () => false,
      onMediaUploaded: jest.fn(),
      reconcileProject: jest.fn(),
      serverSession: true,
      setLibraryProjects: jest.fn(),
    });
    return (
      <PortfolioGalleryView
        controller={
          {
            ...flow,
            serverSession: true,
            projects: [],
            loading: false,
            selected: null,
          } as unknown as PortfolioGalleryController
        }
      />
    );
  };
  const addButton = () =>
    renderer!.root
      .findAllByType(Button)
      .find(node => node.props.title === 'إضافة للبورتفوليو')!;

  beforeEach(async () => {
    jest.useFakeTimers();
    jest.clearAllMocks();
    mockUploadAccess.mockReset().mockResolvedValue(undefined);
    mockBoundary = {...mockBoundary, epoch: mockBoundary.epoch + 1};
    mockCaptureBoundary
      .mockReset()
      .mockImplementation(async () => mockBoundary);
    mountedRef.current = true;
    busyRef.current = false;
    await AsyncStorage.clear();
    await writePortfolioEditorDraft(
      {
        clientRequestId: '11111111-1111-4111-8111-111111111111',
        title: 'مشروعي',
        summary: 'وصف المشروع',
        media: [previousMedia],
        updatedAt: Date.now(),
      },
      mockBoundary,
    );
    mockPicker.mockResolvedValue({
      assets: [{uri: 'file:///picker/new.jpg', type: 'image/jpeg'}],
    });
    mockCacheFile.mockResolvedValue(selectedMedia);
    mockRemoveFile.mockReset().mockResolvedValue(undefined);
    mockCreate.mockResolvedValue({
      id: '71',
      title: 'مشروعي',
      summary: '',
      tools: [],
      media: [],
      publicationState: 'uploading',
    });
    mockStage.mockResolvedValue([]);
    mockUpload.mockResolvedValue({discardedFiles: 0, interrupted: false});
    mockFinalize.mockResolvedValue('published');
    jest.spyOn(Alert, 'alert').mockImplementation(() => undefined);
    await act(async () => {
      renderer = TestRenderer.create(withQueryClient(<Harness />));
      await flush();
    });
    await act(async () => {
      flow.openAddProject();
      await flush();
    });
    expect(flow.draftMediaAssets).toEqual([previousMedia]);
  });

  afterEach(async () => {
    mountedRef.current = false;
    await act(async () => renderer?.unmount());
    renderer = undefined;
    jest.useRealTimers();
    jest.restoreAllMocks();
  });

  it('opens the local picker using the access already checked for this editor', async () => {
    expect(mockUploadAccess).toHaveBeenCalledTimes(1);
    mockUploadAccess.mockRejectedValue(new Error('offline'));
    await act(async () => {await flow.pickDraftMedia();});
    expect(mockPicker).toHaveBeenCalledTimes(1);
    expect(mockUploadAccess).toHaveBeenCalledTimes(1);
  });

  it('blocks a new form and the native picker when the subscription excludes certificates', async () => {
    const denied = {
      status: 403,
      data: {
        code: 'PORTFOLIO_CERTIFICATE_SUBSCRIPTION_REQUIRED',
        message: 'إضافة أعمال للبورتفوليو متاحة مع اشتراك يشمل شهادة',
      },
    };
    mockUploadAccess.mockRejectedValue(denied);
    await act(async () => {
      flow.closeAddProject();
      flow.openAddProject();
      await flush();
    });
    expect(flow.adding).toBe(false);
    await act(async () => {
      await flow.pickDraftMedia();
    });
    expect(mockPicker).not.toHaveBeenCalled();
    expect(mockCacheFile).not.toHaveBeenCalled();
    expect(Alert.alert).toHaveBeenLastCalledWith(
      'لإضافة أعمالك',
      'اشترك في كورس باشتراك يشمل شهادة',
      expect.any(Array),
    );
  });

  it('cannot submit while an additional selection is being copied and retains the earlier files', async () => {
    const copy = deferred<typeof selectedMedia>();
    mockCacheFile.mockReturnValueOnce(copy.promise);
    let picking!: Promise<void>;
    try {
      await act(async () => {
        picking = flow.pickDraftMedia();
        await flush();
      });
      expect(mockCacheFile).toHaveBeenCalledTimes(1);
      await act(async () => {
        await flow.addProject();
        await flush();
      });
      expect(mockCreate).not.toHaveBeenCalled();
      expect(addButton().props.disable).toBe(true);
      const picker = renderer!.root.findByProps({
        accessibilityLabel: 'اختيار صور وفيديوهات المشروع',
      });
      expect(picker.props.disabled).toBe(true);
      expect(picker.props.accessibilityState).toEqual({
        busy: true,
        disabled: true,
      });
      await act(async () => {
        await flow.pickDraftMedia();
      });
      expect(mockPicker).toHaveBeenCalledTimes(1);
      await act(async () => {
        copy.resolve(selectedMedia);
        await picking;
      });
      expect(flow.draftMediaAssets).toEqual([previousMedia, selectedMedia]);
      expect(addButton().props.disable).toBe(false);
      await act(async () => {
        await flow.addProject();
      });
      expect(mockCreate).toHaveBeenCalledTimes(1);
      expect(mockStage).toHaveBeenCalledWith(
        expect.objectContaining({sources: [previousMedia, selectedMedia]}),
      );
    } finally {
      await act(async () => {
        copy.resolve(selectedMedia);
        await picking;
      });
    }
  });

  it('does not combine an outstanding image choice with a different source project', async () => {
    const copy = deferred<typeof selectedMedia>();
    mockCacheFile.mockReturnValueOnce(copy.promise);
    let picking!: Promise<void>;
    try {
      await act(async () => {
        picking = flow.pickDraftMedia();
        await flush();
        flow.chooseSourceProject(sourceProject);
      });
      expect(flow.selectedSourceProject).toBeNull();
      expect(flow.draftTitle).toBe('مشروعي');
      await act(async () => {
        copy.resolve(selectedMedia);
        await picking;
      });
      await act(async () => flow.chooseSourceProject(sourceProject));
      expect(flow.selectedSourceProject).toEqual(sourceProject);
      expect(flow.draftMediaAssets).toEqual([]);
      await act(async () => flow.clearSelectedSourceProject());
      expect(flow.selectedSourceProject).toBeNull();
    } finally {
      await act(async () => {
        copy.resolve(selectedMedia);
        await picking;
      });
    }
  });

  it('locks submit synchronously even before the native picker resolves or the next render', async () => {
    const picker = deferred<{didCancel: boolean}>();
    mockPicker.mockReturnValueOnce(picker.promise);
    let picking!: Promise<void>;
    await act(async () => {
      picking = flow.pickDraftMedia();
      await flow.addProject();
      await flush();
    });
    expect(mockCreate).not.toHaveBeenCalled();
    expect(flow.pickingMedia).toBe(true);
    await act(async () => {
      picker.resolve({didCancel: true});
      await picking;
    });
    expect(flow.pickingMedia).toBe(false);
    expect(flow.draftMediaAssets).toEqual([previousMedia]);
    expect(addButton().props.disable).toBe(false);
  });

  it.each(['close', 'unmount', 'owner'])(
    'never opens the native picker when %s retires a pending boundary capture',
    async retirement => {
      const capturedOwner = mockBoundary;
      const capture = deferred<typeof mockBoundary>();
      mockCaptureBoundary.mockReturnValueOnce(capture.promise);
      let picking!: Promise<void>;
      await act(async () => {
        picking = flow.pickDraftMedia();
        await flush();
      });
      expect(mockPicker).not.toHaveBeenCalled();
      await act(async () => {
        if (retirement === 'close') flow.closeAddProject();
        else if (retirement === 'owner') {
          // Capture may have completed before the awaiting hook continues.
          // The current session still owns whether native UI may open now.
          capture.resolve(capturedOwner);
          mockBoundary = {
            epoch: mockBoundary.epoch + 1,
            scope: 'other-portfolio-owner',
          };
        } else {
          mountedRef.current = false;
          renderer!.unmount();
          renderer = undefined;
        }
        capture.resolve(capturedOwner);
        await picking;
      });
      expect(mockPicker).not.toHaveBeenCalled();
      expect(mockCacheFile).not.toHaveBeenCalled();
      expect(mockCreate).not.toHaveBeenCalled();
      expect(flow.draftMediaAssets).toEqual([previousMedia]);
      expect(Alert.alert).not.toHaveBeenCalled();
      if (retirement === 'close') {
        expect(flow.pickingMedia).toBe(false);
        await act(async () => {
          flow.openAddProject();
          await flush();
        });
        await act(async () => {
          await flow.pickDraftMedia();
        });
        expect(mockPicker).toHaveBeenCalledTimes(1);
        expect(flow.draftMediaAssets).toEqual([previousMedia, selectedMedia]);
      }
    },
  );

  it.each(['native', 'copy'])(
    'keeps the original selection and allows retry after %s failure',
    async failure => {
      if (failure === 'native')
        mockPicker.mockResolvedValueOnce({errorCode: 'permission'});
      else mockCacheFile.mockRejectedValueOnce(new Error('STORAGE_FULL'));
      await act(async () => {
        await flow.pickDraftMedia();
      });
      expect(flow.pickingMedia).toBe(false);
      expect(flow.draftMediaAssets).toEqual([previousMedia]);
      expect(mockCreate).not.toHaveBeenCalled();
      expect(addButton().props.disable).toBe(false);
      await act(async () => {
        await flow.pickDraftMedia();
      });
      expect(flow.draftMediaAssets).toEqual([previousMedia, selectedMedia]);
      expect(mockPicker).toHaveBeenCalledTimes(2);
    },
  );

  it.each(['close', 'owner', 'unmount'])(
    'does not apply delayed files after %s retires their destination',
    async retirement => {
      const copy = deferred<typeof selectedMedia>();
      mockCacheFile.mockReturnValueOnce(copy.promise);
      let picking!: Promise<void>;
      await act(async () => {
        picking = flow.pickDraftMedia();
        await flush();
      });
      await act(async () => {
        if (retirement === 'close') {
          flow.closeAddProject();
          flow.openAddProject();
        } else if (retirement === 'owner') {
          mockBoundary = {...mockBoundary, epoch: mockBoundary.epoch + 1};
        } else {
          mountedRef.current = false;
          renderer!.unmount();
          renderer = undefined;
        }
        await flush();
      });
      await act(async () => {
        copy.resolve(selectedMedia);
        await picking;
      });
      expect(flow.draftMediaAssets).toEqual([previousMedia]);
      expect(mockRemoveFile.mock.calls.map(([file]) => file)).toContainEqual(
        selectedMedia,
      );
      expect(mockCreate).not.toHaveBeenCalled();
      expect(Alert.alert).not.toHaveBeenCalled();
      if (retirement === 'close') {
        expect(flow.pickingMedia).toBe(false);
        await act(async () => {
          await flow.pickDraftMedia();
        });
        expect(flow.draftMediaAssets).toEqual([previousMedia, selectedMedia]);
      }
    },
  );

  it('does not lock a new picker behind retirement of a removed draft file', async () => {
    const cleanup = deferred<void>();
    mockRemoveFile.mockReturnValueOnce(cleanup.promise);
    let first!: Promise<void>;
    const secondCopy = deferred<typeof selectedMedia>();
    let second!: Promise<void>;
    try {
      await act(async () => {
        first = flow.pickDraftMedia();
        await flush();
      });
      expect(flow.draftMediaAssets).toEqual([previousMedia, selectedMedia]);
      await act(async () => {
        flow.removeDraftMedia(previousMedia);
        jest.advanceTimersByTime(250);
        await flush();
      });
      expect(flow.draftMediaAssets).toEqual([selectedMedia]);
      expect(flow.pickingMedia).toBe(false);
      expect(addButton().props.disable).toBe(false);
      mockCacheFile.mockReturnValueOnce(secondCopy.promise);
      await act(async () => {
        second = flow.pickDraftMedia();
        await flush();
      });
      expect(flow.pickingMedia).toBe(true);
      await act(async () => {
        cleanup.resolve();
        await first;
      });
      expect(flow.pickingMedia).toBe(true);
      expect(addButton().props.disable).toBe(true);
    } finally {
      await act(async () => {
        cleanup.resolve();
        secondCopy.resolve({...selectedMedia, uri: 'file:///draft/second.jpg'});
        await first;
        await second;
      });
    }
    expect(flow.pickingMedia).toBe(false);
  });

  it('renders each selected file and removes one by its URI without publishing', async () => {
    await act(async () => {
      await flow.pickDraftMedia();
    });
    expect(flow.draftMediaAssets).toEqual([previousMedia, selectedMedia]);
    const removes = renderer!.root.findAll(
      node =>
        String(node.props.accessibilityLabel || '').startsWith('إزالة ') &&
        typeof node.props.onPress === 'function',
    );
    expect(removes).toHaveLength(2);
    await act(async () => removes[1].props.onPress());
    expect(flow.draftMediaAssets).toEqual([previousMedia]);
    expect(mockCreate).not.toHaveBeenCalled();
    expect(mockUpload).not.toHaveBeenCalled();
  });

  it('blocks file removal while the picker owns the draft', async () => {
    const picker = deferred<{didCancel: boolean}>();
    mockPicker.mockReturnValueOnce(picker.promise);
    let picking!: Promise<void>;
    await act(async () => {
      picking = flow.pickDraftMedia();
      await flush();
      flow.removeDraftMedia(previousMedia);
    });
    expect(flow.draftMediaAssets).toEqual([previousMedia]);
    const remove = renderer!.root.findAll(
      node =>
        String(node.props.accessibilityLabel || '').startsWith('إزالة ') &&
        typeof node.props.onPress === 'function',
    )[0];
    expect(remove.props.disabled).toBe(true);
    await act(async () => {
      picker.resolve({didCancel: true});
      await picking;
    });
    expect(flow.draftMediaAssets).toEqual([previousMedia]);
  });

  it('caps appended files at twelve and never opens an unlimited picker when full', async () => {
    const next = Array.from({length: 15}, (_, index) => ({
      uri: `file:///picker/${index}.jpg`,
      type: 'image/jpeg',
    }));
    mockPicker.mockResolvedValueOnce({assets: next});
    mockCacheFile.mockImplementation(async (_kind, asset) => asset);
    await act(async () => {
      await flow.pickDraftMedia();
    });
    expect(mockPicker).toHaveBeenLastCalledWith(
      expect.objectContaining({selectionLimit: 11}),
    );
    expect(flow.draftMediaAssets).toHaveLength(12);
    expect(flow.draftMediaAssets[0]).toEqual(previousMedia);
    expect(mockCacheFile).toHaveBeenCalledTimes(11);
    await act(async () => {
      await flow.pickDraftMedia();
    });
    expect(mockPicker).toHaveBeenCalledTimes(1);
    expect(
      renderer!.root.findByProps({
        accessibilityLabel: 'اختيار صور وفيديوهات المشروع',
      }).props.disabled,
    ).toBe(true);
    await act(async () => flow.removeDraftMedia(flow.draftMediaAssets[5]));
    expect(flow.draftMediaAssets).toHaveLength(11);
    expect(flow.draftMediaAssets[0]).toEqual(previousMedia);
    expect(flow.draftCover).toEqual({uri: previousMedia.uri});
    expect(mockCreate).not.toHaveBeenCalled();
  });

  it('removes the cover and derives the next cover from remaining images', async () => {
    await act(async () => {
      await flow.pickDraftMedia();
    });
    await act(async () => flow.removeDraftMedia(previousMedia));
    expect(flow.draftMediaAssets).toEqual([selectedMedia]);
    expect(flow.draftCover).toEqual({uri: selectedMedia.uri});
    await act(async () => flow.removeDraftMedia(selectedMedia));
    expect(flow.draftMediaAssets).toEqual([]);
    expect(flow.draftCover).toBeNull();
    expect(addButton().props.disable).toBe(true);
  });

  it.each(['failure', 'closed visit'])(
    'releases the picker after %s without awaiting cleanup of unaccepted copies',
    async retirement => {
      const cleanup = deferred<void>();
      const copy = deferred<typeof selectedMedia>();
      mockRemoveFile.mockReturnValueOnce(cleanup.promise);
      mockPicker.mockResolvedValueOnce({
        assets: [
          {uri: 'file:///picker/one.jpg', type: 'image/jpeg'},
          {uri: 'file:///picker/two.jpg', type: 'image/jpeg'},
        ],
      });
      mockCacheFile
        .mockResolvedValueOnce(selectedMedia)
        .mockReturnValueOnce(copy.promise);
      let picking!: Promise<void>;
      let settled = false;
      try {
        await act(async () => {
          picking = flow.pickDraftMedia().then(() => {
            settled = true;
          });
          await flush();
        });
        expect(mockCacheFile).toHaveBeenCalledTimes(2);
        await act(async () => {
          if (retirement === 'failure') copy.reject(new Error('STORAGE_FULL'));
          else {
            flow.closeAddProject();
            flow.openAddProject();
            copy.resolve({...selectedMedia, uri: 'file:///draft/two.jpg'});
          }
          await flush();
        });
        expect(flow.draftMediaAssets).toEqual([previousMedia]);
        expect(settled).toBe(true);
        expect(flow.pickingMedia).toBe(false);
        expect(addButton().props.disable).toBe(false);
        expect(mockCreate).not.toHaveBeenCalled();
      } finally {
        await act(async () => {
          cleanup.resolve();
          copy.resolve(selectedMedia);
          await picking;
        });
      }
    },
  );
});
