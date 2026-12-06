import {
  getStateFromPath as getNavigationStateFromPath,
  type LinkingOptions,
} from '@react-navigation/native';
import {Linking} from 'react-native';

import {latestExternalTap, recordLaunchLink, recordLinkTap} from './externalNavigationTap';
import {openRoknDestination} from './rootNavigation';
import {
  parseRoknDestination,
  resolveInitialUrlWithinDeadline,
  roknDestinationKey,
  type RoknDestination,
} from './deepLinks';
import {rootResetState} from './rootRoutes';
import type {RootStackParamList} from './types';

let lastDeliveredDestination = '';
let lastDeliveredAt = 0;
let lateInitialDestination: RoknDestination | null = null;
// The native launch URL is read once per process and can resolve after a later tap.
let navigationReady = false;
const WARM_LINK_DEDUPE_MS = 1_500;
let initialAppUrlFlight: Promise<string | null> | null = null;

/** One native cold-start read shared by navigation and OAuth recovery. */
export const getInitialAppUrl = () => {
  if (!initialAppUrlFlight) {
    initialAppUrlFlight = Linking.getInitialURL().catch(() => null);
  }
  return initialAppUrlFlight;
};

const rememberDeliveredDestination = (destination: RoknDestination) => {
  lastDeliveredDestination = roknDestinationKey(destination);
  lastDeliveredAt = Date.now();
};

const deliverLateInitialUrl = (url: string | null) => {
  const destination = parseRoknDestination(url);
  if (!destination || !recordLaunchLink()) return;
  rememberDeliveredDestination(destination);
  if (!navigationReady || !openRoknDestination(destination)) {
    lateInitialDestination = destination;
  }
};

export const resetRoknLinking = () => {
  navigationReady = false;
  lateInitialDestination = null;
};

export const isRoknNavigationReady = () => navigationReady;

export const markRoknNavigationReady = () => {
  navigationReady = true;
};

export const flushLateInitialDestination = () => {
  if (!navigationReady || !lateInitialDestination) return false;
  const destination = lateInitialDestination;
  if (latestExternalTap() === 'notification') {
    lateInitialDestination = null;
    return false;
  }
  if (!openRoknDestination(destination)) return false;
  lateInitialDestination = null;
  return true;
};

export const roknLinking: LinkingOptions<RootStackParamList> = {
  prefixes: ['rokn://', 'https://rokn.app', 'https://www.rokn.app'],
  async getInitialURL() {
    const url = await resolveInitialUrlWithinDeadline(
      getInitialAppUrl(),
      deliverLateInitialUrl,
    );
    const destination = parseRoknDestination(url);
    if (destination) {
      if (!recordLaunchLink()) return null;
      rememberDeliveredDestination(destination);
    }
    return url;
  },
  subscribe(listener) {
    const subscription = Linking.addEventListener('url', ({url}) => {
      const destination = parseRoknDestination(url);
      if (!destination) return;
      recordLinkTap();
      lateInitialDestination = null;
      const destinationKey = roknDestinationKey(destination);
      const now = Date.now();

      if (openRoknDestination(destination)) {
        lastDeliveredDestination = destinationKey;
        lastDeliveredAt = now;
        return;
      }
      if (!navigationReady) lateInitialDestination = destination;
      if (
        destinationKey === lastDeliveredDestination &&
        now - lastDeliveredAt >= 0 &&
        now - lastDeliveredAt < WARM_LINK_DEDUPE_MS
      ) {
        return;
      }
      lastDeliveredDestination = destinationKey;
      lastDeliveredAt = now;
      listener(url);
    });
    return () => subscription.remove();
  },
  filter: url => parseRoknDestination(url) !== null,
  getStateFromPath(path, options) {
    const destination = parseRoknDestination(path);
    if (!destination) return undefined;
    if (destination.name === 'Feedback') {
      return rootResetState(destination);
    }
    const normalizedPath =
      destination.name === 'Home'
        ? 'home'
        : destination.name === 'Profile'
        ? `profile${
            destination.params?.tab ? `/${destination.params.tab}` : ''
          }`
        : destination.name === 'Wallet'
        ? 'wallet'
        : destination.name === 'SavedLibrary'
        ? 'saved'
        : destination.name === 'CourseDetails'
        ? `course/${destination.params.courseId}`
        : destination.params.projectId
        ? `course/${destination.params.courseId}/watch?projectId=${destination.params.projectId}`
        : destination.params.lessonId
        ? `course/${destination.params.courseId}/watch?lessonId=${destination.params.lessonId}`
        : `course/${destination.params.courseId}/watch${
            destination.params.reelId ? `/${destination.params.reelId}` : ''
          }`;
    const state = getNavigationStateFromPath(normalizedPath, options);
    // Home, Profile and Wallet resolve inside the bottom tabs, whose router
    // keeps Home as the Back target. Other screens open above the tabs.
    if (!state?.routes?.length || state.routes[0]?.name === 'Tabs') {
      return state;
    }
    return {
      ...state,
      index: state.routes.length,
      routes: [{name: 'Tabs' as const}, ...state.routes],
    };
  },
  config: {
    screens: {
      Tabs: {
        screens: {
          Home: 'home',
          Profile: 'profile/:tab?',
          Wallet: 'wallet',
        },
      },
      CourseDetails: 'course/:courseId',
      Reels: 'course/:courseId/watch/:reelId?',
      SavedLibrary: 'saved',
      Feedback: 'support/:caseId',
    },
  },
};
