# رُكن · Rokn

Rokn is an Arabic learning platform. Students watch short course lessons, submit projects and discuss their work with the course trainer. The mobile app and the administration dashboard use the same Laravel backend for course access, rewards and payments.

| Working on | Start here |
| --- | --- |
| Tracing a student or staff journey | [خريطة رُكن للفحص](docs/APPLICATION-MAP.md) |
| iOS or Android app | [Mobile setup](mobile/README.md) · [screens](mobile/src/screens) · [API client](mobile/src/services/api) |
| API and business rules | [Backend setup](backend/README.md) · [API routes](backend/routes/api.php) · [application services](backend/app/Services) |
| Administration dashboard | [Operations panel](backend/app/Providers/Filament/OperationsPanelProvider.php) · [Filament screens](backend/app/Filament) · [web routes](backend/routes/web.php) |
| Jobs and scheduling | [Schedule](backend/app/Console/Kernel.php) · [production runbook](backend/PRODUCTION_RUNBOOK.md) |
| Building a release | [Mobile release channels](mobile/RELEASE_CHANNELS.md) · [release and rollback](mobile/docs/RELEASE_PROMOTION_AND_ROLLBACK.md) · [launch checklist in Arabic](docs/LAUNCH-DAY-RUNBOOK-AR.md) |

## Development

Start the API and dashboard using the backend setup above, then configure the app's API URL and start Metro from the mobile directory. Each setup guide lists its toolchain, environment settings and test commands.

[Architecture](ARCHITECTURE.md) describes who owns each write, where data is cached and how the dashboard and mobile app share the same business rules. CI runs from the [repository workflows](.github/workflows).

## Rights

Public visibility is provided for source review. Rights to third-party components are governed by their included licenses.
