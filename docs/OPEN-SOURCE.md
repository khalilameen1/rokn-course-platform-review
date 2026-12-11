# مكتبات ركن حسب الوظيفة

ابدأ من صف الميزة عشان تعرف مين مسؤول عنها وفين الكود اللي بيربطها بركن
مصدر الإصدارات هو ملفات قفل الحزم ومصدر المسؤولية هو موضع الاستخدام المرتبط بكل صف
عند تغيير مكتبة أو نقل مسؤولية من ركن ليها حدّث صف الميزة من ملف التبعيات وموضع الاستخدام
وجود تكامل مع خدمة في الكود وحده ما يثبتش إنها مفعّلة على السيرفر

| الوظيفة | المكتبات أو التكامل | إيه اللي بتعمله وإيه اللي بيحدده ركن |
| --- | --- | --- |
| الدفع | Lunar وBrick Money وBrick Math وSymfony Workflow | طلب الكورس وبنوده وحساب المبلغ بالقروش وانتقالات حالة الطلب — ركن بيربط تأكيد كاشير بنفس الطلب وبيحدد خصم العملات وحق فتح الكورس [طلب الكورس](../backend/app/Services/CourseCashOrder.php) · [حالة الطلب](../backend/app/Services/OrderLifecycleService.php) |
| لوحة الموظف | Filament وLivewire وFilament Shield وSpatie Permission | الجداول والنماذج والإجراءات والأدوار — ركن بيحدد صلاحيات كل موظف ومعنى الأرقام في التقرير وبعض الصفحات بتستخدم Blade وSufee وBootstrap وjQuery [شاشات الموظف](../backend/app/Filament) |
| محرر الكورس والرفع | Uppy وtus-js-client وFilePond وidb-keyval | اختيار ريلز متعددة ومتابعة الرفع واستئنافه ومعاينة المرفقات وحفظ المسودة في المتصفح — ركن بيحدد ترتيب الوحدات وشروط النشر [قائمة الرفع](../backend/resources/js/admin/course-studio-reel-queue.js) · [المرفقات](../backend/resources/js/admin/attachment-picker.js) · [المسودة](../backend/resources/js/admin/authoring-draft.mjs) |
| الدعم والبلاغات | Chatwoot Community Edition والـWeb SDK | محادثة خدمة العملاء وصندوق الموظف وردوده — ركن بيربط هوية الطالب والبلاغ بالمحادثة [فتح المحادثة](../backend/resources/views/support/conversation.blade.php) · [ربط البلاغ](../backend/app/Services/ChatwootReports.php) |
| تشغيل الريلز | react-native-video وAndroidX Media3 وGesture Handler وReanimated | تشغيل الفيديو والتجهيز المسبق على أندرويد والسحب والحركة — ركن بيحدد ترتيب الريلز وإتاحة كل درس [تجهيز الريل التالي](../mobile/android/app/src/main/java/com/rokn/playback/RoknReelPreloading.kt) |
| شات المدرب | Laravel AI وأجزاء من Gifted Chat | الاتصال بـOpenRouter وشريط الكتابة والإرسال ومؤشر الكتابة — السياق وطريقة رد المدرب وحدود استخدام الطالب من ركن [الاتصال بالنموذج](../backend/app/Services/OpenRouterCompletion.php) · [شريط الكتابة](../mobile/src/components/ui/CoachChatToolbar.tsx) |
| البرتفوليو وتسليم المشاريع | tus-js-client وReact Native FS وExpo Document Picker وReact Native Image Picker | اختيار الوسائط وقراءة فيديو البرتفوليو على أجزاء واستئناف رفعه — المعرض وشروط نشر العمل وتسليم مشروع العبور من ركن [رفع فيديو البرتفوليو](../mobile/src/services/portfolioVideoUpload.ts) · [اختيار ملف المشروع](../mobile/src/components/VideoPlayer/projectTransition/pickers.ts) |
| الشهادة | Intervention Image وAr-PHP وEndroid QR Code وFPDF | رسم الصورة وتهيئة العربي وتوليد رمز QR وإخراج PDF — ركن بيحدد التصميم واستحقاق الطالب [الرسم](../backend/app/Services/CertificateArtworkRenderer.php) · [إصدار PDF](../backend/app/Services/CertificatePdfService.php) |
| الدخول | Laravel Sanctum وFortify وSocialite وGoogle Sign-In وExpo Apple Authentication وFirebase PHP-JWT وGoogle2FA | Sanctum يصدر التوكن ويتحقق منه وFortify يؤكد تفعيل التحقق بخطوتين ويدير رموز الاسترداد — ركن يحتفظ بسياسة الأجهزة وإبطال الجلسة ومنع إعادة استخدام الرمز تحت القفل وفيه مسار اختياري لدخول Google عبر Keycloak حسب الإعدادات [هوية الطالب](../backend/app/Auth/StudentIdentityBroker.php) · [التحقق بخطوتين](../backend/app/Auth/TwoFactorAuthenticationProvider.php) |
| بيانات التطبيق والتنقل | React Navigation وTanStack Query وRedux Toolkit وAsyncStorage وAxios وRxJS | التنقل وجلب البيانات والكاش وحالة التطبيق ومتابعة العمليات المنتظرة زي تسليم المشروع وجدولة متابعة إصدار الشهادة [بنية التطبيق](../ARCHITECTURE.md) · [متابعة التسليم](../mobile/src/components/VideoPlayer/courseLearning/projectSubmissionTransport.ts) |
| الواجهة والعربي | React Native وExpo وReact Native Paper وGorhom Bottom Sheet وLucide وi18next وmake-plural وunicode-segmenter | الشاشات والنوافذ والأيقونات والترجمة وصياغة العدد وقص النص مع الحفاظ على الحرف وتشكيله والإيموجي [تنسيق العربي](../mobile/src/constants/arabicFormatting.ts) · [حدود الحروف](../mobile/src/utils/unicodeText.ts) |
| الإشعارات | React Native Firebase Messaging وExpo Notifications وKreait Firebase PHP | إرسال واستقبال الإشعارات وجدولة التذكير المحلي عبر Expo على Android وiOS — ركن بيحدد المستلم والموعد والوجهة اللي تفتح لما يضغط [وجهة الإشعار](../mobile/src/services/pushNotificationNavigation.ts) |
| التقارير وسجل الموظف | Spatie Query Builder وLeague CSV وSpatie Activitylog | فلاتر الاستعلامات وتصدير CSV وتسجيل التعديلات — Activitylog يجمع تغييرات الموديلات وركن يجمعها في سجل إجراء الموظف ويخفي الحقول السرية ويحفظ السجل بعد نجاح المعاملة وتعريف المبيعات وتكلفة الطالب من ركن [تصدير التقارير](../backend/app/Support/CsvDownload.php) · [سجل الموظف](../backend/app/Services/AdminAuditLogReadService.php) |
| تشغيل الباك ومراقبته | Laravel Framework وHorizon وPulse وPennant وFlysystem وSentry SDK | الـAPI والطوابير والمهام المجدولة ومراقبة الأداء ومفاتيح تشغيل الميزات وتخزين الملفات وتسجيل الأعطال [الجدولة](../backend/app/Console/Kernel.php) · [مفاتيح الميزات](../backend/app/Services/ProductFeatureFlagService.php) |
| تحليلات الاستخدام | تكامل PostHog | إرسال أحداث رحلة الطالب وفتح لوحة التحليل حسب الإعدادات — تقارير مبيعات ركن ليها حساباتها الخاصة [إرسال الأحداث](../backend/app/Jobs/SendPostHogJourneys.php) · [صفحة التحليلات](../backend/app/Filament/Pages/ProductAnalytics.php) |
| عقد بيانات الكورس | openapi-typescript | توليد أنواع البيانات الخام من مخطط OpenAPI مشترك — التحويل والتحقق وقت التشغيل في ركن والمخطط يغطي بيانات الكورس فقط [المخطط](../backend/resources/api/course-wire.openapi.json) · [التوليد](../mobile/scripts/generate-api-types.mjs) |
| حصر التبعيات والتراخيص | OSS Review Toolkit | تحليل حزم Composer وتوليد تقارير الحزم والتراخيص المعلنة — فحص الملفات الموزعة وإشعارات أصحابها يظل في بوابات الإصدار [تشغيل ORT](../scripts/licenses/README.md) |
| اختبارات الفريق | PHPUnit وJest وPlaywright وaxe-core وfast-check وLarastan وLighthouse | اختبار الباك والموبايل والداش وفحص سهولة الوصول والأنواع والأداء |

