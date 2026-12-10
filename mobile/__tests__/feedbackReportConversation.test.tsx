import {layoutCoachChat} from './helpers/coachChatLayout';
import {createTestQueryClient, withQueryClient} from './helpers/queryClient';
let feedbackClient: ReturnType<typeof createTestQueryClient>;
beforeEach(() => {
  feedbackClient = createTestQueryClient();
});
import React from 'react';
import AsyncStorage from '@react-native-async-storage/async-storage';
import {Text, TextInput} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';

let mockBoundary = {scope: 'user-7', epoch: 1};
let mockUuid = 0;
jest.mock('../src/constants/api', () => ({
  publicRequest: {get: jest.fn(), post: jest.fn()},
}));
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: jest.fn(async () => ({...mockBoundary})),
  assertAccountSessionBoundary: (boundary: typeof mockBoundary) => {
    if (
      boundary.scope !== mockBoundary.scope ||
      boundary.epoch !== mockBoundary.epoch
    )
      throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
  },
  accountScopedStorageKey: async (key: string, boundary = mockBoundary) =>
    `${key}:${boundary.scope}`,
}));
jest.mock('../src/hooks/useAppActiveState', () => ({
  useAppForegroundState: () => true,
}));
jest.mock('../src/services/learnerDraftFiles', () => ({
  learnerDraftFileIsReadable: jest.fn(async () => true),
  removeLearnerDraftFile: jest.fn(async () => undefined),
  retainLearnerDraftFiles: jest.fn(async () => undefined),
}));
jest.mock('../src/screens/feedback/pickFeedbackScreenshot', () => ({
  pickFeedbackScreenshot: jest.fn(async () => undefined),
}));
jest.mock('../src/utils/secureRandom', () => ({
  secureRandomUuid: () =>
    `11111111-1111-4111-8111-${String(++mockUuid).padStart(12, '0')}`,
}));

import {publicRequest} from '../src/constants/api';
import {captureAccountSessionBoundary} from '../src/services/accountStorage';
import {useFeedbackCases} from '../src/screens/feedback/useFeedbackCases';
import {FeedbackConversation} from '../src/screens/feedback/FeedbackConversation';

const report = (index: number) => ({
  public_id: `01ARZ3NDEKTSV4RRFF${String(index).padStart(8, '0')}`,
  case_number: String(index).padStart(8, '0'),
  category: 'bug',
  status: 'in_progress',
  message: `بلاغ ${index}`,
  created_at: '2026-09-09T12:00:00Z',
  updated_at: '2026-09-09T12:00:00Z',
  attachments: [],
  messages: [],
});
const a = report(1);
const b = report(2);
const response = (payload: unknown) => ({data: {data: payload}});
const drain = async () => {
  for (let index = 0; index < 100; index += 1) await Promise.resolve();
};
const deferred = <T,>() => {
  let resolve!: (value: T) => void;
  let reject!: (reason: unknown) => void;
  const promise = new Promise<T>((done, fail) => {
    resolve = done;
    reject = fail;
  });
  return {promise, resolve, reject};
};
const renderers: TestRenderer.ReactTestRenderer[] = [];
const mount = async (initialRoute = a.public_id) => {
  let cases!: ReturnType<typeof useFeedbackCases>;
  let requested = initialRoute;
  const Harness = () => {
    cases = useFeedbackCases(mockBoundary.scope, requested, true);
    return (
      <FeedbackConversation
        casesBusy={cases.casesBusy}
        casesError={cases.casesError}
        onArtifactLoadError={cases.markArtifactLoadFailed}
        onChooseReplyAttachment={() => void cases.chooseReplyScreenshot()}
        onCloseArtifact={cases.closeArtifact}
        onOpenArtifact={(artifact, retry) =>
          void cases.openArtifact(artifact, retry)
        }
        onRefresh={() => void cases.reloadCases()}
        onRemoveReplyAttachment={cases.removeReplyScreenshot}
        onReplyChange={cases.setReply}
        onSendReply={() => void cases.sendReply()}
        previewArtifact={cases.previewArtifact}
        previewLoadFailed={cases.previewLoadFailed}
        previewBusy={cases.previewBusy}
        previewRequestKey={cases.previewRequestKey}
        replyAttachment={cases.replyAttachment}
        replyAttachmentBusy={cases.replyAttachmentBusy}
        replyBusy={cases.replyBusy}
        replyError={cases.replyError}
        replyReady={cases.replyReady}
        replyRestoreError={cases.replyRestoreError}
        onRetryReplyRestore={cases.retryReplyRestore}
        replyMessage={cases.replyMessage}
        selectedCase={cases.selectedCase}
      />
    );
  };
  let renderer!: TestRenderer.ReactTestRenderer;
  await act(async () => {
    renderer = TestRenderer.create(
      withQueryClient(<Harness />, feedbackClient),
    );
    await drain();
  });
  renderers.push(renderer);
  layoutCoachChat(renderer);
  return {
    get current() {
      return cases;
    },
    renderer,
    routeTo: (caseId: string) => {
      requested = caseId;
      renderer.update(withQueryClient(<Harness />, feedbackClient));
    },
    refreshButton: () =>
      renderer.root.findByProps({
        accessibilityRole: 'button',
        accessibilityLabel: 'تحديث البلاغ',
      }),
  };
};

