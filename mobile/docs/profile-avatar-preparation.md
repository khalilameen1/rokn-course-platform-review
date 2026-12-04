# Account avatar preparation and save ownership

The local account editor now shows image preparation and disables both image controls and saving until the native selection and private file copy finish. Cancelling or failing a replacement keeps the previous image. This unit addresses preparation and transfer to saving, not all account editing or release readiness.

## Reference and actual reuse

[Rocket Chat ChangeAvatarView](https://github.com/RocketChat/Rocket.Chat.ReactNative/blob/f505f82d7bd152c5325b70b42c3c68053a7fa9fd/app/views/ChangeAvatarView/index.tsx) keeps selected avatar data separate from submitting it, renders loading and disabled controls during saving, and treats native picker cancellation quietly. Its adjacent ImagePicker.ts and submitHelpers.ts were also read before implementation. [Rocket Chat reports more than 12 million platform users](https://www.rocket.chat/company/about-us); this is adoption evidence for the platform, not a mobile installation count or a performance benchmark.

This is architectural adaptation, not copied source. The reference uses a different image picker and backend protocol and does not supply a matching private file preparation adapter or the rendered preparation phase added here. That gap was disclosed before implementation. Rokn reuses its installed react-native-image-picker, React Navigation focus hook, existing learner draft cache and cleanup, secure session boundaries, RasterImage and Button. No new library, image upload protocol, avatar screen or storage service was introduced.

## Preparation and saving

- One physical picker or copy flight remains locked until its own completion, including after leaving and returning to the mounted editor. Both image buttons expose disabled and busy accessibility state. A spinner and `جارٍ تجهيز الصورة` explain the temporary save restriction; name and portfolio headline remain editable.
- A focus visit and account identity own the selection. Ownership is checked after capturing the session boundary and after native selection and copying. Returning to the screen does not revive the previous visit. Stale results are discarded and stale errors are silent; account boundary checks also reject replacement credentials for the same account.
- The adopted private file has one synchronous owner in avatarUploadRef. File ownership transfers before rendering and unlocking. Saving freezes that file at acceptance and uses it for the request fingerprint, multipart upload, persistence check and cleanup. A retained save callback cannot upload the preceding image merely because the replacement render has not committed.
- Cancellation and selection failure do not replace or delete the previously adopted image. Replacing it releases the predecessor without waiting for deletion to finish. An unadopted late copy is cleaned up, as is the adopted file when the editor unmounts without an active save.

## Backend and dashboard contracts

No backend or dashboard source was changed for this preparation unit. The mobile API still sends profile_image to user/profile with the existing client_request_id, Idempotency-Key and expected_profile_revision. ProfileController retains its 2 MiB raster validation, decode and re-encode, revision lock, idempotent receipt and deletion service. No request is sent while preparation is pending.

The preparation unit did not rewrite dashboard learner views. A subsequent [student avatar presentation unit](../../backend/docs/student-avatar-presentation-parity.md) now binds the student list and profile card to the API's existing canonical accessor. Actual stored image rendering across mobile and dashboard still belongs to the final integration gate.

The subsequent [account save result unit](profile-save-presentation-ownership.md) separates foreground ownership of save alerts and navigation from the native gallery's editor visit. It also settles the canonical saved avatar and revision after departure or reopening without discarding newer edits.

## Verify the behavior

On Android and iOS return from the image picker while a copy is pending. Check denied permission, leaving the screen and choosing another image.

[profileAvatarPreparation.test.tsx](../__tests__/profileAvatarPreparation.test.tsx) · [profileAvatarEditNavigation.test.tsx](../__tests__/profileAvatarEditNavigation.test.tsx)
