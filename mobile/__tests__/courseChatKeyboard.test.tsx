import React from 'react';
jest.mock('../src/components/FullTrackUpgradeSheet', () => () => null);
import {
  KeyboardAvoidingView,
  Modal,
  Keyboard,
  Dimensions,
  Platform,
  ScrollView,
  Text,
  StyleSheet,
  TextInput,
  View,
} from 'react-native';
import Clipboard from '@react-native-clipboard/clipboard';
import TestRenderer, {act} from 'react-test-renderer';
import {execFileSync} from 'node:child_process';
import path from 'node:path';
import {courseChatStyles as styles} from '../src/components/VideoPlayer/courseChat/styles';
import {CopyButton} from '../src/components/ui/CopyButton';
import {welcomeMessage} from '../src/components/VideoPlayer/courseChat/conversation';
import type {
  ChatAttachmentDraft,
  ChatMessage,
} from '../src/components/VideoPlayer/types';
import type {CourseChatUpgradeStatus} from '../src/components/VideoPlayer/courseChat/useCourseChatUpgrade';

const {execPath} = require('node:process') as {execPath: string};
const mockInsets = {top: 0, bottom: 0, left: 0, right: 0};
jest.unmock('react-native/Libraries/Components/Keyboard/KeyboardAvoidingView');

const mockChatState = {
  hydrated: true,
  hydrationError: '',
  retryHydration: jest.fn(),
  assistantIncluded: true,
  upgradeStatus: 'idle' as CourseChatUpgradeStatus,
  retryUpgradeQuote: jest.fn(),
  preparingSend: false,
  assistantPresence: 'connected',
  attachments: [] as ChatAttachmentDraft[],
  input: 'سؤال مكتوب',
  messages: [] as ChatMessage[],
  sending: false,
  answerPending: false,
  isSendInFlight: () => false,
  pickAttachments: jest.fn(),
  scrollRef: {current: null},
  setInput: jest.fn(),
};
const mockUseCourseChat = jest.fn(() => mockChatState);
jest.unmock('react-native/Libraries/Components/ScrollView/ScrollView');
jest.mock('../src/components/VideoPlayer/courseChat/useCourseChat', () => ({
  useCourseChat: () => mockUseCourseChat(),
}));
jest.mock('../src/components/VideoPlayer/courseLearningApi', () => ({
  openCourseAssistantAttachment: jest.fn(),
}));
jest.mock('../src/constants/api', () => ({
  publicRequest: {post: jest.fn()},
}));
// Keyboard cases exercise an already-consented account.
jest.mock('../src/services/learnerDraftFiles', () => ({
  removeLearnerDraftFile: jest.fn(),
}));
jest.mock('../src/hooks/useReducedMotion', () => ({
  useReducedMotion: () => true,
}));
jest.mock('@react-navigation/native', () => ({
  useNavigation: () => ({navigate: jest.fn()}),
}));
jest.mock('react-native-safe-area-context', () => ({
  useSafeAreaInsets: () => mockInsets,
  SafeAreaListener: 'SafeAreaListener',
}));
jest.mock('@react-native-clipboard/clipboard', () => ({setString: jest.fn()}));

import CourseChatOverlay from '../src/components/VideoPlayer/CourseChatOverlay';
import FullTrackUpgradeSheet from '../src/components/FullTrackUpgradeSheet';
import type {CourseLearningData} from '../src/components/VideoPlayer/types';

// Resolve React Native's lazy native fixtures before timed behavior cases.
// This follows settingsPreferenceWriteOrdering: cold Babel transformation is
// test setup, not part of the restore action's five-second behavior budget.
const nativeChatFixture =
  jest.requireActual<typeof import('react-native')>('react-native');
for (const component of [
  'Modal',
  'Pressable',
  'ScrollView',
  'Text',
  'TextInput',
  'View',
] as const) {
  void nativeChatFixture[component];
}

