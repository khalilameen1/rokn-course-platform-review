import {
  getStateFromPath as getNavigationStateFromPath,
  type LinkingOptions,
} from '@react-navigation/native';
import {Linking} from 'react-native';

import {
  externalNavigationVersion,
  latestExternalTap,
  recordLaunchLink,
  recordLinkTap,
} from './externalNavigationTap';
import {openRoknDestination} from './rootNavigation';
import {
  parseRoknDestination,
  resolveInitialUrlWithinDeadline,
  roknDestinationKey,
  type RoknDestination,
} from './deepLinks';
import {rootResetState} from './rootRoutes';
import type {RootStackParamList} from './types';

let lastLink: {key: string; at: number; version: number} | undefined;
let pendingDestination: RoknDestination | null = null;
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

const rememberLink = (destination: RoknDestination) => {
  lastLink = {
    key: roknDestinationKey(destination),
    at: Date.now(),
    version: externalNavigationVersion(),
  };
};

const deliverLateInitialUrl = (url: string | null) => {
  const destination = parseRoknDestination(url);
  if (!destination || !recordLaunchLink()) return;
  rememberLink(destination);
  if (!navigationReady || !openRoknDestination(destination)) {
    pendingDestination = destination;
  }
};

export const resetRoknLinking = () => {
  navigationReady = false;
  pendingDestination = null;
  lastLink = undefined;
};

export const isRoknNavigationReady = () => navigationReady;

export const markRoknNavigationReady = () => {
  navigationReady = true;
};

export const flushLateInitialDestination = () => {
  if (!navigationReady || !pendingDestination) return false;
  const destination = pendingDestination;
  if (latestExternalTap() === 'notification') {
    pendingDestination = null;
    return false;
  }
  if (!openRoknDestination(destination)) return false;
  pendingDestination = null;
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
      rememberLink(destination);
    }
    return url;
  },
  subscribe() {
    const subscription = Linking.addEventListener('url', ({url}) => {
      const destination = parseRoknDestination(url);
      if (!destination) return;
      const age = lastLink ? Date.now() - lastLink.at : Infinity;
      if (
        lastLink &&
        lastLink.key === roknDestinationKey(destination) &&
        lastLink.version === externalNavigationVersion() &&
        age >= 0 &&
        age < WARM_LINK_DEDUPE_MS
      ) {
        return;
      }
      recordLinkTap();
      rememberLink(destination);
      // Use the same reset for every warm tap, including one received before the ref is ready.
      pendingDestination = openRoknDestination(destination)
        ? null
        : destination;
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
