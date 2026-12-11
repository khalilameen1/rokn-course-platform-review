import AsyncStorage from '@react-native-async-storage/async-storage';

jest.mock('../src/constants/api', () => ({
  publicRequest: {get: jest.fn(), post: jest.fn()},
}));

jest.mock('../src/services/accountStorage', () => ({
  accountScopedStorageKey: async (key: string) => `${key}:user-test-account`,
  assertAccountSessionBoundary: jest.fn(),
  captureAccountSessionBoundary: jest.fn(async () => ({
    epoch: 0,
    scope: 'user-test-account',
  })),
}));

jest.mock('../src/services/learnerDraftFiles', () => ({
  learnerDraftFileIsReadable: jest.fn(async () => true),
  removeLearnerDraftFile: jest.fn(async () => undefined),
}));

import {
  loadProductFeedbackCase,
  loadProductFeedbackReplyDraft,
  saveProductFeedbackReplyDraft,
} from '../src/services/productFeedback';
import {learnerDraftFileIsReadable} from '../src/services/learnerDraftFiles';
import {publicRequest} from '../src/constants/api';

const formFieldNames = (body: unknown): string[] => {
  const candidate = body as {
    _parts?: Array<[string, unknown]>;
    entries?: () => IterableIterator<[string, unknown]>;
    getParts?: () => Array<{fieldName?: string}>;
  };
  if (candidate._parts) return candidate._parts.map(([name]) => name);
  if (candidate.getParts) {
    return candidate
      .getParts()
      .map(part => String(part.fieldName || ''))
      .filter(Boolean);
  }
  if (candidate.entries) {
    return [...candidate.entries()].map(([name]) => name);
  }
  return [];
};

describe('support reply recovery', () => {
  beforeEach(async () => {
    jest.mocked(learnerDraftFileIsReadable).mockResolvedValue(true);
    await AsyncStorage.clear();
  });

  it('keeps the same idempotency key with the unsent reply', async () => {
    const draft = {
      attachment: {
        uri: 'file:///persistent/reply.jpg',
        type: 'image/jpeg',
      },
      clientRequestId: '63efe954-8f6d-4d9e-8859-1bb02108b166',
      message: 'الرد الذي لم تصل استجابته بعد',
    };

    await saveProductFeedbackReplyDraft('01TESTCASE0000000000000000', draft);

    await expect(
      loadProductFeedbackReplyDraft('01TESTCASE0000000000000000'),
    ).resolves.toEqual(draft);
  });

  it('clears a sent reply without leaving a replayable request id', async () => {
    const publicId = '01TESTCASE0000000000000000';
    await saveProductFeedbackReplyDraft(publicId, {
      clientRequestId: '63efe954-8f6d-4d9e-8859-1bb02108b166',
      message: 'تم الإرسال',
    });

    await saveProductFeedbackReplyDraft(publicId, null);

    await expect(loadProductFeedbackReplyDraft(publicId)).resolves.toBeNull();
  });

  it('keeps an attached image while the learner is still writing the reply', async () => {
    const publicId = '01TESTCASE0000000000000000';
    const draft = {
      attachment: {uri: 'file:///persistent/reply.jpg', type: 'image/jpeg'},
      clientRequestId: '63efe954-8f6d-4d9e-8859-1bb02108b166',
      message: '',
    };

    await saveProductFeedbackReplyDraft(publicId, draft);

    await expect(loadProductFeedbackReplyDraft(publicId)).resolves.toEqual(
      draft,
    );
  });

  it('does not replay one key with a changed body when its image disappeared', async () => {
    const publicId = '01TESTCASE0000000000000000';
    await saveProductFeedbackReplyDraft(publicId, {
      attachment: {uri: 'file:///missing/reply.jpg', type: 'image/jpeg'},
      clientRequestId: '63efe954-8f6d-4d9e-8859-1bb02108b166',
      message: 'رد بصورة',
    });
    jest.mocked(learnerDraftFileIsReadable).mockResolvedValue(false);

    await expect(loadProductFeedbackReplyDraft(publicId)).resolves.toEqual({
      attachment: undefined,
      clientRequestId: '',
      message: 'رد بصورة',
    });
  });
});

describe('support case ownership and response contract', () => {
  beforeEach(async () => {
    jest.clearAllMocks();
    await AsyncStorage.clear();
  });

  const publicId = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
  const boundary = {epoch: 0, scope: 'user-a'} as const;
  const report = {
    attachments: [],
    created_at: '2026-09-04T12:00:00.000Z',
    updated_at: '2026-09-04T12:00:00.000Z',
    message: 'يتوقف الفيديو عند الانتقال إلى المقطع التالي',
    messages: [],
    public_id: publicId,
  };

  it('does not request a report for a guest', async () => {
    await expect(
      loadProductFeedbackCase(publicId, {epoch: 0, scope: 'guest-device'}),
    ).rejects.toThrow('SUPPORT_REQUIRES_ACCOUNT');
    expect(publicRequest.get).not.toHaveBeenCalled();
  });

  it.each([
    {...report, messages: undefined},
    {...report, public_id: '01ARZ3NDEKTSV4RRFFQ69G5FAW'},
  ])(
    'rejects a summary or a different report instead of showing it',
    async data => {
      jest
        .mocked(publicRequest.get)
        .mockResolvedValueOnce({data: {data}} as never);
      await expect(loadProductFeedbackCase(publicId, boundary)).rejects.toThrow(
        'INVALID_SUPPORT_CASE',
      );
    },
  );

  it('reads the linked report once without requesting an account list', async () => {
    jest
      .mocked(publicRequest.get)
      .mockResolvedValueOnce({data: {data: report}} as never);
    await expect(
      loadProductFeedbackCase(publicId, boundary),
    ).resolves.toMatchObject({publicId});
    expect(publicRequest.get).toHaveBeenCalledTimes(1);
    expect(publicRequest.get).toHaveBeenCalledWith('feedback/' + publicId, {
      signal: undefined,
    });
  });

  it('reports a failed case request without falling back to a list', async () => {
    jest
      .mocked(publicRequest.get)
      .mockRejectedValueOnce(new Error('REPORT_UNAVAILABLE'));
    await expect(loadProductFeedbackCase(publicId, boundary)).rejects.toThrow(
      'REPORT_UNAVAILABLE',
    );
    expect(publicRequest.get).toHaveBeenCalledTimes(1);
  });
});
