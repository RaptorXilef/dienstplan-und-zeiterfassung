<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\LegalSettingsRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class LegalController extends AbstractController
{
    public function __construct(
        private readonly LegalSettingsRepositoryInterface $settingsRepository,
    ) {
    }

    #[Route('/impressum', name: 'app_legal_impressum', methods: ['GET'])]
    public function impressum(Request $request): Response
    {
        return $this->render('legal/impressum.html.twig', [
            'settings' => $this->settingsRepository->get(),
            'kioskFacilityId' => $this->resolveKioskFacilityId($request),
            'canEditLegal' => $this->isGranted(UserRole::SuperAdmin->value),
        ]);
    }

    #[Route('/datenschutz', name: 'app_legal_datenschutz', methods: ['GET'])]
    public function datenschutz(Request $request): Response
    {
        return $this->render('legal/datenschutz.html.twig', [
            'settings' => $this->settingsRepository->get(),
            'kioskFacilityId' => $this->resolveKioskFacilityId($request),
            'canEditLegal' => $this->isGranted(UserRole::SuperAdmin->value),
        ]);
    }

    private function resolveKioskFacilityId(Request $request): ?string
    {
        if (!$request->hasSession()) {
            return null;
        }

        $raw = $request->getSession()->get(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);

        return is_string($raw) && $raw !== '' ? $raw : null;
    }
}
