<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Storage\AvatarStorageService;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Infrastructure\Image\AvatarImageProcessor;
use Symfony\Component\DomCrawler\Field\FormField;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class AvatarUploadWebpAndCropperWorkflowTest extends DatabaseWebTestCase
{
    /**
     * @var list<string>
     */
    private array $tempFiles = [];

    /**
     * @var list<UserId>
     */
    private array $touchedUserIds = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $filePath) {
            if (is_file($filePath)) {
                @unlink($filePath);
            }
        }
        $this->tempFiles = [];

        if (static::getContainer()->has(AvatarStorageService::class)) {
            /** @var AvatarStorageService $avatarStorage */
            $avatarStorage = static::getContainer()->get(AvatarStorageService::class);
            foreach ($this->touchedUserIds as $userId) {
                $avatarStorage->deleteAllForUser($userId);
            }
        }
        $this->touchedUserIds = [];

        parent::tearDown();
    }

    public function testSelfServiceAvatarUploadConvertsOverTwoMbImageToWebpCleansUpLegacyFilesAndRejectsSvg(): void
    {
        $this->client->disableReboot();

        $facility = $this->createFacility('Kita SelfService Avatar', FacilityType::Kita, 2027);
        $user = $this->createUser(
            email: 'self.avatar@example.test',
            displayName: 'Clara Zuschnitt',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );
        $this->touchedUserIds[] = $user->getId();

        $this->loginUserWithMfa($user);

        // 1. Rendered /account/security page contains CSP-safe cropper dialog & upload input attributes
        $crawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-avatar-crop-dialog]'));
        self::assertCount(1, $crawler->filter('[data-avatar-crop-canvas]'));
        self::assertCount(1, $crawler->filter('[data-avatar-crop-zoom]'));
        self::assertCount(1, $crawler->filter('[data-avatar-crop-confirm]'));
        self::assertCount(1, $crawler->filter('[data-avatar-preview-canvas]'));

        $fileInput = $crawler->filter('[data-avatar-crop-input]');
        self::assertCount(1, $fileInput);
        $accept = (string) $fileInput->attr('accept');
        self::assertStringContainsString('.ico', $accept);
        self::assertStringContainsString('.svg', $accept);
        self::assertStringContainsString('.webp', $accept);
        self::assertStringContainsString('.avif', $accept);

        // 2. Seed a pre-existing legacy .png avatar + stale .jpg file to verify legacy serving AND cleanup on replace
        $storageDir = static::getContainer()->getParameter('app.avatar_storage_dir');
        self::assertIsString($storageDir);
        if (!is_dir($storageDir)) {
            @mkdir($storageDir, 0755, true);
        }
        $legacyPngFilename = sprintf('%s-legacy0000000001.png', $user->getIdString());
        $staleJpgFilename = sprintf('%s-legacy0000000002.jpg', $user->getIdString());
        $legacyPngPath = $storageDir.\DIRECTORY_SEPARATOR.$legacyPngFilename;
        $staleJpgPath = $storageDir.\DIRECTORY_SEPARATOR.$staleJpgFilename;
        file_put_contents($legacyPngPath, $this->createTinyPngBytes());
        file_put_contents($staleJpgPath, 'stale-jpg-bytes');

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $managedUser = $userRepo->findById($user->getId());
        self::assertNotNull($managedUser);
        $managedUser->setAvatarFilename($legacyPngFilename);
        $userRepo->save($managedUser);

        // Pre-existing legacy .png still serves cleanly until replaced
        $this->client->request('GET', sprintf('/account/avatar/%s', $user->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));

        // 3. Upload a > 2 MB non-square BMP (1200 x 900, ~3.24 MB) -> auto-crops to 512x512 WebP <= 2 MB and deletes legacy files!
        $largeBmpPath = $this->createTempLargeBmpFile(1200, 900);
        $largeBmpSize = filesize($largeBmpPath);
        self::assertIsInt($largeBmpSize);
        self::assertGreaterThan(2_100_000, $largeBmpSize);
        self::assertGreaterThanOrEqual(
            $largeBmpSize,
            UploadedFile::getMaxFilesize(),
            'PHP upload_max_filesize/post_max_size must be >= 4M (recommended 16M) for > 2 MB avatar upload tests.',
        );
        $largeUpload = new UploadedFile($largeBmpPath, 'smartphone-photo.bmp', 'image/bmp', null, true);

        $uploadForm = $crawler->selectButton('Profilbild speichern')->form();
        $uploadTokenField = $uploadForm['_token'];
        self::assertInstanceOf(FormField::class, $uploadTokenField);
        $this->client->request(
            'POST',
            '/account/security/avatar',
            ['_token' => $uploadTokenField->getValue()],
            ['avatar' => $largeUpload],
        );
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Ihr Profilbild wurde aktualisiert.');

        $this->entityManager->clear();
        $reloadedUser = $userRepo->findById($user->getId());
        self::assertNotNull($reloadedUser);
        $newFilename = $reloadedUser->getAvatarFilename();
        self::assertNotNull($newFilename);
        self::assertStringEndsWith('.webp', $newFilename);

        $storedWebpPath = $storageDir.\DIRECTORY_SEPARATOR.$newFilename;
        self::assertFileExists($storedWebpPath);
        self::assertFileDoesNotExist($legacyPngPath);
        self::assertFileDoesNotExist($staleJpgPath);

        $storedBytes = file_get_contents($storedWebpPath);
        self::assertIsString($storedBytes);
        self::assertSame('RIFF', substr($storedBytes, 0, 4));
        self::assertSame('WEBP', substr($storedBytes, 8, 4));
        self::assertLessThanOrEqual(AvatarImageProcessor::MAX_OUTPUT_BYTES, strlen($storedBytes));

        $info = getimagesizefromstring($storedBytes);
        self::assertIsArray($info);
        self::assertSame(\IMAGETYPE_WEBP, $info[2]);
        self::assertSame(512, $info[0]);
        self::assertSame(512, $info[1]);

        // Served with Content-Type: image/webp and X-Content-Type-Options: nosniff
        $this->client->request('GET', sprintf('/account/avatar/%s', $user->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame('image/webp', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));

        // 4. Direct POST of raw .svg is strictly rejected and preserves existing WebP
        $svgPath = $this->createTempFile('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'svg');
        $svgUpload = new UploadedFile($svgPath, 'attack.svg', 'image/svg+xml', null, true);

        $crawler2 = $this->client->request('GET', '/account/security');
        $uploadForm2 = $crawler2->selectButton('Profilbild speichern')->form();
        $uploadTokenField2 = $uploadForm2['_token'];
        self::assertInstanceOf(FormField::class, $uploadTokenField2);
        $this->client->request(
            'POST',
            '/account/security/avatar',
            ['_token' => $uploadTokenField2->getValue()],
            ['avatar' => $svgUpload],
        );
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'SVG-Dateien');
        self::assertFileExists($storedWebpPath);

        // 5. Delete avatar removes .webp cleanly
        $crawler3 = $this->client->request('GET', '/account/security');
        $deleteForm = $crawler3->selectButton('Profilbild verbindlich entfernen')->form();
        $this->client->submit($deleteForm);
        self::assertResponseRedirects('/account/security');
        self::assertFileDoesNotExist($storedWebpPath);
    }

    public function testAccountManagementAvatarUploadConvertsOverTwoMbImageToWebpCleansUpLegacyAndRejectsSvg(): void
    {
        $this->client->disableReboot();

        $facility = $this->createFacility('Kita Admin Avatar', FacilityType::Kita, 2027);
        $admin = $this->createUser(
            email: 'admin.avatar@example.test',
            displayName: 'Admin Bild',
            plainPassword: 'Password12345!',
            role: UserRole::Admin,
        );
        $target = $this->createUser(
            email: 'target.avatar@example.test',
            displayName: 'Dora Zielkonto',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );
        $this->touchedUserIds[] = $target->getId();

        $this->loginUserWithMfa($admin);

        $editUrl = sprintf('/accounts/%s/edit', $target->getIdString());
        $uploadUrl = sprintf('/accounts/%s/avatar', $target->getIdString());

        // 1. Rendered /accounts/{id}/edit includes unified CSP-safe cropper dialog & upload input
        $crawler = $this->client->request('GET', $editUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-avatar-crop-dialog]'));
        self::assertCount(1, $crawler->filter('[data-avatar-crop-input]'));
        self::assertCount(1, $crawler->filter('[data-avatar-preview-canvas]'));

        // 2. Direct POST of raw .svg is rejected with zero files written
        $svgPath = $this->createTempFile('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'svg');
        $svgUpload = new UploadedFile($svgPath, 'evil.svg', 'image/svg+xml', null, true);

        $uploadForm = $crawler->selectButton('Profilbild speichern')->form();
        $uploadTokenField = $uploadForm['_token'];
        self::assertInstanceOf(FormField::class, $uploadTokenField);
        $this->client->request(
            'POST',
            $uploadUrl,
            ['_token' => $uploadTokenField->getValue()],
            ['avatar' => $svgUpload],
        );
        self::assertResponseRedirects($editUrl);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'SVG-Dateien');

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $this->entityManager->clear();
        $reloadedTarget = $userRepo->findById($target->getId());
        self::assertNotNull($reloadedTarget);
        self::assertNull($reloadedTarget->getAvatarFilename());

        // 3. Seed legacy .jpg file, then upload > 2 MB non-square BMP -> replaced by 512x512 WebP, legacy deleted
        $storageDir = static::getContainer()->getParameter('app.avatar_storage_dir');
        self::assertIsString($storageDir);
        if (!is_dir($storageDir)) {
            @mkdir($storageDir, 0755, true);
        }
        $legacyJpgFilename = sprintf('%s-old0000000000001.jpg', $target->getIdString());
        $legacyJpgPath = $storageDir.\DIRECTORY_SEPARATOR.$legacyJpgFilename;
        file_put_contents($legacyJpgPath, $this->createTinyPngBytes());
        $reloadedTarget->setAvatarFilename($legacyJpgFilename);
        $userRepo->save($reloadedTarget);

        $largeBmpPath = $this->createTempLargeBmpFile(1200, 900);
        $largeBmpSize = filesize($largeBmpPath);
        self::assertIsInt($largeBmpSize);
        self::assertGreaterThan(2_100_000, $largeBmpSize);
        self::assertGreaterThanOrEqual(
            $largeBmpSize,
            UploadedFile::getMaxFilesize(),
            'PHP upload_max_filesize/post_max_size must be >= 4M (recommended 16M) for > 2 MB avatar upload tests.',
        );
        $largeUpload = new UploadedFile($largeBmpPath, 'team-photo.bmp', 'image/bmp', null, true);

        $crawler2 = $this->client->request('GET', $editUrl);
        $uploadForm2 = $crawler2->selectButton('Profilbild speichern')->form();
        $uploadTokenField2 = $uploadForm2['_token'];
        self::assertInstanceOf(FormField::class, $uploadTokenField2);
        $this->client->request(
            'POST',
            $uploadUrl,
            ['_token' => $uploadTokenField2->getValue()],
            ['avatar' => $largeUpload],
        );
        self::assertResponseRedirects($editUrl);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Profilbild fuer "Dora Zielkonto" wurde aktualisiert.');

        $this->entityManager->clear();
        $updatedTarget = $userRepo->findById($target->getId());
        self::assertNotNull($updatedTarget);
        $storedFilename = $updatedTarget->getAvatarFilename();
        self::assertNotNull($storedFilename);
        self::assertStringEndsWith('.webp', $storedFilename);

        $storedPath = $storageDir.\DIRECTORY_SEPARATOR.$storedFilename;
        self::assertFileExists($storedPath);
        self::assertFileDoesNotExist($legacyJpgPath);

        $storedBytes = file_get_contents($storedPath);
        self::assertIsString($storedBytes);
        self::assertSame('RIFF', substr($storedBytes, 0, 4));
        self::assertSame('WEBP', substr($storedBytes, 8, 4));
        self::assertLessThanOrEqual(AvatarImageProcessor::MAX_OUTPUT_BYTES, strlen($storedBytes));

        $info = getimagesizefromstring($storedBytes);
        self::assertIsArray($info);
        self::assertSame(\IMAGETYPE_WEBP, $info[2]);
        self::assertSame(512, $info[0]);
        self::assertSame(512, $info[1]);

        $this->client->request('GET', sprintf('/account/avatar/%s', $target->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame('image/webp', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));
    }

    private function createTempFile(string $contents, string $extension): string
    {
        $path = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'dpz_avatar_test_'.bin2hex(random_bytes(6)).'.'.$extension;
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }

    private function createTempLargeBmpFile(int $width, int $height): string
    {
        $rowStride = intdiv(($width * 24) + 31, 32) * 4;
        $pixelArraySize = $rowStride * $height;
        $fileSize = 14 + 40 + $pixelArraySize;

        $fileHeader = 'BM'.pack('VvvV', $fileSize, 0, 0, 54);
        $dibHeader = pack('VVVvvVVVVVV', 40, $width, $height, 1, 24, 0, $pixelArraySize, 2835, 2835, 0, 0);

        $rowTemplate = '';
        for ($x = 0; $x < $width; ++$x) {
            $rowTemplate .= chr(($x * 5) & 0xFF).chr(($x * 11) & 0xFF).chr(($x * 17) & 0xFF);
        }
        $padding = str_repeat("\x00", $rowStride - ($width * 3));
        $rowBytes = $rowTemplate.$padding;

        return $this->createTempFile($fileHeader.$dibHeader.str_repeat($rowBytes, $height), 'bmp');
    }

    private function createTinyPngBytes(): string
    {
        $img = imagecreatetruecolor(16, 16);
        self::assertInstanceOf(\GdImage::class, $img);
        $color = imagecolorallocate($img, 15, 118, 110);
        self::assertIsInt($color);
        imagefilledrectangle($img, 0, 0, 16, 16, $color);

        ob_start();
        imagepng($img);
        $bytes = ob_get_clean();
        self::assertIsString($bytes);

        return $bytes;
    }
}
