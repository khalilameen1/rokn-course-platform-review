# App settings and provider cleanup review

`AppSettings` owns the Filament form and field validation. `SettingsController`
only redirects existing read links to the native settings or staff profile page.
There are no parallel HTTP writes for settings, staff credentials or cleanup approval.
Permission identifiers remain shared with the staff role matrix.

`AdminAppSettingsAuthoringService` owns normalization and atomic persistence of
settings, public social links, encrypted provider keys, plan policy and device
locks. These changes share one transaction.

The writer acquires the settings/design singleton locks and compares the editor
version against freshly loaded rows. `AppSettingsEditorVersion` preserves the
existing ordered hash contract, including provider ciphertext revisions without
exposing the secrets. The editor and the writer use the same version calculation.

Saved provider keys are never hydrated into the form. Submitted keys are used
for the encrypted update and cleared after success. Validation failures do not
flash them into the HTTP session. Empty key inputs preserve existing keys.
An incomplete three-tier policy produces a validation error instead of reading
missing array keys. Existing tier limits and normalization remain enforced.

`AdminBunnyCleanupReviewService` owns individual and bulk video cleanup approval.
Both use one reference check and one approval writer under the candidate row lock.
Single approval reloads current deletion state rather than trusting route binding.
Bulk approval skips already reviewed/deleted rows and orders locks by ID. Neither
entry point deletes media or dispatches remote work: retention and the cleanup
worker's later reference check remain in force.

[Settings tests](../tests/Feature/AdminAppSettingsUpdateTest.php) cover stale editors, atomic writes and secret input handling.
[Cleanup review tests](../tests/Feature/AdminBunnyCleanupReviewOwnershipTest.php) cover review state and media still in use.
