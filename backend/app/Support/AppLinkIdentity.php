<?php

declare(strict_types=1);

namespace App\Support;

final readonly class AppLinkIdentity
{
    public const PUBLIC_PATHS = [
        '/profile',
        '/saved',
        '/profile/saved',
        '/profile/certificates',
        '/profile/portfolio',
        '/wallet',
        'NOT /support/open/*',
        '/support/*',
        '/course/*',
    ];

    /** @param list<string> $fingerprints
     * @param  list<string>  $appleIds
     */
    private function __construct(
        public string $androidPackage,
        public array $fingerprints,
        public array $appleIds
    ) {}

    public static function configured(): self
    {
        return new self(
            trim((string) config('app_links.android_package')),
            collect((array) config('app_links.android_sha256_fingerprints', []))
                ->map(static fn ($value) => strtoupper(trim((string) $value)))
                ->filter()->uniqueStrict()->values()->all(),
            collect((array) config('app_links.apple_app_ids', []))
                ->map(static fn ($value) => trim((string) $value))
                ->filter()->uniqueStrict()->values()->all()
        );
    }

    public function contractHash(): string
    {
        $fingerprints = $this->fingerprints;
        $appleIds = $this->appleIds;
        sort($fingerprints);
        sort($appleIds);

        return hash('sha256', json_encode([
            'android_package' => $this->androidPackage,
            'android_fingerprints' => $fingerprints,
            'apple_app_ids' => $appleIds,
            'api_contract' => max(1, (int) config('mobile_contract.current_version', 1)),
            'api_minimum' => max(1, (int) config('mobile_contract.minimum_supported_version', 1)),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function fingerprintsReady(): bool
    {
        return $this->fingerprints !== [] && collect($this->fingerprints)->every(
            static fn (string $value): bool => preg_match('/\A(?:[0-9A-F]{2}:){31}[0-9A-F]{2}\z/', $value) === 1
        );
    }

    public function androidReady(): bool
    {
        return AndroidPackageName::isValid($this->androidPackage) && $this->fingerprintsReady();
    }

    public function appleReady(): bool
    {
        return $this->appleIds !== [] && collect($this->appleIds)->every(
            static fn (string $value): bool => preg_match('/\A[A-Z0-9]{10}\.(?:[A-Za-z0-9-]+\.)+[A-Za-z0-9-]+\z/', $value) === 1
        );
    }
}
