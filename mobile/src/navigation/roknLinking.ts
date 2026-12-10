import type {LinkingOptions} from '@react-navigation/native';
import {Linking} from 'react-native';
import appLinks from '../config/contracts/public_app_links.json';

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
  prefixes: ['rokn://', ...appLinks.hosts.map(host => `https://${host}`)],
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
  getStateFromPath(path) {
    const destination = parseRoknDestination(path);
    return destination ? rootResetState(destination) : undefined;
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
