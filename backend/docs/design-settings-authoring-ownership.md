# Identity and artwork authoring

`AdminDesignSettingsAuthoringService` owns the singleton design document,
video-link normalization, uploaded artwork references, version checks and receipt
completion. `ArtworkSettings` uses the native Filament form and the shared
creation receipt. `DesignSettingController` only redirects the existing read URL. `DesignSettingsEditorVersion` preserves the
full content hash, including same-second changes.

`DesignSetting::EDITABLE_FIELDS` defines text, color and intro-video input for
the native form, draft recovery and persistence. Uploaded file references remain
separate so restoring a draft cannot inject raw storage URLs.

Images are staged before the database transaction with the shared orphan ledger.
The transaction takes the `design_settings` singleton lock, reads the current
version, saves the new references, schedules reference-aware cleanup of replaced
images and completes the receipt. Cleanup rolls back together with a failed receipt.

Only actual uploaded editor files may replace artwork URLs. Existing untouched
images remain unchanged, external URLs are not treated as local storage keys,
and shared files remain protected until the last reference is removed. Physical
deletion remains the existing cleanup worker's responsibility.

Application coverage is in `AdminDesignSettingsUpdateTest`;
`AppArtworkManagementTest` continues to cover the native-form/public-settings/level
fallback integration.
