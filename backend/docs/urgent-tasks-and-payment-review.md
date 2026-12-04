# Payment review

Staff review findings in the [payment review queue](../app/Filament/Resources/PaymentFindingResource.php).
[PaymentReconciliationReviewService](../app/Services/PaymentReconciliationReviewService.php) locks the finding and checks the editor version before saving a decision.

Only open findings can be resolved or ignored. A closed finding must be reopened
before another decision. New evidence invalidates an old editor version even if
the finding is still open. Notes are trimmed and validated at the write boundary.

Human review changes the finding only. It does not settle an order, change a
wallet balance, verify a provider receipt, or issue compensation. Those operations
retain their separate existing owners.

[Payment review tests](../tests/Feature/PaymentReconciliationDashboardTest.php) cover stale decisions, audit records and the order balance boundary.
