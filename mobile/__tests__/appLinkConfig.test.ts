import fs from 'fs';
import path from 'path';
import renderIntentFilters from '@expo/config-plugins/build/android/IntentFilters';
import appConfig from '../app.json';
import appLinks from '../src/config/contracts/public_app_links.json';
import {parseRoknDestination} from '../src/navigation/deepLinks';

const hosts = appLinks.hosts;
const expectedData = (host: string) => [
  {scheme: 'https'},
  {host},
  ...appLinks.exact_paths.map(routePath => ({path: routePath})),
  {
    pathPattern:
      appLinks.support_path_prefix + '.'.repeat(appLinks.support_case_id_length),
  },
  {pathPrefix: appLinks.course_path_prefix},
];

const matchesConfiguredPath = (
  item: {path?: string; pathPattern?: string; pathPrefix?: string},
  pathname: string,
) =>
  item.path === pathname ||
  (item.pathPrefix !== undefined && pathname.startsWith(item.pathPrefix)) ||
  // The verified filters use Android's simple glob with single-character wildcards.
  (item.pathPattern !== undefined &&
    new RegExp(`^${item.pathPattern}$`).test(pathname));

const claimsByHost = (pathname: string) =>
  appConfig.expo.android.intentFilters.map(filter =>
    filter.data.some(item => matchesConfiguredPath(item, pathname)),
  );

describe('native app-link scope', () => {
  it('keeps Expo generation split into one attribute per data tag', () => {
    const filters = appConfig.expo.android.intentFilters;
    const rendered = renderIntentFilters(filters);
    for (const [index, host] of hosts.entries()) {
      const hostFilter = filters[index];
      expect(hostFilter?.autoVerify).toBe(true);
      expect(hostFilter?.data).toEqual(expectedData(host));
      expect(rendered[index].data?.map(item => item.$)).toEqual(
        expectedData(host).map(item =>
          Object.fromEntries(
            Object.entries(item).map(([key, value]) => [
              `android:${key}`,
              value,
            ]),
          ),
        ),
      );
    }
  });

  it('keeps the checked-in Android manifest path-scoped too', () => {
    const manifest = fs.readFileSync(
      path.resolve(__dirname, '../android/app/src/main/AndroidManifest.xml'),
      'utf8',
    );
    const verifiedFilters = [
      ...manifest.matchAll(
        /<intent-filter android:autoVerify="true">([\s\S]*?)<\/intent-filter>/g,
      ),
    ].map(match => match[1]);
    expect(verifiedFilters).toHaveLength(hosts.length);
    for (const host of hosts) {
      const hostFilter = verifiedFilters.find(filter =>
        filter.includes(`<data android:host="${host}" />`),
      );
      const dataAttributes = [
        ...(hostFilter || '').matchAll(/<data\s+([^>]+?)\s*\/>/g),
      ].map(match => match[1]);
      expect(dataAttributes).toEqual(
        expectedData(host).map(item => {
          const [key, value] = Object.entries(item)[0];
          return `android:${key}="${value}"`;
        }),
      );
    }
  });

  it('keeps Expo and native iOS associated domains in sync', () => {
    expect(appConfig.expo.ios.associatedDomains).toEqual(
      hosts.map(host => `applinks:${host}`),
    );
    const entitlements = fs.readFileSync(
      path.resolve(__dirname, '../ios/Rokn/Rokn.entitlements'),
      'utf8',
    );
    const associatedDomains = [
      ...entitlements.matchAll(/<string>applinks:([^<]+)<\/string>/g),
    ].map(match => match[1]);
    expect(associatedDomains).toEqual(hosts);
  });

  it.each([
    '/@student',
    '/course-evil',
    '/courses/42',
    '/coursesX',
    '/home',
    '/homepage',
    '/contact',
    '/contact-other',
    '/contact/anything',
    `/support/open/${'a'.repeat(64)}`,
  ])('does not claim unrelated website path %s', pathname => {
    expect(claimsByHost(pathname)).toEqual([false, false]);
  });

  it('still claims support cases and canonical lesson links on both hosts', () => {
    expect(claimsByHost('/support/01JY7M7QW9WQQRF4S9V4Z0X7GA')).toEqual([
      true,
      true,
    ]);
    expect(claimsByHost('/course/12/lesson/34')).toEqual([true, true]);
    for (const host of hosts) {
      expect(parseRoknDestination(`https://${host}/course/12/lesson/34`)).toEqual({
        name: 'Reels',
        params: {courseId: '12', lessonId: '34'},
      });
      expect(
        parseRoknDestination(`https://${host}/support/open/${'a'.repeat(64)}`),
      ).toBeNull();
    }
  });
});
