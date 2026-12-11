import {TextDecoder as NodeDecoder, TextEncoder} from 'util';
import {streamCourseAssistantTurn} from '../src/components/VideoPlayer/courseLearning/assistant';

let mockToken = 'session-one';
const mockFetch = jest.fn();
jest.mock('expo/fetch', () => ({
  fetch: (...args: unknown[]) => mockFetch(...args),
}));
jest.mock('../src/services/secureSession', () => ({
  peekSecureSession: () => ({session: {api_token: mockToken}}),
}));
jest.mock('../src/services/accountStorage', () => ({
  extractApiToken: (s: {api_token: string}) => s.api_token,
}));
jest.mock('../src/constants/api', () => ({publicRequest: {}}));

it.each([false, true])(
  'reads Arabic split across chunks and drops a retired session (%s)',
  async changed => {
    const decoder = global.TextDecoder;
    Object.defineProperty(global, 'TextDecoder', {
      configurable: true,
      writable: true,
      value: NodeDecoder,
    });
    try {
      mockToken = 'session-one';
      const id = 'test-turn';
      const frame = (status: string, message: string) =>
        'event: update\ndata: ' +
        JSON.stringify({
          code: status === 'streaming' ? 'chat_answer_in_progress' : '',
          data: {
            client_request_id: id,
            turn_status: status,
            partial: status === 'streaming',
            message,
          },
        }) +
        '\n\n';
      const first = new TextEncoder().encode(frame('streaming', 'أول'));
      const split = first.findIndex(byte => byte > 127) + 1;
      const chunks = [
        first.slice(0, split),
        first.slice(split),
        new TextEncoder().encode(frame('completed', 'أول خطوة')),
      ];
      let at = 0;
      mockFetch.mockResolvedValue({
        ok: true,
        headers: {get: () => 'text/event-stream'},
        body: {
          getReader: () => ({
            read: async () => {
              if (at === 2 && changed) mockToken = 'session-two';
              return at < chunks.length
                ? {done: false, value: chunks[at++]}
                : {done: true};
            },
          }),
        },
      });
      const receive = jest.fn();
      await streamCourseAssistantTurn(id, () => true, 8000, receive);
      expect(receive.mock.calls.map(([turn]) => turn.text)).toEqual(
        changed ? ['أول'] : ['أول', 'أول خطوة'],
      );
      expect(mockFetch).toHaveBeenCalledWith(
        expect.stringContaining('/turns/test-turn/events'),
        expect.objectContaining({
          headers: {
            Accept: 'text/event-stream',
            Authorization: 'Bearer session-one',
          },
        }),
      );
    } finally {
      Object.defineProperty(global, 'TextDecoder', {
        configurable: true,
        writable: true,
        value: decoder,
      });
    }
  },
);
