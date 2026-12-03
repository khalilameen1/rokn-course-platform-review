import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import {useAppUpdateNotice} from '../src/screens/appInitializer/useAppUpdateNotice';
import {checkAppUpdatePolicy} from '../src/services/appVersionCheck';

jest.mock('../src/services/appVersionCheck', () => ({
  checkAppUpdatePolicy: jest.fn(),
}));

it('retries after a network failure and throttles after an authoritative answer', async () => {
  const check = jest.mocked(checkAppUpdatePolicy);
  check.mockResolvedValueOnce({authoritative: false, notice: null});
  check.mockResolvedValueOnce({authoritative: true, notice: null});
  let refresh!: ReturnType<typeof useAppUpdateNotice>['refresh'];
  function Harness() {
    refresh = useAppUpdateNotice().refresh;
    return null;
  }
  let view!: TestRenderer.ReactTestRenderer;
  await act(async () => {
    view = TestRenderer.create(<Harness />);
  });
  try {
    await act(async () => {
      await refresh();
      await refresh();
      await refresh();
    });
    expect(check).toHaveBeenCalledTimes(2);
  } finally {
    act(() => view.unmount());
  }
});
