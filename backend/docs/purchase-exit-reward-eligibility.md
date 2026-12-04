# Purchase-exit task eligibility — local source, runtime acceptance pending

## Reference and reuse

Reference: [OneSignal in-app triggers](https://documentation.onesignal.com/docs/en/iam-triggers): audience, action triggers and frequency are distinct; invalidated triggers are removed. [OneSignal's January 2020 adoption report](https://onesignal.com/blog/record-breaking-momentum-and-exceptional-growth-in-2019/) reports more than 10,000 in-app-message customers in 2019. This is historical real adoption, not evidence of Rokn's performance.

This change follows that trigger architecture. No OneSignal SDK or closed-source competitor code was copied. No accessible implementation matching Rokn's course floors, grant/promotion history and indivisible task rewards was found. The original integration reuses Rokn's existing Laravel quote calculator, wallet owner, task/tombstone models and engagement template; no second financial formula or payment flow was introduced.

## Contract

- Only closing course subscription selection before an explicit buy/pay press can request an offer. Authorization errors, cancellation and declined payments are not this audience.
- Buy/pay press consumes this course's exit-offer opportunity immediately, before HTTP or provider launch. Restoring an already pending payment (including a blocking prior checkout) and cancelling it also notify the same owner, so a fresh process cannot misclassify recovery as a first no-attempt close. Showing the offer also consumes it. This is bounded in-process frequency per account/course, not an installation-once or cross-device durable guarantee.
- `/engagement/next` without context retains the existing generic response. With both `course_id` and `access_plan_code`, it returns an additive `purchase_exit` context only for useful course-specific candidates. Incomplete context fails validation; old/generic responses never authorize the new popup.
- The read uses `CourseCheckoutQuoteService::calculate` without funding options, not the durable checkout creation service. It creates no checkout/order/debit/enrollment. Additional useful rewards are the minimum of unpaid shortfall and unused reward capacity after the same promotion allowance, paid floor and current reward allocation used by purchase. An already owned course or unavailable offer has no purchase-exit candidate. Upgrade payments do not use this entry.
- A pending course payment anywhere on the account suppresses the task detour.
- Contextual offers use the existing `NotificationDeliveryPolicy::allowsInbox` marketing audience, honoring the user's offers/news opt-out independently of OS push permission. Generic legacy selection is left unchanged by this audience gate.
- One task selector handles generic and contextual recommendations: active dashboard window/order, usable destination, remaining global capacity, unclaimed ledger/attempt and acquisition tombstones. The complete task credit must fit the configured reward wallet cap; task credit is never silently reduced to its useful course portion.
- Claim and payment still revalidate under their existing write locks. Recommendation is not a reservation of capacity or discount, and cannot promise a specific cash amount or a free course.
- `coin_offer` activation/schedule gates presentation; task amount/order and wallet/promotion settings remain dashboard-owned. Course-exit UI copy is app-owned, not represented as editable template copy. The dashboard hint states this explicitly. The user approved the prototype with heading `اكسب عملات مجانية`, body `تستخدمها في شراء الكورسات`, primary `اكتشف المهام`, secondary `ليس الآن`. It is implemented locally as a centered, vertically scrollable RN Modal card, not a second bottom sheet. Coin-stack uses the same dashboard AppArtwork provider and known-default framing/fallback as welcome; no duplicate image or asset upload was needed.
- Screen focus, foreground, account/course/plan identity, ownership, reopened subscription and payment intent invalidate an in-flight read. Failure quietly omits the optional offer. No background HTTP retry/outbox or fabricated eligibility.

## Acceptance

Verify that a restored payment and a marketing opt-out each suppress the offer.

Authored, not run: backend financial-read-only, useful benefit, wallet full-credit room, saturated promotions/floors, paid coverage, claimed tasks, disabled template, pending recovery, partial context and ownership; mobile no-attempt entry, failed-attempt suppression, once-per-process, unavailable/offline and stale context; mobile response matching/invalid benefit/old backend; real sheet-to-entry restored-pending/cancel/requote/close binding with mocked checkout transport; approved card copy, scrolling/insets, dashboard upload containment/offline fallback and close-before-wallet action.

Final combined gate must execute these tests and prove on phones that closing selection gives one eligible offer, pressing buy never does, navigation/background/account changes cannot surface a stale card, old version 60 remains compatible, and current dashboard/task/payment changes are respected. The local HTML prototype was visibly inspected; actual native pixels/large text/rotation and end-to-end task/payment behavior remain unproven by source review. No tests, build, push or deploy performed for this unit.
