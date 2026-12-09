import {roknLinking} from '../src/navigation/roknLinking';

jest.mock('../src/navigation/rootNavigation', () => ({
  openRoknDestination: jest.fn(() => true),
}));
jest.mock('react-native', () => ({
  Linking: {addEventListener: jest.fn(() => ({remove: jest.fn()}))},
}));

describe('saved library app-link entry', () => {
  it.each(['profile/saved', '/saved'])(
    'opens the saved library above Home on a cold start from %s',
    path => {
      expect(roknLinking.getStateFromPath?.(path, roknLinking.config)).toEqual({
        index: 1,
        routes: [{name: 'Tabs'}, {name: 'SavedLibrary'}],
      });
    },
  );

  it('registers the screen path the old profile tab used to own', () => {
    const screens = roknLinking.config?.screens as Record<string, any>;
    expect(screens.SavedLibrary).toBe('saved');
    expect(screens.Tabs.screens.Profile).toBe('profile/:tab?');
  });
});
