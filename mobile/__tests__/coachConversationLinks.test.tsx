import React from 'react';
import {Alert, Text} from 'react-native';
import Clipboard from '@react-native-clipboard/clipboard';
import renderer, {act} from 'react-test-renderer';
import {
  CoachConversation,
  CoachReportText,
} from '../src/components/ui/CoachConversation';
import {openExternalUrlOnce} from '../src/services/systemActions';
import {layoutCoachChat} from './helpers/coachChatLayout';

jest.mock('../src/services/systemActions', () => ({
  openExternalUrlOnce: jest.fn(async () => undefined),
}));
jest.mock('@react-native-clipboard/clipboard', () => ({setString: jest.fn()}));

it.each(['conversation', 'report'])(
  'opens or copies exactly the link selected in a %s',
  async scope => {
    const first = 'https://example.org/course';
    const second = 'https://developer.mozilla.org/en-US/docs/Web/API?mode=2';
    const text = `اقرأ ${first} وبعده (${second})`;
    const alert = jest.spyOn(Alert, 'alert').mockImplementation(() => {});
    const noop = jest.fn();
    let tree!: renderer.ReactTestRenderer;
    try {
      await act(async () => {
        tree = renderer.create(
          scope === 'report' ? (
            <CoachReportText text={text} />
          ) : (
            <CoachConversation
              messages={[
                {
                  _id: 'reply',
                  text,
                  user: {_id: 'assistant'},
                  createdAt: 0,
                  source: 1,
                },
              ]}
              extra={() => null}
              onCopy={() => true}
              placeholder="رسالة"
              inputLabel="سؤالك"
              sendLabel="إرسال"
              attachLabel="إضافة ملف"
              draft=""
              onChange={noop}
              editable
              canSend={false}
              onSend={noop}
              attachments={[]}
              canAttach={false}
              onRemove={noop}
            />
          ),
        );
      });
      layoutCoachChat(tree);
      for (const [url, label] of [
        [second, 'نسخ الرابط'],
        [first, 'فتح الرابط'],
      ]) {
        const target = tree.root
          .findAllByType(Text)
          .find(
            n =>
              typeof n.props.children === 'string' &&
              n.props.children.startsWith(url) &&
              n.props.onPress,
          );
        expect(target).toBeDefined();
        act(() => target!.props.onPress());
        const [, address, actions] = alert.mock.calls.at(-1)!;
        expect(address).toBe(url);
        const action = actions!.find(a => a.text === label);
        expect(action).toBeDefined();
        await act(async () => {
          action!.onPress!();
        });
      }
      expect(Clipboard.setString).toHaveBeenCalledWith(second);
      expect(openExternalUrlOnce).toHaveBeenCalledWith(first);
    } finally {
      await act(async () => tree?.unmount());
      await new Promise<void>(resolve => setImmediate(resolve));
      alert.mockRestore();
    }
  },
);