beforeEach(async () => {
  jest.useFakeTimers();
  jest.clearAllMocks();
  jest.mocked(publicRequest.get).mockReset();
  jest.mocked(publicRequest.post).mockReset();
  mockBoundary = {scope: 'user-7', epoch: mockBoundary.epoch + 1};
  mockUuid = 0;
  jest.mocked(captureAccountSessionBoundary).mockImplementation(async () => ({
    ...mockBoundary,
  }));
  await AsyncStorage.clear();
  jest
    .mocked(publicRequest.get)
    .mockImplementation(
      async path => response(path.endsWith(b.public_id) ? b : a) as never,
    );
});
afterEach(async () => {
  await act(async () => {
    renderers.splice(0).forEach(renderer => renderer.unmount());
    await drain();
  });
  jest.useRealTimers();
});

it('opens just the linked report, keeps its local reply usable and refreshes the staff channel after an outage', async () => {
  const learnerMessage = {
    public_id: 'learner-1',
    author: 'learner',
    text: 'رد محفوظ في ركن',
    created_at: a.created_at,
  };
  const newReply = {
    ...learnerMessage,
    public_id: 'learner-2',
    text: 'تفاصيل جديدة وقت العطل',
  };
  const staffReply = {
    ...learnerMessage,
    public_id: 'staff-1',
    author: 'support',
    text: 'رد الدعم بعد رجوع القناة',
  };
  const local = {...a, messages: [learnerMessage]};
  jest
    .mocked(publicRequest.get)
    .mockResolvedValueOnce(
      response({...local, support_replies_unavailable: true}) as never,
    )
    .mockResolvedValueOnce(
      response({
        ...local,
        messages: [learnerMessage, newReply, staffReply],
      }) as never,
    );
  jest
    .mocked(publicRequest.post)
    .mockResolvedValueOnce(
      response({...local, messages: [learnerMessage, newReply]}) as never,
    );
  const view = await mount();
  const labels = () =>
    view.renderer.root.findAllByType(Text).map(node => node.props.children);
  expect(publicRequest.get).toHaveBeenCalledTimes(1);
  expect(publicRequest.get).toHaveBeenLastCalledWith(
    `feedback/${a.public_id}`,
    {signal: expect.objectContaining({aborted: false})},
  );
  expect(labels()).toContain(learnerMessage.text);
  expect(labels()).toContain('تعذّر تحميل ردود فريق الدعم دلوقتي');
  expect(labels()).not.toContain('طلبات أقدم');
  expect(labels()).not.toContain('رسالة جديدة');

  await act(async () =>
    view.renderer.root.findByType(TextInput).props.onChangeText(newReply.text),
  );
  const send = view.renderer.root.findAll(
    node => node.props.accessibilityLabel === 'إرسال الرد' && typeof node.props.onPress === 'function',
  )[0];
  expect(send.props.accessibilityState.disabled).toBe(false);
  await act(async () => {
    send.props.onPress();
    await drain();
  });
  expect(publicRequest.post).toHaveBeenCalledWith(
    `feedback/${a.public_id}/messages`,
    expect.anything(),
    expect.anything(),
  );
  expect(labels()).toContain(newReply.text);
  expect(labels()).toContain('تعذّر تحميل ردود فريق الدعم دلوقتي');

  await act(async () => {
    view.refreshButton().props.onPress();
    await drain();
  });
  expect(labels()).toContain(staffReply.text);
  expect(labels()).not.toContain('تعذّر تحميل ردود فريق الدعم دلوقتي');
});

