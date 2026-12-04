# Portfolio transfer progress — local source, runtime acceptance pending

## Reference and actual reuse

Starting reference: Rocket.Chat's shipped React Native file-upload flow, [Upload.ts](https://github.com/RocketChat/Rocket.Chat.ReactNative/blob/develop/app/lib/methods/helpers/fileUpload/Upload.ts) and [Upload.android.ts](https://github.com/RocketChat/Rocket.Chat.ReactNative/blob/develop/app/lib/methods/helpers/fileUpload/Upload.android.ts), report native transport sent/expected bytes separately from the request result. Its [upload presentation](https://github.com/RocketChat/Rocket.Chat.ReactNative/blob/develop/app/views/RoomView/components/UploadProgress.tsx) uses a compact progress line and distinct error/retry states. [Rocket.Chat reports over 12 million platform users](https://www.rocket.chat/company/about-us); this is platform adoption, not a verified count of mobile users or a Rokn performance result.

Actual library reuse: the installed Axios client handles image request progress through `onUploadProgress`, including its existing event throttling. Videos reuse React Native's existing native XMLHttpRequest upload-progress events on the existing bounded 4 MiB TUS chunks. This is architecture/visible UX adaptation, not copying Rocket.Chat's source or claiming access to TikTok's code. Rocket.Chat's Expo-specific Android transport is not compatible with this non-Expo application and is not imported. No suitable full implementation of Rokn's TUS claim/idempotency/account outbox contracts was found; the binding/aggregation is original integration around these existing libraries, not a renamed reference implementation.

## One responsibility and preserved contracts

- Foreground create and add-files-to-existing-project use the same progress projection and presentation. Percentage comes from transport events, weighted by payload size, never completed-file count or a timer. For multipart images, the per-request native sent/total fraction is weighted by image file size; this is a transfer percentage, not an exact multipart-wire byte counter.
- Missing/invalid native transport totals use an indeterminate indicator rather than an estimated percentage. File preparation, upload, server attachment and project finalization have separate labels. A fully transmitted image or chunk is not accepted solely on the upload event.
- Video resume starts from the HEAD-confirmed TUS offset. Each chunk still requires the exact returned offset before advancing; authorization refresh and claim remain unchanged. A rejected chunk may legitimately move presentation back to the confirmed offset. No fake high-water retention promise.
- Foreground and replay join one delivery flight and observers receive its latest snapshot, so subscribing does not create a duplicate upload. Progress callbacks (including initial and per-file settlement presentation) cannot fail the content mutation. Mutation/account guards remain outside presentation catches. Late callbacks and old-account events are suppressed; observers retire on flight settlement.
- Existing backend `PortfolioMediaReadinessService`, claim validation, upload entitlement and dashboard preview readiness remain authoritative. Client percentages create no progress endpoint, database status, public approval or fake `ready` state. No backend/dashboard schema or write changes are needed for this transfer-only unit.
- This transfer-progress unit does not itself enable cancellation or pretend background replay has a new always-visible progress screen. The subsequent source-reviewed [pause/resume unit](portfolio-upload-pause-resume.md) now covers durable stop and resumed-project UI: stopping a transfer must not leave automatic replay free to restart it invisibly. Both units remain pending runtime acceptance.

## Verify the behavior

Watch progress during upload and after the last byte leaves the device. Publish only when the server confirms the file.

[portfolioMediaUploadProgress.test.ts](../__tests__/portfolioMediaUploadProgress.test.ts) · [portfolioUploadProgress.test.ts](../__tests__/portfolioUploadProgress.test.ts)
