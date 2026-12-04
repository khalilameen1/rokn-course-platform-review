import React from 'react';
import Clipboard from '@react-native-clipboard/clipboard';
import {TextInput} from 'react-native';
import renderer, {act} from 'react-test-renderer';
import {CourseChatConversation} from '../src/components/VideoPlayer/courseChat/CourseChatConversation';
import type {ChatMessage} from '../src/components/VideoPlayer/types';

jest.mock('@react-native-clipboard/clipboard', () => ({setString: jest.fn()}));

it('keeps history untouched during typing and copies the updated reply on request', async () => {
  const reads = new Set<number>();
  const messages: ChatMessage[] = Array.from({length: 20}, (_, i) => ({
    id: String(i),
    role: i % 2 ? 'assistant' : 'user',
    createdAt: i,
    deliveryStatus: 'completed',
    get text() {
      reads.add(i);
      return 'رسالة ' + i;
    },
  }));
  const noop = jest.fn();
  const props = {
    courseId: '52',
    answerPending: false,
    assistantPresence: 'ready' as const,
    attachmentLimit: 0,
    attachments: [],
    attachmentsEnabled: false,
    bottomInset: 0,
    onInputChange: noop,
    onPickAttachments: noop,
    onOpenAttachment: noop,
    onRemoveAttachment: noop,
    onRetry: noop,
    onSend: noop,
    onStop: noop,
    scrollRef: {current: null},
    sending: false,
  };
  let tree!: renderer.ReactTestRenderer;
  function view(input: string, history = messages) {
    return (
      <CourseChatConversation
        {...props}
        messages={history}
        input={input}
        hasSendableInput={!!input}
      />
    );
  }
  await act(async () => {
    tree = renderer.create(view(''));
  });
  expect(reads.size).toBe(20);
  reads.clear();
  let input = '';
  for (const char of 'وضح أكتر') {
    input += char;
    await act(async () => tree.update(view(input)));
    expect(tree.root.findByType(TextInput).props.value).toBe(input);
    expect(reads.size).toBe(0);
  }
  const updated = messages.map((message, i) =>
    i === 1 ? {...message, text: 'الرد الجديد'} : message,
  );
  await act(async () => tree.update(view(input, updated)));
  const buttons = (label: string) =>
    tree.root.findAll(
      node =>
        node.props.accessibilityLabel === label &&
        typeof node.props.onPress === 'function',
    );
  expect(buttons('نسخ الرسالة')).toHaveLength(0);
  await act(async () => buttons('إجراءات الرد')[0].props.onPress());
  await act(async () => buttons('نسخ الرسالة')[0].props.onPress());
  expect(Clipboard.setString).toHaveBeenCalledWith('الرد الجديد');
  await act(async () => tree.unmount());
});
