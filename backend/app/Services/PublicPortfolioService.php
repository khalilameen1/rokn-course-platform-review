<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PortfolioItem;
use App\Models\PortfolioMedia;
use App\Models\User;
use App\Support\RoknPublicUrl;
use Illuminate\Support\Str;

/**
 * Public pages render the last approved publication (draft/published model),
 * minus anything the owner has since removed or hidden. The admin preview
 * renders the current draft that is waiting for review.
 */
final class PublicPortfolioService
{
    public function __construct(
        private readonly PortfolioShareIdentityService $shareIdentity,
        private readonly PortfolioReviewReadService $reviews
    ) {}

    public function find(
        string $slug,
        ?int $projectPage = null,
        ?int $projectsPerPage = null
    ): ?array {
        $user = $this->userForSlug($slug);
        if (! $user) {
            return null;
        }

        // Publication fallback and privacy filtering are read-only. Draft state
        // is reconciled by the existing write-path signal, never by a visitor.
        $live = $this->reviews->livePublication($user);
        if (! $live) {
            return null;
        }
        $publication = $live['publication'];

        return $this->portfolioPayload(
            $user,
            (array) ($publication['content']['profile'] ?? []),
            $publication['content']['profile_image_url'] ?? null,
            $live['projects'],
            $slug,
            ['revision' => $publication['revision'], 'snapshot' => $publication['hash']],
            false,
            $projectPage,
            $projectsPerPage
        );
    }

    /** One approved project with its own share URL (Behance-style project page). */
    public function project(string $slug, string $projectPublicId): ?array
    {
        if (! Str::isUuid($projectPublicId)) {
            return null;
        }
        $user = $this->userForSlug($slug);
        $publication = $user ? $this->reviews->publication($user) : null;
        if (! $user || ! $publication) {
            return null;
        }
        $id = strtolower($projectPublicId);
        $content = $publication['content'];
        $entries = $this->reviews->effectiveProjects($user, $content, projectId: $id);
        if ($entries === []) {
            return null;
        }
        $more = $this->reviews->effectiveProjects($user, $content, exclude: $id, limit: 4);
        $portfolio = $this->portfolioPayload(
            $user, (array) ($content['profile'] ?? []), $content['profile_image_url'] ?? null,
            [...$entries, ...$more], $slug, ['revision' => $publication['revision'], 'snapshot' => $publication['hash']],
            false, null, null
        );
        $project = $portfolio['projects'][0];

        return [
            'profile' => $portfolio['profile'],
            'project' => $project,
            'more_projects' => array_slice($portfolio['projects'], 1),
            'share_image' => $this->shareImage([$project]),
        ];
    }

    public function mediaForPortfolio(string $slug, string $mediaPublicId, string $revision = '', string $hash = ''): ?PortfolioMedia
    {
        $user = $this->userForSlug($slug);
        if (! $user || ! Str::isUuid($mediaPublicId)) {
            return null;
        }
        $publication = $this->reviews->publication($user);
        if (! $publication
            || (string) $publication['revision'] !== $revision
            || ! hash_equals($publication['hash'], $hash)) {
            return null;
        }

        $projects = $this->reviews->effectiveProjects($user, $publication['content'], $mediaPublicId);

        return ($projects[0]['item'] ?? null)?->mediaFiles->first();
    }

    /** Only the admin-only preview controller may call this suspension bypass. */
    public function adminPreview(User $user): array
    {
        $user = $user->fresh();
        $snapshot = $this->reviews->snapshot($user);
        $status = $this->reviews->status($user, $snapshot);
        $live = $this->reviews->livePublication($user, $snapshot);

        return $this->portfolioPayload(
            $user,
            $snapshot['content']['profile'],
            $snapshot['profile_image_url'],
            $this->draftEntries($snapshot),
            (string) $user->portfolio_slug,
            ['revision' => $snapshot['revision'], 'snapshot' => $snapshot['hash']],
            true,
            null,
            null
        ) + [
            'review' => [
                'decision' => AdminPortfolioReviewReadService::status($user),
                'account_active' => (bool) $user->active,
                'status' => $status,
                'revision' => $snapshot['revision'],
                'snapshot_hash' => $snapshot['hash'],
                'rejection_reason' => $user->portfolio_sharing_rejection_reason,
                'published' => $live !== null,
            ],
        ];
    }

