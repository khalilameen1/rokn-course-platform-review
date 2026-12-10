import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';

let mockParams: {folderId?: string} | undefined;
let mockUserId = 1;
const mockVisits = jest.fn();

jest.mock('@react-navigation/native', () => ({
  useRoute: () => ({key: 'saved', name: 'SavedLibrary', params: mockParams}),
}));
jest.mock('react-native-safe-area-context', () => ({
  useSafeAreaInsets: () => ({top: 0, bottom: 0, left: 0, right: 0}),
}));
jest.mock('react-redux', () => ({
  useSelector: (select: (state: unknown) => unknown) =>
    select({auth: {userData: {id: mockUserId}}}),
}));
jest.mock('../src/services/accountStorage', () => ({
  sessionIdentityKey: ({id}: {id: number}) => `learner-${id}`,
}));
jest.mock('../src/components/containers/Containers', () => ({
  Container: ({children}: {children: React.ReactNode}) => children,
}));
jest.mock('../src/components/view/HeaderWithBack', () => () => null);
jest.mock('../src/screens/savedLibrary/SavedVideos', () => {
  const ReactModule = require('react') as typeof React;
  return ({initialFolderId}: {initialFolderId?: string}) => {
    ReactModule.useEffect(() => {
      mockVisits(initialFolderId);
    }, [initialFolderId]);
    return null;
  };
});

import SavedLibrary from '../src/screens/SavedLibrary';
import SavedVideos from '../src/screens/savedLibrary/SavedVideos';

describe('saved library route', () => {
  beforeEach(() => {
    mockUserId = 1;
    mockVisits.mockClear();
  });

  it('keeps one opening across account changes and opens a new requested list', async () => {
    mockParams = {folderId: '7'};
    let renderer!: TestRenderer.ReactTestRenderer;
    await act(async () => {
      renderer = TestRenderer.create(<SavedLibrary />);
    });
    try {
      mockUserId = 2;
      await act(async () => renderer.update(<SavedLibrary />));
      expect(mockVisits.mock.calls).toEqual([['7']]);

      mockParams = {folderId: '9'};
      await act(async () => renderer.update(<SavedLibrary />));
      expect(mockVisits.mock.calls).toEqual([['7'], ['9']]);
    } finally {
      await act(async () => renderer.unmount());
    }
  });

  it.each([
    [{folderId: '8'}, '8'],
    [undefined, undefined],
  ])('opens with params %p on list %p', async (params, folderId) => {
    mockParams = params;
    let renderer!: TestRenderer.ReactTestRenderer;
    await act(async () => {
      renderer = TestRenderer.create(<SavedLibrary />);
    });
    try {
      expect(renderer.root.findByType(SavedVideos).props.initialFolderId).toBe(
        folderId,
      );
    } finally {
      await act(async () => renderer.unmount());
    }
  });
});
