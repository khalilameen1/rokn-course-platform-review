# Course selection in the dashboard

Use [the content inventory](../app/Services/AdminContentInventoryReadService.php) for authoring targets.
A hidden original course is eligible. A working copy or publication archive is not.
Historical usage and exports keep the target recorded on the code.

`AdminCourseCodeAuthoringService` checks and locks canonical targets for new
batches and edits that activate or change a target. Grant updates follow the
redemption lock order: code before course. Bulk activation locks selected code
rows first and eligible course rows in ID order, and skips obsolete partial or
non-canonical targets. Deactivation and history-preserving deletion remain
available for old records. 

Coupon authoring uses the same inventory rule, with its own transaction and
image lifecycle documented in `coupon-authoring-ownership.md`.

## Course grants

[CourseCodeResource](../app/Filament/Resources/CourseCodeResource.php) restricts new grants to a whole course.
[Form tests](../tests/Feature/AdminCourseCodeFormsTest.php) cover batch validation, used grants and stale edits.