it('keeps a newer case decision when its older reply receipt arrives in the same second', async () => {
  const reply = {
    public_id: 'learner-13',
    author: 'learner',
    text: 'دي الخطوات اللي حصل فيها العطل',
    created_at: a.updated_at,
  };
  const receipt = deferred<ReturnType<typeof response>>();
  jest
    .mocked(publicRequest.get)
    .mockResolvedValueOnce(
      response({...a, version: 1, status: 'waiting_for_you'}) as never,
    )
    .mockResolvedValueOnce(
      response({...a, version: 3, status: 'resolved', messages: [reply]}) as never,
    );
  jest.mocked(publicRequest.post).mockReturnValueOnce(receipt.promise as never);
  const view = await mount();
  expect(view.current.selectedCase?.status).toBe('waiting_for_you');

  act(() => view.current.setReply(reply.text));
  await act(async () => {
    void view.current.sendReply();
    await drain();
  });
  expect(publicRequest.post).toHaveBeenCalledTimes(1);
  await act(async () => {
    await view.current.reloadCases();
    await drain();
  });
  expect(view.current.selectedCase?.status).toBe('resolved');

  await act(async () => {
    receipt.resolve(
      response({...a, version: 2, status: 'in_progress', messages: [reply]}),
    );
    await drain();
  });
  expect({
    status: view.current.selectedCase?.status,
    messages: view.current.selectedCase?.messages.map(message => message.text),
    draft: view.current.replyMessage,
  }).toEqual({status: 'resolved', messages: [reply.text], draft: ''});
});

it('keeps the accepted reply when an older case refresh finishes afterward', async () => {
  const original = {...a, version: 1, status: 'waiting_for_you'};
  const olderRead = deferred<ReturnType<typeof response>>();
  const reply = {
    public_id: 'learner-14',
    author: 'learner',
    text: 'دي بقية تفاصيل البلاغ',
    created_at: a.updated_at,
  };
  jest
    .mocked(publicRequest.get)
    .mockResolvedValueOnce(response(original) as never)
    .mockReturnValueOnce(olderRead.promise as never);
  const receipt = deferred<ReturnType<typeof response>>();
  jest.mocked(publicRequest.post).mockReturnValueOnce(receipt.promise as never);
  const view = await mount();
  act(() => view.current.setReply(reply.text));
  await act(async () => {
    void view.current.sendReply();
    await drain();
  });
  expect(publicRequest.post).toHaveBeenCalledTimes(1);
  await act(async () => {
    void view.current.reloadCases();
    await drain();
  });
  const request = jest.mocked(publicRequest.get).mock.calls.at(-1)?.[1];
  await act(async () => {
    receipt.resolve(
      response({...a, version: 2, status: 'in_progress', messages: [reply]}),
    );
    await drain();
  });

  expect(request?.signal?.aborted).toBe(false);
  await act(async () => {
    olderRead.resolve(response(original));
    await drain();
  });
  expect(view.current.selectedCase?.status).toBe('in_progress');
  expect(view.current.selectedCase?.messages.map(message => message.text)).toEqual([
    reply.text,
  ]);
});

it('opens a legacy case-level attachment and renews its expired URL', async () => {
  const url = 'https://support.example.test/old.jpg';
  const renewed = 'https://support.example.test/renewed.jpg';
  const attachment = {
    id: 7,
    name: 'صورة البلاغ الأصلية',
    mime: 'image/jpeg',
    size: 40,
  };
  jest
    .mocked(publicRequest.get)
    .mockResolvedValueOnce(
      response({
        ...a,
        attachments: [
          {...attachment, url, expires_at: new Date(0).toISOString()},
        ],
      }) as never,
    )
    .mockResolvedValueOnce(
      response({
        ...a,
        attachments: [
          {
            ...attachment,
            url: renewed,
            expires_at: new Date(Date.now() + 600000).toISOString(),
          },
        ],
      }) as never,
    );
  const view = await mount();
  const button = view.renderer.root.findByProps({
    accessibilityRole: 'button',
    accessibilityLabel: 'فتح الصورة المرفقة',
  });
  await act(async () => {
    button.props.onPress();
    await drain();
  });
  expect(publicRequest.get).toHaveBeenCalledTimes(2);
  expect(view.current.previewArtifact?.url).toBe(renewed);
  expect(view.current.previewArtifact?.id).toBe('7');
});