describe('course conversation keyboard ownership', () => {
  const onClose = jest.fn();
  let renderer: TestRenderer.ReactTestRenderer;
  const render = async () => {
    await act(async () => {
      renderer = TestRenderer.create(
        <CourseChatOverlay
          visible
          course={{id: '7', accessType: 'paid'} as CourseLearningData}
          onClose={onClose}
          onEntitlementChanged={jest.fn()}
        />,
      );
    });
  };
  beforeEach(() => {
    jest.clearAllMocks();
    mockChatState.messages = [
      {
        id: 'answer-1',
        role: 'assistant',
        text: 'ابدأ بتحديد الهدف',
        deliveryStatus: 'completed',
        createdAt: 0,
      },
    ];
    mockChatState.attachments = [];
    mockChatState.answerPending = false;
    mockChatState.input = 'سؤال مكتوب';
    mockChatState.hydrated = true;
    mockChatState.hydrationError = '';
    mockChatState.assistantIncluded = true;
    mockChatState.upgradeStatus = 'idle';
    mockChatState.preparingSend = false;
    mockInsets.top = 0;
    mockInsets.bottom = 0;
  });
  afterEach(async () => {
    await act(async () => renderer?.unmount());
    jest.restoreAllMocks();
  });

  it('keeps the final Arabic grapheme intact at the course question limit', async () => {
    mockChatState.messages = [];
    await render();
    const question = 'رُ'.repeat(1600);
    act(() => renderer.root.findByType(TextInput).props.onChangeText(question + 'س'));
    expect(mockChatState.setInput).toHaveBeenCalledWith(question);
  });

  it.each(['', 'سؤال مكتوب'])(
    'keeps the composer free of sharing copy for draft %j',
    async draft => {
      mockChatState.input = draft;
      await render();
      expect(renderer.root.findAllByType(TextInput)).toHaveLength(1);
      const copy = renderer.root
        .findAllByType(Text)
        .map(node => node.props.children)
        .join(' ');
      expect(copy).not.toMatch(
        /بالإرسال توافق|مشاركة سؤالك|مزوّد الذكاء الاصطناعي/,
      );
    },
  );

  it('offers a local restore retry instead of a usable empty composer after hydration failure', async () => {
    mockChatState.hydrated = false;
    mockChatState.hydrationError = 'تعذّر استعادة المحادثة';
    await render();
    expect(renderer.root.findAllByType(TextInput)).toHaveLength(0);
    const retry = renderer.root.findAll(
      node =>
        node.props.accessibilityRole === 'button' &&
        node.props.onPress === mockChatState.retryHydration,
    )[0];
    expect(retry).toBeDefined();
    await act(async () => retry.props.onPress());
    expect(mockChatState.retryHydration).toHaveBeenCalledTimes(1);
    expect(onClose).not.toHaveBeenCalled();
  });

  it('locks only the consent preparation composer without replacing its draft or inventing a sent question', async () => {
    mockChatState.preparingSend = true;
    mockChatState.attachments = [
      {
        uri: 'file:///work.pdf',
        name: 'work.pdf',
        type: 'application/pdf',
        uploadId: 'file-1',
      },
    ];
    await render();
    const input = renderer.root.findByType(TextInput);
    expect(input.props.editable).toBe(false);
    expect(input.props.value).toBe('سؤال مكتوب');
    const removal = renderer.root.findAllByProps({
      accessibilityLabel: 'حذف work.pdf',
    })[0];
    expect(removal.props.disabled).toBe(true);
    expect(removal.props.accessibilityState).toEqual({disabled: true});
    const send = renderer.root.findAllByProps({accessibilityLabel: 'إرسال'})[0];
    expect(send.props.disabled).toBe(true);
    expect(send.props.accessibilityState.busy).toBe(true);
    expect(mockChatState.answerPending).toBe(false);
  });

  it('opens chat-specific checkout only after a tap and returns to the explanation on reopen', async () => {
    mockChatState.assistantIncluded = false;
    await render();
    expect(renderer.root.findAllByType(FullTrackUpgradeSheet)).toHaveLength(0);
    // This view test replaces the controller. Model its GET-only discovery
    // result explicitly; no purchase is offered while the quote is pending.
    expect(
      renderer.root.findAllByProps({accessibilityLabel: 'ترقية الاشتراك'}),
    ).toHaveLength(0);
    const props = renderer.root.findByType(CourseChatOverlay)
      .props as React.ComponentProps<typeof CourseChatOverlay>;
    mockChatState.upgradeStatus = 'available';
    await act(async () => renderer.update(<CourseChatOverlay {...props} />));
    expect(renderer.root.findAllByType(FullTrackUpgradeSheet)).toHaveLength(0);
    await act(async () =>
      renderer.root
        .findByProps({accessibilityLabel: 'ترقية الاشتراك'})
        .props.onPress(),
    );
    if (Platform.OS === 'ios') {
      await act(async () => renderer.root.findByType(Modal).props.onDismiss());
    }
    expect(
      renderer.root.findByType(FullTrackUpgradeSheet).props.requiredFeature,
    ).toBe('chat');
    await act(async () =>
      renderer.update(<CourseChatOverlay {...props} visible={false} />),
    );
    mockChatState.upgradeStatus = 'loading';
    await act(async () =>
      renderer.update(<CourseChatOverlay {...props} visible />),
    );
    expect(renderer.root.findAllByType(FullTrackUpgradeSheet)).toHaveLength(0);
    expect(
      renderer.root.findAllByProps({accessibilityLabel: 'ترقية الاشتراك'}),
    ).toHaveLength(0);
    mockChatState.upgradeStatus = 'available';
    await act(async () =>
      renderer.update(<CourseChatOverlay {...props} visible />),
    );
    expect(
      renderer.root.findByProps({accessibilityLabel: 'ترقية الاشتراك'}),
    ).toBeDefined();
  });

  it.each(['android', 'ios'] as const)(
    'has one keyboard resize owner on %s',
    async os => {
      jest.replaceProperty(Platform, 'OS', os);
      await render();
      expect(
        renderer.root.findByType(KeyboardAvoidingView).props.behavior,
      ).toBe('padding');
      expect(
        renderer.root.findByType(ScrollView).props.keyboardShouldPersistTaps,
      ).toBe('always');
    },
  );

  it('keeps the full-dialog backdrop outside keyboard padding during send and IME transitions', async () => {
    await render();
    const avoidance = renderer.root.findByType(KeyboardAvoidingView);
    expect(
      avoidance.findAll(node => node.props.style === styles.backdrop),
    ).toHaveLength(0);
    expect(
      renderer.root.findAll(node => node.props.style === styles.backdrop)
        .length,
    ).toBeGreaterThan(0);
  });

  it('avoids only the remaining IME overlap and clears it after resize or hide', async () => {
    jest.replaceProperty(Platform, 'OS', 'android');
    await render();
    // Exercise React Native's installed implementation, not a fake padding calculator.
    const avoidance = renderer.root.findByType(KeyboardAvoidingView).instance;
    const layout = async (height: number) => {
      await act(async () =>
        avoidance._onLayout({
          persist: () => undefined,
          nativeEvent: {layout: {x: 0, y: 0, width: 360, height}},
        }),
      );
    };
    await layout(800);
    await act(async () =>
      avoidance._onKeyboardChange({
        duration: 0,
        endCoordinates: {screenY: 480, screenX: 0, width: 360, height: 320},
      }),
    );
    expect(avoidance.state.bottom).toBe(320);
    expect(
      StyleSheet.flatten(avoidance.render().props.style).paddingBottom,
    ).toBe(320);
    await layout(480); // Older Android already resized the native Dialog.
    expect(avoidance.state.bottom).toBe(0);
    expect(
      StyleSheet.flatten(avoidance.render().props.style).paddingBottom,
    ).toBe(0);
    await layout(800); // Edge-to-edge viewport stays full height instead.
    expect(avoidance.state.bottom).toBe(320);
    await act(async () => avoidance._onKeyboardHide());
    expect(avoidance.state.bottom).toBe(0);
    expect(Keyboard.isVisible()).toBe(false);
  });

  it('uses the Modal safe area instead of the parent Activity or an Android zero', async () => {
    jest.replaceProperty(Platform, 'OS', 'android');
    await render();
    const listener = renderer.root.findByType('SafeAreaListener' as any);
    const composerPadding = () =>
      StyleSheet.flatten(
        renderer.root
          .findAllByType(View)
          .find(
            node =>
              Array.isArray(node.props.style) &&
              node.props.style.includes(styles.composer),
          )!.props.style,
      ).paddingBottom;
    await act(async () =>
      listener.props.onChange({
        frame: {x: 0, y: 0, width: 360, height: 800},
        insets: {top: 24, bottom: 48, left: 32, right: 48},
      }),
    );
    expect(composerPadding()).toBe(54);
    expect(StyleSheet.flatten(listener.props.style)).toMatchObject({
      paddingLeft: 32,
      paddingRight: 48,
    });
    // Listener is inside avoidance: once above the IME it no longer intersects the nav bar.
    await act(async () =>
      listener.props.onChange({
        frame: {x: 0, y: 0, width: 360, height: 480},
        insets: {top: 24, bottom: 0, left: 0, right: 0},
      }),
    );
    expect(composerPadding()).toBe(10);
  });

  it('copies the message without closing the sheet or changing its layout and draft', async () => {
    jest.replaceProperty(Platform, 'OS', 'android');
    await render();
    const historyProps = renderer.root.findByType(ScrollView).props;
    const inputProps = renderer.root.findByType(TextInput).props;
    const sheetProps = renderer.root.findByProps({
      accessibilityViewIsModal: true,
    }).props;
    const overlayRenderCount = mockUseCourseChat.mock.calls.length;
    const message = renderer.root
      .findAllByType(Text)
      .find(node => node.props.children === 'ابدأ بتحديد الهدف');
    expect(message?.props.selectable).toBe(false);
    expect(
      renderer.root
        .findAllByType(Text)
        .some(node => node.props.children === 'نسخ'),
    ).toBe(false);
    await act(async () =>
      renderer.root
        .findByProps({accessibilityLabel: 'إجراءات الرد'})
        .props.onPress(),
    );
    const copyButton = renderer.root.findByType(CopyButton);
    expect(copyButton.props.accessibilityLabel).toBe('نسخ الرسالة');
    await act(async () =>
      copyButton.findByProps({accessibilityRole: 'button'}).props.onPress(),
    );
    expect(Clipboard.setString).toHaveBeenCalledWith('ابدأ بتحديد الهدف');
    expect(onClose).not.toHaveBeenCalled();
    expect(mockChatState.setInput).not.toHaveBeenCalled();
    expect(mockUseCourseChat).toHaveBeenCalledTimes(overlayRenderCount);
    expect(
      renderer.root.findByType(ScrollView).props.keyboardShouldPersistTaps,
    ).toBe(historyProps.keyboardShouldPersistTaps);
    expect(renderer.root.findByType(TextInput).props.value).toBe(
      inputProps.value,
    );
    expect(
      renderer.root.findByProps({accessibilityViewIsModal: true}).props
        .accessibilityViewIsModal,
    ).toBe(sheetProps.accessibilityViewIsModal);
  });

  it('keeps authored questions visible without a copy action in every delivery state', async () => {
    mockChatState.messages = (
      ['submitting', 'sent', 'completed', 'failed', 'cancelled'] as const
    ).map((deliveryStatus, index) => ({
      id: `question-${index}`,
      role: 'user',
      text: `سؤالي ${index}`,
      createdAt: 0,
      deliveryStatus,
      contextEligible: deliveryStatus === 'completed',
    }));
    await render();
    expect(renderer.root.findAllByType(CopyButton)).toHaveLength(0);
    const visibleTexts = renderer.root
      .findAllByType(Text)
      .map(node => node.props.children);
    for (const message of mockChatState.messages) {
      expect(visibleTexts).toContain(message.text);
    }
  });

  it('preserves settled assistant text for copy and hides welcome, empty, and active replies', async () => {
    const assistantMessage = (
      id: string,
      overrides: Partial<ChatMessage> = {},
    ): ChatMessage => ({
      id,
      role: 'assistant',
      text: `رد ${id}`,
      createdAt: 0,
      deliveryStatus: 'completed',
      ...overrides,
    });
    mockChatState.messages = [
      welcomeMessage('7'),
      assistantMessage('answer', {
        text: '  إجابة مكتملة  ',
        contextEligible: true,
      }),
      assistantMessage('legacy', {
        text: 'إجابة محفوظة',
        deliveryStatus: undefined,
      }),
      assistantMessage('system', {contextEligible: false}),
      assistantMessage('empty', {text: ' \u200b '}),
      assistantMessage('error', {
        deliveryStatus: 'failed',
        contextEligible: false,
        errorCode: 'ai_temporarily_unavailable',
      }),
      ...(
        [
          'submitting',
          'checking',
          'queued',
          'sent',
          'streaming',
          'interrupted',
          'failed',
          'cancelled',
        ] as const
      ).map(deliveryStatus =>
        assistantMessage(deliveryStatus, {
          deliveryStatus,
          contextEligible: false,
        }),
      ),
      assistantMessage('attachment-only', {
        role: 'user',
        text: '',
        attachments: [
          {
            uploadId: 'file-1',
            name: 'مشروعي.pdf',
            type: 'application/pdf',
            uri: 'file:///project.pdf',
          },
        ],
      }),
    ];
    await render();
    const visibleCopies = () =>
      renderer.root.findAllByType(CopyButton).map(button => button.props.value);
    expect(visibleCopies()).toEqual(['إجابة محفوظة', 'رد interrupted']);
    const menus = renderer.root.findAll(
      node =>
        node.props.accessibilityLabel === 'إجراءات الرد' &&
        typeof node.props.onPress === 'function',
    );
    for (const menu of menus) {
      await act(async () => menu.props.onPress());
      expect(visibleCopies()).not.toContain('رد streaming');
    }
    expect(menus.length).toBeGreaterThan(0);
  });

  it('does not dismiss a focused composer when a plain message receives a tap', async () => {
    await render();
    // The preset's TextInput.State is a mock, not the state used by the real ScrollView above.
    const inputState =
      // eslint-disable-next-line @react-native/no-deep-imports
      require('react-native/Libraries/Components/TextInput/TextInputState').default;
    jest.spyOn(inputState, 'currentlyFocusedInput').mockReturnValue({});
    const blur = jest.spyOn(inputState, 'blurTextInput');
    const nativeScroll = renderer.root.find(
      node => typeof node.instance?._handleResponderRelease === 'function',
    ).instance;
    jest.spyOn(nativeScroll, '_keyboardIsDismissible').mockReturnValue(true);
    await act(async () => {
      nativeScroll._handleResponderRelease({
        target: {},
        nativeEvent: {touches: []},
      });
    });
    expect(blur).not.toHaveBeenCalled();
    expect(onClose).not.toHaveBeenCalled();
  });

  it.each([
    {width: 320, screen: 568, viewport: 264, fontScale: 1},
    {width: 320, screen: 568, viewport: 224, fontScale: 2},
    {width: 568, screen: 320, viewport: 192, fontScale: 1},
    {width: 568, screen: 320, viewport: 152, fontScale: 2},
    {width: 411, screen: 923, viewport: 430, fontScale: 1},
    {width: 800, screen: 1280, viewport: 640, fontScale: 2},
  ])(
    'keeps six-line input and send inside a resized Modal $width/$viewport/$fontScale',
    async dimensions => {
      mockChatState.input = Array(6).fill('سطر من السؤال').join('\n');
      mockInsets.top = dimensions.width < dimensions.screen ? 24 : 0;
      mockInsets.bottom = 24;
      jest.replaceProperty(Platform, 'OS', 'android');
      const originalGet = Dimensions.get;
      jest.spyOn(Dimensions, 'get').mockImplementation(kind => ({
        ...originalGet(kind),
        width: dimensions.width,
        height: dimensions.screen,
        fontScale: dimensions.fontScale,
      }));
      await render();
      const viewport = renderer.root
        .findAllByType(View)
        .filter(
          node => node.props.onLayout && node.props.style === styles.modal,
        )
        .at(-1)!;
      for (const height of [
        dimensions.screen,
        dimensions.viewport,
        dimensions.screen,
        dimensions.viewport,
      ]) {
        await act(async () =>
          renderer.root.findByType('SafeAreaListener' as any).props.onChange({
            frame: {x: 0, y: 0, width: dimensions.width, height},
            insets: {
              ...mockInsets,
              bottom: height === dimensions.screen ? 24 : 0,
            },
          }),
        );
        await act(async () =>
          viewport.props.onLayout({nativeEvent: {layout: {height}}}),
        );
        const sheet = renderer.root.findByProps({
          accessibilityViewIsModal: true,
        });
        const sheetStyle = StyleSheet.flatten(sheet.props.style);
        const input = renderer.root.findByType(TextInput);
        const views = renderer.root.findAllByType(View);
        const composerStyle = StyleSheet.flatten(
          views.find(
            node =>
              Array.isArray(node.props.style) &&
              node.props.style.includes(styles.composer),
          )!.props.style,
        );
        const headerStyle = StyleSheet.flatten(
          views.find(
            node =>
              Array.isArray(node.props.style) &&
              node.props.style.includes(styles.header),
          )!.props.style,
        );
        const handleVisible = views.some(
          node => node.props.style === styles.handle,
        );
        const tree = {
          name: 'viewport',
          style: {height, width: dimensions.width, justifyContent: 'flex-end'},
          children: [
            {
              name: 'sheet',
              style: sheetStyle,
              children: [
                ...(handleVisible ? [{style: styles.handle}] : []),
                {
                  name: 'header',
                  style: headerStyle,
                  children: [
                    // Yoga measures native text externally too. Supply a conservative
                    // two-line header height and SIX input lines, not a mocked 48px input.
                    {
                      style: styles.headerCopy,
                      measure: {width: 180, height: 32 * dimensions.fontScale},
                    },
                    {style: styles.closeButton},
                  ],
                },
                {
                  name: 'history',
                  style: styles.messages,
                  measure: {width: 200, height: 1000},
                },
                {
                  name: 'composer',
                  style: composerStyle,
                  children: [
                    {
                      name: 'input',
                      style: StyleSheet.flatten(input.props.style),
                      measure: {
                        width: 180,
                        height: 6 * 21 * dimensions.fontScale,
                      },
                    },
                    {style: styles.attachButton},
                    {name: 'send', style: styles.sendButton},
                  ],
                },
              ],
            },
          ],
        };
        const geometry = JSON.parse(
          execFileSync(
            execPath,
            [path.join(__dirname, 'fixtures/chatYogaLayout.mjs')],
            {input: JSON.stringify(tree), encoding: 'utf8'},
          ),
        );
        expect(geometry.send.top + geometry.send.height).toBeLessThanOrEqual(
          height,
        );
        expect(geometry.send.top).toBeGreaterThanOrEqual(geometry.sheet.top);
        expect(geometry.composer.top).toBeGreaterThanOrEqual(
          geometry.header.top + geometry.header.height,
        );
        expect(geometry.history.height).toBeGreaterThan(0);
        expect(geometry.send.width).toBe(48);
        expect(geometry.input.width).toBeGreaterThan(60);
        if (height === dimensions.viewport) {
          expect(geometry.sheet.height).toBe(height);
        }
        if (
          dimensions.width === 320 &&
          dimensions.fontScale === 1 &&
          height === dimensions.viewport
        ) {
          // This is the pre-fix tree: 78% of the already resized Modal,
          // fixed attachments/stop siblings, and a six-line 110dp input.
          const oldTree = {
            ...tree,
            children: [
              {
                style: {...sheetStyle, height: '78%'},
                children: [
                  {style: styles.handle},
                  {style: styles.header},
                  {style: styles.messages, measure: {width: 200, height: 1000}},
                  {style: {height: 58}},
                  {style: {height: 40}},
                  {
                    style: composerStyle,
                    children: [
                      {
                        style: {...styles.input, maxHeight: 110},
                        measure: {width: 180, height: 6 * 21},
                      },
                      {name: 'send', style: styles.sendButton},
                    ],
                  },
                ],
              },
            ],
          };
          const oldGeometry = JSON.parse(
            execFileSync(
              execPath,
              [path.join(__dirname, 'fixtures/chatYogaLayout.mjs')],
              {input: JSON.stringify(oldTree), encoding: 'utf8'},
            ),
          );
          expect(
            oldGeometry.send.top + oldGeometry.send.height,
          ).toBeGreaterThan(height);
        }
      }
    },
  );

  it('keeps attachment removal and stop in the scrollable area rather than pushing send below it', async () => {
    mockChatState.answerPending = true;
    mockChatState.attachments = [
      {
        uploadId: 'file-1',
        name: 'مشروعي.pdf',
        type: 'application/pdf',
        uri: 'file:///project.pdf',
      } as ChatAttachmentDraft,
    ];
    await render();
    const history = renderer.root
      .findAllByType(ScrollView)
      .find(
        node => node.props.accessibilityLabel === 'محادثة استفسارات الكورس',
      )!;
    expect(
      history.findAllByProps({accessibilityLabel: 'حذف مشروعي.pdf'}).length,
    ).toBeGreaterThan(0);
    expect(
      renderer.root
        .findAllByType(Text)
        .every(node => node.props.allowFontScaling !== false),
    ).toBe(true);
    const removeAction = history.findAllByProps({
      accessibilityLabel: 'حذف مشروعي.pdf',
    })[0];
    expect(removeAction.findAllByType(Text)).toHaveLength(0);
    expect(
      removeAction.findAllByProps({accessibilityElementsHidden: true}).length,
    ).toBeGreaterThan(0);
    expect(
      renderer.root.findAllByProps({accessibilityLabel: 'إيقاف الرد'}).length >
        0,
    ).toBe(true);
    expect(history.findAllByProps({accessibilityLabel: 'إرسال'})).toHaveLength(
      0,
    );
    expect(
      history.findAllByType(ScrollView).find(node => node.props.horizontal)
        ?.props.keyboardShouldPersistTaps,
    ).toBe('always');
  });
});
