import React from 'react';
import {Text} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
import {publicRequest} from '../src/constants/api';
import {OpenSupportReports} from '../src/screens/feedback/OpenSupportReports';
import {SupportInbox} from '../src/screens/feedback/SupportInbox';
import {createTestQueryClient, withQueryClient} from './helpers/queryClient';

const mockPush = jest.fn();
jest.mock('@react-navigation/native', () => ({
  useNavigation: () => ({push: mockPush}),
  useIsFocused: () => true,
}));
jest.mock('../src/components/view/HeaderWithBack', () => () => null);
jest.mock('expo-web-browser', () => ({openBrowserAsync: jest.fn()}));
jest.mock('../src/services/supportInbox', () => ({
  openSupportInbox: jest.fn(async () => {
    throw new Error('channel unavailable');
  }),
}));
jest.mock('../src/constants/api', () => ({publicRequest: {get: jest.fn()}}));
jest.mock('../src/services/query/accountQueryScope', () => ({
  useAccountQueryScope: () => ({scope: 'user-7'}),
  captureScopedBoundary: async () => ({scope: 'user-7', epoch: 1}),
}));
jest.mock('../src/services/accountStorage', () => ({
  assertAccountSessionBoundary: jest.fn(),
}));

it('reopens a selected report without a notification even when general support is unavailable', async () => {
  const id = '01ARZ3NDEKTSV4RRFF00000001';
  jest.mocked(publicRequest.get).mockResolvedValue({
    data: {
      data: {
        items: [
          {
            public_id: id,
            message: 'بلاغ عن رد المدرّب',
            created_at: '2026-09-09T12:00:00Z',
          },
        ],
        pagination: {next_before_id: null},
      },
    },
  });
  let screen!: TestRenderer.ReactTestRenderer;
  await act(async () => {
    screen = TestRenderer.create(<SupportInbox />);
  });
  const buttonWith = (label: string) =>
    screen.root
      .findAll(
        node =>
          node.props.accessibilityRole === 'button' &&
          typeof node.props.onPress === 'function' &&
          node.findAllByType(Text).some(text => text.props.children === label),
      )
      .at(-1)!;
  await act(async () => buttonWith('بلاغاتي المفتوحة').props.onPress());
  expect(mockPush).toHaveBeenLastCalledWith('Feedback', {openReports: true});
  const client = createTestQueryClient();
  await act(async () => {
    screen.update(
      withQueryClient(<OpenSupportReports identity="account-7" />, client),
    );
    for (let i = 0; i < 20; i++) await Promise.resolve();
  });
  await act(async () => {
    await new Promise(resolve => setTimeout(resolve, 0));
  });
  expect(publicRequest.get).toHaveBeenCalledWith('feedback', {
    params: {view: 'summary', status_scope: 'open', pagination_mode: 'cursor'},
    signal: expect.anything(),
  });
  await act(async () => buttonWith('بلاغ عن رد المدرّب').props.onPress());
  expect(mockPush).toHaveBeenLastCalledWith('Feedback', {caseId: id});
  await act(async () => screen.unmount());
  client.clear();
});
