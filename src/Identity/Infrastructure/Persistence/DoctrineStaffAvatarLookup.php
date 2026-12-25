<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Contracts\Identity\StaffAvatarEntry;
use App\Contracts\Identity\StaffAvatarLookupInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Storage\AvatarStorageService;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class DoctrineStaffAvatarLookup implements StaffAvatarLookupInterface
{
    private const int PDF_AVATAR_MAX_PX = 96;

    public function __construct(
        private UserRepositoryInterface $userRepository,
        private AvatarStorageService $avatarStorage,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function findByFacilityIds(array $facilityIds, bool $includeDataUri = false): array
    {
        if ($facilityIds === []) {
            return [];
        }

        $users = $this->userRepository->findByFacilityIds($facilityIds);
        $entries = [];

        foreach ($users as $user) {
            if (!$user->isActive()) {
                continue;
            }

            $staffId = $user->getLinkedStaffId();
            if ($staffId === null || !$user->hasAvatar()) {
                continue;
            }

            $resolved = $this->avatarStorage->resolvePath($user->getAvatarFilename());
            if ($resolved === null) {
                continue;
            }

            $avatarUrl = $this->urlGenerator->generate('app_account_avatar', [
                'userId' => $user->getIdString(),
            ]);

            $dataUri = $includeDataUri
                ? $this->encodeAsPdfPngDataUri($resolved['path'], $resolved['mimeType'])
                : null;

            $entries[$staffId->toString()] = new StaffAvatarEntry(
                userId: $user->getIdString(),
                avatarUrl: $avatarUrl,
                dataUri: $dataUri,
            );
        }

        return $entries;
    }

    private function encodeAsPdfPngDataUri(string $path, string $mimeType): ?string
    {
        $bytes = @file_get_contents($path);
        if (!is_string($bytes) || $bytes === '') {
            return null;
        }

        $source = $this->decodeImage($path, $mimeType, $bytes);
        if ($source === null) {
            if ($mimeType === 'image/png') {
                return 'data:image/png;base64,'.base64_encode($bytes);
            }

            return null;
        }

        $srcWidth = imagesx($source);
        $srcHeight = imagesy($source);

        $scale = min(1.0, self::PDF_AVATAR_MAX_PX / max($srcWidth, $srcHeight));
        $targetWidth = max(1, (int) round($srcWidth * $scale));
        $targetHeight = max(1, (int) round($srcHeight * $scale));

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        if (!$canvas instanceof \GdImage) {
            return null;
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        if (is_int($transparent)) {
            imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, $transparent);
        }

        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $srcWidth, $srcHeight);

        ob_start();
        $ok = imagepng($canvas, null, 6);
        $pngBytes = ob_get_clean();

        if (!$ok || !is_string($pngBytes) || $pngBytes === '') {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode($pngBytes);
    }

    private function decodeImage(string $path, string $mimeType, string $bytes): ?\GdImage
    {
        $decoded = match ($mimeType) {
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            'image/png' => function_exists('imagecreatefrompng') ? @imagecreatefrompng($path) : false,
            'image/jpeg' => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($path) : false,
            'image/gif' => function_exists('imagecreatefromgif') ? @imagecreatefromgif($path) : false,
            default => false,
        };

        if ($decoded instanceof \GdImage) {
            return $decoded;
        }

        $fallback = @imagecreatefromstring($bytes);

        return $fallback instanceof \GdImage ? $fallback : null;
    }
}
