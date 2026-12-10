<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Certificate;
use App\Models\User;
use App\Support\RoknPublicUrl;

final class CertificateQrDestinationService
{
    public function __construct(private readonly PortfolioReviewReadService $reviews) {}

    /** @return array{url:string,title:string,hint:string,type:string}|null */
    public function for(Certificate $certificate): ?array
    {
        if (! $certificate->hasCompleteCredentialSnapshot()) {
            return null;
        }

        // Sharing, rendering and recovery all retain the issued destination.
        // The public destination still enforces live revocation/moderation.
        return array_intersect_key($certificate->certificate_qr_snapshot, array_flip(['url', 'title', 'hint', 'type']));
    }

    /**
     * New credentials reference existing approved work, never an empty future
     * portfolio. "Live" is what the public page serves now: a newer draft
     * waiting for review does not take the published version down, so it
     * does not take the QR away either.
     */
    public function forIssuance(User $user, string $publicId, bool $hasPassedProjects): array
    {
        $live = $hasPassedProjects ? $this->reviews->livePublication($user) : null;
        if ($live !== null && $live['projects'] !== []) {
            return [
                'url' => RoknPublicUrl::portfolio((string) $user->portfolio_slug),
                'title' => 'أعمال الطالب',
                'hint' => 'امسح الرمز لعرضها',
                'type' => 'portfolio',
            ];
        }

        return $this->verificationDestination($publicId, 'التحقق من الشهادة');
    }

    /** @return array{url:string,title:string,hint:string,type:string} */
    private function verificationDestination(string $publicId, string $title = 'تحقق من الشهادة'): array
    {
        return [
            'url' => RoknPublicUrl::certificate($publicId),
            'title' => $title,
            'hint' => 'امسح الرمز لعرض بياناتها',
            'type' => 'certificate',
        ];
    }
}