    /** Returns only selected work, never the learner's private drafts. */
    public function adminPreviewMedia(User $user, string $mediaPublicId, string $revision = '', string $hash = ''): ?PortfolioMedia
    {
        $snapshot = $this->reviews->snapshot($user->fresh());
        if ((string) $snapshot['revision'] !== $revision || ! hash_equals($snapshot['hash'], $hash)
            || ! Str::isUuid($mediaPublicId)) {
            return null;
        }

        return $snapshot['items']->flatMap(fn (PortfolioItem $item) => $item->mediaFiles)
            ->first(fn (PortfolioMedia $media) => $media->public_id === $mediaPublicId);
    }

    /** @return list<array{content:array,item:PortfolioItem}> */
    private function draftEntries(array $snapshot): array
    {
        return $snapshot['items']->values()->map(fn (PortfolioItem $item, int $index): array => [
            'content' => $snapshot['content']['projects'][$index],
            'item' => $item,
        ])->all();
    }

    private function userForSlug(string $slug): ?User
    {
        $slug = trim($slug);
        if (
            $slug === ''
            || strlen($slug) > 100
            || ! $this->shareIdentity->isValidUnlistedSlug($slug)
        ) {
            return null;
        }

        return User::query()->where('portfolio_slug', $slug)
            ->whereNull('portfolio_sharing_suspended_at')->where('active', true)->first();
    }

    private function portfolioPayload(
        User $owner,
        array $profileContent,
        ?string $profileImageUrl,
        array $entries,
        string $slug,
        array $mediaQuery,
        bool $adminPreview,
        ?int $projectPage,
        ?int $projectsPerPage
    ): array {
        $profile = (new User)->setRawAttributes($profileContent);
        $projectPagination = null;
        if ($projectPage !== null || $projectsPerPage !== null) {
            $perPage = max(1, min(100, $projectsPerPage ?? 24));
            $page = max(1, $projectPage ?? 1);
            $total = count($entries);
            $projectPagination = [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'total' => $total,
            ];
            $entries = array_slice($entries, ($page - 1) * $perPage, $perPage);
        }
        $projects = array_map(fn (array $entry): array => $this->projectPayload(
            $entry, $slug, $adminPreview, $mediaQuery
        ), $entries);

        // A replaced or removed avatar is never shown from an older approval.
        $sameAvatar = (string) ($profileContent['profile_image'] ?? '') === (string) ($owner->getAttributes()['profile_image'] ?? '');

        return [
            'profile' => [
                'name' => $profile->name,
                'headline' => $profile->portfolio_headline,
                'image_url' => $adminPreview || $sameAvatar ? $profileImageUrl : null,
                'skills' => array_values(array_filter((array) ($profile->portfolio_skills ?? []), 'is_string')),
                'slug' => $slug,
                'public_url' => $adminPreview ? null : RoknPublicUrl::portfolio($slug),
                'share_mode' => 'unlisted',
            ],
            'projects' => $projects,
            'projects_pagination' => $projectPagination,
            'share_image' => $this->shareImage($projects),
        ];
    }

