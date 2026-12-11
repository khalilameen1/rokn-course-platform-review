import React from 'react';
import {Text, TextInput} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
import {FeedbackConversation} from '../src/screens/feedback/FeedbackConversation';
import {layoutCoachChat} from './helpers/coachChatLayout';

jest.mock('react-native-svg', () => ({
  __esModule: true,
  default: 'Svg',
  Svg: 'Svg',
  Path: 'Path',
}));

const image = {uri: 'file:///draft/ready.jpg', type: 'image/jpeg'};

it.each([false, true])(
  'marks reply preparation separately from sending (existing image %s)',
  existingImage => {
    const selectedCase = {
      publicId: '01ARZ3NDEKTSV4RRFFQ69G5FAV',
      caseNumber: 'RKN12345',
      category: 'bug',
      message: 'مشكلة في تشغيل المقطع',
      messages: [],
      attachments: [],
      createdAt: '2026-09-08T12:00:00.000Z',
      updatedAt: '2026-09-08T12:00:00.000Z',
      status: 'received',
    };
    const props: React.ComponentProps<typeof FeedbackConversation> = {
      casesBusy: false,
      casesError: '',
      replyAttachmentBusy: true,
      replyAttachment: existingImage ? image : undefined,
      replyBusy: false,
      replyError: '',
      replyReady: true,
      replyMessage: 'رد مع صورة للمشكلة',
      selectedCase,
      previewLoadFailed: false,
      onChooseReplyAttachment: jest.fn(),
      onCloseArtifact: jest.fn(),
      onArtifactLoadError: jest.fn(),
      onOpenArtifact: jest.fn(),
      onRefresh: jest.fn(),
      onRemoveReplyAttachment: jest.fn(),
      onReplyChange: jest.fn(),
      onSendReply: jest.fn(),
    };
    let renderer!: TestRenderer.ReactTestRenderer;
    act(() => {
      renderer = TestRenderer.create(<FeedbackConversation {...props} />);
    });
    layoutCoachChat(renderer);
    const send = () =>
      renderer.root.findAll(
        node =>
          node.props.accessibilityLabel === 'إرسال الرد' &&
          typeof node.props.onPress === 'function',
      )[0];
    try {
      expect(send().props.accessibilityState).toMatchObject({
        busy: true,
        disabled: true,
      });
      expect(renderer.root.findByType(TextInput).props.editable).toBe(true);
      const labels = renderer.root
        .findAllByType(Text)
        .map(node => node.props.children);
      expect(labels).toContain('جارٍ تجهيز الصورة');
      expect(labels).not.toContain('جارٍ الإرسال');
      const imageButton = renderer.root.findByProps({
        accessibilityRole: 'button',
        accessibilityLabel: existingImage
          ? 'حذف صورة الرد'
          : 'إضافة صورة إلى الرد',
      });
      expect(imageButton.props.disabled).toBe(true);
      act(() => {
        renderer.update(
          <FeedbackConversation
            {...props}
            casesBusy
            replyAttachmentBusy={false}
          />,
        );
      });
      const input = renderer.root.findByType(TextInput);
      expect(input.props.editable).toBe(true);
      act(() => input.props.onChangeText('مسودة أثناء التحديث'));
      expect(props.onReplyChange).toHaveBeenCalledWith('مسودة أثناء التحديث');
      expect(send().props.accessibilityState.disabled).toBe(true);
      act(() => {
        renderer.update(
          <FeedbackConversation
            {...props}
            replyAttachmentBusy={false}
            replyAttachment={image}
          />,
        );
      });
      expect(send().props.accessibilityState.disabled).toBe(false);
      act(() => send().props.onPress());
      expect(props.onSendReply).toHaveBeenCalledTimes(1);
    } finally {
      act(() => renderer.unmount());
    }
  },
);