it('keeps a loaded report and its draft through a failed refresh and retry', async () => {
  const view = await mount();
  await act(async () => view.current.setReply('مسودة للبلاغ الحالي'));
  jest.mocked(publicRequest.get).mockRejectedValueOnce(new Error('offline'));
  await act(async () => {
    view.refreshButton().props.onPress();
    await drain();
  });
  expect(view.current.casesError).toBe('تعذّر تحديث البلاغ الآن');
  expect(view.current.selectedCase?.publicId).toBe(a.public_id);
  expect(view.renderer.root.findByType(TextInput).props.value).toBe(
    'مسودة للبلاغ الحالي',
  );
  await act(async () => {
    view.refreshButton().props.onPress();
    await drain();
  });
  expect(view.current.casesError).toBe('');
  expect(view.current.selectedCase?.publicId).toBe(a.public_id);
});

it.each(['resolve', 'reject'])(
  'late old-route %s cannot replace the current route data, error or busy state',
  async outcome => {
    const view = await mount();
    const oldRead = deferred<ReturnType<typeof response>>();
    const newRead = deferred<ReturnType<typeof response>>();
    jest
      .mocked(publicRequest.get)
      .mockReturnValueOnce(oldRead.promise as never);
    await act(async () => {
      void view.current.reloadCases();
      await drain();
    });
    jest
      .mocked(publicRequest.get)
      .mockReturnValueOnce(newRead.promise as never);
    await act(async () => {
      view.routeTo(b.public_id);
      await drain();
    });
    expect(view.current.selectedCase).toBeUndefined();
    await act(async () => {
      if (outcome === 'resolve') oldRead.resolve(response(a));
      else oldRead.reject(new Error('old route offline'));
      await drain();
    });
    expect(view.current.selectedCase).toBeUndefined();
    expect(view.current.casesError).toBe('');
    expect(view.current.casesBusy).toBe(true);
    await act(async () => {
      newRead.resolve(response(b));
      await drain();
    });
    expect(view.current.casesBusy).toBe(false);
    expect(view.current.selectedCase?.publicId).toBe(b.public_id);
  },
);

it('a retained old-route refresh cannot launch another read', async () => {
  const view = await mount();
  const oldReload = view.current.reloadCases;
  await act(async () => {
    view.routeTo(b.public_id);
    await drain();
  });
  const reads = jest.mocked(publicRequest.get).mock.calls.length;
  await act(async () => oldReload());
  expect(view.current.selectedCase?.publicId).toBe(b.public_id);
  expect(publicRequest.get).toHaveBeenCalledTimes(reads);
});

it('a route change during boundary capture prevents launching the obsolete read', async () => {
  const view = await mount();
  const pending = deferred<typeof mockBoundary>();
  jest
    .mocked(captureAccountSessionBoundary)
    .mockReturnValueOnce(pending.promise);
  const reads = jest.mocked(publicRequest.get).mock.calls.length;
  await act(async () => {
    void view.current.reloadCases();
    await drain();
  });
  await act(async () => {
    view.routeTo(b.public_id);
    await drain();
  });
  expect(publicRequest.get).toHaveBeenCalledTimes(reads + 1);
  await act(async () => {
    pending.resolve({...mockBoundary});
    await drain();
  });
  expect(publicRequest.get).toHaveBeenCalledTimes(reads + 1);
  expect(view.current.selectedCase?.publicId).toBe(b.public_id);
});

it('initial boundary capture cannot launch the former route after navigation changes', async () => {
  const pending = deferred<typeof mockBoundary>();
  // Initial draft restoration also captures a boundary. Hold initial captures
  // together rather than relying on their private effect/call ordering.
  jest
    .mocked(captureAccountSessionBoundary)
    .mockImplementation(() => pending.promise);
  const view = await mount();
  expect(publicRequest.get).not.toHaveBeenCalled();
  jest.mocked(captureAccountSessionBoundary).mockImplementation(async () => ({
    ...mockBoundary,
  }));
  await act(async () => {
    view.routeTo(b.public_id);
    await drain();
  });
  expect(view.current.selectedCase?.publicId).toBe(b.public_id);
  expect(publicRequest.get).toHaveBeenCalledTimes(1);
  await act(async () => {
    pending.resolve({...mockBoundary});
    await drain();
  });
  expect(publicRequest.get).toHaveBeenCalledTimes(1);
  expect(view.current.selectedCase?.publicId).toBe(b.public_id);
});