## الأعداد والتراخيص

- الموبايل فيه ٧٠ تبعية تشغيل مباشرة في [package.json](../mobile/package.json) وسجل التوزيع فيه ٨٠٣ حزمة فريدة لما نحسب التبعيات غير المباشرة كمان في [إشعارات الطرف الثالث](../mobile/THIRD_PARTY_NOTICES.md)
- الباك فيه ٤٠ حزمة Composer مطلوبة مباشرة للتشغيل باستبعاد PHP وامتداداته في [composer.json](../backend/composer.json)
- واجهة الويب والداش فيها ٢٨ تبعية npm مباشرة بينها أدوات البناء والاختبار ومكونات بتدخل الواجهة النهائية في [package.json](../backend/package.json)
- حزمة العربي المستخدمة في رسم الشهادة `khaled.alshamaa/ar-php` ترخيصها المسجل `LGPL-3.0` ومكان استخدامها الباك
- راجع ترخيص **الإصدار الموزع** في [قفل Composer](../backend/composer.lock) أو إشعارات [أندرويد](../mobile/ANDROID_THIRD_PARTY_NOTICES.md) و[iOS](../mobile/IOS_THIRD_PARTY_NOTICES.md) و[واجهة الويب](../backend/public/THIRD_PARTY_NOTICES.frontend.md)
