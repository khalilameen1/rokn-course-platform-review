import type {RootStackParamList, RootTabName} from './types';

// Keep loaders lazy so importing the access policy never evaluates a screen.
export const accountTabScreens = [
  {
    name: 'MyCorner',
    getComponent: () => require('../screens/MyCorner').default,
  },
  {name: 'Wallet', getComponent: () => require('../screens/Wallet').default},
  {name: 'Profile', getComponent: () => require('../screens/Profile').default},
] as const satisfies readonly {
  name: RootTabName;
  getComponent: () => unknown;
}[];

export const accountStackScreens = [
  {
    name: 'Feedback',
    getComponent: () => require('../screens/Feedback').default,
  },
  {
    name: 'EditAccount',
    getComponent: () => require('../screens/EditAccount').default,
  },
  {
    name: 'CourseCertificate',
    getComponent: () => require('../screens/CourseCertificate').default,
  },
  {
    name: 'Notifications',
    getComponent: () => require('../screens/Notifications').default,
  },
  {
    name: 'DeviceSessions',
    getComponent: () => require('../screens/DeviceSessions').default,
  },
  {
    name: 'SavedLibrary',
    getComponent: () => require('../screens/SavedLibrary').default,
  },
] as const satisfies readonly {
  name: keyof RootStackParamList;
  getComponent: () => unknown;
}[];

type AccountScreenName =
  | (typeof accountTabScreens)[number]['name']
  | (typeof accountStackScreens)[number]['name'];

export const requiresAccountSession = (name: string): name is AccountScreenName =>
  accountTabScreens.some(screen => screen.name === name) ||
  accountStackScreens.some(screen => screen.name === name);
