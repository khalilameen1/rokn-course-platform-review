# Course video uploads

Uppy Dashboard handles video selection, metadata, progress and retries in the course studio. The same adapter serves the video field in the Filament reel editor and the bulk upload action on a module. Its source is `resources/js/admin/course-studio-reel-queue.js`. Edit the source and publish the browser bundle with `npm run build:admin-vendor-assets`.

## Saving a reel

Bunny grants a signed upload to one staff member, course, section and authoring revision. The transfer uses tus-js-client to renew the signature and continue from the provider's last confirmed offset. Browser resume records are scoped by account, course, editor or module, tab, file identity and revision. A duplicated tab cannot take ownership of an unfinished upload.

The Filament video field marks a replacement as pending as soon as a file is selected. It provides a claim to the form only after the transfer completes. Closing the editor stops the active transfer. Selecting the same file in the same revision can resume it.

The bulk action processes numbered filenames in natural order. Each confirmed save advances the course revision, so it allocates the next upload only after the previous save. `course-studio-queued-lesson.js` submits the title, module and claim with a creation intent. On a lost response it looks up the existing receipt before attempting another creation. A terminal claim error requires a fresh allocation. Uploading again after an unconfirmed save keeps the creation intent.

## Verification

From `backend` run `npm run test:admin-upload` for resume ownership, expiry and transport behavior. The Playwright studio specs `bunny-direct-upload-recovery.browser.mjs` and `course-studio-reel-queue.browser.mjs` cover the single-file field and the bulk picker in Chrome with a local provider fixture. `CourseReelUploadQueueTest` exercises revision and claim validation on the Laravel endpoint.
