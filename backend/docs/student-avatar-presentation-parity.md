# Student avatar consistency between dashboard and mobile

The local student list and student profile card now read User::profile_image_url, the same accessor returned by StudentProfileResource to the mobile app. Previously both dashboard views used HasPhoto::getImageAttribute, which could prefer a historical featured photo or construct a local asset URL instead of the configured public disk URL. A current learner upload or social avatar could therefore differ from the dashboard image.

## Reference and reuse

[Rocket Chat AvatarContainer](https://github.com/RocketChat/Rocket.Chat.ReactNative/blob/f505f82d7bd152c5325b70b42c3c68053a7fa9fd/app/containers/Avatar/AvatarContainer.tsx) supplies shared user and server information to [Avatar](https://github.com/RocketChat/Rocket.Chat.ReactNative/blob/f505f82d7bd152c5325b70b42c3c68053a7fa9fd/app/containers/Avatar/Avatar.tsx), which uses one getAvatarURL resolver. AvatarContainer, Avatar and useAvatarETag were read before this change. [Rocket Chat reports over 12 million platform users](https://www.rocket.chat/company/about-us), not a mobile installation count.

This change follows the shared resolution principle. No Rocket Chat code, cache invalidation system, database or avatar protocol was copied. The actual reuse is Rokn's existing canonical User accessor and PublicDiskUrl through Laravel Blade. There was no need to write another resolver or introduce a library for two view bindings.

## Scope and contracts

Only the avatar bindings in admin/users/index.blade.php and admin/users/partials/show/profile.blade.php changed. Their existing placeholder, alternative text, CSS classes and escaping remain intact. Neither view can override the current learner profile image with a historical featured relation.

ProfileController, StudentProfileResource, mobile profile parsing, upload validation, private file preparation, revision and receipt handling, storage and cleanup remain unchanged. Teacher portraits, generic HasPhoto consumers and admin authoring commands were not rewritten. Photo-only legacy authoring records are not migrated by this read-side change; the canonical learner policy is still the API's existing policy. This is not a claim that every image writer or legacy record in the project has been audited.

## Independent review and final gate

Independent review accepted the source and authored cases within this consumer scope. It confirmed that the student read models contain the required User columns and that the two views consume the same accessor as the API.

StudentAvatarPresentationParityTest exercises the actual profile API and dashboard routes, not mocked URL resolution. Authored cases cover a real learner raster replacement while a historical featured relation remains, social HTTPS URLs with escaped query parameters, configured public disk CDN URLs with raw and storage-prefixed keys, and placeholders for absent or insecure canonical images. Image assertions target the student image classes so a dashboard header image cannot satisfy them accidentally.

These tests have not been executed. Native device behavior, rendered dashboard verification, tests, lint, build, commit, push and deployment remain deferred to the combined final gate. No database migration or external upload was performed for this unit, and the overall goal remains open.
