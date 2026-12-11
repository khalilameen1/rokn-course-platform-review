import {act, type ReactTestRenderer} from 'react-test-renderer';
import {Chat} from '@kesha-antonov/react-native-chat';

export function layoutCoachChat(tree: ReactTestRenderer) {
  const wrapper = tree.root.findAll(
    node =>
      node.props.testID === 'GC_WRAPPER' &&
      typeof node.props.onLayout === 'function',
  )[0];
  if (wrapper)
    act(() =>
      wrapper.props.onLayout({
        nativeEvent: {layout: {x: 0, y: 0, width: 360, height: 460}},
      }),
    );
}

export function copyCoachReply(tree: ReactTestRenderer, text: string) {
  const chat = tree.root.findByType(Chat).props;
  const message = chat.messages.find(
    (item: {text: string}) => item.text === text,
  );
  const action =
    message &&
    chat
      .messageActions(message)
      .find((item: {label: string}) => item.label === 'نسخ');
  if (action) act(() => action.onPress());
  return Boolean(action);
}
