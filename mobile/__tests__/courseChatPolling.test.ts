jest.mock('../src/components/VideoPlayer/courseLearning/assistant', () => ({
  pollCourseAssistantTurn: jest.fn(),
  streamCourseAssistantTurn: jest.fn(),
}));

import {
  pollCourseAssistantTurn,
  streamCourseAssistantTurn,
} from '../src/components/VideoPlayer/courseLearning/assistant';
import {
  COURSE_CHAT_DEFAULT_POLL_WINDOW_MS,
  COURSE_CHAT_MAX_POLL_WINDOW_MS,
  pollAcceptedCourseChatTurn,
} from '../src/components/VideoPlayer/courseChat/turnPolling';

const requestId = 'b1644f1f-21ff-4a52-bfc3-cf98fd87a388';
const missingTurn = {
  text: 'لم يصل سؤالك',
  offline: false,
  turnStatus: 'failed' as const,
  code: 'chat_turn_not_found',
  canRetry: true,
  clientRequestId: requestId,
};

describe('course chat foreground polling', () => {
  beforeEach(() => {
    jest.useFakeTimers();
    jest.clearAllMocks();
  });

  afterEach(() => {
    jest.useRealTimers();
  });

  it('renders the partial and finishes the streamed turn without requesting it again', async () => {
    const onPartial = jest.fn();
    jest
      .mocked(streamCourseAssistantTurn)
      .mockImplementationOnce(async (id, _, __, receive) => {
        receive({
          clientRequestId: id,
          text: 'أول',
          offline: false,
          partial: true,
          code: 'chat_answer_in_progress',
          turnStatus: 'streaming',
        });
        receive({
          clientRequestId: id,
          text: 'أول خطوة',
          offline: false,
          turnStatus: 'completed',
        });
      });
    const result = await pollAcceptedCourseChatTurn({
      clientRequestId: requestId,
      initialResponse: {
        text: '',
        offline: false,
        eventStream: true,
        code: 'chat_answer_in_progress',
      },
      isActive: () => true,
      onPartial,
      onStatus: jest.fn(),
    });
    expect(onPartial).toHaveBeenCalledWith('أول');
    expect(result.response.text).toBe('أول خطوة');
    expect(pollCourseAssistantTurn).not.toHaveBeenCalled();
  });

  it.each([false, true])(
    'recovers the same delayed admission after an initial missing status (reopened: %s)',
    async reopened => {
      jest
        .mocked(pollCourseAssistantTurn)
        .mockResolvedValueOnce(missingTurn)
        .mockResolvedValueOnce({
          text: 'الإجابة وصلت',
          offline: false,
          turnStatus: 'completed',
          clientRequestId: requestId,
        });
      const result = pollAcceptedCourseChatTurn({
        clientRequestId: requestId,
        initialResponse: reopened
          ? missingTurn
          : {
              text: '',
              offline: true,
              turnStatus: 'queued',
              code: 'chat_answer_in_progress',
              admissionUnconfirmed: true,
            },
        recoverUnconfirmedAdmission: reopened,
        isActive: () => true,
        onPartial: jest.fn(),
        onStatus: jest.fn(),
      });

      await jest.runAllTimersAsync();
      await expect(result).resolves.toEqual({
        foregroundWaitExpired: false,
        response: expect.objectContaining({
          clientRequestId: requestId,
          turnStatus: 'completed',
        }),
      });
      expect(jest.mocked(pollCourseAssistantTurn).mock.calls).toEqual([
        [requestId],
        [requestId],
      ]);
    },
  );

  it('returns an explicit retry on the same identity when admission remains missing', async () => {
    jest.mocked(pollCourseAssistantTurn).mockResolvedValue(missingTurn);
    const result = pollAcceptedCourseChatTurn({
      clientRequestId: requestId,
      initialResponse: missingTurn,
      recoverUnconfirmedAdmission: true,
      isActive: () => true,
      onPartial: jest.fn(),
      onStatus: jest.fn(),
    });

    await jest.runAllTimersAsync();
    await expect(result).resolves.toEqual({
      foregroundWaitExpired: false,
      response: missingTurn,
    });
    expect(jest.mocked(pollCourseAssistantTurn).mock.calls).toEqual([
      [requestId],
      [requestId],
    ]);
  });

  it('keeps one accepted turn alive beyond the former ten-probe cutoff', async () => {
    jest
      .mocked(pollCourseAssistantTurn)
      .mockResolvedValueOnce({
        text: 'نجهز إجابتك الآن',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 1,
      })
      .mockResolvedValueOnce({
        text: 'نجهز إجابتك الآن',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 1,
      })
      .mockResolvedValueOnce({
        text: 'نجهز إجابتك الآن',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 1,
      })
      .mockResolvedValueOnce({
        text: 'نجهز إجابتك الآن',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 1,
      })
      .mockResolvedValueOnce({
        text: 'نجهز إجابتك الآن',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 1,
      })
      .mockResolvedValueOnce({
        text: 'نجهز إجابتك الآن',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 1,
      })
      .mockResolvedValueOnce({
        text: 'نجهز إجابتك الآن',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 1,
      })
      .mockResolvedValueOnce({
        text: 'نجهز إجابتك الآن',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 1,
      })
      .mockResolvedValueOnce({
        text: 'نجهز إجابتك الآن',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 1,
      })
      .mockResolvedValueOnce({
        text: 'نجهز إجابتك الآن',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 1,
      })
      .mockResolvedValueOnce({
        text: 'الإجابة وصلت',
        offline: false,
        turnStatus: 'completed',
      });

    const result = pollAcceptedCourseChatTurn({
      clientRequestId: requestId,
      initialResponse: {
        text: 'نجهز إجابتك الآن',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 1,
        pollWindowSeconds: 95,
      },
      isActive: () => true,
      onPartial: jest.fn(),
      onStatus: jest.fn(),
    });

    await jest.runAllTimersAsync();

    await expect(result).resolves.toEqual({
      foregroundWaitExpired: false,
      response: expect.objectContaining({
        text: 'الإجابة وصلت',
        turnStatus: 'completed',
      }),
    });
    expect(pollCourseAssistantTurn).toHaveBeenCalledTimes(11);
  });

  it('suspends without manufacturing a terminal answer when the app leaves foreground', async () => {
    let active = true;
    jest.mocked(pollCourseAssistantTurn).mockImplementation(async () => {
      active = false;
      return {
        text: 'جزء من الرد',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'streaming',
        partial: true,
      };
    });

    const result = pollAcceptedCourseChatTurn({
      clientRequestId: requestId,
      initialResponse: {
        text: 'نجهز إجابتك الآن',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 1,
      },
      isActive: () => active,
      onPartial: jest.fn(),
      onStatus: jest.fn(),
    });
    await jest.runAllTimersAsync();

    await expect(result).resolves.toEqual({
      foregroundWaitExpired: false,
      response: expect.objectContaining({
        code: 'chat_answer_in_progress',
        turnStatus: 'streaming',
      }),
    });
  });

  it('bounds a server-requested foreground wait without abandoning the accepted id', async () => {
    jest.mocked(pollCourseAssistantTurn).mockResolvedValue({
      text: '',
      offline: false,
      code: 'chat_answer_in_progress',
      turnStatus: 'queued',
      retryAfterSeconds: 5,
    });
    const result = pollAcceptedCourseChatTurn({
      clientRequestId: requestId,
      initialResponse: {
        text: '',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 5,
        pollWindowSeconds: 120,
      },
      isActive: () => true,
      onPartial: jest.fn(),
      onStatus: jest.fn(),
    });

    await jest.advanceTimersByTimeAsync(COURSE_CHAT_MAX_POLL_WINDOW_MS + 1000);

    await expect(result).resolves.toEqual({
      foregroundWaitExpired: true,
      response: expect.objectContaining({
        text: 'لم يصل الرد بعد\nتحقّق مرة أخرى',
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
      }),
    });
    expect(pollCourseAssistantTurn).toHaveBeenCalled();
    expect(
      jest.mocked(pollCourseAssistantTurn).mock.calls.length,
    ).toBeLessThanOrEqual(36);
  });

  it('renders only forward partial progress so a stale probe cannot shrink the answer', async () => {
    jest
      .mocked(pollCourseAssistantTurn)
      .mockResolvedValueOnce({
        text: 'مرحبا',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'streaming',
        partial: true,
        retryAfterSeconds: 1,
      })
      .mockResolvedValueOnce({
        text: 'مرحبا بك اليوم',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'streaming',
        partial: true,
        retryAfterSeconds: 1,
      })
      .mockResolvedValueOnce({
        text: 'مرحبا بك اليوم',
        offline: false,
        turnStatus: 'completed',
      });
    const onPartial = jest.fn();
    const result = pollAcceptedCourseChatTurn({
      clientRequestId: requestId,
      initialResponse: {
        text: 'مرحبا بك',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'streaming',
        partial: true,
        retryAfterSeconds: 1,
      },
      isActive: () => true,
      onPartial,
      onStatus: jest.fn(),
    });

    await jest.runAllTimersAsync();
    await expect(result).resolves.toEqual({
      foregroundWaitExpired: false,
      response: expect.objectContaining({turnStatus: 'completed'}),
    });
    expect(onPartial.mock.calls).toEqual([['مرحبا بك'], ['مرحبا بك اليوم']]);
  });

  it('does not publish an initial checkpoint after its foreground owner is gone', async () => {
    const onPartial = jest.fn();
    const onStatus = jest.fn();
    await pollAcceptedCourseChatTurn({
      clientRequestId: requestId,
      initialResponse: {
        text: 'جزء وصل بعد المغادرة',
        offline: false,
        partial: true,
        code: 'chat_answer_in_progress',
        turnStatus: 'streaming',
      },
      isActive: () => false,
      onPartial,
      onStatus,
    });
    expect(onPartial).not.toHaveBeenCalled();
    expect(onStatus).not.toHaveBeenCalled();
    expect(pollCourseAssistantTurn).not.toHaveBeenCalled();
  });

  it('receives a healthy answer after 45 seconds within the server window', async () => {
    const startedAt = Date.now();
    jest.mocked(pollCourseAssistantTurn).mockImplementation(async () => {
      const elapsed = Date.now() - startedAt;
      return elapsed >= 55_000
        ? {text: 'الإجابة مكتملة', offline: false, turnStatus: 'completed'}
        : {
            text: `جزء متزايد من الإجابة ${'أ'.repeat(
              Math.floor(elapsed / 1000),
            )}`,
            offline: false,
            code: 'chat_answer_in_progress',
            turnStatus: 'streaming',
            partial: true,
            retryAfterSeconds: 1,
          };
    });
    const result = pollAcceptedCourseChatTurn({
      clientRequestId: requestId,
      initialResponse: {
        text: '',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        pollWindowSeconds: 95,
        retryAfterSeconds: 1,
      },
      isActive: () => true,
      onPartial: jest.fn(),
      onStatus: jest.fn(),
    });
    await jest.runAllTimersAsync();
    await expect(result).resolves.toEqual({
      foregroundWaitExpired: false,
      response: expect.objectContaining({
        turnStatus: 'completed',
        text: 'الإجابة مكتملة',
      }),
    });
  });

  it('never probes sooner than the server retry interval', async () => {
    jest.mocked(pollCourseAssistantTurn).mockResolvedValue({
      text: 'الإجابة مكتملة',
      offline: false,
      turnStatus: 'completed',
    });
    const result = pollAcceptedCourseChatTurn({
      clientRequestId: requestId,
      initialResponse: {
        text: '',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 5,
      },
      isActive: () => true,
      onPartial: jest.fn(),
      onStatus: jest.fn(),
    });
    await jest.advanceTimersByTimeAsync(4999);
    expect(pollCourseAssistantTurn).not.toHaveBeenCalled();
    await jest.runAllTimersAsync();
    await expect(result).resolves.toEqual({
      foregroundWaitExpired: false,
      response: expect.objectContaining({turnStatus: 'completed'}),
    });
  });

  it('adopts the server window after the send response was lost', async () => {
    const startedAt = Date.now();
    await jest.advanceTimersByTimeAsync(15_000);
    jest.mocked(pollCourseAssistantTurn).mockImplementation(async () =>
      Date.now() - startedAt >= 55_000
        ? {text: 'الإجابة المستعادة', offline: false, turnStatus: 'completed'}
        : {
            text: '',
            offline: false,
            code: 'chat_answer_in_progress',
            turnStatus: 'queued',
            pollWindowSeconds: 95,
            retryAfterSeconds: 3,
          },
    );
    const result = pollAcceptedCourseChatTurn({
      clientRequestId: requestId,
      attemptStartedAt: startedAt,
      initialResponse: {
        text: '',
        offline: true,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        retryAfterSeconds: 2,
      },
      isActive: () => true,
      onPartial: jest.fn(),
      onStatus: jest.fn(),
    });
    await jest.runAllTimersAsync();
    await expect(result).resolves.toEqual({
      foregroundWaitExpired: false,
      response: expect.objectContaining({turnStatus: 'completed'}),
    });
    expect(
      jest
        .mocked(pollCourseAssistantTurn)
        .mock.calls.every(([id]) => id === requestId),
    ).toBe(true);
  });

  it.each([95, 110])(
    'counts the send timeout inside the %s-second foreground window',
    async pollWindowSeconds => {
      const attemptStartedAt = Date.now();
      await jest.advanceTimersByTimeAsync(15_000);
      jest.mocked(pollCourseAssistantTurn).mockResolvedValue({
        text: '',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        pollWindowSeconds,
        retryAfterSeconds: 3,
      });
      const result = pollAcceptedCourseChatTurn({
        clientRequestId: requestId,
        attemptStartedAt,
        initialResponse: {
          text: '',
          offline: true,
          code: 'chat_answer_in_progress',
          turnStatus: 'queued',
          retryAfterSeconds: 2,
        },
        isActive: () => true,
        onPartial: jest.fn(),
        onStatus: jest.fn(),
      });
      await jest.runAllTimersAsync();
      expect(Date.now() - attemptStartedAt).toBe(pollWindowSeconds * 1000);
      await expect(result).resolves.toEqual({
        foregroundWaitExpired: true,
        response: expect.objectContaining({code: 'chat_answer_in_progress'}),
      });
    },
  );

  it('keeps an unreachable origin bounded even with a longer provider window', async () => {
    jest.mocked(pollCourseAssistantTurn).mockResolvedValue({
      text: '',
      offline: true,
      code: 'chat_answer_in_progress',
      turnStatus: 'queued',
      retryAfterSeconds: 5,
    });
    const result = pollAcceptedCourseChatTurn({
      clientRequestId: requestId,
      initialResponse: {
        text: '',
        offline: false,
        code: 'chat_answer_in_progress',
        turnStatus: 'queued',
        pollWindowSeconds: 95,
        retryAfterSeconds: 1,
      },
      isActive: () => true,
      onPartial: jest.fn(),
      onStatus: jest.fn(),
    });
    await jest.advanceTimersByTimeAsync(COURSE_CHAT_DEFAULT_POLL_WINDOW_MS + 1);
    await expect(result).resolves.toEqual({
      foregroundWaitExpired: true,
      response: expect.objectContaining({offline: true}),
    });
  });
});
