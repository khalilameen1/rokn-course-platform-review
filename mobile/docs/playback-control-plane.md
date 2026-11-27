# Rokn playback control plane

This layer keeps Bunny as the media provider and makes Rokn the authority that
decides whether, how, and for whom a lesson plays.

## Runtime contract

1. An authenticated learner opens an accessible lesson.
2. `POST /api/v1/lessons/{lesson}/playback-manifest` checks the existing course
   and module entitlement policy.
3. The backend returns a short-lived signed HLS URL, only qualities known to
   exist, media readiness, and a UUID playback session.
4. The app keeps that session in memory and attaches an increasing `sequence`
   to watch-history heartbeats.
5. The backend ignores duplicate or out-of-order samples before they reach
   learning evidence or rewards. Resume position is monotonic across devices.

The existing course video URL remains a temporary compatibility fallback if
the manifest control plane is unreachable. It must not be treated as the
source of truth by new clients.

## Media lifecycle

`lesson_media_states.status` is one of:

- `unknown`: legacy media has not been probed yet.
- `processing`: upload exists but usable renditions are not confirmed.
- `ready`: Bunny reports a playable rendition.
- `failed`: source is missing or the provider reports a failed encode.

New and replaced uploads enter `processing`. Media Health can probe an item
without publishing or changing the lesson pointer. Explicit course publishing
is blocked when a known media state is not `ready`; already-published legacy
courses are not silently unpublished.

## Compatibility and rollback

- No payment, wallet, grant, chat, certificate, project, or portfolio schema is
  changed.
- Legacy clients may continue sending watch history without a session; they
  retain the previous server-qualified evidence rules.
- Removing the manifest request from the app restores the former playback path.
- The migration rollback drops only playback sessions and media-health state;
  lesson and progress records remain intact.
- P2P distribution, federation, server-side transcoding, downloads, and
  subtitles are intentionally outside this layer.

## Deployment order

1. Deploy backend code.
2. Run the new migration.
3. Probe the media items shown in Product Operations and resolve failures.
4. Publish the mobile build.
5. Watch `media_attention`, playback sessions, provider errors, and duplicate
   sequence rates during rollout.

## Playback preferences when offline

Quality and speed changes take effect locally without waiting for the profile
API. Signed-in accounts first persist a coalescing command in
`@rokn/pending-playback-preferences/v1` under the existing account scope.
Guest preferences remain local. This is preference synchronization, not an
offline entitlement, purchase, or media download mechanism.

The architectural reference is Expensify's
[Offline UX Pattern A](https://github.com/Expensify/App/blob/main/contributingGuides/philosophies/OFFLINE.md).
Its [published app](https://play.google.com/store/apps/details?id=org.me.mobiexpensifyg&hl=en-US)
lists more than one million downloads. Rokn does not copy Expensify API or Onyx
source code: this implementation uses Rokn's existing account boundaries,
AsyncStorage, keyed native write queue, and profile endpoint.

Actual library reuse is `@react-native-community/netinfo` 11.5.2 for connectivity
events. Expensify's [package manifest](https://github.com/Expensify/App/blob/main/package.json)
uses the same library at 11.4.1; Rokn uses the version listed for
[Expo SDK 55](https://docs.expo.dev/versions/v55.0.0/sdk/netinfo/), not Expensify's
exact version. The upstream MIT license is preserved in
`scripts/licenses/upstream/react-native-netinfo-11.5.2-LICENSE`.

The local write queue never owns a network request. Settings toggle transactions
are ordered independently by account and field; their native writes alone use
the shared preference queue. A slow privacy or notification request therefore
cannot prevent a playback change from reaching durable storage.

Playback synchronization has one HTTP worker per account. An acknowledgement
retires only its persisted revision after the local cache is valid. A newer
edit is drained by the worker rather than erased by an older response. Failed
HTTP, cache repair, or journal deletion leaves the command for recovery at app
entry, foreground return, or connectivity restoration. Reads that started
while a command was pending cannot overwrite it with an older profile response.
Session epoch checks prevent old responses from touching a replacement session.

No backend or dashboard schema change is required. The existing profile update
accepts partial quality and speed fields, including the `data_saver` to `360p`
API mapping. Backend profile tests have been authored for persistence, repeated
partial updates, and rejected values; this is not a claim that they have run.

## Final preference verification

Source changes and regression cases are local. Runtime acceptance is deferred
to the requested combined final gate. It must include:

- Installing the locked dependency and checking Android and iOS native linking,
  including the iOS lockfile.
- Regenerating and verifying the package and native third-party notices. The
  preserved upstream license does not replace the generated app inventory.
- Running playback journal, settings ordering, readiness, and backend profile
  tests, plus the release type, lint, and compatibility checks.
- On a device, editing quality and speed offline, terminating and reopening the
  app, reconnecting while an old request is pending, and switching accounts.
- Verifying that a pending notification or privacy request does not delay the
  durable playback write, and that failed notification activation retains the
  existing permission retry behavior.
