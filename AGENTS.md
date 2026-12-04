# Rokn working instructions

Read and follow `.cursor/rules/proven-reference-first.mdc` for every task in this repository.

Reuse established implementations and shipped UX where the task matches. Identify the source, evidence of adoption and the integration Rokn owns.

Preserve approved designs, existing user changes and compatibility across mobile, backend and dashboard. Never claim payment integration or release readiness from unit tests alone.

For a cross-stack review start with the [application map](docs/APPLICATION-MAP.md). Its links connect student and staff journeys to handlers, models and behavior tests.

## Engineering rules

`ARCHITECTURE.md` is the single doctrine: one accepted way per concern across backend, mobile and dashboard, with the tool that enforces it and the convergence counts that may only go down. Follow it; a second way to do the same thing is a defect even when it works.

A readability change should help the next developer find the owner, understand the decision and verify the result. Keep each change independently reviewable. Use task or domain names for headings and explain constraints at the decision point. Keep session history out of maintained prose. Preserve contributor credits, licenses, provider identifiers and build contracts.

Use the pinned Prettier configuration for edited mobile code. Follow the existing Laravel Pint configuration and Blade conventions for the backend and dashboard. Review comments against [Cloudflare’s writing guidance](https://developers.cloudflare.com/style-guide/) and [Google’s review criteria](https://google.github.io/eng-practices/review/reviewer/looking-for.html).

- **Controllers delegate.** An HTTP controller validates, calls one application service, and shapes the response. Transactions, locks, wallet and enrollment writes live in services.
- **One writer per aggregate.** Enrollments are written only through `CourseEnrollmentWriter`, wallet balances only through `WalletService`, order approval only through `OrderLifecycleService`. Add a method to the owner instead of writing the table elsewhere.
- **Lock order is user, then course, then other rows.** Readers that only need a stable course take `sharedLock()`; only publishing takes the course exclusively. Never upgrade a shared lock to exclusive inside one transaction.
- **GET never writes.** Remapping, backfills and repairs belong on write paths, queued jobs or migrations.
- **Merged migrations are append-only.** `database/migration-lock.json` holds their checksums and `MigrationLockTest` fails on any edit. Add a new migration instead; run `php scripts/lock-migrations.php --write` after adding one.
- **Test behaviour, not source text.** New tests go through HTTP, services or rendered views. `SourceTextTestRatchetTest` blocks new source-reading tests; convert listed ones when you touch them.
- **Branch on codes, not messages.** Refusals carry stable codes (`CourseCheckoutRejected`, `KashierCheckoutConflict`); never compare exception text.
- **Delete what you replace.** When a new path supersedes an old one, remove the old code, its routes and its tests in the same change.
- **Small commits.** One concern per commit, named reference in the message. A commit touching hundreds of files cannot be reviewed.
- **Learner-facing AI text** goes through `AiPromptPolicy` and `CoachReplyText`; do not add another prompt or formatter elsewhere.
