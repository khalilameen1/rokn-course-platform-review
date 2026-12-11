# خريطة رُكن للفحص

اختار الرحلة من الفهرس واتبع الطلب من نقطة الدخول لحد مصدر البيانات وافتح اختبار السلوك قبل اقتراح تعديل

خط أساس خريطة الرحلات `57bb9fd6` ومراجعة العلاقات عند `24b45883`<br>
الخريطة تشمل كل مسارات API المسجلة في Laravel عند خط الأساس ومداخل الويب المرتبطة بالرحلات ومداخل الإدارة في Filament والداش<br>
خانة البيانات بتحدد الموديلات اللي تراجعها في الرحلة والجدول اللي Eloquent بيربطه بكل موديل<br>
الاختبار المرتبط دليل على مكان فحص السلوك وحالة الفحص المقترحة ممكن تحتاج جهاز أو بوابة اختبار

[حالات الرحلات وتغيّر النتيجة حسب ترتيب الأحداث](JOURNEY-STATES.md)

[مكتبات ركن حسب الوظيفة واستخدامها في الكود](OPEN-SOURCE.md)

**الدخول والتصفح**<br>
[فتح التطبيق وتحديثه](#startup) · [الرئيسية والفهرس والبحث](#catalogue) · [الدخول والجلسات](#sessions) · [الملف الشخصي وحذف الحساب](#account)

**الشراء والمكافآت**<br>
[اختيار الاشتراك والترقية](#checkout) · [كود المنحة](#grants) · [الدفع الخارجي والرجوع للتطبيق](#kashier) · [إيصالات المتاجر](#stores) · [رصيد المكافآت والمهام](#wallet) · [الاستمرارية والإنجاز](#streak)

**التعلم والمحتوى**<br>
[تشغيل الريلز وجهوزية الفيديو](#playback) · [تقدم الطالب وركني وسجل المشاهدة](#progress) · [المحفوظات](#saved) · [مرفقات الكورس وتقييمه](#course-extras) · [شات المدرب](#coach) · [تسليم المشروع وتقييمه](#submission) · [تقرير المشروع ومناقشته](#report) · [البرتفوليو من المسودة للنشر](#portfolio) · [الشهادة ورابط التحقق](#certificate)

**التواصل والتشغيل**<br>
[الإشعارات ورسائل الرئيسية](#inbox) · [المساعدة والبلاغات](#support) · [الإعدادات والمحتوى المنشور](#settings) · [قياس الاستخدام والتحليلات](#analytics) · [صحة الخدمة والتشغيل](#health)

**الداش والموقع**<br>
[تأليف الكورس ونشره](#studio) · [إدارة الفريق والصلاحيات](#staff) · [الحسابات وتقرير المبيعات](#finance) · [الموقع والروابط اللي بتفتح التطبيق](#public-web)

في Antigravity افتح فولدر المشروع واستخدم `/rokn-map` مع اسم الرحلة أو وصف المشكلة<br>
[تعليمات فحص الرحلة](../.agents/skills/rokn-map/SKILL.md)

## دليل التصاميم داخل التطبيق

[معرض قبل وبعد المحفوظ مع الفرع](../docs/design-reviews/index.html)

الأرقام بنفس ترتيب جولات مراجعة الواجهات الـ٤٦ وتشمل الشاشات والنوافذ والحالات الفرعية
العمود الأول يفتح رحلة الميزة والعمود الأخير يفتح التنفيذ في النسخة المحلية
العرض على جهاز فعلي له فحص مستقل في [دليل الإطلاق](../docs/LAUNCH-DAY-RUNBOOK-AR.md)

<details>
<summary>عرض دليل الواجهات الـ٤٦</summary>

| الجولة والواجهة | التفصيلة اللي تراجعها | مكان التنفيذ |
| --- | --- | --- |
| ١ [الشهادة داخل التطبيق](#certificate) | عرض الشهادة ومشاركتها وتنزيلها | [CertificateContent](../mobile/src/screens/Profile/certificates/CertificateContent.tsx) |
| ٢ [شاشة البدء](#startup) | الانتقال من الشعار للرئيسية | [StartupExperience](../mobile/src/screens/appInitializer/StartupExperience.tsx) |
| ٣ [الرئيسية والبحث](#catalogue) | غلاف الكورس البطل وزره وتناسق عناوين الكورسات ونتائج البحث | [HomeCatalogueFeed](../mobile/src/screens/home/HomeCatalogueFeed.tsx) · [SearchAssist](../mobile/src/components/search/SearchAssist.tsx) |
| ٤ [الدخول](#sessions) | العلامة المرتبطة بخيار الدخول وروابط الشروط | [SocialAuthView](../mobile/src/components/auth/SocialAuthView.tsx) |
| ٥ [ركني](#progress) | استكمل وشريط التقدم لكل كورس وإضافة قائمة من علامة الزائد | [CourseShelf](../mobile/src/screens/myCorner/CourseShelf.tsx) · [SavedPreview](../mobile/src/screens/myCorner/SavedPreview.tsx) |
| ٦ [مكافآتي](#wallet) | الرقم بجوار العملات وأزرار المهام حسب الفعل وسهم موحد للتفاصيل والمهام المكتملة | [WalletView](../mobile/src/screens/wallet/WalletView.tsx) · [RewardsTaskList](../mobile/src/screens/wallet/RewardsTaskList.tsx) |
| ٧ [حسابي](#account) | تبويبا الأعمال والشهادات والإجراءات الخاصة بكل تبويب | [index](../mobile/src/screens/Profile/index.tsx) · [Certificates](../mobile/src/screens/Profile/Certificates.tsx) |
| ٨ [تفاصيل الكورس](#catalogue) | معاينة الغلاف واسم مقدم الكورس والنبذة عنه | [index](../mobile/src/screens/CourseDetails/index.tsx) · [CourseAbout](../mobile/src/screens/CourseDetails/details/CourseAbout.tsx) |
| ٩ [مشغل الريلز](#playback) | الفيديو الرأسي وأزرار المشغل فوقه | [FeedRow](../mobile/src/components/VideoPlayer/FeedRow.tsx) · [FeedActions](../mobile/src/components/VideoPlayer/feedSideBar/FeedActions.tsx) · [VideoChrome](../mobile/src/components/VideoPlayer/video/VideoChrome.tsx) |
| ١٠ [المحفوظات](#saved) | إنشاء قائمة من العنوان وحذف القائمة من خياراتها | [SavedVideos](../mobile/src/screens/savedLibrary/SavedVideos.tsx) |
| ١١ [الإشعارات](#inbox) | تمييز غير المقروء ووجهة الإشعار وعرض نص الإشعار المعلوماتي | [Notifications](../mobile/src/screens/Notifications.tsx) |
| ١٢ [الإعدادات](#settings) | الوصول لتعديل الحساب وترتيب تفضيلات المشاهدة | [Settings](../mobile/src/screens/Settings.tsx) · [SettingsSections](../mobile/src/screens/settings/SettingsSections.tsx) |
| ١٣ [تعديل الحساب](#account) | بيانات الحساب والمسميات وسبب تعطّل زر الحفظ | [EditAccount](../mobile/src/screens/EditAccount.tsx) |
| ١٤ [الأجهزة المسجلة](#sessions) | تمييز الجهاز الحالي وتحديد الجلسة عند تسجيل الخروج | [DeviceSessions](../mobile/src/screens/DeviceSessions.tsx) |
| ١٥ [الدعم](#support) | فتح محادثات الدعم العامة في Chatwoot أو متابعة بلاغ محتوى محدد من رابطه | [Feedback](../mobile/src/screens/Feedback.tsx) |
| ١٦ [عن رُكن](#settings) | النص المعروض عن الخدمة والاشتراك | [InformationPage](../mobile/src/screens/Informations/InformationPage.tsx) · [about](../backend/resources/lang/ar/about.php) |
| ١٧ [سياسة الخصوصية](#settings) | الفهرس والانتقال إلى بند وقراءة الوثيقة كاملة | [InformationPage](../mobile/src/screens/Informations/InformationPage.tsx) · [publicPages.ar](../mobile/src/content/publicPages.ar.json) |
| ١٨ [شروط الاستخدام](#settings) | فهرس البنود والوصول لسياسة الاسترجاع | [InformationPage](../mobile/src/screens/Informations/InformationPage.tsx) · [publicPages.ar](../mobile/src/content/publicPages.ar.json) |
| ١٩ [سياسة الاسترجاع](#settings) | حالات الدفع وخطوات الطلب ومدخل الدعم | [InformationPage](../mobile/src/screens/Informations/InformationPage.tsx) · [returns](../backend/resources/lang/ar/returns.php) |
| ٢٠ [تحديث التطبيق](#startup) | رسالة التحديث وحالة تعذّر فتح المتجر | [AppUpdateGate](../mobile/src/components/AppUpdateGate.tsx) |
| ٢١ [تنبيه صلاحية الكورس](#checkout) | تنبيه الميزة غير المتاحة والمحاولة والرجوع للمشاهدة | [CourseAccessNotice](../mobile/src/components/CourseAccessNotice.tsx) |
| ٢٢ [اختيار الاشتراك](#checkout) | فروق الاشتراكات وحالة نجاح الشراء وبدء الكورس | [CourseSubscriptionSheet](../mobile/src/components/CourseSubscriptionSheet.tsx) |
| ٢٣ [ترقية الاشتراك](#checkout) | فرق السعر والخيار المتاح عند الترقية | [FullTrackUpgradeSheet](../mobile/src/components/FullTrackUpgradeSheet.tsx) |
| ٢٤ [جودة الفيديو](#playback) | القيمة المختارة في المشغل وفي الإعدادات | [FeedHeader](../mobile/src/components/VideoPlayer/FeedHeader.tsx) · [SettingsChoiceModal](../mobile/src/components/settings/SettingsChoiceModal.tsx) |
| ٢٥ [موعد التذكير](#settings) | عرض الموعد المحفوظ داخل النافذة وخارجها | [SettingsChoiceModal](../mobile/src/components/settings/SettingsChoiceModal.tsx) · [settingsData](../mobile/src/screens/settings/settingsData.ts) |
| ٢٦ [إذن الإشعارات](#inbox) | الإجراء المتاح عند إغلاق الإذن أو تعذر التفعيل | [NotificationPermissionPrimer](../mobile/src/components/ui/NotificationPermissionPrimer.tsx) |
| ٢٧ [تنزيل المرفق](#course-extras) | الفرق بين إخفاء النافذة وإلغاء التنزيل | [AttachmentDownloadNoticeHost](../mobile/src/components/VideoPlayer/AttachmentDownloadNoticeHost.tsx) |
| ٢٨ [شات المدرب](#coach) | عنوان المحادثة والرسائل وحقل الكتابة وحالات صلاحية الشات | [CourseChatOverlay](../mobile/src/components/VideoPlayer/CourseChatOverlay.tsx) · [CourseChatConversation](../mobile/src/components/VideoPlayer/courseChat/CourseChatConversation.tsx) · [CourseChatGate](../mobile/src/components/VideoPlayer/courseChat/CourseChatGate.tsx) |
| ٢٩ [فهرس المشغل](#playback) | الوحدة الحالية والمقطع والمشروع ومقابلهما في فهرس الكورس | [CourseIndex](../mobile/src/components/VideoPlayer/feedSideBar/CourseIndex.tsx) · [Lessons](../mobile/src/screens/CourseDetails/Lessons.tsx) |
| ٣٠ [حفظ الريل في قائمة](#saved) | مكان حفظ الدرس وعلامة الزائد لإنشاء قائمة | [FeedSideBar](../mobile/src/components/VideoPlayer/FeedSideBar.tsx) · [useSavedFolderPicker](../mobile/src/components/VideoPlayer/feedSideBar/useSavedFolderPicker.ts) |
| ٣١ [ملفات الكورس](#course-extras) | نسخ رابط ملف الكمبيوتر وتنزيل ملف الموبايل من المدخلين | [ContentFiles](../mobile/src/screens/CourseDetails/details/ContentFiles.tsx) · [CourseFiles](../mobile/src/components/VideoPlayer/feedSideBar/CourseFiles.tsx) |
| ٣٢ [معاينة صورة الدعم](#support) | عرض المرفق كاملًا وإعادة المحاولة عند التعذر | [FeedbackConversation](../mobile/src/screens/feedback/FeedbackConversation.tsx) |
| ٣٣ [الهدية الترحيبية](#inbox) | استلام الهدية بتسجيل الدخول أو متابعة التصفح كزائر | [HomeOverlays](../mobile/src/screens/home/HomeOverlays.tsx) |
| ٣٤ [محتوى جديد](#inbox) | شارة الغلاف وعنوان الكورس وإجراء البدء وحالة تعذر الصورة | [HomeOverlays](../mobile/src/screens/home/HomeOverlays.tsx) |
| ٣٥ [إصدار الشهادة](#certificate) | الاسم الثلاثي بالعربي قبل الإصدار وفتح الشهادة الصادرة | [CourseCertificate](../mobile/src/screens/CourseCertificate.tsx) · [CertificateContent](../mobile/src/screens/Profile/certificates/CertificateContent.tsx) |
| ٣٦ [رمز مشاركة البرتفوليو](#portfolio) | اسم صاحب الملف وحجم الرمز وإغلاق النافذة | [index](../mobile/src/screens/Profile/index.tsx) |
| ٣٧ [كيف يعمل الرصيد](#wallet) | فتح الشرح من نفس الصفحة وتوضيح استخدام المكافآت | [WalletView](../mobile/src/screens/wallet/WalletView.tsx) |
| ٣٨ [حركات الرصيد](#wallet) | تاريخ الحركة وحالة تعذر تحديث السجل | [RewardsDetailsSheet](../mobile/src/screens/wallet/RewardsDetailsSheet.tsx) |
| ٣٩ [اكتشف المهام](#checkout) | الدخول للمهام أو إغلاق العرض بعد الخروج من اختيار الاشتراك | [CourseRetentionDialog](../mobile/src/screens/CourseDetails/details/CourseRetentionDialog.tsx) |
| ٤٠ [تفاصيل مشروع البرتفوليو](#portfolio) | عرض المشروع ومشاركته وفتح خياراته | [PortfolioGalleryView](../mobile/src/screens/Profile/gallery/PortfolioGalleryView.tsx) |
| ٤١ [إضافة مشروع للبرتفوليو](#portfolio) | اختيار الملفات والوصف وحالة رفع الملفات | [PortfolioGalleryView](../mobile/src/screens/Profile/gallery/PortfolioGalleryView.tsx) |
| ٤٢ [بيانات البرتفوليو](#portfolio) | مكان تعديل المسمى المهني وإزالة مدخل تعديل المهارات من العرض | [PortfolioGalleryView](../mobile/src/screens/Profile/gallery/PortfolioGalleryView.tsx) · [EditAccount](../mobile/src/screens/EditAccount.tsx) |
| ٤٣ [تسليم المشروع](#submission) | طرق التسليم وإرشاد طول النص عند الحاجة | [ProjectSubmissionEditor](../mobile/src/components/VideoPlayer/projectTransition/ProjectSubmissionEditor.tsx) |
| ٤٤ [تقرير المشروع](#report) | اسم المشروع والنتيجة والتقرير ثم السؤال الاختياري | [ProjectFeedbackPanel](../mobile/src/components/VideoPlayer/projectTransition/ProjectFeedbackPanel.tsx) |
| ٤٥ [تواصل معنا](#support) | فتح محادثات الدعم العامة بجلسة Chatwoot | [SupportInbox](../mobile/src/screens/feedback/SupportInbox.tsx) |
| ٤٦ [متابعة بلاغ محتوى](#support) | فتح البلاغ المحدد من رابط التأكيد أو الإشعار أو من بلاغاتي المفتوحة | [Feedback](../mobile/src/screens/Feedback.tsx) |

</details>

ورقة الشهادة نفسها لها [مولّد الإصدار](../backend/app/Services/CertificateArtworkRenderer.php) وهو منفصل عن شاشة عرضها
ستايل الحالات المشترك في [PremiumUI](../mobile/src/components/ui/PremiumUI.tsx) والألوان والمحاذاة في [designSystem](../mobile/src/constants/designSystem.ts)
الشارات في [قسم الإنجازات](../mobile/src/screens/myCorner/ProfessionalProgress.tsx) وأيقونة المتجر في [إعداد التطبيق](../mobile/app.json)
صفحة الهبوط لها [تنسيق الموقع](../backend/public/css/landing.css) وإدخال ملفات الكورس في الداش له [نموذج المرفق](../backend/resources/views/admin/course-pdfs/partials/form.blade.php)

## قبل ما تبدأ

اقرأ [قواعد ملكية البيانات](../ARCHITECTURE.md) لما نفس القيمة تظهر في أكتر من شاشة<br>
ادخل من [مسارات الموبايل](../mobile/src/navigation/rootRoutes.ts) أو [مسارات API](../backend/routes/api.php) أو [مسارات الويب والداش](../backend/routes/web.php)<br>
لو النتيجة بتظهر بعد ما الطلب خلص ارجع لـ [مواعيد الاسترداد](../backend/app/Console/Kernel.php) و[إعداد الطوابير](../backend/config/queue.php) و[إعداد Horizon](../backend/config/horizon.php)<br>
لو بتفحص إصدار على جهاز حدد المنصة وقناة الإصدار وحالة تسجيل الدخول والاشتراك وإصدار الكورس قبل المقارنة

من فولدر `backend` وبعد تثبيت اعتماديات المشروع شغّل الفحص المحلي عند تغيير المسارات أو نقل الملفات

```sh
php scripts/check-application-map.php
node --test scripts/tests/application-map.test.mjs
php artisan route:list -vv --path=api/v1/course-checkouts
vendor/bin/phpunit --filter CourseCheckoutServiceTest
```

ومن فولدر `mobile` تقدر تشغل اختبار الرحلة لوحده

```sh
npx jest --runInBand --runTestsByPath __tests__/courseSubscriptionCheckout.test.tsx
```

لتحديث الخريطة عدّل رحلة الميزة وروابطها في الملف ده وشغّل الفحص مرة تانية<br>
الفحص بيطابق المسار والمعالج وجدول الموديل وبيبلغ عن أي مسار API جديد مالوش مكان في الخريطة<br>
تحت استدعاءات مباشرة السهم بيربط المسار أو دالة الباك باستدعاء موجود في جسم الدالة وقد يكون مشروط بحالة الطلب<br>
الخدمات المرتبطة مراجع للتتبّع اليدوي وقد تكون أبعد من المعالج بخطوات<br>
بعد اسم المعالج بتظهر بوابات الميزة والمشاركة وإيقاف الكتابة أثناء الاسترداد حسب تسجيل Laravel ولعرض كل شروط الدخول والتقييد استخدم أمر route:list اللي فوق

في مراجعة إجراءات الداش استخدمنا مراجع مستقل بنطاق `concerns` من [GSD Map Codebase](https://github.com/open-gsd/gsd-core/blob/b3ca3c6a83f0bc6bbd5743842498afc72e4126da/skills/gsd-map-codebase/SKILL.md)
الأمثلة اللي تحت بتتبع تصرف الموظف لحد أثره عند الطالب ومسارات الداش المختارة تخص الإجراءات المذكورة في كل رحلة

## لو جاي من بلاغ طالب

**دفع ورجع للكورس ولسه مقفول**

ابدأ من [الدفع الخارجي](#kashier) برقم الطلب وشوف التسوية ثم حركة المحفظة ثم [الاشتراك](#checkout) وصلاحية نفس الطالب في نفس الكورس
الرجوع من Chrome وحده ما يثبتش إن التسوية حصلت
المسؤول عن كتابة الرصيد هو [WalletService](../backend/app/Services/WalletService.php) وعن كتابة الالتحاق [CourseEnrollmentWriter](../backend/app/Services/CourseEnrollmentWriter.php)

**رسالة المدرب فضلت معلقة**

تتبّع `client_request_id` في [طلب الشات](#coach) من لحظة الإرسال لحد استعلام الحالة
[مهمة توليد الرد](../backend/app/Jobs/GenerateCourseChatReply.php) بتقرأ اسم الطابور من `queue.channels.ai_chat` والقيمة الافتراضية `ai-chat`
[الجدولة](../backend/app/Console/Kernel.php) بتطلب استرداد الأدوار المعلقة كل خمس ثواني
نجاح فحص HTTP وحده ما يقيسش تنفيذ المهمة أو استجابة المزوّد

**الطالب رجع للمشروع ومش عارف التسليم وصل ولا لأ**

ابدأ من [تسليم المشروع](#submission) بنفس `client_submission_id` قبل ما تعيد إرسال الملفات
[معالج التسليم والاستعلام](../backend/app/Http/Controllers/API/ProjectController.php) بيقبل مفتاح التكرار وبيبحث عن التسليم المسجل
لو التسليم موجود والتقرير متأخر انقل الفحص لـ [التقرير ومناقشته](#report)

**الشارة متسجلة وشكلها أو مكانها غلط**

افحص علاقة `earnedLevels` في [User](../backend/app/Models/User.php) وجدول الربط `user_level` وقارن `course_id` و`earned_at` بنفس الكورس
بعدها اتبع `earned_badges` من [بيانات البروفايل](../backend/app/Http/Resources/StudentProfileResource.php) لحد [ركني](../mobile/src/screens/MyCorner.tsx)
تعديل الصورة في [إدارة المستويات](../backend/app/Filament/Resources/LevelResource.php) منفصل عن منح الشارة و[اختبار منح شارة الكورس](../backend/tests/Feature/CourseLevelBadgeTest.php) هو نقطة البداية لو المشكلة في الاستحقاق

**الشهادة صدرت لكن الصورة أو اللينك مختلف**

ابدأ من [رحلة الشهادة](#certificate) وافصل قرار الاستحقاق عن نسخة البيانات المحفوظة وقت الإصدار وعن [رسم الصورة](../backend/app/Services/CertificateArtworkRenderer.php)
افتح رابط الشهادة العام ثم وجهة QR كل واحد لوحده

**التعديل موجود في الداش والطالب لسه شايف النسخة القديمة**

ابدأ من [المسودة والنشر](#studio) ثم [الرئيسية والتفاصيل](#catalogue) بنفس الطالب
افحص [اختيار نسخة الكورس للطالب](../backend/app/Services/CourseRevisionResolver.php) قبل ما تعتبر اختلاف المحتوى مشكلة كاش
رقم النسخة المنشورة مصدره `Course::publishedRevision` في [موديل الكورس](../backend/app/Models/Course.php) وتستخدمه القراءة والتشغيل وسجل المشاهدة والشهادة والدفع
السعر الأدنى وحالة المجانية وإتاحة الشات في الكتالوج ترجع إلى `CourseAccessPlanService::catalogueFacts` باستخدام بيانات الاستعلام أو الفئات المحمّلة من غير جلب إضافي لكل كارت
الموبايل يعرض `is_free` في الكارت من خلال `isFree` ويحفظ نفس القيمة في كاش الكتالوج من غير استنتاجها من السعر
فحص النسخة وقت التنفيذ يظل داخل قفل المعاملة ولا يعتمد على رقم أرسله العميل
صلاحية جلسة التشغيل مصدرها [PlaybackSession](../backend/app/Models/PlaybackSession.php) ويستخدمها قبول المشاهدة وتجديد الرابط واستكمال النسخة المؤرشفة
مهلة إغلاق الجلسة غير النشطة تظل إعدادًا تشغيليًا مستقلًا عن عمر الجلسة الأقصى

<a id="startup"></a>

## فتح التطبيق وتحديثه

**حالة للفحص**<br>
افتح بعد تحديث فوق نسخة قديمة ثم افصل الشبكة وسجّل أي انتظار يخص قرار التحديث وأي انتظار يخص الكتالوج

**ابدأ من**<br>
[AppInitializer.tsx](../mobile/src/screens/AppInitializer.tsx)

[appVersionPolicy.ts](../mobile/src/services/appVersionPolicy.ts) يفك رد التحديث مرة واحدة ويرجع صلاحية القرار والرسالة معًا
[appVersionCheck.ts](../mobile/src/services/appVersionCheck.ts) يرسل الطلب ويحفظ تأجيل التحديث الاختياري
قناة التوزيع ورقم البناء مطلوبان ولا يوجد تخمين للقناة أو مقارنة باسم الإصدار التسويقي

**استدعاءات مباشرة**

- [AppReleasePolicyService::activeVersions](../backend/app/Services/AppReleasePolicyService.php) ← `POST /api/v1/app/check-version`

**البيانات**<br>
[AppVersion](../backend/app/Models/AppVersion.php) → `app_versions`

**الداش**<br>
[AppVersionResource](../backend/app/Filament/Resources/AppVersionResource.php)

**اختبارات قريبة**<br>
[AppVersionPolicyTest.php](../backend/tests/Feature/AppVersionPolicyTest.php) · [startupCoverLifecycle.test.tsx](../mobile/__tests__/startupCoverLifecycle.test.tsx)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`POST /api/v1/app/check-version`](../backend/app/Http/Controllers/API/AppVersionController.php) → `checkVersion`

</details>

<a id="catalogue"></a>

## الرئيسية والفهرس والبحث

الموظف يرتب الوحدات والريلز ومشاريع العبور في [محرر الفهرس](../backend/app/Livewire/CourseOutline.php) ورفع الفيديو المفرد والدفعات يمر عبر [Uppy في استوديو الكورس](../backend/resources/js/admin/course-studio-reel-queue.js)
مدة العرض في الكتالوج والداش وتفاصيل المقطع والحفظ تستخدم قياس الفيديو المرتبط بالدرس حاليًا أو المدة المكتوبة في الاستوديو إذا لم يوجد قياس له
مدة العرض مستقلة عن سماح التشغيل وإثبات المشاهدة
تظهر معاينة الكورس من المقاطع اللي يسمح مخطط الكورس بتشغيلها ويقرأ التطبيق نفس المخطط عند فتح التفاصيل

**حالة للفحص**<br>
انشر تعديل اسم كورس ثم قارنه في الرئيسية والبحث وتفاصيل الكورس بنفس حساب الطالب

**ابدأ من**<br>
[useHomeCatalogue.ts](../mobile/src/screens/home/useHomeCatalogue.ts) · [useHomeSearch.ts](../mobile/src/screens/home/useHomeSearch.ts) · [index.tsx](../mobile/src/screens/CourseDetails/index.tsx)

[صفحات الكتالوج](../mobile/src/services/query/cataloguePagination.ts) تبدأ من صفحة النسخة الجديدة لما الخادم يعيد بداية القائمة أثناء التحديث أو جلب المزيد ويستخدم التخزين المحلي نفس القرار

[رقم نسخة الكتالوج](../backend/app/Services/CourseCatalogueRevisionService.php) يربط قراءة الكروت والبحث والتصنيفات بنفس النسخة ويعرض البيانات الحالية من قاعدة البيانات لما مخزن النسخ يتعذر
[مسار التصنيفات](../backend/app/Http/Controllers/API/ClassificationController.php) يستخدم فحص نسخة الكتالوج نفسه ويعيد القراءة مرة عند النشر أثناء الطلب عشان يرجع التصنيفات برقم النسخة اللي اتقرت منها.

[حالة الوسائط](../backend/app/Models/LessonMediaState.php) تحدّث النسخة عند تغيّر التحقق من المصدر وتحتفظ بنفس النسخة لو اتغيّر وقت إعادة الفحص بس
فهرس المسار وركني يرتّبوا المستويات المتاحة من نفس [إسقاط المسار](../backend/app/Models/Path.php) للكورسات المنشورة الظاهرة. بطاقة الكورس المعلن عنه قبل النشر تظهر في الفهرس، ومستوَاه يبقى متاحًا عند نشر كورس فيه.

**استدعاءات مباشرة**

- [CourseCatalogueQueryService::readStablePage](../backend/app/Services/CourseCatalogueQueryService.php) ← `GET /api/v1/classifications`
- [CourseReadService::readStablePublishedPayload](../backend/app/Services/CourseReadService.php) ← `GET /api/v1/courses/{courseId}/details`
- [CourseSearchService::results](../backend/app/Services/CourseSearchService.php) ← `GET /api/v1/search/courses`

**البيانات**<br>
[Course](../backend/app/Models/Course.php) → `courses` · [CourseModule](../backend/app/Models/CourseModule.php) → `course_modules` · [CourseSection](../backend/app/Models/CourseSection.php) → `course_sections` · [CourseAuthoringRevision](../backend/app/Models/CourseAuthoringRevision.php) → `course_authoring_revisions`

**الداش**<br>
[ContentWorkspace](../backend/app/Filament/Pages/ContentWorkspace.php) · [ClassificationResource](../backend/app/Filament/Resources/ClassificationResource.php)

**اختبارات قريبة**<br>
[CourseCatalogueRevisionOwnershipTest.php](../backend/tests/Feature/CourseCatalogueRevisionOwnershipTest.php) · [CompactCourseSearchTest.php](../backend/tests/Feature/CompactCourseSearchTest.php) · [homeSearchResultSettlement.test.tsx](../mobile/__tests__/homeSearchResultSettlement.test.tsx)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/v1/classifications`](../backend/app/Http/Controllers/API/ClassificationController.php) → `index`
- [`GET /api/v1/courses/list`](../backend/app/Http/Controllers/API/CourseController.php) → `listCourses`
- [`GET /api/v1/courses/{courseId}/details`](../backend/app/Http/Controllers/API/CourseController.php) → `viewCourseDetails`
- [`GET /api/v1/grades`](../backend/app/Http/Controllers/API/GradeController.php) → `index`
- [`GET /api/v1/grades/{grade}`](../backend/app/Http/Controllers/API/GradeController.php) → `show`
- [`GET /api/v1/grades/{grade}/courses`](../backend/app/Http/Controllers/API/GradeController.php) → `courses`
- [`GET /api/v1/paths`](../backend/app/Http/Controllers/API/PathController.php) → `index`
- [`GET /api/v1/paths/{path}`](../backend/app/Http/Controllers/API/PathController.php) → `show`
- [`GET /api/v1/search/courses`](../backend/app/Http/Controllers/API/CourseSearchController.php) → `__invoke`
- [`GET /api/v1/user/paths`](../backend/app/Http/Controllers/API/PathController.php) → `userPaths`

</details>

<a id="sessions"></a>

`SocialOAuthAttempt` يملك شروط صلاحية الحالة ورمز الاستكمال ويستخدمها `SocialOAuthAttemptService` في القراءة والتنفيذ تحت القفل
إيصال الدخول المكتمل يظل قابلًا للاستلام خلال الصلاحية لكنه لا يسمح بإصدار جلسة ثانية
`SocialOAuthAttemptLifecycleTest` يغطي حدود الصلاحية وتبديل مالك التنفيذ واستلام الإيصال


## الدخول والجلسات

ربط هويات الطالب مصدره `SocialAccount` ومزوّد الدخول الخاص بكل جلسة مصدره `ApiToken`
إعادة التحقق وسياج حذف الحساب يستخدمان الربط الموثّق ومكافأة الترحيب تستقبل مزوّد المحاولة الموثّقة صراحة

`mobile/src/services/socialAuthAttemptIdentity.ts` يحدد هوية محاولة الدخول للتخزين والاستكمال واستعادة الجلسة
تغيير رابط الرجوع أو إضافة إيصال الجلسة لا ينشئ محاولة جديدة وتظل إعادة التحقق مختلفة عن تسجيل الدخول
فحوص الاستبدال والحذف المشروط في `secureSession.test.ts` وفحوص الاستكمال والاستعادة تغطي المستهلكين
[الجلسة](../mobile/src/services/secureSession.ts) تحدد معرّف الحساب للمشاهد والبيانات المحلية
[التخزين المحلي](../mobile/src/services/accountStorage.ts) يخصص للجلسة السارية التي ينقصها معرّف الحساب نطاقًا منفصلًا بمفتاح مشتق من الجلسة
[مجموعة الشاشات](../mobile/src/navigation/Navigation.tsx) تستخدم معرّف الجلسة لتبدأ من الصفحة الرئيسية فور تبديل الحساب، ثم تطبق الرجوع المحفوظ للحساب الجديد عند وجوده
استكمال دخول الزائر يحفظ الوجهة الآمنة اللي كان فاتحها أو الوجهة المطلوبة في شاشة الدخول
الرابط اللي الطالب فتحه أثناء جلسة الزائر له أولوية على رجوع دخول أو دفع اتحفظ قبله

الشاشات الخاصة تتسجل في `mobile/src/navigation/accountScreens.ts` ويُشتق منها قرار الرجوع للزائر بعد إلغاء الدخول
المسارات العامة للكورس ومعاينة الريلز تظل خارج بوابة الحساب

إنهاء الجلسة على الجهاز في [accountExit](../mobile/src/services/accountExit.ts)
الشبكة تطلب معالجة انتهاء الصلاحية والإعدادات تطلب الخروج أو الحذف من نفس الخدمة
[أخطاء ملكية الجلسة](../mobile/src/services/accountSessionErrors.ts) توحّد رموز تغيّر الحساب المستخدمة في الشبكة والشاشات وطوابير العمل. كل مستهلك يحتفظ بنطاق الإلغاء المناسب له.
انتهاء الصلاحية يحفظ وجهة الرجوع من خلال إيصال الدخول المشترك ويوقف تنظيف الجلسة لو اتأكد دخول جديد أثناء الحفظ
شاشة الدخول تستخدم الجلسة الحالية من `secureSession` عند المتابعة أو الإغلاق وتعيد قراءتها بعد انتظار تنظيف محاولة الدخول
نسخة الحساب المعروضة في Redux لا تستبدل نتيجة التخزين الآمن بعد اكتمال قراءته
الحالات في `socialAuthDismissal.test.tsx` تشمل استرجاع الحساب أثناء الإغلاق واستبداله أو إنهاءه قبل تحديث الواجهة

**حالة للفحص**<br>
بدّل الحساب ثم افتح الأجهزة وتأكد إن أي رد متأخر من الحساب الأول مابيظهرش في التاني

**ابدأ من**<br>
[Login.tsx](../mobile/src/screens/Login.tsx) · [useSessionBootstrap.ts](../mobile/src/screens/appInitializer/useSessionBootstrap.ts) · [DeviceSessions.tsx](../mobile/src/screens/DeviceSessions.tsx)

**استدعاءات مباشرة**

- [NativeLoginSessionService::recoverReauthentication](../backend/app/Services/NativeLoginSessionService.php) ← `POST /api/v1/social-login`
- [NativeSessionRotationService::refresh](../backend/app/Services/NativeSessionRotationService.php) ← `POST /api/v1/session/refresh`

Sanctum مسؤول عن إصدار توكن الدخول والتحقق منه عبر [HasApiTokens](../backend/app/Traits/HasApiTokens.php)
سياسة الجهاز وإبطال الجلسة ومدة صلاحيتها في [ApiTokenPolicy](../backend/app/Auth/ApiTokenPolicy.php)
تدوير الجلسة يظل تحت قفل خدمة الجلسات
`DeviceLoginService::purgeExpiredSessions` ينظف الجلسات على دفعات ويعيد فحص انتهاء الصلاحية تحت قفل الحساب
عرض الأجهزة وتجديد الجلسة والتنظيف يستخدمون نطاق `ApiToken::whereHasNotExpired` ولا توجد صلاحية دائمة لتاريخ انتهاء مفقود
إزالة Push بعد التنظيف تستخدم نفس قرار إزالة التسجيل بعد إنهاء جلسة الجهاز

**البيانات**<br>
[User](../backend/app/Models/User.php) → `users` · [SocialAccount](../backend/app/Models/SocialAccount.php) → `social_accounts` · [ApiToken](../backend/app/Models/ApiToken.php) → `api_tokens`

**الداش**<br>
[DeviceSessions](../backend/app/Filament/Pages/DeviceSessions.php)

**اختبارات قريبة**<br>
[NativeLoginSessionOwnershipTest.php](../backend/tests/Feature/NativeLoginSessionOwnershipTest.php) · [deviceSessionsAccountSwitch.test.tsx](../mobile/__tests__/deviceSessionsAccountSwitch.test.tsx)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/v1/auth-methods`](../backend/app/Http/Controllers/API/SignController.php) → `authMethods`
- [`POST /api/v1/logout`](../backend/app/Http/Controllers/API/SignController.php) → `logout`
- [`POST /api/v1/session/refresh`](../backend/app/Http/Controllers/API/NativeSessionController.php) → `refresh`
- [`POST /api/v1/session/revoke`](../backend/app/Http/Controllers/API/NativeSessionController.php) → `revoke`
- [`POST /api/v1/social-auth/google/android`](../backend/app/Http/Controllers/API/SocialOAuthController.php) → `startGoogleAndroid`
- [`POST /api/v1/social-auth/broker/logout`](../backend/app/Http/Controllers/API/StudentBrokerLogoutController.php) → `__invoke`
- [`POST /api/v1/social-auth/complete`](../backend/app/Http/Controllers/API/SocialOAuthController.php) → `complete`
- [`POST /api/v1/social-auth/reauthenticate`](../backend/app/Http/Controllers/API/SocialOAuthController.php) → `complete`
- [`GET /api/v1/social-auth/{socialProvider}/callback`](../backend/app/Http/Controllers/API/SocialOAuthController.php) → `callback`
- [`GET /api/v1/social-auth/{socialProvider}/start`](../backend/app/Http/Controllers/API/SocialOAuthController.php) → `start`
- [`POST /api/v1/social-login`](../backend/app/Http/Controllers/API/SignController.php) → `socialLogin`
- [`POST /api/v1/social-login/reauthenticate`](../backend/app/Http/Controllers/API/SignController.php) → `socialLogin`
- [`GET /api/v1/user/sessions`](../backend/app/Http/Controllers/API/UserSessionController.php) → `index`
- [`DELETE /api/v1/user/sessions`](../backend/app/Http/Controllers/API/UserSessionController.php) → `destroyOthers`
- [`DELETE /api/v1/user/sessions/{sessionId}`](../backend/app/Http/Controllers/API/UserSessionController.php) → `destroy`

</details>

<a id="account"></a>

## الملف الشخصي وحذف الحساب

**حالة للفحص**<br>
راجع أثر الحذف على الجلسة والملفات المرفوعة وإيصال الحذف كل واحد له مسار مختلف

حذف الحساب يعتمد على مخطط الترحيلات الحالي ويثبت مسح البيانات الشخصية داخل معاملة واحدة
مراجع الملفات تفضل خاصة لحد نجاح التنظيف بعد تثبيت المعاملة واختبارات الحذف تستخدم نفس الترحيلات بدل جداول مختصرة

قاعدة تغيير اسم الطالب في [LearnerDisplayName](../backend/app/Support/LearnerDisplayName.php) وتستخدمها خدمة البروفايل ومحرر الطالب في الداش بعد قفل السجل
إرسال الاسم دون تغييره يحافظ على القيم الموجودة وتغيير الاسم يلغي الأسماء المترجمة التي قد تخفيه
قرار السماح بالتعديل ونسخة السجل وإيصال إعادة المحاولة تظل لدى خدمة الحفظ

حقول قراءة الاسم يحددها [User::displayNameColumns](../backend/app/Models/User.php) مع نفس ترتيب الاسم الذي يعرضه الحساب
تستخدمها مراجعة المشروعات والدعم والأجهزة والعمليات وسجل المنح وتصدير الطلاب بدل اختيار حقول اسم مختلفة لكل شاشة
البحث في الاسم يمر عبر [AdminStudentSearch::nameContains](../backend/app/Support/AdminStudentSearch.php) مع بقاء قواعد البحث بالبريد والهاتف وصلاحيات الاطلاع كما هي
المراجع غير المصرّح له بهوية الطالب يستلم المعرّف فقط ولا تُحمّل له حقول الاسم

**ابدأ من**<br>
[EditAccount.tsx](../mobile/src/screens/EditAccount.tsx) · [Settings.tsx](../mobile/src/screens/Settings.tsx)

**استدعاءات مباشرة**

- [StudentProfileService::replaceInterests](../backend/app/Services/StudentProfileService.php) ← `POST /api/v1/user/interests`
- [AccountDeletionService::delete](../backend/app/Services/AccountDeletionService.php) ← `POST /api/v1/delete-account`
- [AccountDeletionReceiptService::confirmed](../backend/app/Services/AccountDeletionReceiptService.php) ← `GET /api/v1/account-deletion/receipt`

**البيانات**<br>
[User](../backend/app/Models/User.php) → `users` · [AccountFileDeletion](../backend/app/Models/AccountFileDeletion.php) → `account_file_deletions` · [ProfileUpdateReceipt](../backend/app/Models/ProfileUpdateReceipt.php) → `profile_update_receipts`

**الداش**<br>
[StudentResource](../backend/app/Filament/Resources/StudentResource.php)

**اختبارات قريبة**<br>
[AccountDeletionOutboxTest.php](../backend/tests/Feature/AccountDeletionOutboxTest.php) · [AccountUploadedContentErasureTest.php](../backend/tests/Feature/AccountUploadedContentErasureTest.php) · [AccountDeletionEndpointTest.php](../backend/tests/Feature/API/AccountDeletionEndpointTest.php)

**تنفيذ في الخلفية**<br>
[DeleteAccountFile.php](../backend/app/Jobs/DeleteAccountFile.php) · [CleanupDeletedAccountPortfolioMedia.php](../backend/app/Jobs/CleanupDeletedAccountPortfolioMedia.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/v1/account-deletion/receipt`](../backend/app/Http/Controllers/API/SignController.php) → `accountDeletionReceipt`
- [`POST /api/v1/delete-account`](../backend/app/Http/Controllers/API/SignController.php) → `deleteAccount`
- [`POST /api/v1/user/interests`](../backend/app/Http/Controllers/API/ProfileController.php) → `updateInterests`
- [`GET /api/v1/user/profile`](../backend/app/Http/Controllers/API/ProfileController.php) → `index`
- [`PUT /api/v1/user/profile`](../backend/app/Http/Controllers/API/ProfileController.php) → `update`
- [`POST /api/v1/user/profile`](../backend/app/Http/Controllers/API/ProfileController.php) → `update`

</details>

<a id="checkout"></a>

## اختيار الاشتراك والترقية

شرط الاشتراك النشط في [CourseEnrollment](../backend/app/Models/CourseEnrollment.php) تستخدمه الإتاحة وعدّ الطلاب والتذكير وجمهور الإشعارات والتقرير التجاري
فحص الحق وقت التغيير وتسوية الدفع يظل تحت القفل

شراء الكورس يفتح الصلاحية من طلب كاشير نفسه عبر `CourseCashOrder` والمنحة تُصرف عبر `CourseCodeRedemptionService`
لا يوجد مسار اعتماد طلب يدوي بديل لمنح الكورس
ونتيجة تسوية كاشير تستخدم `Order::isFinanciallyEffective` قبل إغلاق ملاحظات التسوية حتى يظل أثر الاسترداد ضمن نفس الحكم المالي

وقف الشراء الجديد يسمح باستكمال دفعة سبق تفويضها أما أثناء استعادة قاعدة البيانات فيقرأ زر التحقق حالة الطلب المحفوظة فقط

**حالة للفحص**<br>
قارن أول شراء بالترقية من Basic وراجع فرق السعر وحساب المكافآت قبل تأكيد الصلاحية

**ابدأ من**<br>
[useCourseSubscriptionCheckout.ts](../mobile/src/hooks/useCourseSubscriptionCheckout.ts) · [courseCheckout.ts](../mobile/src/services/api/courseCheckout.ts) · [courseUpgrade.ts](../mobile/src/services/api/courseUpgrade.ts)

**استدعاءات مباشرة**

- [CourseCheckoutService::create](../backend/app/Services/CourseCheckoutService.php) ← `POST /api/v1/course-checkouts`
- [CourseCheckoutService::authorize](../backend/app/Services/CourseCheckoutService.php) ← `POST /api/v1/course-checkouts/{checkout}/authorize`
- [CoursePlanUpgradeQuoteService::quote](../backend/app/Services/CoursePlanUpgradeQuoteService.php) ← `GET /api/v1/courses/{course}/full-track-upgrade`

`CoursePlanUpgradeQuoteService` يقرأ التحاق الطالب الحالي بعد قفل قراءة الطالب ثم الكورس ويبني العرض من `CoursePlanUpgradeEligibilityService`. لو الطالب ما اختارش خطة، العرض بيختار أول خطة من نفس القائمة المعروضة. عند الشراء يتعاد التحقق من التحاقه والخطة في معاملة الـcheckout.
عروض الشراء والترقية تخص دفع الكورس نفسه. الطلب المحفوظ يحتفظ بسعره ويمكن استكماله لو فيه حقول باقات من إصدار سابق.
[CourseBrowserPaymentService](../backend/app/Services/CourseBrowserPaymentService.php) يتحقق من حالة المحاولة الحالية والموعد المسجل على طلب الدفع قبل توقيع الرابط. رد الاشتراك يسمح بإعادة فتح الدفع لما الرابط يتصدر، ونتيجة التحقق من كاشير تقدر تمنع إعادة الفتح أثناء انتظار التأكيد.
مصالحة كاشير المجدولة تكمل التسوية من دليل المزوّد. استئناف التطبيق يتحقق من نفس الطلب ويقرأ حق الطالب بعد تسويته.

**خدمات مرتبطة بالرحلة**<br>
[CourseEnrollmentWriter](../backend/app/Services/CourseEnrollmentWriter.php)

**البيانات**<br>
[CourseCheckout](../backend/app/Models/CourseCheckout.php) → `course_checkouts` · [CourseAccessPlan](../backend/app/Models/CourseAccessPlan.php) → `course_access_plans` · [CourseEnrollment](../backend/app/Models/CourseEnrollment.php) → `course_enrollments`

**الداش**<br>
[ContentWorkspace](../backend/app/Filament/Pages/ContentWorkspace.php) · [OrderResource](../backend/app/Filament/Resources/OrderResource.php)

**اختبارات قريبة**<br>
[CourseCheckoutServiceTest.php](../backend/tests/Feature/CourseCheckoutServiceTest.php) · [CoursePlanOwnershipTest.php](../backend/tests/Feature/CoursePlanOwnershipTest.php) · [courseSubscriptionCheckout.test.tsx](../mobile/__tests__/courseSubscriptionCheckout.test.tsx)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/v1/course-checkouts`](../backend/app/Http/Controllers/API/CourseCheckoutController.php) → `latest`
- [`POST /api/v1/course-checkouts`](../backend/app/Http/Controllers/API/CourseCheckoutController.php) → `create` · `product.feature:checkout`
- [`GET /api/v1/course-checkouts/{checkout}`](../backend/app/Http/Controllers/API/CourseCheckoutController.php) → `show`
- [`POST /api/v1/course-checkouts/{checkout}/authorize`](../backend/app/Http/Controllers/API/CourseCheckoutController.php) → `authorizeCheckout` · `product.feature:checkout`
- [`POST /api/v1/course-checkouts/{checkout}/cancel`](../backend/app/Http/Controllers/API/CourseCheckoutController.php) → `cancel` · `recovery.write`
- [`POST /api/v1/course-checkouts/{checkout}/resume`](../backend/app/Http/Controllers/API/CourseCheckoutController.php) → `resume` · `recovery.write`
- [`GET /api/v1/courses/{course}/full-track-upgrade`](../backend/app/Http/Controllers/API/CourseChatUpgradeController.php) → `quote`

</details>

<a id="grants"></a>

## كود المنحة

**حالة للفحص**<br>
استخدم الكود ثم أعد المحاولة بنفس الحساب وتتبّع عدد مرات الاستعمال والصلاحية اللي اتمنحت

**ابدأ من**<br>
[CourseCodeEntry.tsx](../mobile/src/screens/CourseDetails/details/CourseCodeEntry.tsx) · [courseRedemption.ts](../mobile/src/services/api/courseRedemption.ts)

**استدعاءات مباشرة**

- [CourseCodeEligibilityService::assess](../backend/app/Services/CourseCodeEligibilityService.php) ← `POST /api/v1/course-codes/check`
- [CourseCodeRedemptionService::redeem](../backend/app/Services/CourseCodeRedemptionService.php) ← `POST /api/v1/course-codes/redeem`

وصف محتوى الكود يرجع إلى عنوان الكورس أو المقطع حسب لغة العرض، وسجل الاستخدام والتصدير يقرآن مقاطع الأكواد القديمة دفعة واحدة.
أكواد المقاطع القديمة تُقرأ في السجل، ويُرفض فحصها أو صرفها قبل البحث عن الكورس المستهدف.
صرف الكود بيراجع تفعيل الحساب بعد قفل سجل الطالب وقبل إنشاء الاستخدام أو إيصال المنحة. صلاحية الكورس للالتحاق الجديد مشتركة بين فحص الكود وصرفه وشراء الكورس.
أهلية المنحة ترجع لبصمة البريد في سجل المطالبة حتى بعد حذف الحساب. الصرف توقف عن حفظ تلميح البريد، وحذف الحساب يمسح التلميح القديم مع الاحتفاظ بسجل الصرف والإيصال.
`CourseCode` يحدد حالة الكود حسب التفعيل ونافذة الاستخدام والعدد المتبقي. فحص المنحة وفلتر الداش وملفات التصدير بيرجعوا للقواعد دي.

**البيانات**<br>
[CourseCode](../backend/app/Models/CourseCode.php) → `course_codes` · [CourseCodeUsage](../backend/app/Models/CourseCodeUsage.php) → `course_code_usages` · [CourseGrantClaim](../backend/app/Models/CourseGrantClaim.php) → `course_grant_claims`

**الداش**<br>
[CourseCodeResource](../backend/app/Filament/Resources/CourseCodeResource.php) يحفظ كود منحة واحدًا في كل طلب إنشاء عن طريق [AdminCourseCodeAuthoringService::createGrant](../backend/app/Services/AdminCourseCodeAuthoringService.php). الكود له حد استخدامات ويمكن إيقافه من الداش. نطاقات البريد المسجلة في الأكواد القديمة تُقرأ عند الصرف وفي سجل الداش.

**اختبارات قريبة**<br>
[CourseCodeRedemptionOwnershipTest.php](../backend/tests/Feature/API/CourseCodeRedemptionOwnershipTest.php) · [courseCodeRedemption.test.tsx](../mobile/__tests__/courseCodeRedemption.test.tsx)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`POST /api/v1/course-codes/check`](../backend/app/Http/Controllers/API/CourseCodeController.php) → `check`
- [`GET /api/v1/course-codes/my-codes`](../backend/app/Http/Controllers/API/CourseCodeController.php) → `myCodes`
- [`POST /api/v1/course-codes/redeem`](../backend/app/Http/Controllers/API/CourseCodeController.php) → `redeem` · `recovery.write`

</details>

<a id="kashier"></a>

## الدفع الخارجي والرجوع للتطبيق

طلب شراء الكورس أو ترقيته يرسل `direct` من [courseCheckout.ts](../mobile/src/services/api/courseCheckout.ts) على كل توزيعات الموبايل، وتُفتح صفحة الدفع الموقّعة في متصفح الجهاز.
استرجاع طلب الكورس مسؤولية `useCourseSubscriptionCheckout` ويعتمد على حالة الطلب من الباك
ملكية النتيجة تربط الحساب وزيارة شاشة الاشتراك وتُفحص بعد انتظار الشبكة وتنظيف رابط الرجوع قبل تحديث الشاشة أو الرصيد
استكمال وجهة الدفع عند فتح التطبيق يراجع نفس نطاق الجلسة المرفق بالإيصال بعد طلب التسوية وقبل فتح شاشة الكورس
لو الطالب فتح رابط ينقله لشاشة تانية، وجهة الدفع الأقدم ما ترجعش تفتح شاشتها بعد إعادة تشغيل التطبيق. حالة الطلب تفضل قابلة للتحقق من الكورس.
رجوع كاشير يمر عبر `/payment/callback` ويستخدم نفس تسوية طلب الكورس
استرجاع إيصالات المتاجر في `useAppRuntime` مستقل عن طلب الكورس ولا يوجد دفتر محلي لمحاولات الشحن المستقل

**حالة للفحص**<br>
اقفل المتصفح بعد التأكيد ثم افتح التطبيق وقارن حالة الطلب بدفتر المحفظة عند وصول تأكيد البوابة مرتين

**ابدأ من**<br>
[checkoutReturn.ts](../mobile/src/navigation/checkoutReturn.ts) · [useCourseSubscriptionCheckout.ts](../mobile/src/hooks/useCourseSubscriptionCheckout.ts)

**استدعاءات مباشرة**

- [KashierCheckoutFlowService::abandon](../backend/app/Services/KashierCheckoutFlowService.php) ← `POST /api/v1/payment/abandon/{orderRef}`

**خدمات مرتبطة بالرحلة**<br>
[KashierOrderSettlementService](../backend/app/Services/KashierOrderSettlementService.php) · [KashierReconciliationService](../backend/app/Services/KashierReconciliationService.php)

[KashierGatewayEvidenceService](../backend/app/Services/KashierGatewayEvidenceService.php) يستبعد فحص 3DS من معاملات الدفع قبل استنتاج حالة التحصيل واختيار مرجع المعاملة
إعادة التسوية تقفل ملاحظات الفحص اللي نتيجتها اتحسمت. غياب سجل لدى كاشير لا يحسم ملاحظة عملية كانت معلقة عنده. تحصيل محاولة متأخرة فوق دفعة أحدث يفضل ظاهر للمراجعة بعد إثبات التحصيل.
مرجع الطلب من دليل كاشير بيتراجع في [KashierOrderSettlementService](../backend/app/Services/KashierOrderSettlementService.php) قبل أي أثر للاسترداد. لو المرجع يخص طلب تاني، حالة الطلب تفضل زي ما هي وتظهر الملاحظة من الفحص أو تأكيد الإشعار في لوحة التسوية.
تفاصيل معاملة الاسترداد تمر على فحص المبلغ والعملة حتى لو المزود وصفها بالكاملة. الدليل الناقص أو المتعارض يفتح مراجعة مالية قبل استرجاع الرصيد بالكامل.
غياب حالة دفع مؤكدة يترك طلب الكورس قيد الانتظار
[طلبات الشراء في التطبيق](../mobile/src/services/api/courseCheckout.ts) تتأكد من معرّف الطلب أو الكورس المطلوب قبل تحديث بيانات تقدّم الطالب
الفلاتر وحالة المعاملة في الداش تقرأ حالة الدليل المحفوظ من واجهة كاشير حتى بعد انتهاء مهلة شاشة الدفع
[نتيجة المطابقة](../backend/app/Models/PaymentReconciliationFinding.php) تحدد القرارات المتاحة للمراجع حسب حالتها ويعيد المعالج فحصها تحت القفل مع نسخة الدليل التي فتحها

**البيانات**<br>
[Order](../backend/app/Models/Order.php) → `orders` · [OrderFinancialEvent](../backend/app/Models/OrderFinancialEvent.php) → `order_financial_events` · [WalletTransaction](../backend/app/Models/WalletTransaction.php) → `wallet_transactions` · [CourseCheckout](../backend/app/Models/CourseCheckout.php) → `course_checkouts`

**الداش**<br>
[OrderResource](../backend/app/Filament/Resources/OrderResource.php) · [PaymentFindingResource](../backend/app/Filament/Resources/PaymentFindingResource.php)

**اختبارات قريبة**<br>
[KashierPaymentTest.php](../backend/tests/Feature/KashierPaymentTest.php) · [KashierReconciliationTest.php](../backend/tests/Feature/KashierReconciliationTest.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`POST /api/v1/payment/abandon/{orderRef}`](../backend/app/Http/Controllers/API/PaymentController.php) → `abandon` · `recovery.write`
- [`POST /api/v1/payment/reconcile/{orderRef}`](../backend/app/Http/Controllers/API/PaymentController.php) → `reconcile` · `recovery.write`
- [`GET /api/v1/payment/status/{orderRef}`](../backend/app/Http/Controllers/API/PaymentController.php) → `status`
- [`GET /course-payment/{checkoutId}`](../backend/app/Http/Controllers/CourseBrowserPaymentController.php) → `__invoke` · `recovery.write`
- [`GET /payment/callback`](../backend/app/Http/Controllers/API/PaymentController.php) → `callback` · `recovery.write`
- [`POST /payment/webhook`](../backend/app/Http/Controllers/API/PaymentController.php) → `webhook` · `recovery.write`

</details>

<a id="stores"></a>

## إيصالات المتاجر

الباقات في تشغيل المنتج تعرض عدد سجلات المخزون المستخدمة مع إيصالات المتاجر والسجل المالي.

**حالة للفحص**<br>
وجود المسار في الكود لا يحدد القناة المفعلة في النسخة المنشورة افحص قناة البناء ثم أعد تسليم نفس الإيصال

**ابدأ من**<br>
[nativeStoreBilling.ts](../mobile/src/services/nativeStoreBilling.ts)
استرجاع قائمة إيصالات المتجر وإرسالها للتحقق يتبعوا جلسة الحساب اللي طلبت السياق. إشعار تحديث المحفظة يخص الحساب صاحب الإيصال وتستمر إعادة المحاولة للإيصالات المعلقة.

**استدعاءات مباشرة**

- [StorePurchaseService::verifyAndCredit](../backend/app/Services/StorePurchaseService.php) ← `POST /api/v1/store-purchases/verify`
- [StoreServerNotificationService::handleApple](../backend/app/Services/StoreServerNotificationService.php) ← `POST /api/store-notifications/apple`

**خدمات مرتبطة بالرحلة**<br>
[StorePurchaseFinalizationService](../backend/app/Services/StorePurchaseFinalizationService.php)

[StorePurchaseService::applyGoogleReversal](../backend/app/Services/StorePurchaseService.php) يطبق الإلغاء والاسترداد سواء وصل الإشعار أولًا أو كان الإيصال موجودًا ويسجل القرار في الطلب والإيصال والإشعار في معاملة واحدة

[StoreNotificationEvent::googleReversalReceipts](../backend/app/Models/StoreNotificationEvent.php) يطابق الإشعار مع الإيصال في الاستقبال والاسترجاع ويستخدم المنتج مع رمز الشراء عند إلغاء عملية المنتج

حالة إشعار المتجر تتراجع تحت قفل السجل قبل حفظ نتيجة الاستقبال. لو استرجاع الإيصال أنهى التسوية أثناء وصول الإشعار، تفضل الحالة النهائية ظاهرة في الداش.

[StorePurchase::matchingReceipt](../backend/app/Models/StorePurchase.php) يطابق الإيصال في إعادة الطلب والتعارض عند التسجيل ويقبل معرّف العملية بعد التحقق من المزود

[Order::isFinanciallyEffective](../backend/app/Models/Order.php) يحكم الإقرار برصيد الإيصال وتعتمد إعادة محاولة إقفال Google على نفس حالة الطلب من خلال [StorePurchaseFinalizationService](../backend/app/Services/StorePurchaseFinalizationService.php)

**البيانات**<br>
[StorePurchase](../backend/app/Models/StorePurchase.php) → `store_purchases` · [StoreNotificationEvent](../backend/app/Models/StoreNotificationEvent.php) → `store_notification_events` · [Order](../backend/app/Models/Order.php) → `orders`

**الداش**<br>
[PackageResource](../backend/app/Filament/Resources/PackageResource.php) · [OrderResource](../backend/app/Filament/Resources/OrderResource.php)

**اختبارات قريبة**<br>
[StorePurchaseServiceTest.php](../backend/tests/Feature/StorePurchaseServiceTest.php) · [StorePurchaseRecoveryTest.php](../backend/tests/Feature/StorePurchaseRecoveryTest.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`POST /api/store-notifications/apple`](../backend/app/Http/Controllers/API/StoreServerNotificationController.php) → `apple` · `recovery.write`
- [`POST /api/store-notifications/google`](../backend/app/Http/Controllers/API/StoreServerNotificationController.php) → `google` · `recovery.write`
- [`GET /api/v1/packages`](../backend/app/Http/Controllers/API/PackageController.php) → `index`
- [`GET /api/v1/packages/{id}`](../backend/app/Http/Controllers/API/PackageController.php) → `show`
- [`GET /api/v1/store-billing/context`](../backend/app/Http/Controllers/API/StorePurchaseController.php) → `context` · `recovery.write`
- [`POST /api/v1/store-purchases/verify`](../backend/app/Http/Controllers/API/StorePurchaseController.php) → `verify` · `recovery.write`

</details>

<a id="wallet"></a>

## رصيد المكافآت والمهام

**حالة للفحص**<br>
ارجع من المهمة قبل اكتمالها ثم افتح سجل الرصيد وافحص اللي اتسجل فعلا

**ابدأ من**<br>
[Wallet.tsx](../mobile/src/screens/Wallet.tsx) · [coinTasks.ts](../mobile/src/services/api/coinTasks.ts)

**استدعاءات مباشرة**

- [WalletQueryService::summary](../backend/app/Services/WalletQueryService.php) ← `GET /api/v1/wallet`
- [CoinTaskService::claim](../backend/app/Services/CoinTaskService.php) ← `POST /api/v1/claim-coins`
- [LearningRewardConfigurationService::configuration](../backend/app/Services/LearningRewardConfigurationService.php) ← `GET /api/v1/economy-config`

[LearningRewardConfigurationService](../backend/app/Services/LearningRewardConfigurationService.php) هو مصدر سقف رصيد المكافآت والمساحة المتاحة تحته ويستخدمه عرض العروض واعتماد إعداداتها وكتابة الرصيد

[WhatsAppLinkService::configuredBotPhone](../backend/app/Services/WhatsAppLinkService.php) يحدد صلاحية رقم الربط الذي يظهر عرضه في المحفظة ويُستخدم عند فتح واتساب وتتحقق بوابة الإطلاق من حفظه بالأرقام الدولية

[CoinTaskService::start](../backend/app/Services/CoinTaskService.php) يعيد قراءة الحملة بعد قفل الطالب ويستخدم حالتها ومدة الانتظار الحالية قبل تسجيل محاولة أو فتح واتساب

[CoinEarningMethod::canBeOffered](../backend/app/Models/CoinEarningMethod.php) يحدد المهام المتاحة للمحفظة والعروض ومؤشر الداش مع استبعاد المكافآت التلقائية والمهام بلا رابط صالح أو بلا مطالبات متاحة وتظل الإيصالات المكتملة ظاهرة في المحفظة

[useWalletController](../mobile/src/screens/wallet/useWalletController.ts) يعرض قائمة المهام المرسلة من الباك ويستبعد التخزين المؤقت نسخ المهام من قبل توحيد الأهلية مع استمرار استرجاع آخر رصيد محفوظ

[UserCoinTaskAttempt::secondsUntilClaim](../backend/app/Models/UserCoinTaskAttempt.php) يحسب الانتظار للعرض وبدء المهمة وإنفاذ الاستلام ويطلب الموبايل حالة جديدة عند انتهاء الانتظار ويستمر ربط واتساب في الاعتماد على إثبات ملكية الرقم

[CoursePromotionPolicy](../backend/app/Services/CoursePromotionPolicy.php) يحدد حد الخصم على الاشتراك وتعرض المحفظة أرصدة العملات منفصلة في التطبيق والداش ويبيّن عرض سعر الاشتراك قيمة الخصم قبل الدفع

[WalletQueryService](../backend/app/Services/WalletQueryService.php) يختار من دفتر الحركات ما له جزء من المكافآت لملخص المحفظة والسجل الكامل ويطلب التطبيق صفحة السجل عند فتحها ويعرض جزء المكافآت فقط من الحركات المشتركة. إجمالي الحركات وعناصر كل صفحة يتقروا من نفس حالة السجل
[قراءة المحفظة على التطبيق](../mobile/src/services/api/walletEconomy.ts) بتعيد طلب ملخص الرصيد أو صفحة السجل مرة واحدة لو وصلت تسوية للحساب أثناء القراءة قبل نشر النتيجة

[نص شرح رصيد المكافآت](../backend/resources/learner-contracts/reward_wallet_help.json) هو النص الافتراضي لإعدادات الداش ورد المحفظة والنسخة المرفقة بالتطبيق ويأخذ الرد والتطبيق النص المحفوظ في إعدادات المكافآت متى توفر

**البيانات**<br>
[WalletTransaction](../backend/app/Models/WalletTransaction.php) → `wallet_transactions` · [WalletCreditLot](../backend/app/Models/WalletCreditLot.php) → `wallet_credit_lots` · [UserCoinTaskAttempt](../backend/app/Models/UserCoinTaskAttempt.php) → `user_coin_task_attempts` · [UserCoinEarning](../backend/app/Models/UserCoinEarning.php) → `user_coin_earnings`

**الداش**<br>
[CoinEarningMethodResource](../backend/app/Filament/Resources/CoinEarningMethodResource.php) · [RewardSettings](../backend/app/Filament/Pages/RewardSettings.php)

**اختبارات قريبة**<br>
[CoinEarningTaskLifecycleTest.php](../backend/tests/Feature/CoinEarningTaskLifecycleTest.php) · [WalletLedgerTest.php](../backend/tests/Feature/WalletLedgerTest.php) · [WhatsAppTaskRetirementTest.php](../backend/tests/Feature/WhatsAppTaskRetirementTest.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`POST /api/v1/claim-coins`](../backend/app/Http/Controllers/API/CoinEarningMethodController.php) → `claim` · `recovery.write`
- [`GET /api/v1/coin-earning-methods`](../backend/app/Http/Controllers/API/CoinEarningMethodController.php) → `index`
- [`POST /api/v1/coin-earning-methods/{method}/start`](../backend/app/Http/Controllers/API/CoinEarningMethodController.php) → `start` · `recovery.write`
- [`GET /api/v1/economy-config`](../backend/app/Http/Controllers/API/LearningRewardController.php) → `configuration`
- [`GET /api/v1/wallet`](../backend/app/Http/Controllers/API/WalletController.php) → `show`
- [`GET /api/v1/wallet/transactions`](../backend/app/Http/Controllers/API/WalletController.php) → `transactions`
- [`GET /api/v1/whatsapp-connection`](../backend/app/Http/Controllers/API/WhatsAppConnectionController.php) → `show`
- [`PUT /api/v1/whatsapp-connection/consent`](../backend/app/Http/Controllers/API/WhatsAppConnectionController.php) → `consent`
- [`POST /api/v1/whatsapp/webhook`](../backend/app/Http/Controllers/API/WhatsAppConnectionController.php) → `webhook` · `recovery.write`

</details>

<a id="streak"></a>

## الاستمرارية والإنجاز

**حالة للفحص**<br>
جرب الانتقال من السبت للأحد والعودة مباشرة للمشغل وقارن أيام الاستمرارية بحركة المكافأة

`user_reward_checkins` هو مصدر أيام الاستمرارية. [RewardRule](../backend/app/Models/RewardRule.php) يحدد مدة المكافأة الفعلية ويحسب داخلها الاستحقاق والعد التنازلي. الداش يستخدم نفس الحد الأدنى عند تعديل القاعدة، والعد التنازلي في ركني يتبع القاعدة المنشورة، بينما الصرف يتبع نسخة القاعدة المثبتة على يوم الفتح.
آخر ٧ أيام تأتي من السيرفر وحده دون سجل نشاط في تخزين المشغل أو نافذة أسبوع قديمة
توقيت العرض وأيام الاستحقاق من `business_calendar.json` المشترك بين `BusinessClock` والموبايل
خدمة `LearningAchievementSignalService` تحفظ قيمة مكافأة الإنجاز مرة واحدة والصرف يستخدمها دون الرجوع لقاعدة اليوم
`CourseRevisionResolver::archivedOriginFor` يربط الإنجاز وصرف المكافأة بنفس الكورس الأصلي ولا يعامل المسودة كإنجاز منشور
تخفيض سقف الرصيد يراعي المكافأة المنتظرة حتى بعد انتقال إكمال الكورس إلى إشارة الصرف المستقلة
هدية التسجيل تقرأ قاعدة `welcome_bonus` وحدها مع إضافة مزوّد الدخول الموصى به من إعداداته ولا تعود لقيمة بيئة أو إعداد قديم

**ابدأ من**<br>
[useDailyCheckin.ts](../mobile/src/screens/appInitializer/useDailyCheckin.ts)

**استدعاءات مباشرة**

- [LearningRewardService::claimDaily](../backend/app/Services/LearningRewardService.php) ← `POST /api/v1/rewards/daily`

**خدمات مرتبطة بالرحلة**<br>
[StreakService](../backend/app/Services/StreakService.php) · [LearningAchievementSignalService](../backend/app/Services/LearningAchievementSignalService.php)

**البيانات**<br>
[UserDailyLearningActivity](../backend/app/Models/UserDailyLearningActivity.php) → `user_daily_learning_activities` · [InternalSignal](../backend/app/Models/InternalSignal.php) → `internal_signals` · [WalletTransaction](../backend/app/Models/WalletTransaction.php) → `wallet_transactions`

**الداش**<br>
[RewardRuleResource](../backend/app/Filament/Resources/RewardRuleResource.php) · [RewardSettings](../backend/app/Filament/Pages/RewardSettings.php)

**اختبارات قريبة**<br>
[LearningRewardOwnershipTest.php](../backend/tests/Feature/API/LearningRewardOwnershipTest.php) · [dailyCheckinRecovery.test.tsx](../mobile/__tests__/dailyCheckinRecovery.test.tsx) · [playerDailyCheckin.test.tsx](../mobile/__tests__/playerDailyCheckin.test.tsx)

**تنفيذ في الخلفية**<br>
[ProcessInternalSignal.php](../backend/app/Jobs/ProcessInternalSignal.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`POST /api/v1/rewards/daily`](../backend/app/Http/Controllers/API/LearningRewardController.php) → `daily` · `recovery.write`
- [`GET /api/v1/streaks`](../backend/app/Http/Controllers/API/StreakController.php) → `index`

</details>

<a id="playback"></a>

`useReelOverlayLayout` يملك وضع أدوات المشغل المضغوط وموضع الوصف وتأكيد الحفظ فوق شريط التقدم
يتابع أبعاد نافذة React Native وحجم الخط ويستخدمه `FeedFooter` و`FeedSideBar` بدون تغيير حدود المقاسات المعتمدة
`useReelsProgress` ينقل المشاهدة عند نهاية الريل للريل التالي لو متاح. الإكمال المؤكد يحدّث تقدم الريل. قفل الريلز وإتاحة مشروع العبور ومحتواه يرجعوا لخريطة الكورس اللي بيرجعها الخادم.
[CourseSectionAccessService](../backend/app/Services/CourseSectionAccessService.php) يحدد أول مشروع عبور لسه ما اتجتازش في ترتيب الكورس. الخريطة وفحص الدخول يطبّقوا القفل على الخطوات اللي بعد المشروع.

## تشغيل الريلز وجهوزية الفيديو

**حالة للفحص**<br>
افصل رفض الصلاحية عن انتظار تجهيز الفيديو وقس زمن أول فريم على جهاز فعلي

**ابدأ من**<br>
[usePlaybackManifest.ts](../mobile/src/screens/reels/usePlaybackManifest.ts) · [useReelsPlaybackRuntime.ts](../mobile/src/screens/reels/useReelsPlaybackRuntime.ts)

**استدعاءات مباشرة**

- [PlaybackManifestService::issue](../backend/app/Services/PlaybackManifestService.php) ← `POST /api/v1/lessons/{lesson}/playback-manifest`

[LessonMediaState](../backend/app/Models/LessonMediaState.php) يطابق حالة التحقق مع مصدر الفيديو في الفهرس وطلب التشغيل ويحدد إيقاف تشغيله عند تسجيل حالة العزل أو وقتها
المعاينة في الكتالوج وخريطة الكورس وطلب رابط التشغيل تستخدم نفس القرار
النشر وفحص التشغيل في الداش يتطلبان تحققًا أدق من إتاحة طلب رابط المقطع المنشور أثناء عطل مؤقت في الفحص
المشغل يقرأ مصدر التشغيل من رد السيرفر ويطلب تجديده من نفس المسار عند انتهاء الصلاحية أو استنفاد محاولات ضبط الجودة
صف الريل يعرض الجودة المتاحة من تفضيل الطالب الحالي. لو الريل بيدعم الجودة التلقائية بس، العرض يرجع للتلقائي والتفضيل بيتغيّر لما الطالب يختار من نافذة المشاهدة.
لما يتعزل الفيديو صراحة بيرجع [طلب الرابط](../backend/app/Services/PlaybackManifestService.php) نفس منع تشغيل المقطع غير المتاح وبيوقف المشغل استخدام الرابط السابق عند وصول الرد
[تجديد رابط المقطع](../mobile/src/screens/reels/useReelsManifestOwner.ts) يحفظ موعد إعادة المحاولة أثناء توقف المشغل بسبب نافذة ويستأنفها بعد الإغلاق
[طلب رابط المقطع](../mobile/src/screens/reels/usePlaybackManifest.ts) يتحقق من حساب الطالب وعرض الكورس عند الإرسال وعند تطبيق الرد، بما فيها الردود اللي كانت مستنية تحديث واجهة المشغل.
[صفوف المشغل](../mobile/src/screens/reels/useReelsFeedRenderer.tsx) تستخدم أحدث أفعال العرض نفسه. بعد تبديل الحساب أو الكورس، الصف القديم ما يبعتش أمر للرابط أو للحفظ أو للتقدم أو للمشروع في العرض الجديد.
تحديث نسخة الكورس يحافظ على الدرس اللي قدام الطالب. لو الرد جاي من درس فات، المشغل يحمّل النسخة الجديدة من غير ما ينقله لبديل الدرس السابق.
[ReelsPager](../mobile/src/screens/reels/ReelsPager.tsx) يثبّت الصفحة المختارة عند تغيّر مساحة العرض ويبلّغ المشغل لو الحركة كانت اتقبلت قبل تغيّر المقاس. السحب اللي ما اكتملش بيرجع لنفس الصفحة.
[متحكم الفيديو](../mobile/src/components/VideoPlayer/video/useVideoController.tsx) يحدد المصدر والمشغل الحالي. لما التطبيق يرجع من الخلفية يبقى للمشغل الجديد هوية مستقلة، حتى لو رجع لنفس الرابط. ردود المشغل القديم عن التحميل والتقدم ونهاية الفيديو والصوت ما تغيّرش حالة المشغل الجديد.

**خدمات مرتبطة بالرحلة**<br>
[LessonMediaDeliveryService](../backend/app/Services/LessonMediaDeliveryService.php) · [BunnyDeliveryService](../backend/app/Services/BunnyDeliveryService.php)

**البيانات**<br>
[Lesson](../backend/app/Models/Lesson.php) → `lessons` · [LessonMediaState](../backend/app/Models/LessonMediaState.php) → `lesson_media_states` · [PlaybackSession](../backend/app/Models/PlaybackSession.php) → `playback_sessions`

**الداش**<br>
[PlaybackOperations](../backend/app/Filament/Pages/PlaybackOperations.php) وواجهة المقاييس وأمر الصيانة يرجعوا لنفس مهلة الخمول في [PlaybackSession](../backend/app/Models/PlaybackSession.php). أمر الصيانة ينهي كمان جلسة التحميل المسبق اللي ما أرسلتش نشاطًا حسب وقت إنشائها.

**اختبارات قريبة**<br>
[PlaybackSessionLifecycleTest.php](../backend/tests/Feature/PlaybackSessionLifecycleTest.php) · [BunnyVideoStatusContractTest.php](../backend/tests/Feature/BunnyVideoStatusContractTest.php) · [reelsPlaybackLifecycle.test.tsx](../mobile/__tests__/reelsPlaybackLifecycle.test.tsx)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`POST /api/integrations/bunny/stream`](../backend/app/Http/Controllers/API/BunnyStreamWebhookController.php) → `__invoke`
- [`GET /api/v1/internal/playback/metrics`](../backend/app/Http/Controllers/API/PlaybackMetricsController.php) → `index`
- [`POST /api/v1/lessons/{lesson}/playback-manifest`](../backend/app/Http/Controllers/API/PlaybackController.php) → `manifest` · `product.feature:playback`

</details>

<a id="progress"></a>

## تقدم الطالب وركني وسجل المشاهدة

**حالة للفحص**<br>
كمّل درس ثم اقفل التطبيق وافتح ركني وقارن حالة الدرس في الفهرس بتاريخ المشاهدة

**ابدأ من**<br>
[MyCorner.tsx](../mobile/src/screens/MyCorner.tsx) · [useReelsProgress.ts](../mobile/src/screens/reels/useReelsProgress.ts) · [watchHistory.ts](../mobile/src/services/api/watchHistory.ts)

**استدعاءات مباشرة**

- [LearningDashboardService::forUser](../backend/app/Services/LearningDashboardService.php) ← `GET /api/v1/learning/courses`
- [CourseCompletionService::complete](../backend/app/Services/CourseCompletionService.php) ← `POST /api/v1/courses/{courseId}/sections/{sectionId}/complete`
- [WatchHistoryRecorder::record](../backend/app/Services/WatchHistoryRecorder.php) ← `POST /api/v1/user/watch-history`

`WatchHistoryRecorder` يطلب قرار صلاحية الكورس من `CourseEntitlementService` بعد قفل سجل الطالب وقبل تسجيل المشاهدة. لو الوصول انتهى، المقطع المدفوع يتوقف عن قبول العينات والعينة من ريل المعاينة تستمر لجلسة التشغيل فقط. [LearnerLockOrderTest](../backend/tests/Feature/API/LearnerLockOrderTest.php) يغطي الحالتين.

قرار حفظ موضع الاستكمال و`tracking_enabled` في الرد بيطلعوا من إعداد سجل المشاهدة وقت قفل الطالب للحفظ. إثبات المشاهدة بيتسجل حتى لو الطالب قفل سجل الاستكمال.
حالة تفعيل الحساب تُقرأ من سجل الطالب وقت قفله لقبول المشاهدة وحفظ موضع الاستكمال وإكمال القسم. تعطيل الحساب من الداش يسري على أي عملية لم تحصل على القفل بعد.

[Lesson::providerDurationSeconds](../backend/app/Models/Lesson.php) supplies the reconciled duration to watch admission, learning evidence and resume display. [WatchingLog::resumeTiming](../backend/app/Models/WatchingLog.php) can use the saved duration for the displayed playhead percentage. `LearningEvidenceService` requires provider duration for new verified completion and retains earned completion.

`SectionProgressSummary` owns exact completion and display percentages after entitlement and revision filtering. `LearningProgressStateService`, path progress and course health consume that decision. The mobile learning contract carries course `is_completed` as `completed` through cached dashboards, course cards and continuation. Display percentages do not decide completion or certificate eligibility. Student profile reads include earned badges when Rukni requests them. Course progress comes from the learning response.

`projectRemote::projectReviewPollingComplete` owns when review polling stops for immediate submission responses, durable submission recovery and the player watcher. Course-map refresh still owns access to the next step.

**البيانات**<br>
[StudentSectionProgress](../backend/app/Models/StudentSectionProgress.php) → `student_section_progress` · [WatchingLog](../backend/app/Models/WatchingLog.php) → `watching_logs` · [LessonWatchEvidence](../backend/app/Models/LessonWatchEvidence.php) → `lesson_watch_evidence`

**الداش**<br>
[StudentProgressResource](../backend/app/Filament/Resources/StudentProgressResource.php)
استوديو الكورس يفتح تفاصيل تقدم الطلاب على نفس الكورس المنشور اللي بيحسب منه الأداء حتى لو المحرر فاتح مسودة.
`Course::activeEnrollments` يحدد التحاقات الطلاب لحساب العدد في رأس الاستوديو وتجميع أرقام الأداء.
`Course::publishedForLearning` يحدد الكورسات اللي خرجت من حالة قريبًا وعندها أقسام في تفاصيل الطالب وتقدمه وحقوق التعلّم والريلز المحفوظة. ظهور الكورس في الكتالوج ليه شروط إضافية وبيشمل كورسات قريبًا.
`CourseEnrollment::currentForLearning` يجمع حالة الالتحاق مع إتاحة الكورس. `FinancialEntitlementHoldReadService` يطابق وقف الدفع مع طلب شراء الكورس الحالي في فحص الحق وقائمة التعلّم. الشغل المقبول زي تقرير المشروع يرجع لرقم الالتحاق اللي اتسجل عند القبول ويفضل يخضع لإيقاف الالتحاق أو وقف الدفع.

**اختبارات قريبة**<br>
[LearningDashboardResumeTest.php](../backend/tests/Feature/LearningDashboardResumeTest.php) · [WatchHistoryReadWritePathTest.php](../backend/tests/Feature/API/WatchHistoryReadWritePathTest.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/v1/courses/{courseId}/progress`](../backend/app/Http/Controllers/API/CourseController.php) → `getCourseProgress`
- [`POST /api/v1/courses/{courseId}/sections/{sectionId}/complete`](../backend/app/Http/Controllers/API/CourseController.php) → `markSectionComplete`
- [`GET /api/v1/learning/courses`](../backend/app/Http/Controllers/API/LearningDashboardController.php) → `courses`
- [`GET /api/v1/user/watch-history`](../backend/app/Http/Controllers/API/WatchHistoryController.php) → `index`
- [`POST /api/v1/user/watch-history`](../backend/app/Http/Controllers/API/WatchHistoryController.php) → `store`
- [`DELETE /api/v1/user/watch-history`](../backend/app/Http/Controllers/API/ProfileController.php) → `clearWatchHistory`

</details>

<a id="saved"></a>

## المحفوظات

واجهة خدمات التعلم العامة في [courseLearningApi](../mobile/src/services/courseLearningApi.ts) ويستهلكها المشغل وركني

**حالة للفحص**<br>
احفظ درس ثم انشر نسخة معدلة منه وافتحه من نفس الفولدر

**ابدأ من**<br>
[SavedLibrary.tsx](../mobile/src/screens/SavedLibrary.tsx) · [useSavedLibrary.ts](../mobile/src/screens/savedLibrary/useSavedLibrary.ts)

اختيار مجلد من ركني يفتح عرض المجلد المطلوب وتغيير الحساب يرجع العرض إلى كل المحفوظات من خلال صاحب الاختيار في الصفحة

إنشاء المجلد من ركني وكتابات صفحة المحفوظات ترجع لنفس [خدمة المحفوظات](../mobile/src/components/VideoPlayer/courseLearning/savedCollections.ts) بجلسة الطالب اللي بدأت الإجراء حتى لو التنفيذ استنى اكتمال قراءة أو تأكيد حذف

**استدعاءات مباشرة**

- [SavedLibraryService::folders](../backend/app/Services/SavedLibraryService.php) ← `GET /api/v1/saved-folders`

**خدمات مرتبطة بالرحلة**<br>
[SavedLessonQuery](../backend/app/Services/SavedLessonQuery.php)

[SavedLibraryService::save](../backend/app/Services/SavedLibraryService.php) ينقل الحفظ للدرس المنشور الحالي من غير ما يغير تاريخ الحفظ وترتيب الدرس وغلاف المجلد عند إعادة الطلب

قائمة اختيار المجلد والحفظ يرجعوا لنفس قاعدة الدرس المنشور في [Lesson::publishedLearningGraph](../backend/app/Models/Lesson.php) وقرار الحفظ بيقراها بعد قفل المجلد

[SavedFolder::ownedBy](../backend/app/Models/SavedFolder.php) يحدد مجلدات الطالب وتشترك قراءة العضويات المسجلة في [SavedLessonQuery](../backend/app/Services/SavedLessonQuery.php) بين عرض المكتبة وحالة زر الحفظ والحذف من مجلد

واجهة الحفظ تحدد سبب رفض الطلب ويرجع الموبايل للمجلد البديل لو المجلد الأصلي اختفى ويحافظ على المجلد لما الدرس نفسه يتشال من النشر

[عقد أسماء المحفوظات](../backend/resources/learner-contracts/saved_folders.json) يحدد حد الاسم والاسم المحفوظ للمشاهدة لاحقًا وتقرأه واجهة الحفظ والموبايل

**البيانات**<br>
[SavedFolder](../backend/app/Models/SavedFolder.php) → `saved_folders` · [Lesson](../backend/app/Models/Lesson.php) → `lessons`

**الداش**<br>
رحلة شخصية لإدارة محفوظات الطالب

**اختبارات قريبة**<br>
[SavedFolderEndpointTest.php](../backend/tests/Feature/API/SavedFolderEndpointTest.php) · [SavedLessonRevisionAcknowledgementTest.php](../backend/tests/Feature/API/SavedLessonRevisionAcknowledgementTest.php) · [savedLibraryRouteFolder.test.tsx](../mobile/__tests__/savedLibraryRouteFolder.test.tsx)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/v1/saved-folders`](../backend/app/Http/Controllers/API/SavedSectionController.php) → `getFolders`
- [`POST /api/v1/saved-folders`](../backend/app/Http/Controllers/API/SavedSectionController.php) → `createFolder`
- [`GET /api/v1/saved-folders/{id}`](../backend/app/Http/Controllers/API/SavedSectionController.php) → `getFolder`
- [`DELETE /api/v1/saved-folders/{id}`](../backend/app/Http/Controllers/API/SavedSectionController.php) → `deleteFolder`
- [`GET /api/v1/saved-folders/{id}/lessons`](../backend/app/Http/Controllers/API/SavedSectionController.php) → `getFolderLessons`
- [`POST /api/v1/saved-folders/{id}/lessons`](../backend/app/Http/Controllers/API/SavedSectionController.php) → `saveLesson`
- [`DELETE /api/v1/saved-folders/{id}/lessons/{lessonId}`](../backend/app/Http/Controllers/API/SavedSectionController.php) → `removeLesson`
- [`GET /api/v1/saved-lessons`](../backend/app/Http/Controllers/API/SavedSectionController.php) → `getSavedLessons`
- [`GET /api/v1/saved-lessons/state`](../backend/app/Http/Controllers/API/SavedSectionController.php) → `getSavedLessonState`
- [`DELETE /api/v1/saved-lessons/{lessonId}`](../backend/app/Http/Controllers/API/SavedSectionController.php) → `removeLessonEverywhere`
- [`GET /api/v1/saved-lessons/{lessonId}/folders`](../backend/app/Http/Controllers/API/SavedSectionController.php) → `getLessonFolders`

</details>

<a id="course-extras"></a>

## مرفقات الكورس وتقييمه

`StoredFileUploadService` ينشئ محاولة رفع مستقلة ويسجل تنظيفها قبل كتابة الملف للمرفقات وصورة الحساب وصور الحملات وصور البلاغات
كتابة مرفقات الذكاء الاصطناعي تمر من نفس المالك بعد حجز الملكية والحصة
ملف الشهادة يحتفظ باسم محاولة الإصدار وصلاحية التخزين الخاصة ويفوض الكتابة وتسجيل التنظيف لنفس المالك
`Certificate` يملك حالة الشهادة السارية والملغاة في قراءة السجل والاستعلامات
الإصدار والتسليم والاستعادة وإحصائيات الداش تستخدم نفس الحالة ولا تعتبر الحالة الفارغة شهادة سارية
تاريخ الإلغاء يكفي لاستبعاد الشهادة من الشهادات المتأخرة حتى لو بقي حقل الحالة active
رد الشهادة الموجودة مشترك بين القراءة وطلب الإصدار ويطلب الاستعادة فقط من POST
الموبايل يطبق رد الإصدار وتحديث الحالة بنفس المسار ويعيد قراءة القائمة بعد فشل الإصدار أو إعادة التجهيز
`Certificate` يحدد أسباب توقف تجهيز الصورة نهائيًا للعرض والطابور والاستعادة المجدولة
الشهادة التي تحتاج تدخل الدعم تصل للموبايل كغير متاحة ولا تظهر كأنها قيد التجهيز
عنوان مستوى التحقق في التطبيق ورابط الشهادة يأتي من `Certificate::verificationLabel`
معاينة الشهادة وإصدارها واستعادتها تستخدم التصميم المعتمد editorial_v3 ووجهة QR المحفوظة عند الإصدار
السجل الذي ينقصه التصميم أو وجهة الرمز لا يُستكمل من بيانات الحساب الحالية
محرر المرفق يمرر الامتداد المعتمد من فحص المحتوى وتظل إعادة إرسال الطلب والتسوية عند أصحاب الرحلات
`CourseAttachmentService::pdfFile` يحدد التخزين والمسار واسم الملف ونوعه للمعاينة والتنزيل
صلاحية الطالب وتوقيع الرابط وإثبات جلسة تنزيل الموبايل تبقى عند التسليم ولا تمنع رابط الكمبيوتر المباشر
زيارة رابط ركن الموقّع للكمبيوتر أو الموبايل ترجع للمرفق المنشور حاليًا وتعيد فحص إتاحته. الرابط المباشر اللي الطالب نسخه من موقع خارجي إتاحته ترجع للموقع نفسه.
صف المرفق في صفحة الكورس وفهرس المشغل يستخدم هوية النسخة نفسها للانتظار والإلغاء وتأكيد النسخ. رد نسخة قديمة ما يعطّلش زر النسخة الحالية ولا يعرض عليها تأكيد النسخ.
[نافذة المرفقات](../mobile/src/components/VideoPlayer/feedSideBar/useAttachmentPrompt.ts) تظهر مرة لكل طالب وكورس بعد الوقت المنشور
[إيصال ظهور النافذة](../mobile/src/services/attachmentPrompt.ts) يُكتب عند ظهورها فعليًا ويرافق انتقال الضيف إلى حسابه


**حالة للفحص**<br>
ادخل بباقتين مختلفتين وافحص صلاحية فتح الملف ثم عدّل تقييم نفس الطالب<br>
افتح نفس المرفق من محتوى الكورس ومن فهرس المشغل وجرّب نسخ رابط التنزيل المباشر لملف مخصص للكمبيوتر

**ابدأ من**<br>
[مدخل الملفات من صفحة الكورس](../mobile/src/screens/CourseDetails/details/ContentFiles.tsx) · [قائمة الملفات المشتركة مع فهرس المشغل](../mobile/src/components/VideoPlayer/feedSideBar/CourseFiles.tsx) · [فتح الملف وتنزيله](../mobile/src/components/VideoPlayer/attachmentActions.ts) · [تقييم الكورس](../mobile/src/screens/CourseDetails/details/useCourseRating.ts)

**استدعاءات مباشرة**

- [CourseAttachmentService::currentPublishedFile](../backend/app/Services/CourseAttachmentService.php) ← `GET /api/v1/courses/{courseId}/pdfs/{pdfId}`
- [CourseRatingService::rate](../backend/app/Services/CourseRatingService.php) ← `POST /api/v1/courses/{courseId}/rate`

`Course::loadedRatingSummary` يوحّد عدد التقييمات ومتوسطها في الكتالوج والبحث والداش ورد الحفظ من البيانات المجمّعة دون استعلامات أثناء العرض
`CourseRatingEligibilityService` يحدد أهلية التقييم ويعيد `CourseRatingService` فحصها تحت القفل وقت الحفظ. الحفظ والحذف في التطبيق يتبعان [ملكية زيارة الصفحة](../mobile/src/hooks/usePreparationOwner.ts) من أول الضغط لحد تطبيق الرد أو استرجاع النتيجة.

**البيانات**<br>
[CoursePdf](../backend/app/Models/CoursePdf.php) → `course_pdfs` · [CourseRating](../backend/app/Models/CourseRating.php) → `course_ratings`

**الداش**<br>
[ContentWorkspace](../backend/app/Filament/Pages/ContentWorkspace.php)

**اختبارات قريبة**<br>
[CourseAttachmentLearnerLifecycleTest.php](../backend/tests/Feature/CourseAttachmentLearnerLifecycleTest.php) · [CourseRatingVersionLifecycleTest.php](../backend/tests/Feature/API/CourseRatingVersionLifecycleTest.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/v1/courses/{courseId}/pdfs`](../backend/app/Http/Controllers/API/CoursePdfController.php) → `index`
- [`GET /api/v1/courses/{courseId}/pdfs/{pdfId}`](../backend/app/Http/Controllers/API/CoursePdfController.php) → `show`
- [`POST /api/v1/courses/{courseId}/rate`](../backend/app/Http/Controllers/API/CourseRatingController.php) → `store`
- [`DELETE /api/v1/courses/{courseId}/rate`](../backend/app/Http/Controllers/API/CourseRatingController.php) → `destroy`
- [`GET /api/v1/courses/{course}/pdfs/{pdf}/download`](../backend/app/Http/Controllers/API/CoursePdfController.php) → `download`
- [`GET /course-attachments/{course}/{pdf}`](../backend/app/Http/Controllers/CourseAttachmentDownloadController.php) → `__invoke`

</details>

<a id="coach"></a>

## شات المدرب

إتاحة الشات والتقرير والمناقشة تُقرأ من `CourseAccessPlanService::publicPayloadFromTerms` في العرض وحجز الاستخدام

`CourseAccessPlanService::includesFeature` owns required-feature selection for purchase and upgrade quotes. Upgrade offers separately check remaining capacity through `AiEntitlementBudgetService`; existing consumption is preserved and authorization recalculates terms under the transaction.
حالة انتظار نتيجة المزوّد في [AiUsageEvent](../backend/app/Models/AiUsageEvent.php) وحساب مهلة الطلب الجاري في [PaidAiCallExecutionService](../backend/app/Services/PaidAiCallExecutionService.php)
فحص حالة الحجز وقرار إلغائه أو تسويته يظلان عند التنفيذ تحت القفل

شات الدرس ومناقشة المشروع بيستخدموا [واجهة المحادثة](../mobile/src/components/ui/CoachConversation.tsx)
[نافذة الشات](../mobile/src/components/VideoPlayer/CourseChatOverlay.tsx) تقيس المساحة المتاحة بعد تعديل موضع لوحة المفاتيح، ومنها تحسب ارتفاع الكتابة وشكل العنوان عند ضيق النافذة.
الطالب يفتح شات المدرب من زر «اسأل» في المشغّل. رجوع الدفع قبل اكتماله يحتفظ بالميزة المطلوبة في عرض الترقية على تفاصيل الكورس.
[سياق سؤال الشات](../backend/app/Services/CourseChatPromptContextService.php) يتبع نسخة الكورس المنشورة. تغيير اختيار الكورس للصفحة الرئيسية ما يقطعش سياق الأسئلة، والسؤال الجديد يرجع للدرس الحالي بينما الطلب المقبول يحتفظ بالمحتوى اللي اتحجز عليه.
[شات الدرس](../mobile/src/components/VideoPlayer/courseChat/useCourseChat.ts) يربط تحرير السؤال وزر الإرسال وإعادته بفتحة المحادثة الحالية. إغلاق الشات والرجوع له يحفظ المسودة والطلب المقبول، وأمر من الواجهة السابقة ما يبدأش سؤال جديد.
[استعادة المحادثة](../mobile/src/components/VideoPlayer/courseChat/useCourseChatConversation.ts) تتحقق من جلسة الحساب والمحادثة مع بعض قبل عرض الرسائل والمسودة، حتى لو الحساب نفسه بدأ جلسة جديدة.

**حالة للفحص**<br>
اقطع الاتصال بعد الإرسال وارجع بنفس الحساب وراجع رسالة واحدة واستهلاك واحد وهوية صاحب الرد

**ابدأ من**<br>
[useCourseChatTurn.ts](../mobile/src/components/VideoPlayer/courseChat/useCourseChatTurn.ts) · [courseChat.ts](../mobile/src/services/api/courseChat.ts)

**استدعاءات مباشرة**

- [CourseChatAdmissionService::admit](../backend/app/Services/CourseChatAdmissionService.php) ← `POST /api/v1/courses/{course}/chat`
- [CourseChatPromptContextService::version](../backend/app/Services/CourseChatPromptContextService.php) ← `POST /api/v1/courses/{course}/chat`
- [CourseChatReplyDispatcher::dispatch](../backend/app/Services/CourseChatReplyDispatcher.php) ← `POST /api/v1/courses/{course}/chat`
- [CourseChatTurnService::hasUsageForRequest](../backend/app/Services/CourseChatTurnService.php) ← `GET /api/v1/course-chat/turns/{clientRequestId}`

**تتبّع القرار**

لو الإرسال اترفض قبل ما يتسجل دور للشات ابدأ بـ [مفتاح الميزة](../backend/app/Http/Middleware/RequireProductFeature.php) ثم [شرط مشاركة الطلب](../backend/app/Http/Middleware/RequireAiConsent.php)
الكود `feature_temporarily_unavailable` مع `503` يختلف عن `ai_consent_required` مع `403`
شرط المشاركة بيقبل طلب المدرب اللي فيه `X-Rokn-Trainer-Flow: on-demand` أو الموافقة المسجلة للحساب
بعد العبور راجع اشتراك الطالب والحد المتاح لرسائله داخل المعالج [قرار المشاركة](../backend/app/Services/AiConsentService.php)

**البيانات**<br>
[CourseChatTurn](../backend/app/Models/CourseChatTurn.php) → `course_chat_turns` · [AiEntitlementUsage](../backend/app/Models/AiEntitlementUsage.php) → `ai_entitlement_usages`

**الداش**<br>
[ProductFeatureSwitches](../backend/app/Filament/Pages/ProductFeatureSwitches.php) · [OperationsStatus](../backend/app/Filament/Pages/OperationsStatus.php)

**اختبارات قريبة**<br>
[CourseChatLifecycleTest.php](../backend/tests/Feature/CourseChatLifecycleTest.php) · [AiConsentAndReportingTest.php](../backend/tests/Feature/API/AiConsentAndReportingTest.php) · [courseChatTurnOwner.test.tsx](../mobile/__tests__/courseChatTurnOwner.test.tsx)

[CourseChatTurnService](../backend/app/Services/CourseChatTurnService.php) يحافظ على بصمة السؤال ومعرّف الريل الأصلي مع إعادة الطلب من نسخة تحمل حالته بعد النشر
سجل المحادثة والإرسال يرجعان لنفس تسلسل نسخ الريل ويظل السؤال الجديد مربوطًا بالمحتوى المنشور
[أنواع مرفقات المدرب](../backend/app/Services/AiAttachmentContent.php) تحدد فحص مستندات Office لشات الدرس ومناقشة المشروع والتسليم. شرط النوع الحالي يسري عند إنشاء مرفق جديد، ويظل إيصال المرفق المحفوظ مرتبطًا ببصمة الملف المقبول.

**تنفيذ في الخلفية**<br>
[GenerateCourseChatReply.php](../backend/app/Jobs/GenerateCourseChatReply.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`POST /api/v1/ai-content-reports`](../backend/app/Http/Controllers/API/AiContentReportController.php) → `store`
- [`GET /api/v1/course-chat/messages`](../backend/app/Http/Controllers/API/CourseChatController.php) → `history`
- [`GET /api/v1/course-chat/turns/{clientRequestId}/events`](../backend/app/Http/Controllers/API/CourseChatController.php) → `events`
- [`GET /api/v1/course-chat/turns/{clientRequestId}`](../backend/app/Http/Controllers/API/CourseChatController.php) → `status`
- [`DELETE /api/v1/course-chat/turns/{clientRequestId}`](../backend/app/Http/Controllers/API/CourseChatController.php) → `cancel`
- [`POST /api/v1/courses/{course}/chat`](../backend/app/Http/Controllers/API/CourseChatController.php) → `sendForCourse` · `product.feature:ai_chat ai.consent`
- [`POST /api/v1/courses/{course}/chat/attachments`](../backend/app/Http/Controllers/API/CourseChatController.php) → `uploadAttachment` · `product.feature:ai_chat ai.consent`

</details>

<a id="submission"></a>

## تسليم المشروع وتقييمه

مدة حجز الطلب المنتظر في الطابور من `AiEntitlementBudgetService::queuedReservationExpiresAt` سواء أول محاولة أو إعادة محاولة قديمة
بعد بدء الاتصال بالمزوّد تصبح للطلب مهلة تنفيذ يملكها `PaidAiCallExecutionService` ولا تُحسب من تاريخ إنشاء المحاولة الأولى

**حالة للفحص**<br>
اقطع الشبكة بعد رفع الملف وقبل استلام الرد ثم ارجع للمشروع وراجع نفس التسليم ونتيجته

**ابدأ من**<br>
[useProjectSubmission.ts](../mobile/src/components/VideoPlayer/projectTransition/useProjectSubmission.ts) · [projectSubmissions.ts](../mobile/src/services/api/projectSubmissions.ts)

**استدعاءات مباشرة**

- [ProjectSubmissionOrchestrator::submit](../backend/app/Services/ProjectSubmissionOrchestrator.php) ← `POST /api/v1/projects/{project}/submissions`
- [ProjectSubmissionEvaluationService::retryEvaluation](../backend/app/Services/ProjectSubmissionEvaluationService.php) ← `POST /api/v1/project-submissions/{submission}/review/retry`
- [ProjectSubmissionReviewService::reviewByStaff](../backend/app/Services/ProjectSubmissionReviewService.php) ← [ViewProjectSubmission::decide](../backend/app/Filament/Resources/ProjectSubmissionResource/Pages/ViewProjectSubmission.php)

**تتبّع القرار**

من [مراجعة المحاولة](../backend/app/Filament/Resources/ProjectSubmissionResource/Pages/ViewProjectSubmission.php) الإجراءين `pass` و`reject` بيتحققوا من صلاحية المراجع وأحدث محاولة
القبول بيسجل التقدم وطلب إعادة التسليم بيظهر للطالب مع السبب
`ProjectSubmission::canReceiveStaffDecision` owns the reviewable state for the dashboard and review service. The service rechecks it and the latest attempt under the learner transaction before saving. Final decisions cannot be reopened by a staff action.

[اختبار مراجعة مشروع بعد النشر](../backend/tests/Feature/API/ProjectRevisionLineageTest.php) يفتح الإجراء في الداش ثم ينشر النسخة الجديدة ويقرأ نفس المحاولة بعد قبولها في تفاصيل المشروع وخريطة الكورس

[المشغل](../mobile/src/screens/reels/useReelsController.tsx) يعرض نتيجة المحاولة في عرض الكورس اللي بدأها ويستنى خريطة التعلم الجديدة قبل إتاحة الانتقال للمقطع التالي

لو التعديل في رابط المرفق أو مدة صلاحيته فمكانه [ProjectAttachmentDownloadService](../backend/app/Services/ProjectAttachmentDownloadService.php) وبيستخدمه تقرير المشروع والشات وطلب تجديد الرابط

**البيانات**<br>
[Project](../backend/app/Models/Project.php) → `projects` · [ProjectSubmission](../backend/app/Models/ProjectSubmission.php) → `project_submissions` · [AiInputAttachment](../backend/app/Models/AiInputAttachment.php) → `ai_input_attachments`

**الداش**<br>
[ProjectSubmissionResource](../backend/app/Filament/Resources/ProjectSubmissionResource.php)

**اختبارات قريبة**<br>
[ProjectSubmissionLookupTest.php](../backend/tests/Feature/API/ProjectSubmissionLookupTest.php) · [ProjectSubmissionEvaluationTest.php](../backend/tests/Feature/ProjectSubmissionEvaluationTest.php) · [projectSubmissionOutboxOwnership.test.ts](../mobile/__tests__/projectSubmissionOutboxOwnership.test.ts)

**تنفيذ في الخلفية**<br>
[EvaluateProjectSubmission.php](../backend/app/Jobs/EvaluateProjectSubmission.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/project-input-attachments/{attachment}/download`](../backend/app/Http/Controllers/API/ProjectController.php) → `downloadInputAttachment`
- [`GET /api/v1/ai-input-attachments/{attachment}`](../backend/app/Http/Controllers/API/ProjectController.php) → `showInputAttachment`
- [`GET /api/v1/project-submissions/{submission}`](../backend/app/Http/Controllers/API/ProjectController.php) → `submissionStatus`
- [`POST /api/v1/project-submissions/{submission}/report/retry`](../backend/app/Http/Controllers/API/ProjectController.php) → `retryInitialReport` · `product.feature:ai_chat ai.consent recovery.write`
- [`POST /api/v1/project-submissions/{submission}/review/request-human`](../backend/app/Http/Controllers/API/ProjectController.php) → `requestHumanReview` · `recovery.write`
- [`POST /api/v1/project-submissions/{submission}/review/retry`](../backend/app/Http/Controllers/API/ProjectController.php) → `retryEvaluation` · `product.feature:project_uploads ai.consent recovery.write`
- [`GET /api/v1/projects/{project}`](../backend/app/Http/Controllers/API/ProjectController.php) → `show`
- [`POST /api/v1/projects/{project}/submissions`](../backend/app/Http/Controllers/API/ProjectController.php) → `submit` · `product.feature:project_uploads ai.consent`
- [`POST /api/v1/projects/{project}/submissions/uploads`](../backend/app/Http/Controllers/API/ProjectController.php) → `uploadSlots` · `product.feature:project_uploads ai.consent`
- [`GET /api/v1/projects/{project}/submissions/uploads`](../backend/app/Http/Controllers/API/ProjectController.php) → `uploadSlots` · `product.feature:project_uploads ai.consent`
- [`GET /api/v1/projects/{project}/submissions/lookup`](../backend/app/Http/Controllers/API/ProjectController.php) → `lookupSubmission`

- [`GET /operations/project-submissions/{record}`](../backend/app/Filament/Resources/ProjectSubmissionResource/Pages/ViewProjectSubmission.php) → `__invoke`

</details>

<a id="report"></a>

## تقرير المشروع ومناقشته

**حالة للفحص**<br>
اطلب التقرير ثم افتح الشات منه وبدّل المشروع وراجع ارتباط الرد بالتسليم الصحيح

**ابدأ من**<br>
[useProjectFeedbackThread.ts](../mobile/src/components/VideoPlayer/projectTransition/useProjectFeedbackThread.ts) · [useProjectFeedback.ts](../mobile/src/components/VideoPlayer/projectTransition/useProjectFeedback.ts)

**استدعاءات مباشرة**

- [ProjectFeedbackThreadService::payload](../backend/app/Services/ProjectFeedbackThreadService.php) ← `GET /api/v1/project-feedback-threads/{thread}`

**خدمات مرتبطة بالرحلة**<br>
[ProjectReportRetryService](../backend/app/Services/ProjectReportRetryService.php)

[ProjectReportAccessService](../backend/app/Services/ProjectReportAccessService.php) يحدد أهلية إنشاء التقرير من الحساب الحالي والاشتراك وشروط التسليم المحفوظة ويستخدمه تسليم المراجعة للتقرير وعرض إعادة المحاولة وقبولها وعامل التقرير نفسه
[ProjectFeedbackThreadService::reportReadState](../backend/app/Services/ProjectFeedbackThreadService.php) يحدد إتاحة التقرير وحالته للمناقشة والتسليم والفهرس من عقد التسليم المحفوظ أو الرد الأول المكتمل والمنشور. قراءة التقرير المحفوظ لا تمنح توليدًا جديدًا أو إعادة محاولة. [ProjectFeedbackThread::publishedInitialReport](../backend/app/Models/ProjectFeedbackThread.php) يحدد اكتمال نشر التقرير الأول من حالة الرسالة ومحتواها. الفهرس يجلب مؤشر وجود التقرير المكتمل دون الرسائل، ويطبق أمر الاستعادة المعيار نفسه عند استعادة جواب مدفوع لم يكتمل نشره.

[ProjectFeedbackThreadService::replyContextFor](../backend/app/Services/ProjectFeedbackThreadService.php) يحدد أهلية الرد الجديد من حالة المناقشة والاشتراك الحالي ويستخدمه العرض ورفع المرفقات وقبول الرسالة والعامل
استرجاع رد مدفوع بالفعل يسبق هذا الفحص في العامل ولا يولد طلبا جديدا
ملخص الفهرس يستخدم شرط جاهزية المناقشة من الخدمة نفسها مع قرار الاشتراك المحسوب للكورس ولا يعيد فحص التمويل لكل مشروع

[AiEntitlementBudgetService::projectFollowupCapacity](../backend/app/Services/AiEntitlementBudgetService.php) يجمع الاستهلاك والحجوزات والرسائل المنتظرة مرة واحدة لتحديد الرصيد المتبقي والانتظار ونفاد السعة
قبول الرسالة وعرض المناقشة وأهلية الترقية يرجعون لهذا الحساب ويظل حجز تكلفة طلب المزود تحت القفل

[ProjectSubmissionFileRetentionService](../backend/app/Services/ProjectSubmissionFileRetentionService.php) يحدد انتهاء الاحتفاظ بملفات التسليم من حالة التقرير وسبب فشله والمهلة ويعيد القرار من السجل المقفول قبل فصل المرفقات
العامل والمراجعة والتنظيف المجدول يطلبون الحذف من الخدمة ولا يمررون قرار حذف محسوبا مسبقا

**البيانات**<br>
[ProjectSubmission](../backend/app/Models/ProjectSubmission.php) → `project_submissions` · [ProjectFeedbackThread](../backend/app/Models/ProjectFeedbackThread.php) → `project_feedback_threads` · [ProjectFeedbackMessage](../backend/app/Models/ProjectFeedbackMessage.php) → `project_feedback_messages`

**الداش**<br>
[ProjectSubmissionResource](../backend/app/Filament/Resources/ProjectSubmissionResource.php)

**اختبارات قريبة**<br>
[ProjectFeedbackReplyPublicationRecoveryTest.php](../backend/tests/Feature/ProjectFeedbackReplyPublicationRecoveryTest.php) · [projectFeedbackLifecycle.test.tsx](../mobile/__tests__/projectFeedbackLifecycle.test.tsx)

**تنفيذ في الخلفية**<br>
[GenerateProjectFeedback.php](../backend/app/Jobs/GenerateProjectFeedback.php) · [GenerateProjectFeedbackReply.php](../backend/app/Jobs/GenerateProjectFeedbackReply.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/v1/project-feedback-threads/{thread}`](../backend/app/Http/Controllers/API/ProjectController.php) → `feedbackThread`
- [`POST /api/v1/project-feedback-threads/{thread}/attachments`](../backend/app/Http/Controllers/API/ProjectController.php) → `uploadFeedbackAttachment` · `product.feature:ai_chat ai.consent`
- [`POST /api/v1/project-feedback-threads/{thread}/messages`](../backend/app/Http/Controllers/API/ProjectController.php) → `sendFeedbackMessage` · `product.feature:ai_chat ai.consent`

</details>

<a id="portfolio"></a>

## البرتفوليو من المسودة للنشر

[متابعة اكتمال الرفع](../mobile/src/services/portfolioMediaDelivery.ts) تحفظ رقم التحديث للحساب حتى بعد حفظ بياناته أو تجديد جلسته
منع تكرار الطلب وحماية نتيجته يظلان مرتبطين بالحساب والجلسة معًا

[سعة الملفات](../backend/app/Services/PortfolioUploadCapacity.php) تحسب الصور المكتملة وحجوزات الفيديو النشطة وتستثني حجز الفيديو نفسه عند إعادة المحاولة
فحص السعة قبل حفظ الصورة أو حجز الفيديو أو إلحاقه يظل تحت قفل المشروع
[سجل الملفات المحذوفة](../backend/app/Models/PortfolioDeletedUpload.php) يملك هوية الرفع المحذوف وقرار رفض إعادة محاولته للصورة والفيديو

[سجل النشر](../backend/app/Models/PortfolioPublication.php) هو مصدر النسخة العامة
حالة الموافقة على الحساب لا تنشر مسودة ولا يُنشأ سجل نشر تلقائيًا عند تعديل الاسم أو العمل أو الملف
إيصال حذف ملف يعيد حالة العمل من نفس قراءة المشروع ويوقف إتاحة المشاركة لو آخر ملف منشور اتحذف حتى لو لسه فيه ملف في المسودة.

**حالة للفحص**<br>
افتح الرابط العام أثناء رفع الفيديو ثم بعد الاعتماد وقارن اللي يشوفه الزائر باللي يشوفه صاحب العمل

**ابدأ من**<br>
[usePortfolioCreateFlow.ts](../mobile/src/screens/Profile/gallery/usePortfolioCreateFlow.ts) · [usePortfolioPublication.ts](../mobile/src/screens/Profile/gallery/usePortfolioPublication.ts) · [usePortfolioUploadSession.ts](../mobile/src/screens/Profile/gallery/usePortfolioUploadSession.ts)

**استدعاءات مباشرة**

- [PortfolioUploadAccessService::decision](../backend/app/Services/PortfolioUploadAccessService.php) ← `GET /api/v1/portfolio/upload-access`
- [PublicPortfolioService::find](../backend/app/Services/PublicPortfolioService.php) ← `GET /api/v1/public/portfolios/{slug}`
- [PortfolioModerationService::setSharingSuspended](../backend/app/Services/PortfolioModerationService.php) ← [ViewFeedback::getHeaderActions](../backend/app/Filament/Resources/FeedbackResource/Pages/ViewFeedback.php)

**خدمات مرتبطة بالرحلة**<br>
[PortfolioVideoUploadService](../backend/app/Services/PortfolioVideoUploadService.php)

**تتبّع القرار**

الطالب يضغط «نشر العمل» ليتاح العمل المختار وحده على الرابط العام بعد جاهزية ملفاته
فتح المعرض أو إكمال رفع ملف أو تسليم مشروع الكورس يترك المسودة خاصة
عند وجود بلاغ يمكن لصاحب صلاحية إدارة الأعمال إيقاف المشاركة أو إعادتها من [البلاغ](../backend/app/Filament/Resources/FeedbackResource/Pages/ViewFeedback.php)

**البيانات**<br>
[PortfolioItem](../backend/app/Models/PortfolioItem.php) → `portfolio_items` · [PortfolioMedia](../backend/app/Models/PortfolioMedia.php) → `portfolio_media` · [PortfolioVideoUpload](../backend/app/Models/PortfolioVideoUpload.php) → `portfolio_video_uploads` · [PortfolioPublication](../backend/app/Models/PortfolioPublication.php) → `portfolio_publications`

**الداش**<br>
[معاينة العمل المبلّغ عنه](../backend/app/Http/Controllers/Admin/PortfolioPreviewController.php)

**اختبارات قريبة**<br>
[PortfolioUploadAccessTest.php](../backend/tests/Feature/API/PortfolioUploadAccessTest.php) · [PortfolioPublicationTest.php](../backend/tests/Feature/PortfolioPublicationTest.php) · [portfolioPublicationMutationBoundary.test.tsx](../mobile/__tests__/portfolioPublicationMutationBoundary.test.tsx)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/v1/portfolio`](../backend/app/Http/Controllers/API/PortfolioController.php) → `index`
- [`POST /api/v1/portfolio`](../backend/app/Http/Controllers/API/PortfolioController.php) → `store`
- [`GET /api/v1/portfolio-profile`](../backend/app/Http/Controllers/API/PortfolioProfileController.php) → `show`
- [`PUT /api/v1/portfolio-profile`](../backend/app/Http/Controllers/API/PortfolioProfileController.php) → `update`
- [`GET /api/v1/portfolio/eligible-projects`](../backend/app/Http/Controllers/API/PortfolioController.php) → `eligibleProjects`
- [`GET /api/v1/portfolio/upload-access`](../backend/app/Http/Controllers/API/PortfolioController.php) → `uploadAccess`
- [`GET /api/v1/portfolio/{id}`](../backend/app/Http/Controllers/API/PortfolioController.php) → `show`
- [`POST /api/v1/portfolio/{id}`](../backend/app/Http/Controllers/API/PortfolioController.php) → `update`
- [`DELETE /api/v1/portfolio/{id}`](../backend/app/Http/Controllers/API/PortfolioController.php) → `destroy`
- [`POST /api/v1/portfolio/{id}/finalize`](../backend/app/Http/Controllers/API/PortfolioController.php) → `finalize`
- [`POST /api/v1/portfolio/{id}/move`](../backend/app/Http/Controllers/API/PortfolioController.php) → `move`
- [`POST /api/v1/portfolio/{id}/media`](../backend/app/Http/Controllers/API/PortfolioMediaController.php) → `append`
- [`POST /api/v1/portfolio/{id}/media/video-uploads`](../backend/app/Http/Controllers/API/PortfolioMediaController.php) → `issueVideoUpload`
- [`POST /api/v1/portfolio/{id}/media/video-uploads/claim`](../backend/app/Http/Controllers/API/PortfolioMediaController.php) → `claimVideoUpload`
- [`POST /api/v1/portfolio/{id}/media/video-uploads/renew`](../backend/app/Http/Controllers/API/PortfolioMediaController.php) → `renewVideoUpload`
- [`DELETE /api/v1/portfolio/{id}/media/{mediaId}`](../backend/app/Http/Controllers/API/PortfolioMediaController.php) → `destroy`
- [`GET /api/v1/public/portfolios/{slug}`](../backend/app/Http/Controllers/API/PublicPortfolioController.php) → `show`
- [`GET /@{slug}`](../backend/app/Http/Controllers/PublicPortfolioController.php) → `show`
- [`GET /@{slug}/p/{projectId}`](../backend/app/Http/Controllers/PublicPortfolioController.php) → `project`
- [`POST /@{slug}/report`](../backend/app/Http/Controllers/PortfolioReportController.php) → `store`

- [`GET /dashboard/users/{user}/portfolio-preview`](../backend/app/Http/Controllers/Admin/PortfolioPreviewController.php) → `show`

</details>

<a id="certificate"></a>

## الشهادة ورابط التحقق

[CourseEntitlementService](../backend/app/Services/CourseEntitlementService.php) يحدد صلاحيات الشات والشهادة للكورس ويستخدم عرض تفاصيل الكورس ورد الترقية المفعّلة بالفعل نفس الحق. إصدار الشهادة يراجع شروط الإنجاز بشكل منفصل.
قائمة ترقية الشهادات تستخدم `CourseProgress.completed` من حالة الاكتمال المحسوبة على السيرفر ولا تستخدم تقريب النسبة

[تنسيق الحروف العربية](../backend/app/Support/CertificateText.php) مشترك بين رسامي الشهادة ويترك قياس السطور للرسم المعتمد

**حالة للفحص**<br>
ابدأ باسم حساب ثنائي من شاشة الكورس أو من شهادات الحساب ثم اكتب اسمًا ثلاثيًا بالعربي واطلب الإصدار مرتين وتأكد إن الشهادة واحدة والاسم محفوظ زي ما كتبته<br>
الإصدار الجديد يقبل ٣ كلمات عربية أو أكتر عشان الاسم المركب ويقبل التشكيل والمسافات المتكررة قبل حفظ الاسم<br>
افتح شهادة قديمة باسم ثنائي ثم جرّب استرجاع صورتها لو كانت معلقة وتأكد إنها تفتح باسمها وتصميمها الأصليين

**ابدأ من**<br>
[شاشة الكورس](../mobile/src/screens/CourseCertificate.tsx) · [شهادات الحساب](../mobile/src/screens/Profile/Certificates.tsx) · [خانة الاسم المشتركة](../mobile/src/screens/Profile/certificates/CertificateContent.tsx) · [شرط تفعيل زر الإصدار](../mobile/src/utils/certificateHolderName.ts) · [تأكيد الإصدار والاسترداد](../mobile/src/screens/Profile/certificates/useCertificatesController.ts) · [طلب الموبايل](../mobile/src/services/api/certificates.ts) · [شرط الاسم في الباك](../backend/app/Support/CertificateHolderName.php)

**استدعاءات مباشرة**

- [CertificateEligibilityService::for](../backend/app/Services/CertificateEligibilityService.php) ← `POST /api/v1/certificates/{courseId}/issue`
- [CertificateService::generate](../backend/app/Services/CertificateService.php) ← `POST /api/v1/certificates/{courseId}/issue`

**خدمات مرتبطة بالرحلة**<br>
[CertificateIssuanceSnapshotService](../backend/app/Services/CertificateIssuanceSnapshotService.php) · [CertificateQrDestinationService](../backend/app/Services/CertificateQrDestinationService.php)

فتح الشهادة ومشاركتها وحفظها وإلغاء تنزيلها ترجع لنفس عرض الشهادة السارية في الحساب الحالي من شاشة الكورس أو صفحة الحساب

[التسوية المالية](../backend/app/Services/FinancialProvenanceService.php) تسحب أو تستعيد إتاحة نفس الشهادة بحسب الحق المتبقي من الشراء ولا تغيّر بيانات الإصدار المحفوظة

فحص ملفات الشهادات في [استعادة النسخة الاحتياطية](../backend/app/Console/Commands/VerifyRestoreDrill.php) يستخدم `Certificate::activeCredential` على قاعدة الاستعادة قبل تحديد حجم العينة ولا يحسب ملفات الشهادات الملغية ضمن الملفات المطلوبة

وقت الإصدار بيتحفظ الاسم وإصدار التصميم ووجهة الـQR في سجل الشهادة<br>
لو الطالب اجتاز مشاريع الكورس وعنده أعمال منشورة فالرمز بيفتح أعماله وفي باقي الحالات بيفتح التحقق من الشهادة<br>
[مولّد الصورة](../backend/app/Services/CertificateArtworkRenderer.php) بيرسم بيانات الإصدار المحفوظة على [خلفية الشهادة المعتمدة](../backend/resources/certificates/paper/paper.png) و[مولّد الـPDF](../backend/app/Services/CertificatePdfService.php) بيضمّن نفس الصورة

**البيانات**<br>
[Certificate](../backend/app/Models/Certificate.php) → `certificates` · [CourseEnrollment](../backend/app/Models/CourseEnrollment.php) → `course_enrollments`

**الداش**<br>
[ContentWorkspace](../backend/app/Filament/Pages/ContentWorkspace.php) · [معاينة الشهادة بنفس مولّد الإصدار](../backend/app/Http/Controllers/Admin/CourseCertificatePreviewController.php)

**اختبارات قريبة**<br>
[CertificateIssuanceSnapshotTest.php](../backend/tests/Feature/CertificateIssuanceSnapshotTest.php) · [CertificateIssuanceRecoveryTest.php](../backend/tests/Feature/CertificateIssuanceRecoveryTest.php) · [courseCertificateJourney.test.tsx](../mobile/__tests__/courseCertificateJourney.test.tsx) · [حدود النص والتصميم حسب إصدار الشهادة](../backend/tests/Unit/CertificateArtworkRendererTest.php) · [مطابقة معاينة الداش](../backend/tests/Feature/AdminCourseCertificatePreviewTest.php)

**تنفيذ في الخلفية**<br>
[RecoverPendingCertificate.php](../backend/app/Jobs/RecoverPendingCertificate.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/v1/certificates`](../backend/app/Http/Controllers/API/CertificateController.php) → `index`
- [`GET /api/v1/certificates/{courseId}`](../backend/app/Http/Controllers/API/CertificateController.php) → `show`
- [`POST /api/v1/certificates/{courseId}/issue`](../backend/app/Http/Controllers/API/CertificateController.php) → `issue`
- [`GET /dashboard/courses/{course}/certificate-preview`](../backend/app/Http/Controllers/Admin/CourseCertificatePreviewController.php) → `__invoke`
- [`GET /c/{publicId}`](../backend/app/Http/Controllers/PublicCertificateController.php) → `show`
- [`GET /c/{publicId}/artifact`](../backend/app/Http/Controllers/PublicCertificateController.php) → `artifact`
- [`GET /c/{publicId}/download`](../backend/app/Http/Controllers/PublicCertificateController.php) → `download`

</details>

<a id="inbox"></a>

## الإشعارات ورسائل الرئيسية

`AdminNotification::isCampaignPolicy` يميز إعداد مهلة حملات الكورس عن القالب الذي يصيغ رسالة تلقائية
في `course_promotion` و`continue_course` تعدّل الصفحة مهلة الجمهور فقط أما النص والصورة والموعد وإلغاء الإرسال فتملكها الحملة
الحفظ تحت القفل يرفض كتابة خصائص القالب القديمة لهذين النوعين وتصفية التفعيل لا تصنفهما كقالب مفعّل أو موقوف
نسخة المحرر ترتبط بمهلة الإرسال ولا تتأثر بصورة أو نص قديم غير مستخدم

[NotificationTemplateVariables](../backend/app/Support/NotificationTemplateVariables.php) يملك متغيرات كل حدث وقواعد استبدالها في العنوان والنص والأزرار
محرر القالب والحفظ تحت القفل يرجعان لنفس العقد حسب هوية القالب المحفوظة
لو سياق الإرسال ناقص يستخدم الحدث نصه البديل ولا يرسل متغيرًا غير مستبدل أو يضع مكافأة الترحيب مكان مكافأة حدث آخر
[اختبار القوالب والتسليم](../backend/tests/Feature/NotificationTemplateVariablesTest.php)

صياغة الإشعار المعروض تمر عبر `StudentNotificationResource` و`StudentNotificationPresentationService` فقط ولا توجد دوال ترجمة موازية في الموديل
عنوان الوجهة في سجل الحملة يعتمد على نفس تحويل روابط ركن المستخدم في صندوق الوارد مع الاحتفاظ بالرابط الأصلي في سجل التسليم

`StudentNotification` يملك إيصال القراءة في التحديث الفردي والجماعي ويحدّث غير المقروء فقط حتى يحتفظ بوقت أول قراءة وحساب صاحب الإشعار

`mobile/src/services/notificationContract.ts` يملك قواعد الإشعار الجاهز للعرض ونوعه في رد API والتخزين المحلي
`markNotificationRead` يؤكد القراءة على السيرفر ثم يحدّث `mobile/src/services/notificationCache.ts` لكل مداخل الإشعار
التخزين المحلي يحافظ على القراءة المؤكدة عند وصول صفحة أقدم ولا يؤخر فتح وجهة الإشعار
دليل المداخل والتخزين وتبديل الحساب في `mobile/__tests__/notificationReadCache.test.ts`
رد الصفحة يرفض السجل غير الصالح حتى لا يتخطاه المؤشر بينما استعادة التخزين تتجاهل السجل التالف وتحافظ على الباقي

قنوات أندرويد مصدرها `backend/resources/learner-contracts/notification_channels.json` ويستخدمها مرسل Push والهاتف
أمر `node mobile/scripts/sync-learner-contracts.js` يزامن نسخة الهاتف واسم القناة الافتراضية في إعداد Expo وAndroidManifest ويكشف اختلافها بوضع `--check`
معرّف فئة إجراءات التذكير في iOS مستقل عن قناة أندرويد ولو اتفق النص الحالي

`NotificationAudience::normalizeIds` يحدد هوية مجموعة المستلمين والاستبعادات في الحفظ وإعادة المحاولة وعامل الإرسال ومفتاح تفرد الدفعة بغض النظر عن ترتيب الأرقام أو تكرارها

`NotificationCampaign::canDeliverCourse` يحدد إتاحة الكورس للحملة عند التنسيق وعند تسليم الدفعة مع بقاء قراءة الكورس تحت القفل
استثناء الكورس المخفي للطالب المحدد أو جمهور المشتركين مصدره `NotificationDeliveryPolicy::allowsHiddenCourse` ويستخدمه محرر الحملة أيضًا
فحص جاهزية النشر في المحرر منفصل عن فحص الإتاحة الحالية وقت التسليم

عداد تعثر Push في الحملة ولوحة التشغيل يرجع إلى `StudentNotification::failedPushes` ويستبعد التخطي بسبب الأهلية أو مهلة الإرسال
سجل الحملة يحتفظ بالفشل غير المصنف أما تنبيه التشغيل فيشترط وجود كود خطأ

[آخر ضغطة من رابط أو إشعار](../mobile/src/navigation/externalNavigationTap.ts) تحدد الوجهة حتى لو تأخر تحميل تفاصيل الإشعار السابق

**حالة للفحص**<br>
افصل رسالة الهدية على الرئيسية عن صندوق الإشعارات وعن Push واختبر تحديد الكل كمقروء مع أكتر من صفحة

**ابدأ من**<br>
[Notifications.tsx](../mobile/src/screens/Notifications.tsx) · [useHomeEngagement.ts](../mobile/src/screens/home/useHomeEngagement.ts)

**استدعاءات مباشرة**

- [StudentHomeNotificationReadService::constrainCandidates](../backend/app/Services/StudentHomeNotificationReadService.php) ← `GET /api/v1/notifications`
- [EngagementOfferService::next](../backend/app/Services/EngagementOfferService.php) ← `GET /api/v1/engagement/next`
- [AdminNotificationCampaignAuthoringService::author](../backend/app/Services/AdminNotificationCampaignAuthoringService.php) ← [CreateNotificationCampaign::handleRecordCreation](../backend/app/Filament/Resources/NotificationCampaignResource/Pages/CreateNotificationCampaign.php)
- [NotificationCampaignService::queue](../backend/app/Services/NotificationCampaignService.php) ← [AdminNotificationCampaignAuthoringService::author](../backend/app/Services/AdminNotificationCampaignAuthoringService.php)

**تتبّع القرار**

تفعيل تذكير التعلم من الإعدادات أو المشغل يمر من [طابور تعديل إعدادات الحساب](../mobile/src/services/pendingAccountWrites.ts). التفعيل المؤكد يلغي الإيقاف الأقدم المعلّق، وإذا تعذر تسجيل الجهاز يظل الإيقاف في الطابور لحد ما البروفايل يأكده.

[سياسة التسليم](../backend/app/Services/NotificationDeliveryPolicy.php) تملك شروط نشاط الحساب وقبول التسويق
[اختيار المستلمين](../backend/app/Support/NotificationRecipientSelector.php) يستخدمها للمعاينة والإرسال ويضيف شروط جمهور الكورس وفترة الانتظار
تُراجع الأهلية مرة أخرى تحت قفل المستلم قبل كتابة الإشعار وقفل إشعارات الجهاز لا يمنع صندوق الإشعارات داخل التطبيق

إلغاء الحملة وإعادة المحاولة يمران من [إجراء الحملة](../backend/app/Filament/Support/NotificationCampaignAction.php) إلى `cancel` و`retry` في [خدمة الحملات](../backend/app/Services/NotificationCampaignService.php)

إرسال تجربة من [صفحة إنشاء الحملة](../backend/app/Filament/Resources/NotificationCampaignResource/Pages/CreateNotificationCampaign.php) بيختبر حساب واحد
للجمهور الإنشاء بيسجل الحملة وفي الإرسال المجدول [أمر فك الجدولة](../backend/app/Console/Commands/DispatchScheduledNotificationCampaigns.php) بيطلقها لما يحين وقتها
[اختيار المستلمين](../backend/app/Jobs/SendStudentNotification.php) يسبق [كتابة إشعاراتهم](../backend/app/Jobs/DeliverStudentNotificationChunk.php) وظهور الحملة في الداش لوحده ما يؤكدش وصولها
في [صفحة الحملة](../backend/app/Filament/Resources/NotificationCampaignResource/Pages/ViewNotificationCampaign.php) الإجراءين هما الإلغاء وإعادة المحاولة [اختبار التسليم](../backend/tests/Feature/NotificationCampaignDeliveryTest.php)

**البيانات**<br>
[StudentNotification](../backend/app/Models/StudentNotification.php) → `student_notifications` · [NotificationCampaign](../backend/app/Models/NotificationCampaign.php) → `notification_campaigns` · [NotificationPushDelivery](../backend/app/Models/NotificationPushDelivery.php) → `notification_push_deliveries` · [UserDeviceToken](../backend/app/Models/UserDeviceToken.php) → `user_device_tokens`

**الداش**<br>
[NotificationCampaignResource](../backend/app/Filament/Resources/NotificationCampaignResource.php) · [NotificationTemplateResource](../backend/app/Filament/Resources/NotificationTemplateResource.php)

**اختبارات قريبة**<br>
[EngagementExperienceTest.php](../backend/tests/Feature/EngagementExperienceTest.php) · [StudentNotificationDeliveryTest.php](../backend/tests/Feature/StudentNotificationDeliveryTest.php) · [notificationReadAcknowledgement.test.tsx](../mobile/__tests__/notificationReadAcknowledgement.test.tsx)

**تنفيذ في الخلفية**<br>
[DeliverStudentNotificationChunk.php](../backend/app/Jobs/DeliverStudentNotificationChunk.php) · [SendUserPushNotification.php](../backend/app/Jobs/SendUserPushNotification.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/v1/engagement/messages/{systemKey}`](../backend/app/Http/Controllers/API/AdminNotificationsController.php) → `message`
- [`GET /api/v1/engagement/next`](../backend/app/Http/Controllers/API/EngagementController.php) → `next`
- [`GET /api/v1/notifications`](../backend/app/Http/Controllers/API/StudentNotificationController.php) → `getAll`
- [`POST /api/v1/notifications/mark-all-read`](../backend/app/Http/Controllers/API/StudentNotificationController.php) → `markAllAsRead`
- [`GET /api/v1/notifications/{id}`](../backend/app/Http/Controllers/API/StudentNotificationController.php) → `show`
- [`POST /api/v1/notifications/{id}/mark-read`](../backend/app/Http/Controllers/API/StudentNotificationController.php) → `markAsRead`
- [`POST /api/v1/user/device-token`](../backend/app/Http/Controllers/API/SignController.php) → `updateDeviceToken`
- [`DELETE /api/v1/user/device-token`](../backend/app/Http/Controllers/API/SignController.php) → `deleteDeviceToken`

- [`GET /operations/notifications/create`](../backend/app/Filament/Resources/NotificationCampaignResource/Pages/CreateNotificationCampaign.php) → `__invoke`
- [`GET /operations/notifications/{record}`](../backend/app/Filament/Resources/NotificationCampaignResource/Pages/ViewNotificationCampaign.php) → `__invoke`

</details>

<a id="support"></a>

## المساعدة والبلاغات

فتح بلاغ ومتابعة الردود يتطلبان تسجيل الدخول وتظل صفحة التواصل العامة متاحة لمشاكل الدخول

جلسة Chatwoot تُقرأ من `POST /api/v1/support/widget-session` وتوقيع الحساب يخرج من الباك فقط
يفتح Chatwoot SDK المحادثة بعد استبدال التذكرة بجلسة المتصفح ويتيح تحديث الصفحة في الجلسة نفسها
بيئة التطوير الخاصة بالدعم في [compose.chatwoot.yaml](../backend/compose.chatwoot.yaml)
اضبط `CHATWOOT_SECRET_KEY_BASE` و`CHATWOOT_POSTGRES_PASSWORD` محليًا ثم شغّل `docker compose -f backend/compose.chatwoot.yaml up -d` من جذر المشروع
الخدمة متاحة محليًا على المنفذ 3100 ويصل محاكي Android إليه عبر `adb reverse tcp:3100 tcp:3100`
في قناة Website فعّل فرض التحقق من هوية المستخدم وانقل عنوان الخدمة ورمز القناة وسر التحقق إلى إعدادات الباك
المحادثات ومرفقاتها في Chatwoot CE ويظل رابط بلاغ المحتوى يفتح البلاغ نفسه في ركن
يفتح الموظف محادثة البلاغ من الداش ويصل الطالب لنفس البلاغ من الإشعار
اربط بلاغات الطلاب بقناة API مستقلة مع تفعيل Lock to single conversation وسجّل رقمها في `CHATWOOT_REPORT_INBOX_ID`
لكل بلاغ source_id مستقل وتستخدم قناة الدعم العام Website حتى يظل سجل كل بلاغ منفصلا
اضبط Webhook القناة على `/api/integrations/chatwoot/reports` من عنوان الباك الذي يصل إليه عامل Chatwoot واحفظ سر توقيع القناة في `CHATWOOT_REPORT_WEBHOOK_SECRET`
عامل Laravel على طابور `operations` يرسل رسائل الطالب والصور بعد حفظ البلاغ ويحتاج التطوير المحلي عامل `database` إذا كان الطابور الافتراضي `sync`
موظف خدمة العملاء يفتح محادثة البلاغ في Chatwoot ويحوّلها للفريق من نفس المكان وصرف التعويض يحتاج صلاحية المالية

من شاشة تواصل معنا يقدر الطالب يرجع لبلاغاته المفتوحة من غير ما يستنى إشعار
القائمة بتقرأ ملخص بلاغات الحساب بس من `GET /api/v1/feedback?view=summary&status_scope=open` من غير طلبات لـ Chatwoot
يقرأ التطبيق ردود الموظف العامة من Chatwoot ويسجل الباك إشعارا واحدا لكل رد موقع بينما تبقى حالة البلاغ والتعويض في ركن
أضف خاصية اتصال من نوع رابط بالمفتاح `rokn_student` لفتح ملف الطالب وطلباته في ركن حيث تتحقق صلاحيات المالية عند التعويض
اضبط `CHATWOOT_ACCOUNT_ID` و`CHATWOOT_API_TOKEN` لحساب الخدمة المحلي ليضع المجدول حذف كل جهة اتصال في مهمة مستقلة على طابور operations بعد حذف حساب ركن

فتح إشعار لنفس البلاغ يحدّث المحادثة من غير ما يمسح مسودة الرد
لو ردود Chatwoot ما اتحمّلتش يفضل البلاغ ورسائل ركن وصندوق الرد متاحين ويظهر تنبيه منفصل

**حالة للفحص**<br>
ابعث بلاغ بمرفق ثم افتح الرد من الحساب صاحب البلاغ وراجع ظهوره في الداش
Chatwoot يأخذ اسم العرض من `User::name` مثل البروفايل ويحتفظ برقم الطالب الثابت لتعريف المحادثة

**ابدأ من**<br>
[Feedback.tsx](../mobile/src/screens/Feedback.tsx)

**استدعاءات مباشرة**

- [ChatwootSupport::openUrl](../backend/app/Services/ChatwootSupport.php) ← `POST /api/v1/support/widget-session`
- [SupportCaseReadService::customerHistory](../backend/app/Services/SupportCaseReadService.php) ← `GET /api/v1/feedback`
- [ContactSubmissionService::submit](../backend/app/Services/ContactSubmissionService.php) ← `POST /api/v1/contact`
- [SupportCaseCompensationService::compensate](../backend/app/Services/SupportCaseCompensationService.php) ← [ViewFeedback::getHeaderActions](../backend/app/Filament/Resources/FeedbackResource/Pages/ViewFeedback.php)
- [OrderLifecycleService::compensateCourseOrder](../backend/app/Services/OrderLifecycleService.php) ← [SupportCaseCompensationService::compensate](../backend/app/Services/SupportCaseCompensationService.php)

**تتبّع القرار**

رقم نسخة البلاغ يخرج من نفس قراءة الحالة في الباك ويرتب تحديث تفاصيل البلاغ وإيصال الرد في التطبيق لما الردود توصل بترتيب مختلف

[مرفق البلاغ](../backend/app/Models/FeedbackAttachment.php) يتاح للعميل في عرض البلاغ وعند فتح الرابط الموقّع بنفس شرط ظهور الرسالة وحالة فحص الملف ويرجع عرض الموظف لصلاحية الداش

من [شاشة البلاغ](../backend/app/Filament/Resources/FeedbackResource/Pages/ViewFeedback.php) إجراء `compensate` بيراجع نسخة البلاغ والطلب المؤكد قبل تسجيل التعويض
[تأكيد التعويض](../backend/tests/Feature/AdminSupportCaseCompensationFormTest.php) يعيد قراءة صلاحية المالية حتى لو النموذج اتفتح قبل تغيير الدور
اتبع رقم الطلب لحد حركة المحفظة من نوع `course_service_compensation` وتحقق من حدث البلاغ في نفس المعاملة [اختبار التعويض](../backend/tests/Feature/SupportCaseAdministrationOwnershipTest.php)

**البيانات**<br>
[FeedbackReport](../backend/app/Models/FeedbackReport.php) → `feedback_reports` · [FeedbackAttachment](../backend/app/Models/FeedbackAttachment.php) → `feedback_attachments` · [SupportCaseMessage](../backend/app/Models/SupportCaseMessage.php) → `support_case_messages` · [Contact](../backend/app/Models/Contact.php) → `contacts`

**الداش**<br>
[FeedbackResource](../backend/app/Filament/Resources/FeedbackResource.php) · [ContactResource](../backend/app/Filament/Resources/ContactResource.php)

**اختبارات قريبة**<br>
[SupportWidgetSessionTest.php](../backend/tests/Feature/SupportWidgetSessionTest.php) · [feedbackReplyDraft.test.ts](../mobile/__tests__/feedbackReplyDraft.test.ts)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/feedback/{publicId}/attachments/{attachment}`](../backend/app/Http/Controllers/API/FeedbackController.php) → `attachment`
- [`POST /api/v1/contact`](../backend/app/Http/Controllers/API/TasksController.php) → `contact`
- [`POST /api/v1/support/widget-session`](../backend/app/Http/Controllers/API/SupportWidgetSessionController.php) → `__invoke` · `recovery.write`
- [`POST /api/integrations/chatwoot/reports`](../backend/app/Http/Controllers/API/ChatwootReportWebhookController.php) → `__invoke` · `recovery.write`
- [`GET /api/v1/feedback`](../backend/app/Http/Controllers/API/FeedbackController.php) → `index`
- [`GET /api/v1/feedback/{publicId}`](../backend/app/Http/Controllers/API/FeedbackController.php) → `show`
- [`POST /api/v1/feedback/{publicId}/messages`](../backend/app/Http/Controllers/API/FeedbackController.php) → `reply` · `recovery.write`

- [`GET /operations/feedback/{record}`](../backend/app/Filament/Resources/FeedbackResource/Pages/ViewFeedback.php) → `__invoke`

</details>

<a id="settings"></a>

## الإعدادات والمحتوى المنشور

المشغّل والصفحات اللي بتعرض صور التطبيق وشاشة الإعدادات بتستهلك نفس نسخة الإعدادات العامة في TanStack Query. تحديث النسخة من شاشة الإعدادات أو رجوع التطبيق للمقدمة يوصل للمشاهد المفتوحة اللي بتعرض الصور وروابط المتاجر.

[تفضيلات الحساب](../mobile/src/services/api/accountProfile.ts) تتحقق من القيم المحفوظة في رد البروفايل قبل حذف طلب المشاهدة أو الخصوصية من [طابور المزامنة](../mobile/src/services/pendingAccountWrites.ts). [عقد جودة التشغيل](../mobile/src/config/playbackQuality.ts) يربط توفير البيانات بجودة البروفايل المشتركة مع الاحتفاظ باختيار الجهاز في الإعدادات والمشغل.

[ActionSheet](../mobile/src/components/ui/ActionSheet.tsx) يملك تمرير المحتوى ذي الارتفاع التلقائي وإعدادات الكيبورد للنوافذ
نماذج الشهادة والبورتفوليو داخله تستخدم `BottomSheetScrollView` و`BottomSheetTextInput` لإبقاء القياس والتمرير والتركيز عند المكتبة نفسها
شاشة الشهادة المستقلة تحتفظ بإدخالها العادي ولا تعتمد على سياق النافذة

**حالة للفحص**<br>
قارن قيمة محفوظة في الداش باللي بيقرأه التطبيق بعد إعادة فتح الصفحة

**ابدأ من**<br>
[Settings.tsx](../mobile/src/screens/Settings.tsx) · [InformationPage.tsx](../mobile/src/screens/Informations/InformationPage.tsx)

**استدعاءات مباشرة**

- [PublicAppSettingsService::snapshot](../backend/app/Services/PublicAppSettingsService.php) ← `GET /api/v1/content/pages/{page}`
- [ManagedPublicContentService::body](../backend/app/Services/ManagedPublicContentService.php) ← `GET /api/v1/content/pages/{page}`
- [AdminProductFeatureAuthoringService::update](../backend/app/Services/AdminProductFeatureAuthoringService.php) ← [ProductFeatureSwitches::table](../backend/app/Filament/Pages/ProductFeatureSwitches.php)

**تتبّع القرار**

إجراء `decide` في [مفاتيح التشغيل](../backend/app/Filament/Pages/ProductFeatureSwitches.php) يحتاج صلاحية تعديل الميزة
لو مفتاح مقفول للطالب بيرجع الطلب المحمي `503` قبل دخول المعالج
قارن بوابات مسار القراءة بمسار الكتابة لنفس الميزة [اختبار مفاتيح التشغيل](../backend/tests/Feature/ProductFeatureFlagTest.php)

**البيانات**<br>
[Setting](../backend/app/Models/Setting.php) → `settings` · [ProductFeatureFlag](../backend/app/Models/ProductFeatureFlag.php) → `product_feature_flags`

**الداش**<br>
[AppSettings](../backend/app/Filament/Pages/AppSettings.php) · [PublicContent](../backend/app/Filament/Pages/PublicContent.php) · [ProductFeatureSwitches](../backend/app/Filament/Pages/ProductFeatureSwitches.php)

**اختبارات قريبة**<br>
[FilamentPublicContentWorkflowTest.php](../backend/tests/Feature/FilamentPublicContentWorkflowTest.php) · [settingsContract.test.ts](../mobile/__tests__/settingsContract.test.ts)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/v1/content/pages/{page}`](../backend/app/Http/Controllers/API/PublicContentController.php) → `show`
- [`GET /api/v1/product-features`](../backend/app/Http/Controllers/API/ProductFeatureController.php) → `index`
- [`GET /api/v1/settings`](../backend/app/Http/Controllers/API/HomeController.php) → `settings`

- [`GET /operations/product-feature-switches`](../backend/app/Filament/Pages/ProductFeatureSwitches.php) → `__invoke`

</details>

<a id="analytics"></a>

## قياس الاستخدام والتحليلات

عند ضبط `POSTHOG_INGEST_HOST` و`POSTHOG_PROJECT_TOKEN` يرسل طابور `operations` أحداث التصفح المعتمدة ومراحل الشراء والمشاهدة التي أكدها السيرفر عبر [واجهة PostHog](https://posthog.com/docs/api/capture)
تفتح صفحة تحليلات المنتج لوحة الموظفين الخاصة من `POSTHOG_DASHBOARD_URL` ومنها تقرير مصدر فتح الكورس والشراء
لإنشاء اللوحة في مشروع PostHog جديد يرسل مسؤول المشروع ناتج الأمر `php backend/scripts/export-posthog-journeys.php` إلى `POST /api/projects/{project_id}/dashboards/create_from_template_json/` مرة واحدة ثم يضبط رابط اللوحة الخاصة
مقياس الجلسات في الداش محلي ولا يُرسل معرّف الجلسة إلى PostHog
هوية الحدث تثبت عند أول استقبال ولا تتغير بإعادة الإرسال بعد تسجيل الدخول حتى يظل التقرير مطابقًا لما تسلّمه PostHog
الأحداث الجديدة بعد الدخول تُنسب للحساب ولا تُدمج جلسة الزائر بأثر رجعي
مهلة إرسال أحداث العميل وسماح فرق الساعة يحددهما عقد `client_event_timing.json` ويستخدمهما التطبيق والتحقق والتسجيل في الباك
بلاغ العطل يحتفظ محليًا بمفتاح صاحبه من `sessionIdentityKey` ولا يرسل تسجيل الدخول إلا إذا ظل الحساب نفسه
إذا تغيّر الحساب أو كان تقرير إغلاق من النظام بلا صاحب مؤكد يُرسل بلا نسبة لحساب ولا يُحفظ التوكن في الطابور
تصنيف الأعطال في القائمة والعداد يملكه `ClientEvent::failures`
هوية الكورس الأصلي في التقرير تأتي من `CourseRevisionResolver::reportingIdFor` وتقبل الأصل المحذوف دون منح حق تعديل له
محاولة المشروع ترجع للكورس المسجل وقت التسليم. المحاولات الأقدم تتبع المشروع الأصلي لو انتقل للأرشيف أثناء النشر حتى بعد انتهاء مهلة تشغيل النسخة القديمة.
شرط مطابقة اسم الكورس في بحث الموظفين يملكه `Course::nameContains` وتبقى أهلية الظهور لكل شاشة في خدمتها
سجلات `visitors` تاريخية وتخضع لمدة الاحتفاظ المعتادة، وزيارات التطبيق الجديدة تُقاس في `product_events` بدون كتابة من طلب الكتالوج
حقل `posthog_accepted_at` يعني أن نقطة الاستقبال قبلت الدفعة وقد تتأخر معالجة الأحداث في التقارير
قرار اعتماد الحدث يملكه `ProductEvent` ويستخدمه سجل التكاملات وعامل الإرسال وتقرير المستخدمين وPostHog
أحداث الإنجاز القادمة من العميل تظل تشخيصًا للاستقبال ولا تثبت شراءً أو منحةً أو مشروعًا أو شهادةً أو إكمال درس أو وحدة
تقرير نشاط الشهادات يحسب الإصدار من أثر الملف المحفوظ أو التحقق السابق منه حسب تاريخ الشهادة. عداد التشغيل يعرض الشهادات النشطة اللي لها ملف حالي.
مصادر أحداث العميل وأسماء الشاشات وحد طول البحث المسجل تأتي من عقد `product_events.json` المشترك بين التطبيق والباك
تسجيل البحث يحتفظ بطوله المحدود فقط ولا يرسل نصه إلى التحليلات
قالب PostHog يأخذ مراحل التحويل من `ProductEvent` ومدة كل تقرير من `config/product_events.php` مثل التقرير المحلي
أبعاد مطابقة الخطوات مصدرها `ProductEvent` أيضًا. الشراء يطابق الطالب والكورس والمشاهدة تطابق الطالب والكورس والريل.
تغيير التعريف المحلي لا يعدّل تلقائيًا لوحة PostHog المنشورة سابقًا ويحتاج تحديث إعدادها
عند مقارنة تقرير التحويل استخدم هوية الطالب نفسها ومدة التقرير المضبوطة وهي افتراضيًا ١٤ يومًا وطابق الكورس بين الخطوات والدرس أيضًا في تقرير المشاهدة
الفترة تخص بداية الرحلة ويمكن أن يقع التأكيد بعدها داخل النافذة ويظل الطالب الذي اشترى مرتين طالبًا واحدًا في الإجمالي

**حالة للفحص**<br>
حدد الفترة ونوع الحدث قبل مقارنة رقم الداش بالأحداث الخام ولا تساوي عدد الأحداث بعدد الطلاب

**ابدأ من**<br>
[ProductAnalytics.php](../backend/app/Filament/Pages/ProductAnalytics.php)

**خدمات مرتبطة بالرحلة**<br>
[AdminProductAnalyticsReadService](../backend/app/Services/AdminProductAnalyticsReadService.php)

**البيانات**<br>
[ClientEvent](../backend/app/Models/ClientEvent.php) → `client_events` · [ProductEvent](../backend/app/Models/ProductEvent.php) → `product_events` · [Visitor](../backend/app/Models/Visitor.php) → `visitors`

**الداش**<br>
[ProductAnalytics](../backend/app/Filament/Pages/ProductAnalytics.php) · [CommercialReport](../backend/app/Filament/Pages/CommercialReport.php)

**اختبارات قريبة**<br>
[ProductEventEndpointTest.php](../backend/tests/Feature/ProductEventEndpointTest.php) · [ProductEventTrustTest.php](../backend/tests/Feature/ProductEventTrustTest.php) · [ProductEventIdentityTest.php](../backend/tests/Feature/ProductEventIdentityTest.php) · [ClientEventTimingTest.php](../backend/tests/Feature/ClientEventTimingTest.php) · [ClientEventAccountAttributionTest.php](../backend/tests/Feature/ClientEventAccountAttributionTest.php) · [AdminProductAnalyticsReadServiceTest.php](../backend/tests/Feature/AdminProductAnalyticsReadServiceTest.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`POST /api/v1/client-events`](../backend/app/Http/Controllers/API/ClientEventController.php) → `store`
- [`POST /api/v1/product-events`](../backend/app/Http/Controllers/API/ProductEventController.php) → `store`
- [`GET /api/v1/visitors/recent`](../backend/app/Http/Controllers/API/VisitorController.php) → `getRecentVisitors`
- [`GET /api/v1/visitors/stats`](../backend/app/Http/Controllers/API/VisitorController.php) → `getStats`

</details>

<a id="health"></a>

## صحة الخدمة والتشغيل

**حالة للفحص**<br>
لو HTTP بيرد والشات واقف راجع نبض طابور التشغيل والجدولة وحالة الطلب نفسه

**ابدأ من**<br>
[Kernel.php](../backend/app/Console/Kernel.php)

**استدعاءات مباشرة**

- [OperationalHealthReadiness::launchReport](../backend/app/Services/OperationalHealthReadiness.php) ← `GET /api/health/launch-ready`

قراءة أدلة النسخ والاستعادة في الداش تستخدم نفس نتيجة فحص الجاهزية بدل قراءة الملفات الموقّعة مرة أخرى، وتعرض وجود دليل التشغيل ضمن فحوص تشغيل الفريق.
جاهزية الإطلاق والداش وتنبيهات العامل تقرأ نبض كل طابور من نفس المصدر. مفتاح النبض السابق يخص الطابور الافتراضي فقط خلال تحديث العمال.
تعرض بوابة الجاهزية والداش نفس فحوص الدفع والدخول وروابط التطبيق المطلوبة لكل قناة. شراء الكورس عبر كاشير مطلوب حتى لو كانت قناة الإصدار المعلنة متجرًا فقط.
[AppReleasePolicyService](../backend/app/Services/AppReleasePolicyService.php) يحدد القنوات المعلنة المطلوبة للنسخ وروابط التطبيق والدفع. القناة غير المعروفة توقف فحوص الإصدار وتظهر للإدارة. الداش يعرض نتيجة الفحوص الآلية وقرار الإطلاق العام يرجع لبوابات الإطلاق الفعلية.
مؤشر الكورس الرئيسي يحسب الكورسات المنشورة اللي تقدر تظهر في كتالوج التطبيق. واتساب الدعم يتبع الرابط الصالح من الإعدادات العامة ويستخدم رابط واتساب العام لو رابط الدعم غير متاح. صفحة التواصل وواجهة القراءة والداش يقرؤوا نفس الاختيار.
شدة العطل في [OperationalIncident](../backend/app/Models/OperationalIncident.php) تحدد أولوية عرضه في الداش ووصفه في رسالة التنبيه وترتيبه عند التصعيد. العامل يحسب شدة غياب النبض بنفس القاعدة للجدولة والطوابير.
صلاحية حجز الإشارة الداخلية يحددها نموذج الإشارة للعامل والداش والصيانة. عند انتهاء الحجز تعيد الصيانة الإشارة للانتظار وتمسح علامة الإرسال السابقة ليقدر مسار الإرسال يستكملها.
[OutboxService](../backend/app/Services/OutboxService.php) يرسل أحداث Outbox من التسجيل والصيانة وإعادة المحاولة من الداش. [OutboxEvent](../backend/app/Models/OutboxEvent.php) يحدد انتهاء حجز المعالجة للعامل والصيانة.

**خدمات مرتبطة بالرحلة**<br>
[OperationsReadinessService](../backend/app/Services/OperationsReadinessService.php)

**البيانات**<br>
[OperationalIncident](../backend/app/Models/OperationalIncident.php) → `operational_incidents` · [InternalSignal](../backend/app/Models/InternalSignal.php) → `internal_signals` · [OutboxEvent](../backend/app/Models/OutboxEvent.php) → `outbox_events`

**الداش**<br>
[OperationsStatus](../backend/app/Filament/Pages/OperationsStatus.php) · [OperationalRecovery](../backend/app/Filament/Pages/OperationalRecovery.php)

**اختبارات قريبة**<br>
[FilamentOperationalRecoveryTest.php](../backend/tests/Feature/FilamentOperationalRecoveryTest.php) · [AdminOperationalRecoveryOwnershipTest.php](../backend/tests/Feature/AdminOperationalRecoveryOwnershipTest.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /api/health/launch-ready`](../backend/app/Http/Controllers/API/OperationalHealthController.php) → `launchReady`
- [`GET /api/health/live`](../backend/app/Http/Controllers/API/OperationalHealthController.php) → `live`
- [`GET /api/health/ready`](../backend/app/Http/Controllers/API/OperationalHealthController.php) → `ready`

</details>

<a id="studio"></a>

## تأليف الكورس ونشره

تبدأ المسودة باسم الكورس وعند النشر يلزم كل وحدة ريل بعنوان وفيديو جاهز
قرار إخفاء الكورس من الكتالوج يرجع لنفس قاعدة الحفظ في الداش وعند تنفيذ الإزالة تحت القفل. الكورس اللي سبق نشره أو له طلب أو التحاق يحتفظ بسجله وتُؤرشف المسودة الخالية من السجل.
قراءة تفاصيل الكورس تعيد تقييم الإتاحة لو اتغير ظهور الكورس أثناء تجهيز الرد. إخفاء الكورس يحدّث عرضه للزائر ويحفظ رقم نسخة التعلّم للطالب الملتحق.
عنوان الوحدة ووصف الريل ومشروع العبور والمرفقات اختيارية
حذف آخر مرفق يخفي مدخل الملفات والتنبيه عن الطالب حتى لو كان التنبيه مفعّلًا
يعرض التطبيق وقت التنبيه المعتمد في الكورس ويتحقق النشر من وقوعه قبل نهاية أول مقطع حسب مدته المقاسة في [Lesson::providerDurationSeconds](../backend/app/Models/Lesson.php)
يغطي [اختبار التأليف والنشر](../backend/tests/Feature/CourseAuthoringPolicyTest.php) حفظ المسودة ونشرها بعد حذف آخر مرفق

إلغاء إعداد الكورس يرجّع الحقول لآخر حفظ ناجح ويمسح الغلاف المختار من النموذج
وتحذير المغادرة يقارن كل التصنيفات والمحاضرين المختارين

**حالة للفحص**<br>
احفظ مسودة ثم افتح النسخة المنشورة كطالب قبل وبعد النشر وقارن ترتيب الوحدات وصلاحيات الخطة

[CourseSectionSequenceService](../backend/app/Services/CourseSectionSequenceService.php) يحدد ترتيب الوحدات والمقاطع في الداش وخريطة الطالب وملخص التقدم ويستخدم ترتيب الوحدة ورقمها قبل ترتيب المقاطع داخلها

[NotificationDeliveryPolicy::isCourseReadyForCampaign](../backend/app/Services/NotificationDeliveryPolicy.php) يراجع جاهزية النشر قبل إنشاء إشعار الكورس من الداش أو عند النشر ويقرأ مسار الإشعار التلقائي وضع الكورس الحالي قبل اختيار جمهور التحديث أو الإعلان
إعادة نفس طلب الحملة تسترجع سجل الإرسال بعد مطابقة البيانات الأصلية حتى لو اتغير ظهور الكورس بعدها وتظل الحملة الجديدة خاضعة لأهلية الإرسال الحالية

[CourseAuthoringRevision::isActiveDraft](../backend/app/Models/CourseAuthoringRevision.php) يحسم ملكية خانة المسودة قبل الحفظ والنشر وتحدد حالة [Course::hasNeverBeenPublished](../backend/app/Models/Course.php) متى تكون النسخة الأولى قابلة للتحرير ومتى يعتبر النشر أول إصدار

**ابدأ من**<br>
[ContentWorkspace.php](../backend/app/Filament/Pages/ContentWorkspace.php)

**استدعاءات مباشرة**

- [AdminCourseAuthoringService::update](../backend/app/Services/AdminCourseAuthoringService.php) ← `PUT /dashboard/courses/{course}`
- [CourseStagedAuthoringService::publish](../backend/app/Services/CourseStagedAuthoringService.php) ← [AdminCourseAuthoringService::update](../backend/app/Services/AdminCourseAuthoringService.php)
- [CourseStagedAuthoringService::draftFor](../backend/app/Services/CourseStagedAuthoringService.php) ← `POST /dashboard/courses/{course}/authoring-draft`

**خدمات مرتبطة بالرحلة**<br>
[CoursePublishingService](../backend/app/Services/CoursePublishingService.php)

**تتبّع القرار**

عند الحفظ افتح طلب تعديل الكورس بقيمة `publishing_intent=publish` وراجع [اختيار مسودة التحرير](../backend/app/Http/Middleware/ResolveCourseAuthoringDraft.php)
أول نشر ونشر تعديل على كورس موجود ليهم مسارين جوه خدمة التأليف
في النشر من مسودة بيتحفظ الإصدار القديم وبيتسجل طلب الإشعار مع عملية النشر
ظهور الكورس في الكتالوج له قرار منفصل عن نشر المحتوى [اختبار النشر من مسودة](../backend/tests/Feature/CourseStagedPublishAfterCommitTest.php)

**البيانات**<br>
[Course](../backend/app/Models/Course.php) → `courses` · [CourseAuthoringRevision](../backend/app/Models/CourseAuthoringRevision.php) → `course_authoring_revisions` · [CourseAccessPlan](../backend/app/Models/CourseAccessPlan.php) → `course_access_plans`

**الداش**<br>
[ContentWorkspace](../backend/app/Filament/Pages/ContentWorkspace.php)

**اختبارات قريبة**<br>
[AdminCourseModuleEditorTest.php](../backend/tests/Feature/AdminCourseModuleEditorTest.php) · [CourseStagedPublishAfterCommitTest.php](../backend/tests/Feature/CourseStagedPublishAfterCommitTest.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`POST /dashboard/courses`](../backend/app/Http/Controllers/Admin/CourseController.php) → `store`
- [`GET /dashboard/courses`](../backend/app/Filament/Pages/CourseCatalogue.php) → `__invoke`
- [`POST /dashboard/courses/{course}/authoring-draft`](../backend/app/Http/Controllers/Admin/CourseController.php) → `startDraft`
- [`POST /dashboard/courses/{course}/sections`](../backend/app/Http/Controllers/Admin/CourseSectionController.php) → `store`
- [`GET /operations/content-workspace`](../backend/app/Filament/Pages/ContentWorkspace.php) → `__invoke`

- [`PUT /dashboard/courses/{course}`](../backend/app/Http/Controllers/Admin/CourseController.php) → `update`
- [`PATCH /dashboard/courses/{course}`](../backend/app/Http/Controllers/Admin/CourseController.php) → `update`
- [`GET /dashboard/courses/{course}/student-preview`](../backend/app/Http/Controllers/Admin/CourseController.php) → `studentPreview`

</details>

<a id="staff"></a>

## إدارة الفريق والصلاحيات

يسجل [سجل تغييرات الداش](../backend/app/Support/AdminAuditChangeRecorder.php) تغيير قناة المتجر وسبب قرار التشغيل ونقل الكورس بين المسارات حتى لو اتعدل حقل واحد 
إجراءات Filament للدعم والتواصل ومراجعة التسوية وإنهاء جلسة المشاهدة واعتماد تنظيف الفيديو تستخدم سجل تغييرات النماذج نفسه من دون نسخ الرسائل الخاصة
فلتر المنفّذ يرجع للأشخاص اللي لهم عمليات في سجل التدقيق. الاسم المعروض من حساب المنفّذ ودوره وقت التنفيذ من سجل العملية.
[اختبار سجل إجراءات الموظف](../backend/tests/Feature/NativeStaffDecisionAuditTest.php) ينفذ طلبات Livewire الحقيقية ويتحقق من الموظف والنتيجة المسجلة


**حالة للفحص**<br>
افتح نفس الإجراء بحسابين مختلفين وراجع قرار الخادم بجانب ظهور الزر

**ابدأ من**<br>
[OperationsPanelProvider.php](../backend/app/Providers/Filament/OperationsPanelProvider.php)

**خدمات مرتبطة بالرحلة**<br>
[AdminMfaService](../backend/app/Services/AdminMfaService.php)

تأكيد التفعيل وتوليد رموز الاسترداد وتعطيل التحقق بخطوتين يستخدم إجراءات Fortify
مفتاح الإعداد يظل في جلسة المتصفح حتى تأكيد الرمز وتمنع خدمة ركن إعادة استخدام الرمز تحت قفل المستخدم
جلسة الداش تحفظ بصمة إعداد المصادقة اللي قبله التحقق تحت القفل وتطابقها مع الإعداد الحالي عند كل دخول محمي
`User` يحدد دور الموظف وأهليته الحالية للداش. الدخول وإجراءات الحساب والصلاحيات والتحقق بخطوتين أثناء الحفظ يرجعوا لأهلية الحساب النشط. الاستعلامات اللي تعرض سجل الموظفين أو تحدد حساب لإعادة ضبط المصادقة تعتمد على دور الحساب حتى لو موقوف.
[RecordsStaffChanges](../backend/app/Traits/RecordsStaffChanges.php) يجمع تغييرات الموديلات عبر Activitylog في سجل الإجراء الموجود ويستبعد الحقول السرية

**البيانات**<br>
[StaffMember](../backend/app/Models/StaffMember.php) → `staff_members` · [StaffRole](../backend/app/Models/StaffRole.php) → `roles` · [AdminAuditLog](../backend/app/Models/AdminAuditLog.php) → `activity_log` (`log_name = staff`)

**الداش**<br>
[StaffMemberResource](../backend/app/Filament/Resources/StaffMemberResource.php) · [AuditLogResource](../backend/app/Filament/Resources/AuditLogResource.php)

**اختبارات قريبة**<br>
[StaffPermissionsTest.php](../backend/tests/Feature/StaffPermissionsTest.php) · [AdminAuthorizationMatrixTest.php](../backend/tests/Feature/AdminAuthorizationMatrixTest.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /operations/staff-members`](../backend/app/Filament/Resources/StaffMemberResource/Pages/ListStaffMembers.php) → `__invoke`
- [`GET /operations/audit-log`](../backend/app/Filament/Resources/AuditLogResource/Pages/ListAuditLogs.php) → `__invoke`

</details>

<a id="finance"></a>

## الحسابات وتقرير المبيعات

**حالة للفحص**<br>
طابق تقرير فترة محددة بطلب مسوّى وتتبّع أثر الاسترداد في نفس الفترة قبل اعتبار الطلب إيراد

**ابدأ من**<br>
[CommercialReport.php](../backend/app/Filament/Pages/CommercialReport.php)

**خدمات مرتبطة بالرحلة**<br>
[PlatformCommercialReportService](../backend/app/Services/PlatformCommercialReportService.php) · [CourseFinancialLedgerReportService](../backend/app/Services/CourseFinancialLedgerReportService.php) · [AdminPaymentOperationsReadService](../backend/app/Services/AdminPaymentOperationsReadService.php)

[Order](../backend/app/Models/Order.php) يحسب انتهاء مهلة الدفع على مستوى الثانية في حالة الصف والفلتر والتصدير. مراجعة الدفعات اللي عندها تأكيد قيد المعالجة تفضل خاضعة لدليل المزوّد. [فحص الجاهزية المالية](../backend/app/Services/FinancialProvenanceReadiness.php) وأمر استعادة مصادر العملات يرجعوا لنفس عدادات تدقيق الدفعات والخصومات المدفوعة. فحص الإصدار يراجع كمان توافق آخر حركة بالرصيد الحالي، ويطبق [اختبار الاستعادة](../backend/app/Console/Commands/VerifyRestoreDrill.php) نفس تدقيق الرصيد على اتصال النسخة المستعادة. الجاهزية المالية للاستعادة تقرأ إصدار التدقيق الموجود في تقرير الاستعادة الموقّع. [جاهزية المخطط](../backend/app/Services/ProductSchemaReadiness.php) تطابق التقرير مع بصمة ملفات الترحيل الفعلية وملفات الاستئناف المساعدة من خطة الإصدار الحالية. سجل قاعدة البيانات يحتفظ بمعرّفات الترحيل نفسها. بيانات وسائل التحويل اليدوي القديمة تُحفظ للطلبات التاريخية.

**البيانات**<br>
[Order](../backend/app/Models/Order.php) → `orders` · [OrderFinancialEvent](../backend/app/Models/OrderFinancialEvent.php) → `order_financial_events` · [OperatingCostPool](../backend/app/Models/OperatingCostPool.php) → `operating_cost_pools`

**الداش**<br>
[FinancialOverview](../backend/app/Filament/Pages/FinancialOverview.php) · [CommercialReport](../backend/app/Filament/Pages/CommercialReport.php) · [OperatingCostResource](../backend/app/Filament/Resources/OperatingCostResource.php)

**اختبارات قريبة**<br>
[CourseCommercialReportServiceTest.php](../backend/tests/Feature/CourseCommercialReportServiceTest.php) · [AdminPaymentOperationsReadServiceTest.php](../backend/tests/Feature/AdminPaymentOperationsReadServiceTest.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /operations/commercial-report`](../backend/app/Filament/Pages/CommercialReport.php) → `__invoke`
- [`GET /operations/financial-overview`](../backend/app/Filament/Pages/FinancialOverview.php) → `__invoke`
- [`GET /operations/payment-findings`](../backend/app/Filament/Resources/PaymentFindingResource/Pages/ListPaymentFindings.php) → `__invoke`

</details>

<a id="public-web"></a>

## الموقع والروابط اللي بتفتح التطبيق

رابط بدء التشغيل الصريح يسبق استعادة إشعار من التشغيل السابق والضغطة الجديدة تسبق الاثنين
نطاقات فتح التطبيق ونطاق المسارات المعلنة مصدرها [public_app_links.json](../backend/resources/learner-contracts/public_app_links.json). ملف Apple وإعداد Expo وفلتر الروابط في التطبيق يرجعوا للعقد ده. روابط محادثة الدعم في المتصفح تفضل خارج فتح التطبيق.
فحص الاتصال بعد تحويل المرور يطابق ملفات الربط المنشورة على كل نطاق مع هوية التطبيق ومسارات المنصة النشطة قبل الترقية العامة.

**حالة للفحص**<br>
افتح رابط درس على موبايل عليه التطبيق وعلى متصفح مستقل وراجع وجهة الرجوع في الحالتين

**ابدأ من**<br>
[LandingPageController.php](../backend/app/Http/Controllers/LandingPageController.php) · [deepLinks.ts](../mobile/src/navigation/deepLinks.ts)

**خدمات مرتبطة بالرحلة**<br>
[ManagedPublicContentService](../backend/app/Services/ManagedPublicContentService.php)

**البيانات**<br>
مدخل الويب وتوجيه التطبيق هنا من غير موديل مخصص للرابط

**الداش**<br>
[PublicContent](../backend/app/Filament/Pages/PublicContent.php)

**اختبارات قريبة**<br>
[AppAssociationTest.php](../backend/tests/Feature/AppAssociationTest.php) · [FilamentPublicContentWorkflowTest.php](../backend/tests/Feature/FilamentPublicContentWorkflowTest.php)

<details>
<summary>مسارات الطلب والمعالج</summary>

- [`GET /`](../backend/app/Http/Controllers/LandingPageController.php) → `index`
- [`GET /course/{course}/lesson/{lesson}`](../backend/app/Http/Controllers/AppLinkFallbackController.php) → `__invoke`
- [`GET /privacy-policy`](../backend/app/Http/Controllers/StaticPageController.php) → `privacy`
- [`GET /account-deletion`](../backend/app/Http/Controllers/AccountDeletionRequestController.php) → `show`
- [`POST /account-deletion`](../backend/app/Http/Controllers/AccountDeletionRequestController.php) → `store`

</details>

## قرارات مشتركة بين التطبيق والتقارير

- حقيقة تمويل الكورس والترقية في `Order::fundsCourseAccess` و`Order::isPaidUpgradeFor` وتستخدمها الحقوق والتقرير التجاري
- [CourseFinancialLedgerReportService](../backend/app/Services/CourseFinancialLedgerReportService.php) يربط خصم العملات بطلب الكورس بنفس الاستعلام في تفاصيل الطلبات وإجماليات الداش. يشمل خصم المكافآت من شراء كاشير ويستبعد الشحن المستقل من مصروف الكورسات.
- قراءات التحصيل وواجهة الطلب والتقرير التجاري تستخدم حكم `Order` على أرقام المزود. تقدير الكتالوج يدخل بالقيمة المحفوظة للطلب. صافي كشف التسوية يبقى منفصل عن صافي الإسناد للتقرير التجاري اللي ممكن يحسبه من إجمالي ورسوم أكدهم المزود.
- عملة القيمة المحفوظة من الكتالوج هي الجنيه حتى لو إيصال المتجر فيه عملة مختلفة. التقارير تستخدم عملة المزود للرقم المسجل منه وتنتظر دليله لو الرقم ناقص.
- قائمة الطلبات وتقريرها وتصديرها يبحثون في أسماء الطالب وبريده وهاتفه عن النص المكتوب، بما فيه أجزاء بيانات الاتصال والحسابات المحذوفة. تعريف أعمدة الاسم والبحث الحرفي في `AdminStudentSearch`، واسم الكورس من `Course::nameContains`.
- `BunnyConfiguration::readiness` يستخدم إعدادات التشغيل نفسها في فحص النشر وشاشة الجاهزية و`SocialEndpoint::isPublicApi` يحدد رابط الدخول المقبول
- قواعد إحياء الكاش في `publicAppSettingsContract` و`publicContentContract` و`productFeaturesContract` ولا تعتمد على خدمات الشبكة
- Filament هو مدخل تحرير الطلاب والمحاضرين والمشرفين والمسارات والمستويات وفواتير التشغيل ومسارات CRUD القديمة مغلقة
- اقتصاديات التشغيل وتصدير الطلاب يبحثان في كل أسماء الطالب وبريده وعناوين الكورس من نفس مصادر البحث المستخدمة في الداش. لغة العرض لا تحدد الاسم الذي يمكن البحث عنه.
- فواتير التشغيل تسجل المبلغ والفترة والنطاق ولا توزع المبلغ على الطلاب بتقدير استهلاك غير مقاس
- إدخال الفاتورة وفلتر التقرير يبحثان في أسماء الكورسات باللغتين ويعرضان عنوان الكورس من `Course::title`. الفاتورة المسجلة تظل مرتبطة بالكورس المؤرشف أو نسخة التأليف القديمة.
- قائمة الفواتير تعرض الفواتير المتداخلة مع الفترة المختارة. تقرير التكلفة يحسب الفاتورة النهائية كاملة عند نهاية فترتها. فلتر الكورس في التقرير وتصدير الطلاب يرجع للكورس الأصلي حتى لو الرابط قديم. فواتير نسخ التأليف السابقة تظل محفوظة في السجل وإجمالي المنصة.
