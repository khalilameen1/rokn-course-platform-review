<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\PlaybackQuality;
use App\Exceptions\CourseRevisionChangedException;
use App\Exceptions\LessonVideoProcessing;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonMediaState;
use App\Models\PlaybackSession;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class PlaybackManifestService
{
    public function __construct(
        private BunnyDeliveryService $delivery,
        private CourseSectionAccessService $sectionAccess,
        private PlaybackCapabilityService $capabilities,
        private CourseRevisionResolver $revisionResolver,
        private CourseEntitlementService $courseAccess
    ) {}

    public function issue(User $user, Lesson $lesson, array $clientContext = []): array
    {
        $lesson = Lesson::query()
            ->with(['courseSection.module', 'course'])
            ->findOrFail($lesson->id);

        $section = $lesson->courseSection;
        $course = $lesson->course;
        $graceRevision = $course && $course->is_coming_soon
            ? $this->revisionResolver->activeArchiveForCourse($course)
            : null;
        $graceContext = $graceRevision
            ? $this->revisionResolver->archivedPlaybackContinuation(
                $user,
                $lesson,
                $clientContext['playback_session_id'] ?? null
            )
            : null;
        if ($graceRevision && ! $graceContext) {
            $canonical = $graceRevision->canonicalCourse()->firstOrFail();
            throw new CourseRevisionChangedException(
                (int) $canonical->id,
                (int) ($canonical->last_published_authoring_version ?: $canonical->authoring_version)
            );
        }
        $publishedOrGrace = $course
            && ($course->isPublishedForLearning() || $graceContext !== null);

        // Route model binding can still resolve a legacy Lesson after its
        // section/course was removed from the authored graph. Never let the
        // preview flag resurrect orphaned or unpublished media.
        if (
            ! $course
            || ! $section
            || ! $publishedOrGrace
            || (int) $lesson->list_id !== (int) $course->id
            || (int) $section->course_id !== (int) $course->id
            || $section->getSectionType() !== 'lesson'
            || (int) $section->sectionable_id !== (int) $lesson->id
        ) {
            throw new AuthorizationException('This lesson is not published.');
        }

        $clientCapabilities = $this->capabilities->normalize(
            isset($clientContext['client_capabilities']) && is_array($clientContext['client_capabilities'])
                ? $clientContext['client_capabilities']
                : null
        );
        $networkPolicy = $this->capabilities->networkPolicy($clientCapabilities);
        $playbackReason = $this->capabilities->playbackReason($clientCapabilities, $networkPolicy);
        $sessionAttributes = $this->capabilities->sessionAttributes(
            $clientCapabilities,
            isset($clientContext['client']) ? (string) $clientContext['client'] : null,
            $playbackReason
        );

        [$session, $state, $source] = DB::transaction(function () use (
            $user,
            $course,
            $lesson,
            $section,
            $sessionAttributes,
            $clientContext,
            $graceContext
        ): array {
            // One lock order for every learner write: user, then course, then
            // dependent rows (completion, purchase, rating and certificate
            // issuance use the same order). The user lock also serializes the
            // tiny session-allocation section below. A refresh reuses a
            // session only when the client names it; two fresh players must
            // never share a sequence namespace merely because they opened the
            // same lesson within a short time window.
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! $lockedUser->active) {
                throw new AuthorizationException('lesson_locked');
            }

            // Publishing takes an exclusive lock on the canonical course
            // before swapping its graph. A shared lock waits for that publish
            // and blocks the next one until this transaction commits, so the
            // boundary stays exact: a session either exists before the
            // publish timestamp and receives archive grace, or this request
            // observes the new graph and asks the client to reload. Shared
            // locks are compatible with each other, so concurrent learners
            // opening reels of one course no longer queue on its row.
            $lockedCourse = Course::query()
                ->whereKey($course->id)
                ->sharedLock()
                ->first();
            $currentLesson = $lockedCourse && ($graceContext !== null || $lockedCourse->isPublishedForLearning())
                ? Lesson::query()
                    ->whereKey($lesson->id)
                    ->where('list_id', $lockedCourse->id)
                    ->whereHas('courseSection', fn ($sections) => $sections
                        ->whereKey($section->id)
                        ->where('course_id', $lockedCourse->id)
                        ->where('sectionable_type', Lesson::class)
                        ->where('sectionable_id', $lesson->id))
                    ->first()
                : null;
            if (! $lockedCourse || ! $currentLesson) {
                throw new CourseRevisionChangedException(
                    (int) ($lockedCourse?->id ?? $course->id),
                    (int) (
                        $lockedCourse?->last_published_authoring_version
                        ?: $lockedCourse?->authoring_version
                        ?: 1
                    )
                );
            }

            if (! $currentLesson->is_opened) {
                if ($graceContext !== null) {
                    if (! $this->courseAccess->hasLearningAccess($lockedUser->id, $graceContext['canonical_course']->id)) {
                        throw new AuthorizationException('course_purchase_required');
                    }
                } else {
                    $section->setRelation('course', $lockedCourse);
                    $access = $this->sectionAccess->sectionAccessState($lockedUser, $section);
                    if (! $access['can_access']) {
                        throw new AuthorizationException($access['lock_reason'] ?? 'lesson_locked');
                    }
                }
            }

            // Playback only reads the media generation; probes and
            // reconciliation own its writes under an exclusive lock. A shared
            // lock still reads the latest committed row and holds a concurrent
            // quarantine until this session is allocated, without making
            // learners of the same reel wait for each other.
            $lockedState = LessonMediaState::query()
                ->where('lesson_id', $lesson->id)
                ->sharedLock()
                ->first();
            $lessonGuid = strtolower(trim((string) $currentLesson->bunny_video_id));
            $stateGuid = strtolower(trim((string) $lockedState?->provider_media_id));
            if (! $currentLesson->usesBunnyVideo() || ! $lockedState || ! hash_equals($lessonGuid, $stateGuid)
                || $lockedState->status === 'failed' || $lockedState->integrity_status === 'quarantined') {
                throw new RuntimeException('The lesson video is unavailable.');
            }
            $currentLesson->setRelation('mediaState', $lockedState);
            if (! $currentLesson->hasReadyMediaState()) {
                throw new LessonVideoProcessing('The lesson video is still being prepared.');
            }

            $requestedSessionId = (string) ($clientContext['playback_session_id'] ?? '');
            $requested = $requestedSessionId !== ''
                ? PlaybackSession::query()
                    ->whereKey($requestedSessionId)
                    ->where('user_id', $user->id)
                    ->where('lesson_id', $lesson->id)
                    ->whereNull('ended_at')
                    ->lockForUpdate()
                    ->first()
                : null;
            $sessionExpired = $requested && $requested->started_at?->lt(now()->subHours(12));
            if ($graceContext !== null && (! $requested || $sessionExpired)) {
                $canonical = $graceContext['canonical_course'];
                throw new CourseRevisionChangedException(
                    (int) $canonical->id,
                    (int) ($canonical->last_published_authoring_version ?: $canonical->getAttribute('authoring_version'))
                );
            }

            // Bunny's signer performs no remote I/O. Allocate the URL only
            // after the current entitlement and the named session are known.
            $source = $this->delivery->videoPlayback((string) $currentLesson->bunny_video_id);
            if (! $source || empty($source['url']) || empty($source['expires_at'])) {
                throw new RuntimeException('A secure playback source could not be issued.');
            }
            $sessionAttributes['source_expires_at'] = Carbon::parse((string) $source['expires_at']);
            $sessionAttributes['source_host'] = parse_url((string) $source['url'], PHP_URL_HOST) ?: null;

            if ($requested && ! $sessionExpired) {
                $requested->forceFill($sessionAttributes)->save();

                return [$requested, $lockedState, $source];
            }
            if ($requested) {
                $requested->forceFill([
                    'event_type' => 'stop',
                    'ended_at' => now(),
                    'end_reason' => 'session_expired',
                ])->save();
            }

            $session = PlaybackSession::query()->create([
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'lesson_id' => $lesson->id,
                'course_section_id' => $section?->id,
                'started_at' => now(),
                'event_type' => 'play',
                'source_protocol' => 'hls',
            ] + $sessionAttributes);

            return [$session, $lockedState, $source];
        }, 3);

        $sourceExpiresAt = $session->source_expires_at;
        $refreshAfter = $this->refreshAfter($sourceExpiresAt);
        $qualities = collect($state->available_qualities ?: ['auto'])
            ->filter(fn ($quality) => in_array($quality, PlaybackQuality::options(), true))
            ->unique()->values()->all();
        if (! in_array('auto', $qualities, true)) {
            array_unshift($qualities, 'auto');
        }

        $expiresInSeconds = $sourceExpiresAt
            ? (int) max(0, now()->diffInSeconds($sourceExpiresAt, false))
            : null;
        $refreshInSeconds = $refreshAfter
            ? (int) max(0, now()->diffInSeconds($refreshAfter, false))
            : null;
        $poster = null;
        if (trim((string) $lesson->thumbnail_path) !== '') {
            $poster = $this->delivery->storageUrl(
                (string) $lesson->thumbnail_path,
                max(600, (int) ($expiresInSeconds ?: 3600))
            );
        } else {
            $providerThumbnail = trim((string) data_get($state->manifest, 'thumbnail_file_name'));
            if ($providerThumbnail !== '') {
                $poster = $this->delivery->videoThumbnail(
                    (string) $lesson->bunny_video_id,
                    $providerThumbnail
                )['url'] ?? null;
            }
        }

        // Sideloaded WebVTT next to the HLS source. The player also honours
        // subtitle renditions declared in the master playlist; these cover a
        // playlist that does not declare them.
        $captionTracks = [];
        foreach ((array) data_get($state->manifest, 'captions', []) as $caption) {
            $language = (string) ($caption['language'] ?? '');
            $file = $sourceExpiresAt
                ? $this->delivery->videoCaption((string) $lesson->bunny_video_id, $language, $sourceExpiresAt->getTimestamp())
                : null;
            if ($file !== null) {
                $captionTracks[] = [
                    'url' => $file['url'],
                    'language' => $language,
                    'label' => (string) ($caption['label'] ?? '') ?: ($language === 'ar' ? 'العربية' : $language),
                    'kind' => 'captions',
                ];
            }
        }

        return [
            'playback_session_id' => $session->id,
            'lesson_id' => $lesson->id,
            'source_url' => $source['url'],
            'protocol' => 'hls',
            'expires_at' => $source['expires_at'],
            'expires_in_seconds' => $expiresInSeconds,
            'refresh_after' => $refreshAfter?->toIso8601String(),
            'refresh_in_seconds' => $refreshInSeconds,
            'poster_url' => $poster,
            'poster_expires_at' => $poster ? $source['expires_at'] : null,
            'duration_seconds' => $state->duration_seconds,
            'available_qualities' => $qualities,
            'quality_sources' => (object) [],
            'quality_source_reason' => 'adaptive_master_manifest',
            'playback_reason' => $playbackReason,
            'network_policy' => $networkPolicy,
            'media_status' => $state->status,
            'caption_tracks' => $captionTracks,
        ];
    }

    private function refreshAfter(?CarbonInterface $expiresAt): ?CarbonInterface
    {
        $secondsLeft = $expiresAt ? (int) now()->diffInSeconds($expiresAt, false) : 0;
        if (! $expiresAt || $secondsLeft <= 0) {
            return null;
        }

        // Never interpret a legacy one-hour lead time as a request to renew
        // a fresh short-lived URL immediately.
        $margin = min(
            max(60, (int) config('playback.manifest_refresh_margin_seconds', 120)),
            max(1, intdiv($secondsLeft, 4))
        );

        return $expiresAt->copy()->subSeconds($margin);
    }
}
