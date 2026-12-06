import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import Feedback from '../src/screens/Feedback';
import {FeedbackConversation} from '../src/screens/feedback/FeedbackConversation';
import {FeedbackForm} from '../src/screens/feedback/FeedbackForm';

let mockSequence = 0;
const mockCases = jest.fn(() => ({supportCases: []}));
jest.mock('@react-navigation/native', () => ({
  useRoute: () => ({params: {caseId: 'CASE-A', refreshSequence: mockSequence}}),
  useIsFocused: () => true,
}));
jest.mock('react-redux', () => ({useSelector: () => undefined}));
jest.mock('../src/services/accountStorage', () => ({
  sessionIdentityKey: () => 'student',
}));
jest.mock('../src/screens/feedback/useFeedbackCases', () => ({
  useFeedbackCases: (...args: []) => mockCases(...args),
}));
jest.mock('../src/screens/feedback/useFeedbackComposer', () => ({
  useFeedbackComposer: () => ({message: 'نص المسودة'}),
}));
jest.mock('../src/components/containers/Containers', () => ({
  Container: 'Container',
  Content: 'Content',
}));
jest.mock('../src/components/ui/PremiumUI', () => ({
  ResponsiveFrame: 'Frame',
  StatusView: 'Status',
}));
jest.mock('../src/components/view/HeaderWithBack', () => 'Header');
jest.mock('../src/screens/feedback/FeedbackConversation', () => ({
  FeedbackConversation: () => null,
}));
jest.mock('../src/screens/feedback/FeedbackForm', () => ({
  FeedbackForm: () => null,
}));

it('reopens the same support case on a second tap without clearing the composer draft', () => {
  let view!: TestRenderer.ReactTestRenderer;
  act(() => {
    view = TestRenderer.create(<Feedback />);
  });
  try {
    act(() => view.root.findByType(FeedbackConversation).props.onCompose());
    expect(view.root.findByType(FeedbackForm).props.message).toBe('نص المسودة');
    act(() => {
      mockSequence++;
      view.update(<Feedback />);
    });
    expect(view.root.findAllByType(FeedbackForm)).toHaveLength(0);
    expect(mockCases).toHaveBeenLastCalledWith(
      'student',
      'CASE-A',
      true,
      mockSequence,
    );
    act(() => view.root.findByType(FeedbackConversation).props.onCompose());
    expect(view.root.findByType(FeedbackForm).props.message).toBe('نص المسودة');
  } finally {
    act(() => view.unmount());
  }
});
