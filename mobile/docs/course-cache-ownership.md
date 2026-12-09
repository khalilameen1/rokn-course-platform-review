# Catalogue and course-details cache

TanStack Query owns the loaded queries. `services/query/catalogueQueries.ts`
owns catalogue paging, revision resets and removal of unavailable courses.
`services/query/persistedQueryPolicies.ts` selects which data can survive an app
restart and validates it on restore. `queryPersistence.ts` applies those policies
through the TanStack AsyncStorage persister and isolates public and account data.

The public browse snapshot contains at most four pages and lives for two hours.
Its policy exports `CATALOGUE_CACHE_MAX_AGE_MS`, also used by catalogue `gcTime`,
so inactive queries cannot disappear before that retention period. Search queries
keep their own normal garbage collection. The two-minute foreground stale time
controls network refresh and is separate from device retention.

Only guest course details are persisted, for up to eight courses and 24 hours.
Restored details exclude the learning envelope and do not establish paid access.
`services/api/courseDetails.ts` requires a fresh response for authenticated reads
and publishes confirmed 404/410 unavailability to remove retired catalogue items.

`queryPersistence.test.tsx`, `homeCatalogueQueryOwnership.test.tsx`,
`courseCatalogueUnavailableRecovery.test.tsx` and `courseDetailsQuery.test.tsx`
cover the storage policies and their query consumers. Device playback and live
server access are separate checks.
