# Store receipt recovery

Course subscriptions open Kashier for the course order. Store builds recover previously purchased wallet receipts when the learner signs in or the app returns to the foreground.

- `nativeStoreBilling` connects to the store and checks outstanding purchases against the signed-in account. Pending purchases remain with the store.
- `nativeStoreReceipt` shares verification between listener and foreground recovery. The backend verifies the account, credits the wallet and authorizes finalization. Apple transactions finish on the device. A Google receipt consumed by the server is already final. Old course hints are removed after finalization.
- `nativeStoreCredits` delivers the confirmed wallet change to the current account once per receipt.

After checking the provider, operators can acknowledge a store notification with `php artisan store:review-notification {provider} {event} --note="statement reference"`. The command records the review separately from receipt processing.
