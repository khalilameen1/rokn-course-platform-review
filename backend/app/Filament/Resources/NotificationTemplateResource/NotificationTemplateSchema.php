<?php

declare(strict_types=1);

namespace App\Filament\Resources\NotificationTemplateResource;

use App\Models\AdminNotification;
use App\Rules\BusinessDateTime;
use App\Rules\KnownNotificationPlaceholders;
use App\Rules\RoknNotificationDestination;
use App\Services\StudentNotificationPresentationService;
use App\Support\NotificationTemplateCopy;
use App\Support\NotificationTemplateVariables;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;

/** Native schema adapts Rokn fields; fixed welcome policy still belongs to the model/writer. */
final class NotificationTemplateSchema
{
    public static function welcome(?AdminNotification $record): bool
    {
        return $record?->system_key === 'guest_registration_prompt';
    }

    private static function hasCourseDestination(?AdminNotification $record): bool
    {
        return StudentNotificationPresentationService::hasCourseDestination((string) $record?->system_key);
    }

    private static function actionRequired(string $field, Get $get, ?AdminNotification $record): bool
    {
        return isset(NotificationTemplateCopy::requiredActions(
            (bool) $get('is_active'),
            self::welcome($record),
            $get('link'),
            $get('action_label_ar'),
            self::hasCourseDestination($record)
        )[$field]);
    }

