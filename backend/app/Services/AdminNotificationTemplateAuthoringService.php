<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AdminNotification;
use App\Rules\KnownNotificationPlaceholders;
use App\Support\NotificationTemplateVariables;
use App\Support\BusinessClock;
use App\Support\NotificationTemplateCopy;
use App\Support\NotificationTemplateEditorVersion;
use App\Support\RoknAppLink;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Saved templates and their images; campaign delivery has a separate owner. */
final class AdminNotificationTemplateAuthoringService
{
    public function __construct(
        private readonly StoredFileUploadService $uploads,
        private readonly StoredFileDeletionService $cleanup
    ) {}

    /** @param array<string, mixed> $validated */
    public function update(int $id, array $validated, string $editorVersion, ?UploadedFile $image, bool $removeImage): void
    {
        $path = $this->stageImage($image, implode('|', ['admin-message-template-update', $id, $editorVersion]));
        try {
            DB::transaction(function () use ($id, $validated, $editorVersion, $path, $removeImage): void {
                $notification = AdminNotification::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $this->assertCurrentVersion($notification, $editorVersion, 'الحفظ');
                if ($notification->isCampaignPolicy()) {
                    $this->updateCampaignPolicy($notification, $validated, $path !== null, $removeImage);

                    return;
                }
                Validator::make($validated, array_fill_keys(
                    NotificationTemplateVariables::COPY_FIELDS,
                    ['sometimes', 'nullable', 'string', new KnownNotificationPlaceholders($notification->system_key)]
                ))->validate();
                $payload = $this->payload($validated + $notification->only([
                    'surface', 'title_ar', 'title_en', 'description_ar', 'description_en', 'link',
                    'action_label_ar', 'secondary_action_label_ar', 'is_active', 'is_dismissible',
                ]));
                foreach (['starts_at', 'ends_at'] as $field) {
                    if (! array_key_exists($field, $validated)) {
                        $payload[$field] = $notification->{$field};
                    }
                }
                if ($payload['starts_at'] && $payload['ends_at'] && $payload['ends_at'] <= $payload['starts_at']) {
                    throw ValidationException::withMessages(['ends_at' => 'انتهاء العرض لازم يكون بعد بدايته']);
                }
                $payload['system_key'] = $notification->system_key;
                // The locked template identity, not a submitted key, owns its
                // fixed journey policy. Other template options stay authored.
                $payload = array_replace($payload, AdminNotification::presentationOverrides($payload['system_key'] ?? null));
                $this->assertPresentation($payload);
                $notification->update(array_intersect_key($payload, $validated)
                    + AdminNotification::presentationOverrides($notification->system_key));
                if ($path !== null) {
                    $oldPhotos = $notification->allPhotos()->where('type', 'featured')->lockForUpdate()->get();
                    $newPhoto = $notification->allPhotos()->firstOrCreate(['path' => $path, 'type' => 'featured']);
                    $oldPhotos->where('id', '!=', $newPhoto->id)->each->delete();
                } elseif ($removeImage) {
                    $notification->allPhotos()->where('type', 'featured')->lockForUpdate()->get()->each->delete();
                }
            }, 3);
        } catch (\Throwable $exception) {
            if ($path !== null) {
                $this->cleanup->deleteOrQueue('public', $path);
            }
            throw $exception;
        }
    }

    /** Returns true when a system template was disabled, false when a manual template was deleted. */
    public function deleteOrDisable(int $id, string $editorVersion): bool
    {
        return DB::transaction(function () use ($id, $editorVersion): bool {
            $notification = AdminNotification::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->assertCurrentVersion($notification, $editorVersion, 'الإيقاف أو الحذف');
            if ($notification->isCampaignPolicy()) {
                throw ValidationException::withMessages(['system_key' => 'الإرسال والإلغاء من سجل الحملات']);
            }
            if ($notification->isSystemTemplate()) {
                $notification->update(['is_active' => false]);

                return true;
            }
            $notification->delete();

            return false;
        }, 3);
    }

    /** @param array<string, mixed> $input */
    private function updateCampaignPolicy(AdminNotification $notification, array $input, bool $hasImage, bool $removeImage): void
    {
        $unused = array_diff(array_keys($input), ['cooldown_hours', 'system_key', 'editor_version']);
        if ($unused !== [] || $hasImage || $removeImage) {
            throw ValidationException::withMessages(array_fill_keys(
                [...$unused, ...($hasImage || $removeImage ? ['image'] : [])],
                'هذا الإعداد يخص الحملة ويُعدّل من سجل الحملات'
            ));
        }
        $validated = Validator::make($input, ['cooldown_hours' => [
            'sometimes', 'required', 'integer', 'min:0', 'max:'.AdminNotification::MAX_COOLDOWN_HOURS,
        ]])->validate();
        $notification->update($validated);
    }

    /** Journey invariants apply to native and compatibility entry points alike. */
    private function assertPresentation(array $payload): void
    {
        if (blank($payload['system_key'] ?? null) && ($payload['surface'] ?? null) !== 'announcement') {
            throw ValidationException::withMessages(['surface' => 'الإعلان اليدوي يظهر في مساحة الإعلانات فقط']);
        }
        $required = NotificationTemplateCopy::requiredActions(
            $payload['is_active'],
            ($payload['system_key'] ?? null) === 'guest_registration_prompt',
            $payload['link'],
            $payload['action_label_ar'] ?? null,
            StudentNotificationPresentationService::hasCourseDestination((string) ($payload['system_key'] ?? ''))
        );
        foreach ($required as $field => $message) {
            if (blank($payload[$field] ?? null)) {
                throw ValidationException::withMessages([$field => $message]);
            }
        }
    }

    private function stageImage(?UploadedFile $image, string $identityPrefix): ?string
    {
        if ($image === null) {
            return null;
        }
        $path = $this->uploads->storeTrackedUpload(
            $image, 'admin_notifications', 'public', 60,
            $identityPrefix.'|'.hash_file('sha256', $image->getRealPath())
        );
        if ($path === '') {
            throw new \RuntimeException('Notification template image storage failed');
        }

        return $path;
    }

    private function assertCurrentVersion(AdminNotification $notification, string $version, string $operation): void
    {
        if (! hash_equals(NotificationTemplateEditorVersion::for($notification), $version)) {
            throw ValidationException::withMessages([
                'editor_version' => "تغيّر القالب منذ فتح الصفحة\nأعد تحميله قبل {$operation}",
            ]);
        }
    }

    private function payload(array $validated): array
    {
        $payload = Arr::except($validated, ['image', 'remove_image', 'authoring_request_id', 'editor_version']);
        $payload['description_ar'] ??= '';
        $payload['title_en'] = trim((string) ($payload['title_en'] ?? '')) ?: $payload['title_ar'];
        $payload['description_en'] = trim((string) ($payload['description_en'] ?? '')) ?: $payload['description_ar'];
        foreach (['starts_at', 'ends_at'] as $field) {
            $payload[$field] = BusinessClock::localInputToUtc($payload[$field] ?? null);
        }
        $payload['link'] = RoknAppLink::normalize($payload['link'] ?? null);
        $payload['is_active'] = (bool) ($payload['is_active'] ?? false);
        $payload['is_dismissible'] = (bool) ($payload['is_dismissible'] ?? false);

        return $payload;
    }
}
