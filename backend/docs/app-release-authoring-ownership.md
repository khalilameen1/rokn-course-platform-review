# Release authoring

`AppReleaseAuthoringService` is the write owner for dashboard releases and the
explicit direct-Android bootstrap. Both creation paths acquire the same
platform-scoped singleton lock before comparing channel/platform build numbers
and cross-channel display names. A new direct release cannot bypass the rules
used for a dashboard release. Bootstrap accepts only an exact already-active
retry and never overwrites or reactivates an existing record.

Dashboard updates reload and lock the current row, reject stale editor versions
and preserve platform, distribution channel and build identity. Activation still
requires a usable channel-specific URL and identifier. Active releases must be
deactivated before deletion. The receipt callback shares the creation transaction.
`AppVersionEditorVersion` defines the same field ordering as the prior controller.

The Filament resource owns field validation, platform-specific normalization and
editor state. The dashboard controller only redirects saved links to native pages. The bootstrap command retains environment/channel opt-in guards,
option validation, console messages and exit codes. Neither owns the persistence
rules anymore. `AppReleasePolicyService` remains the read-side channel/link policy;
the model still owns post-commit release/public-settings cache invalidation.

`AppReleaseAuthoringOwnershipTest` covers receipt rollback, shared channel identity,
stale editors, immutable build identity, inactive deletion, incomplete activation,
bootstrap replay and independent iOS numbering. `FilamentAppVersionWorkflowTest`
covers native authoring, while `AppVersionPolicyTest` covers public update checks
and the bootstrap command.

Update checks require the installed build's distribution channel and numeric identity
(`version_code` on Android, `build_number` on iOS). Both platforms compare that
identity with the same forced-hop calculation. Marketing version names are display
labels. Channel-less releases are not an alternate update policy.
`AppReleasePolicyService::isUsableRelease()` owns the identity and download-link
requirements for activation, public download links and update checks.

`AppVersionPolicyTest` covers channel isolation, missing identity, forced hops,
invalid stored links and newer builds whose marketing names sort differently.