    public static function components(): array
    {
        $copyRules = fn (?AdminNotification $record): array => [new KnownNotificationPlaceholders($record?->system_key)];
        $campaignPolicy = fn (?AdminNotification $record): bool => $record?->isCampaignPolicy() ?? false;

        return [
            Hidden::make('system_key')->dehydrateStateUsing(fn (?AdminNotification $record): ?string => $record?->system_key),
            Section::make('النص والوجهة')->hidden($campaignPolicy)->description(fn (?AdminNotification $record): ?string => ($names = NotificationTemplateVariables::namesFor($record?->system_key))
                ? 'المتغيرات المتاحة {'.implode('} {', $names).'}' : null)->columns(2)->schema([
                TextEntry::make('event_identity')->label('الحدث')->state(fn (?AdminNotification $record): string => $record?->system_key ?: 'إعلان يدوي'),
                Select::make('surface')->label('مكان الاستخدام')->options(AdminNotification::SURFACES)->default('announcement')->required()
                    ->disabled(fn (?AdminNotification $record): bool => ! $record?->isSystemTemplate() || self::welcome($record))->dehydrated()
                    ->dehydrateStateUsing(fn ($state, ?AdminNotification $record) => $record?->isSystemTemplate() ? $state : 'announcement'),
                TextInput::make('title_ar')->label('العنوان بالعربية')->required()->minLength(NotificationTemplateCopy::MIN_LENGTH)->maxLength(NotificationTemplateCopy::TITLE_MAX)->rules($copyRules),
                TextInput::make('title_en')->label('العنوان بالإنجليزية')->minLength(NotificationTemplateCopy::MIN_LENGTH)->maxLength(NotificationTemplateCopy::TITLE_MAX)->rules($copyRules)->extraInputAttributes(['dir' => 'ltr']),
                Textarea::make('description_ar')->label('النص بالعربية')->required(fn (?AdminNotification $record): bool => ! self::welcome($record))
                    ->minLength(NotificationTemplateCopy::MIN_LENGTH)->maxLength(NotificationTemplateCopy::BODY_MAX)->rows(3)->rules($copyRules)
                    ->helperText(fn (?AdminNotification $record): ?string => self::welcome($record) ? 'اختياري ولا يظهر في بطاقة الهدية' : null),
                Textarea::make('description_en')->label('النص بالإنجليزية')->minLength(NotificationTemplateCopy::MIN_LENGTH)->maxLength(NotificationTemplateCopy::BODY_MAX)->rows(3)->rules($copyRules)->extraInputAttributes(['dir' => 'ltr']),
                TextInput::make('action_label_ar')->label('نص الزر بالعربية')->maxLength(NotificationTemplateCopy::ACTION_MAX)->rules($copyRules)
                    ->required(fn (Get $get, ?AdminNotification $record): bool => self::actionRequired('action_label_ar', $get, $record)),
                TextInput::make('action_label_en')->label('نص الزر بالإنجليزية')->maxLength(NotificationTemplateCopy::ACTION_MAX)->rules($copyRules)->extraInputAttributes(['dir' => 'ltr']),
                TextInput::make('secondary_action_label_ar')->label('نص الإغلاق بالعربية')->maxLength(NotificationTemplateCopy::ACTION_MAX)->rules($copyRules)
                    ->required(fn (Get $get, ?AdminNotification $record): bool => self::actionRequired('secondary_action_label_ar', $get, $record)),
                TextInput::make('secondary_action_label_en')->label('نص الإغلاق بالإنجليزية')->maxLength(NotificationTemplateCopy::ACTION_MAX)->rules($copyRules)->extraInputAttributes(['dir' => 'ltr']),
                TextInput::make('link')->label('الوجهة داخل التطبيق')->maxLength(NotificationTemplateCopy::LINK_MAX)->placeholder('/wallet أو /course/52')->rules([new RoknNotificationDestination])
                    ->visible(fn (?AdminNotification $record): bool => ! self::welcome($record) && ! self::hasCourseDestination($record))
                    ->required(fn (Get $get, ?AdminNotification $record): bool => self::actionRequired('link', $get, $record))
                    ->extraInputAttributes(['dir' => 'ltr'])->columnSpanFull(),
                TextEntry::make('course_destination')->label('الوجهة داخل التطبيق')
                    ->visible(fn (?AdminNotification $record): bool => self::hasCourseDestination($record))
                    ->state('تتحدد تلقائيًا حسب الكورس المرتبط بالإشعار')->columnSpanFull(),
                TextEntry::make('welcome_policy')->label('هدية الترحيب')->visible(fn (?AdminNotification $record): bool => self::welcome($record))
                    ->state('تظهر مرة واحدة على الجهاز وتفتح تسجيل الدخول — العدد من مكافأة الترحيب والصورة الافتراضية من صور التطبيق')->columnSpanFull(),
                TextEntry::make('coin_offer_policy')->label('اقتراح المهام')->visible(fn (?AdminNotification $record): bool => $record?->system_key === 'coin_offer')
                    ->state('يظهر قبل محاولة الدفع فقط عند وجود مكافأة قابلة للاستخدام — النص والتصميم ثابتان في التطبيق وإيقاف القالب يوقف الاقتراح')->columnSpanFull(),
            ])->columnSpanFull(),
            TextEntry::make('campaign_policy')->visible($campaignPolicy)->label('إعداد جمهور الحملات')
                ->state('تُعدّل الرسالة والصورة والموعد ويُلغى الإرسال من سجل الحملات. هنا تُحدد المهلة بين الرسائل فقط.')->columnSpanFull(),
            Section::make('الظهور والتوقيت')->columns(2)->schema([
                Toggle::make('is_active')->label('مفعّل')->default(true)->live()->hidden($campaignPolicy),
                Toggle::make('is_dismissible')->hidden($campaignPolicy)->label('يمكن للطالب إغلاقه')->default(true)->disabled(fn (?AdminNotification $record): bool => self::welcome($record))->dehydrated(),
                TextInput::make('priority')->hidden($campaignPolicy)->label('الأولوية')->helperText('الرقم الأقل يظهر أولًا')->required()->integer()->minValue(0)->maxValue(AdminNotification::MAX_PRIORITY)->default(100)
                    ->disabled(fn (?AdminNotification $record): bool => self::welcome($record))->dehydrated(),
                TextInput::make('cooldown_hours')->label('مهلة إعادة الإرسال بالساعات')->required()->integer()->minValue(0)->maxValue(AdminNotification::MAX_COOLDOWN_HOURS)->default(72)
                    ->helperText(fn (?AdminNotification $record): ?string => match (true) {
                        self::welcome($record) => null,
                        ! $record?->isSystemTemplate() => 'الإعلانات اليدوية لا تستخدم هذه المهلة',
                        $record->system_key === 'learning_nudge' => 'تستبعد من الجمهور من وصله إشعار من نفس النوع أو نوع مرتبط خلال المهلة. أقل مهلة للتذكير التلقائي ساعة واحدة.',
                        default => 'تستبعد من الجمهور من وصله إشعار من نفس النوع أو نوع مرتبط خلال المهلة.',
                    })
                    ->disabled(fn (?AdminNotification $record): bool => self::welcome($record))->dehydrated(),
                TextInput::make('starts_at')->hidden($campaignPolicy)->label('يبدأ بتوقيت القاهرة')->type('datetime-local')->rules(['nullable', new BusinessDateTime]),
                TextInput::make('ends_at')->hidden($campaignPolicy)->label('ينتهي بتوقيت القاهرة')->type('datetime-local')
                    ->rules(fn (Get $get): array => ['nullable', new BusinessDateTime, ...(filled($get('starts_at')) ? ['after:data.starts_at'] : [])]),
            ])->columnSpanFull(),
            Section::make('الصورة')->hidden($campaignPolicy)->columns(2)->schema([
                ImageEntry::make('current_image')->label('الصورة الحالية')->hiddenOn('create')->imageHeight(144)->state(fn (?AdminNotification $record): ?string => $record?->photo?->assetPath()),
                FileUpload::make('image')->label('صورة بديلة')->image()->rules(['image'])->maxSize(4096)->disk('public')->visibility('public')->storeFiles(false),
                Toggle::make('remove_image')->label('حذف الصورة الحالية')->visible(fn (?AdminNotification $record): bool => $record?->photo !== null)->default(false),
            ])->columnSpanFull(),
        ];
    }
}
