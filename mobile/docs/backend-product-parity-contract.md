# Mobile playback and catalogue APIs

The versioned endpoints are registered in [the API routes](../../backend/routes/api.php).

| Change | Implementation | Behaviour covered |
| --- | --- | --- |
| Resume a course | `GET /api/v1/learning/courses` returns the resume target through [the learning dashboard](../../backend/app/Http/Controllers/API/LearningDashboardController.php). | [Resume target eligibility](../../backend/tests/Feature/LearningDashboardResumeTest.php) |
| Sync playback preferences | `GET` and `PUT /api/v1/user/profile` share playback speed and video quality across devices. [Player preferences](../src/screens/reels/usePlaybackPreferences.ts) apply them on mobile. | [Profile fields and retired settings](../../backend/tests/Feature/AccountPlaybackPreferencesTest.php) |
| Select a video source | [The playback manifest](../../backend/app/Services/PlaybackManifestService.php) describes the available sources. [Player source selection](../src/components/VideoPlayer/video/useVideoSourceSelection.ts) handles quality and fallback. | [Lesson delivery and access](../../backend/tests/Feature/API/LessonMediaDeliveryContractTest.php) |
| Send learner feedback | `POST /api/v1/feedback` goes through [FeedbackController](../../backend/app/Http/Controllers/API/FeedbackController.php). Support staff use [the feedback resource](../../backend/app/Filament/Resources/FeedbackResource.php). | [Anonymous reports and private access](../../backend/tests/Feature/LearnerFeedbackPrivacyTest.php) |
| Search courses | `GET /api/v1/search/courses` uses [CourseSearchController](../../backend/app/Http/Controllers/API/CourseSearchController.php). The catalogue revision keeps pages from different result sets apart. | [Search results and fields exposed](../../backend/tests/Feature/CompactCourseSearchTest.php) |
