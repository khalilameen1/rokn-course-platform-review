# Portfolio upload pause and explicit resume

Local source unit. Native/runtime acceptance remains deferred to the final combined gate.

## Established reference and actual reuse

- [Rocket.Chat React Native upload](https://github.com/RocketChat/Rocket.Chat.ReactNative/blob/develop/app/lib/methods/helpers/fileUpload/Upload.ts) uses native XHR upload progress and abort; its [upload progress UI](https://github.com/RocketChat/Rocket.Chat.ReactNative/blob/develop/app/views/RoomView/components/UploadProgress.tsx) provides compact stop/retry controls. [Rocket.Chat's company page](https://www.rocket.chat/company/about-us) reports 12 million platform users; this is not a verified count of mobile users or evidence of Rokn performance.
- This is architectural/observable-flow adaptation, not copied Rocket.Chat code. Its Android Expo upload task and chat-server endpoint do not match Rokn, so neither is imported. No suitable prebuilt implementation matching Rokn's existing durable media outbox, Bunny claims and portfolio publication contract was found; those bindings remain original project integration.
- Actual reuse is the existing Axios `signal`/`onUploadProgress`, React Native XHR `abort`/upload callbacks and AbortController/fetch signal. No new dependency, SDK, provider or parallel upload protocol is introduced.

## One authoritative ownership path

- Explicit pause is saved on the account-scoped durable media outbox, under its existing mutation lock, **before** aborting transport. A failed storage write leaves transport live and shows a retryable error; it never claims the upload stopped.
- All pending siblings inherit the project's pause. Old entries without the optional boolean remain active. Replay skips paused rows and delivery rechecks the live project pause under the same lock, so an old replay list cannot override a saved decision.
- Images propagate signal through entitlement and Axios multipart transport. Video authorization/renewal/claim, provider create/HEAD and native PATCH honor the same delivery controller. Chunk abort detaches listeners; the existing provider URL, claim and confirmed offset remain available to resume.
- A positive accepted server receipt still wins and retires its intent. An aborted/unknown response retains the original UUID/claim for idempotent reconciliation; pausing does not undo an accepted file. Percentage is never publication proof.
- Creation Back/stop uses its upload session after files are durably staged. Its accepted server item/outbox take over file ownership before the editor draft is retired. Preparation is not advertised as cancellable.
- Selected-project upload has a separate mutation owner shared by add/resume. Preparation updates React state even before the picker and keeps selection open; its close control is visibly disabled. Once transfer is active, the one visible stop button and Android Back call the same durable pause. The window stays until the pause result and mutation finish; a later normal close is available. Normal edit/delete closing is unchanged.
- A central mounted/account/selection/generation/mutation guard checks the selected upload before unpausing and starting transport, including after native staging. Teardown cannot start an old selection's bytes or unpause it after delayed entitlement.
- Opening/foregrounding a paused project does not resume it. Details offer `استكمال الرفع` ahead of finalize/share; pending work blocks another media batch and explicit premature publication. Unreadable pending state offers a local reread, not a guessed empty queue. Explicit resume freshly verifies entitlement and removes pause under the same outbox lock before using the ordinary delivery path.

## Backend/dashboard consistency

No new server pause state is needed: pause concerns unaccepted local files. Existing server entitlement, media UUID receipts, video claims/provider readiness and portfolio review/publication remain authoritative. Dashboard approval cannot see client percentage as readiness and no approval/public link is created by pausing or resuming. Existing server APIs stay additive-compatible with version 60; no server deployment was made for this local unit.

## Verify the behavior

On each platform pause during an image upload and a Bunny TUS video upload. Leave, reopen and resume. Check the same flow after changing accounts.

[portfolioUploadPauseBinding.test.tsx](../__tests__/portfolioUploadPauseBinding.test.tsx) · [portfolioUploadSession.test.tsx](../__tests__/portfolioUploadSession.test.tsx)