    /** Public share payloads use public slugs/UUIDs, never database keys. */
    private function projectPayload(array $entry, string $slug, bool $adminPreview, array $mediaQuery): array
    {
        $content = $entry['content'];
        /** @var PortfolioItem $live */
        $live = $entry['item'];
        $item = (new PortfolioItem)->setRawAttributes((array) ($content['item'] ?? []));
        $coverId = (int) $live->cover_media_id;
        $media = [];
        $cover = null;
        foreach ((array) ($content['media'] ?? []) as $raw) {
            $payload = is_array($raw) ? $this->mediaPayload($raw, $slug, (int) $live->user_id, $adminPreview, $mediaQuery) : null;
            if (! $payload) {
                continue;
            }
            $media[] = $payload;
            if ($coverId > 0 && (int) ($raw['id'] ?? 0) === $coverId && $payload['file_type'] === 'image') {
                $cover = $payload;
            }
        }
        $cover ??= collect($media)->firstWhere('file_type', 'image') ?? ($media[0] ?? null);
        $course = is_array($content['course'] ?? null)
            ? ['name' => ($content['course']['name_ar'] ?? null) ?: ($content['course']['name_en'] ?? null)]
            : null;
        $publicId = (string) $live->public_id;

        return [
            'public_id' => $publicId !== '' ? $publicId : null,
            'url' => ! $adminPreview && $publicId !== '' ? RoknPublicUrl::portfolioProject($slug, $publicId) : null,
            'title' => (string) $item->title,
            'description' => $item->description,
            'role' => $item->role,
            'tools' => array_values(array_filter((array) ($item->tools ?? []), 'is_string')),
            'external_url' => SafeExternalUrl::sanitize($item->external_url),
            'completed_at' => $item->completed_at?->format('Y-m-d'),
            'is_featured' => (bool) $live->is_featured,
            'course' => $course && $course['name'] ? $course : null,
            'cover' => $cover,
            'media' => $media,
        ];
    }

    private function mediaPayload(array $raw, string $slug, int $ownerId, bool $adminPreview, array $mediaQuery): ?array
    {
        $publicId = (string) ($raw['public_id'] ?? '');
        $type = (string) ($raw['file_type'] ?? '');
        if (! Str::isUuid($publicId) || ! in_array($type, ['image', 'video'], true)) {
            return null;
        }
        // These are Rokn delivery routes, NOT signed CDN URLs. The controller
        // validates this publication before issuing a CDN URL.
        $base = $adminPreview
            ? route('admin.portfolio-preview.media', ['user' => $ownerId, 'mediaId' => $publicId])
            : RoknPublicUrl::portfolioMedia($slug, $publicId);
        $url = $base.'?'.http_build_query($mediaQuery);
        $width = (int) ($raw['width'] ?? 0);
        $height = (int) ($raw['height'] ?? 0);

        $payload = [
            'file_type' => $type,
            'caption' => $raw['caption'] ?? null,
            'width' => $width > 0 ? $width : null,
            'height' => $height > 0 ? $height : null,
            'duration_seconds' => isset($raw['duration_seconds']) ? (int) $raw['duration_seconds'] : null,
        ];
        if ($type === 'image') {
            $payload['image_url'] = $url;
        } else {
            $payload['video_url'] = $url;
            $payload['poster_url'] = $adminPreview ? null : $base.'?'.http_build_query($mediaQuery + ['variant' => 'poster']);
        }

        return $payload;
    }

    /** Prefer an approved still image, then reuse the public video poster. */
    private function shareImage(array $projects): ?array
    {
        $poster = null;
        foreach ($projects as $project) {
            $candidates = array_merge($project['cover'] ? [$project['cover']] : [], $project['media'] ?? []);
            foreach ($candidates as $media) {
                if (($media['file_type'] ?? null) === 'image' && ! empty($media['image_url'])) {
                    return [
                        'url' => $media['image_url'],
                        'width' => $media['width'],
                        'height' => $media['height'],
                        'alt' => ($media['caption'] ?? null) ?: $project['title'],
                    ];
                }

                if ($poster === null && ! empty($media['poster_url'])) {
                    $poster = [
                        'url' => $media['poster_url'],
                        'alt' => ($media['caption'] ?? null) ?: $project['title'],
                    ];
                }
            }
        }

        return $poster;
    }
}
