import React from 'react';
import {Linking} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';

import InformationPage from '../src/screens/Informations/InformationPage';
import {
  accountDeletionUrl,
  publicContactUrl,
} from '../src/services/publicLinks';

const mockNavigate = jest.fn();
const mockBrowser = jest.fn();
let mockUser: {api_token: string} | null = null;
jest.mock('@react-navigation/native', () => ({
  useNavigation: () => ({navigate: mockNavigate}),
}));
jest.mock('expo-web-browser', () => ({
  openBrowserAsync: (...args: unknown[]) => mockBrowser(...args),
}));
jest.mock('react-redux', () => ({
  useSelector: (select: Function) => select({auth: {userData: mockUser}}),
}));
jest.mock('../src/components/containers/Containers', () => ({
  Container: ({children}: {children: React.ReactNode}) => children,
  Content: ({children}: {children: React.ReactNode}) => children,
}));
jest.mock('../src/components/ui/PremiumUI', () => ({
  ResponsiveFrame: ({children}: {children: React.ReactNode}) => children,
}));
jest.mock('../src/components/view/HeaderWithBack', () => () => null);
jest.mock('../src/services/publicContent', () => {
  const page = {title: 'عن ركن', sections: [], contact_label: 'تواصل معنا'};
  return {getPublicContent: async () => page, bundledPublicContent: () => page};
});

it.each([false, true])(
  'opens About contact for a signed-in student: %s',
  async signedIn => {
    mockNavigate.mockClear();
    mockBrowser.mockClear();
    mockUser = signedIn ? {api_token: 'account-token'} : null;
    let renderer!: TestRenderer.ReactTestRenderer;
    try {
      await act(async () => {
        renderer = TestRenderer.create(<InformationPage page="about" />);
      });
      const contact = renderer.root.findByProps({accessibilityRole: 'button'});
      await act(async () => contact.props.onPress());
      if (signedIn) {
        expect(mockNavigate).toHaveBeenCalledWith('Feedback');
        expect(mockBrowser).not.toHaveBeenCalled();
      } else {
        expect(mockBrowser).toHaveBeenCalledWith(publicContactUrl);
        expect(mockNavigate).not.toHaveBeenCalled();
      }
    } finally {
      if (renderer) await act(async () => renderer.unmount());
    }
  },
);

it('offers the public account deletion page straight from Privacy Policy', async () => {
  const open = jest.spyOn(Linking, 'openURL').mockResolvedValue(undefined);
  mockUser = null;
  let renderer!: TestRenderer.ReactTestRenderer;
  try {
    await act(async () => {
      renderer = TestRenderer.create(<InformationPage page="privacy" />);
    });
    await act(async () =>
      renderer.root.findByProps({accessibilityRole: 'link'}).props.onPress(),
    );
    expect(open).toHaveBeenCalledWith(accountDeletionUrl);
  } finally {
    if (renderer) await act(async () => renderer.unmount());
    open.mockRestore();
  }
});
