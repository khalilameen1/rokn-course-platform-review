import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import Feedback from '../src/screens/Feedback';
import {FeedbackConversation} from '../src/screens/feedback/FeedbackConversation';
import {SupportInbox} from '../src/screens/feedback/SupportInbox';
let mockId: string | undefined = 'CASE-A';

let mockSequence = 0;
const mockCases = jest.fn(() => ({}));
jest.mock('@react-navigation/native', () => ({
  useRoute: () => ({params: {caseId: mockId, refreshSequence: mockSequence}}),
  useIsFocused: () => true,
}));
jest.mock('react-redux', () => ({useSelector: () => 'student'}));
jest.mock('../src/services/accountStorage', () => ({
  sessionIdentityKey: () => 'student',
}));
jest.mock('../src/screens/feedback/useFeedbackCases', () => ({
  useFeedbackCases: (...args: []) => mockCases(...args),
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
jest.mock('../src/screens/feedback/OpenSupportReports', () => ({OpenSupportReports: () => null}));
jest.mock('../src/screens/feedback/SupportInbox', () => ({SupportInbox: () => null}));

it('opens Chatwoot for support and the original moderation report for a report link', () => {
  let view!: TestRenderer.ReactTestRenderer;
  mockId = undefined;
  act(() => { view = TestRenderer.create(<Feedback />); });
  expect(view.root.findAllByType(SupportInbox)).toHaveLength(1);
  mockId = 'CASE-A';
  act(() => view.update(<Feedback />));
  expect(view.root.findAllByType(FeedbackConversation)).toHaveLength(1);
  const first = mockCases.mock.lastCall;
  mockSequence++;
  act(() => view.update(<Feedback />));
  expect(mockCases.mock.lastCall).not.toEqual(first);
  act(() => view.unmount());
});
