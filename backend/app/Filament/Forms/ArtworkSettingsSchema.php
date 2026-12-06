<?php

declare(strict_types=1);

namespace App\Filament\Forms;

use App\Models\DesignSetting;

use App\Filament\Pages\ArtworkSettings;
use App\Services\AppArtworkService;
use App\Support\ArtworkUpload;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\ImageEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;

final class ArtworkSettingsSchema
{
    public static function fields(): array
    {
        return ['name_ar', 'name_en', 'slogan_1_ar', 'slogan_1_en', 'slogan_2_ar', 'slogan_2_en', 'slogan_3_ar', 'slogan_3_en',
            'color_1', 'color_2', 'color_3', 'color_4', 'show_how_platform_works', 'how_platform_works_title_ar', 'how_platform_works_title_en', 'how_platform_works_video_link'];
    }

    public static function fileFields(): array
    {
        return ['logo_file', 'icon_file', 'home_background_file', ...array_map(fn (string $key): string => $key.'_image_file', array_keys(AppArtworkService::assets()))];
    }

    public static function components(): array
    {
        $copy = fn (string $field, string $label): TextInput => TextInput::make($field)->label($label)->maxLength(255);
        $pictures = [
            self::picture('logo', 'شعار المنصة', ArtworkUpload::BrandMark), self::picture('icon', 'أيقونة الموقع', ArtworkUpload::BrandMark),
            self::picture('home_background', 'خلفية الرئيسية', ArtworkUpload::HomeBackground),
        ];
        foreach (AppArtworkService::assets() as $key => $asset) {
            $pictures[] = self::picture($key, $asset['label'], ArtworkUpload::RewardArtwork);
        }

        return [
            Section::make('اسم ونصوص المنصة')->columns(2)->schema([
                $copy('name_ar', 'الاسم بالعربية')->required(), $copy('name_en', 'الاسم بالإنجليزية')->required()->extraInputAttributes(['dir' => 'ltr']),
                ...array_merge(...array_map(fn (int $index): array => [
                    $copy('slogan_'.$index.'_ar', 'الشعار النصي '.$index.' بالعربية'),
                    $copy('slogan_'.$index.'_en', 'الشعار النصي '.$index.' بالإنجليزية')->extraInputAttributes(['dir' => 'ltr']),
                ], [1, 2, 3])),
            ])->collapsible()->collapsed()->columnSpanFull(),
            ...$pictures,
            Section::make('الألوان')->columns(2)->schema(array_map(fn (string $field, string $label): ColorPicker => ColorPicker::make($field)
                ->label($label)->required()->rules([DesignSetting::COLOR_RULE])->extraInputAttributes(['dir' => 'ltr']),
                ['color_1', 'color_2', 'color_3', 'color_4'], ['اللون الأساسي', 'اللون الثانوي', 'اللون المحايد', 'اللون المميز']))->collapsible()->collapsed()->columnSpanFull(),
            Section::make('فيديو التعريف في الموقع')->columns(2)->schema([
                Toggle::make('show_how_platform_works')->label('إظهار الفيديو')->live()->columnSpanFull(),
                $copy('how_platform_works_title_ar', 'العنوان بالعربية'),
                $copy('how_platform_works_title_en', 'العنوان بالإنجليزية')->extraInputAttributes(['dir' => 'ltr']),
                TextInput::make('how_platform_works_video_link')->label('رابط YouTube أو Vimeo')->url()->rules(DesignSetting::INTRO_VIDEO_URL_RULES)->maxLength(DesignSetting::INTRO_VIDEO_URL_MAX_LENGTH)
                    ->required(fn (Get $get): bool => (bool) $get('show_how_platform_works'))->extraInputAttributes(['dir' => 'ltr'])->columnSpanFull(),
            ])->collapsible()->collapsed()->columnSpanFull(),
        ];
    }

    private static function picture(string $key, string $label, ArtworkUpload $upload): Section
    {
        $artwork = $upload === ArtworkUpload::RewardArtwork;
        $file = $key.($artwork ? '_image_file' : '_file');

        return Section::make($label)->columns(2)->schema([
            ImageEntry::make($key.'_preview')->label('الصورة الحالية')->imageHeight(112)->placeholder('لم تُرفع صورة')
                ->state(fn (ArtworkSettings $livewire): ?string => $livewire->images[$key] ?? null),
            FileUpload::make($file)->label('صورة بديلة — '.$label)->image()->rules($upload->imageRules())
                ->acceptedFileTypes($upload->mimeTypes())
                ->maxSize($upload->value)->disk('public')->visibility('public')->storeFiles(false),
        ])->collapsible()->collapsed(! $artwork)->columnSpanFull();
    }
}
