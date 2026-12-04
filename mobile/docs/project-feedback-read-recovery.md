# Project report and discussion read recovery

## Reference and provenance

The reference is Bluesky's shipped native inline error/retry component
[`ErrorMessage`](https://github.com/bluesky-social/social-app/blob/main/src/view/com/util/error/ErrorMessage.tsx).
Its [official Android listing](https://play.google.com/store/apps/details?id=xyz.blueskyweb.app)
shows 10M+ downloads as inspected on 2026-10-04. That proves distribution of the
application, not the success rate of this particular recovery control.

We follow its observable same-surface retry pattern. We do not import or claim
to copy its ALF/Lingui-specific source. Rokn reuses its existing authenticated
thread GET, native Pressable/Text and shared typography and touch-target tokens.

## Defect and scope

An exhausted transcript GET previously asked the learner to close and reopen
the project. With no received transcript, the screen could label a network read
failure as failed report generation. A loaded report's pending reply also had
no in-place read recovery after bounded polling stopped.

`useProjectFeedbackThread` now owns initial hydration, access refresh, pending
polling and explicit retry through one GET lifecycle. Initial hydration retains
three automatic attempts and pending polling retains a bounded thirty-read
cycle. An explicit failed retry is acknowledged immediately, not hidden behind
another hydration backoff cycle. A successful explicit read of a still-pending
reply resumes the bounded polling cycle.

Read failures are separate from message-send errors. The shared native recovery
appears beside an empty report or its existing transcript. It receives only
`retryRead`, never report-generation retry or message-send retry. A received
report and an open discussion remain mounted during access refresh/retry;
continuing the passed course does not depend on a successful transcript read.

Each read failure has a distinct action receipt. Its callback is consumed
synchronously and invalidated on close, background, unmount, context change or
successful read. An old callback cannot restart a closed visit, a recovered
thread or a later failure that happens to have the same displayed text.

## Backend and dashboard contract

No new endpoint, migration, dashboard setting or billing path is required.
`projectRemote.loadProjectFeedbackThread` uses the existing authenticated GET
and account-session boundary. `ProjectController.feedbackThread` verifies thread
ownership. `ProjectFeedbackThreadService.payload` reads the transcript, retains
the initial report outside the recent-message window and exposes current
enrollment permissions/quota. This GET does not generate a report, send a paid
question, grant access or alter balances. Existing dashboard enrollment/reply
settings remain authoritative.

Draft consumption still belongs to the existing acknowledged-request logic
when a GET discovers a message already accepted by the server. Merely reloading
a report without that acknowledgement does not consume the learner's draft.

## Verify the behavior

Background the app during review and return to the report. Check the optional discussion with the keyboard open and with a screen reader.

[projectFeedbackLifecycle.test.tsx](../__tests__/projectFeedbackLifecycle.test.tsx) · [projectPartialReport.test.tsx](../__tests__/projectPartialReport.test.tsx) · [projectJourneyState.test.ts](../__tests__/projectJourneyState.test.ts)
