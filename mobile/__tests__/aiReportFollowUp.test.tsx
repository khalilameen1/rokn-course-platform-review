import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import {Alert, Text} from 'react-native';
import {AiResponseReportButton} from '../src/components/ui/AiResponseReportButton';
import {publicRequest} from '../src/constants/api';
const mockNavigate = jest.fn();

jest.mock('@react-navigation/native', () => ({
  useNavigation: () => ({navigate: mockNavigate}),
}));
jest.mock('../src/constants/api', () => ({publicRequest: {post: jest.fn()}}));
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: jest.fn(async () => ({
    scope: 'student',
    epoch: 1,
  })),
  assertAccountSessionBoundary: jest.fn(),
}));

it.each(['01ARZ3NDEKTSV4RRFFQ69G5FAV', null])(
  'opens the support destination for receipt %s without another alert',
  async id => {
    const spy = jest.spyOn(Alert, 'alert').mockImplementation(() => {});
    const beforeFollow = jest.fn();
    jest
      .mocked(publicRequest.post)
      .mockResolvedValue({data: {success: true, data: {public_id: id}}});
    let renderer!: TestRenderer.ReactTestRenderer;
    try {
      await act(async () => {
        renderer = TestRenderer.create(
          <AiResponseReportButton
            target={{
              scope: 'project_feedback',
              thread_id: '1',
              message_id: '2',
            }}
            beforeFollow={beforeFollow}
          />,
        );
      });
      act(() =>
        renderer.root
          .findByProps({accessibilityRole: 'button'})
          .props.onPress(),
      );
      const confirm = spy.mock.calls[0][2]![1].onPress!;
      await act(async () => {
        confirm();
      });
      expect(spy).toHaveBeenCalledTimes(1);
      expect(
        renderer.root.findAllByType(Text).map(node => node.props.children),
      ).toContain('وصل بلاغك');
      act(() =>
        renderer.root
          .findByProps({accessibilityRole: 'button'})
          .props.onPress(),
      );
      expect(beforeFollow).toHaveBeenCalledTimes(1);
      expect(mockNavigate).toHaveBeenCalledWith(
        'Feedback',
        id ? {caseId: id} : undefined,
      );
    } finally {
      spy.mockRestore();
      act(() => renderer?.unmount());
    }
  },
);
