<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Storage\AvatarStorageService;
use App\SharedKernel\Domain\UserId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class AccountAvatarController extends AbstractController
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly AvatarStorageService $avatarStorage,
        private readonly RegionalLeadScopeLookupInterface $regionalLeadScopeLookup,
    ) {
    }

    #[Route('/account/avatar/{userId}', name: 'app_account_avatar', methods: ['GET'])]
    public function show(string $userId): Response
    {
        $actor = $this->getUser();
        if (!$actor instanceof UserEntity) {
            throw new AccessDeniedHttpException('Anmeldung erforderlich.');
        }

        try {
            $parsedUserId = UserId::fromString($userId);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Profilbild wurde nicht gefunden.', previous: $e);
        }

        $targetUser = $this->userRepository->findById($parsedUserId);
        if ($targetUser === null) {
            throw new NotFoundHttpException('Profilbild wurde nicht gefunden.');
        }

        if (!$this->canViewAvatar($actor, $targetUser)) {
            throw new AccessDeniedHttpException('Keine Berechtigung fuer dieses Profilbild.');
        }

        if (!$targetUser->hasAvatar()) {
            throw new NotFoundHttpException('Profilbild wurde nicht gefunden.');
        }

        $resolved = $this->avatarStorage->resolvePath($targetUser->getAvatarFilename());
        if ($resolved === null) {
            throw new NotFoundHttpException('Profilbild wurde nicht gefunden.');
        }

        $response = new BinaryFileResponse($resolved['path']);
        $response->headers->set('Content-Type', $resolved['mimeType']);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, max-age=3600');

        return $response;
    }

    private function canViewAvatar(UserEntity $actor, UserEntity $targetUser): bool
    {
        if ($actor->getId()->equals($targetUser->getId()) || $actor->isSystemAdmin()) {
            return true;
        }

        if (
            $actor->getFacilityId() !== null
            && $targetUser->getFacilityId() !== null
            && $actor->getFacilityId()->equals($targetUser->getFacilityId())
        ) {
            return true;
        }

        if ($actor->carrierId() !== null && $targetUser->getFacilityId() !== null) {
            $targetFacility = $this->facilityDirectory->findSummaryById($targetUser->getFacilityId());
            if ($targetFacility?->carrierId !== null && $actor->carrierId()->equals($targetFacility->carrierId)) {
                if ($actor->highestRole() === UserRole::RegionalLead) {
                    return $this->regionalLeadScopeLookup->isFacilityAssigned(
                        $actor->getActorUserId(),
                        $targetUser->getFacilityId(),
                    );
                }

                return true;
            }
        }

        return false;
    }
}
