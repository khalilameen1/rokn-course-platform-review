# Student support

The account owns its cases on the server. The mobile client reads the paginated
inbox and fetches the selected conversation when the list contains summaries.
A failed refresh keeps the last visible list.

A report or reply stays in the account's draft storage until the server accepts
it. Retries use the same request ID. Draft writes and attachment cleanup are
ordered in `drafts.ts` so a pending save cannot discard an image still in use.
