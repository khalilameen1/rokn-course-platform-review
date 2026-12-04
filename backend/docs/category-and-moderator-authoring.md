# Content staff accounts

[ModeratorResource](../app/Filament/Resources/ModeratorResource.php) edits staff accounts.
Course classifications have a [separate editor](../app/Filament/Resources/ClassificationResource.php).

`AdminModeratorAuthoringService` owns content-staff account writes and receipt
atomicity. It forces the moderator role at creation, rechecks role and editor
version under lock for updates, increments the profile revision and changes
credentials only with explicit `manage_credentials` intent. Email verification
is cleared only when the normalized address changes.

[Staff account tests](../tests/Feature/AdminModeratorManagementTest.php) cover the write service.
[Editor tests](../tests/Feature/FilamentModeratorWorkflowTest.php) cover the Filament workflow.
