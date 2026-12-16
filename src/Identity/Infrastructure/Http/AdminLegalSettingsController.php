<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Application\LegalSettings\UpdateLegalSettingsCommand;
use App\Identity\Application\LegalSettings\UpdateLegalSettingsHandler;
use App\Identity\Application\Port\LegalSettingsRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class AdminLegalSettingsController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly LegalSettingsRepositoryInterface $settingsRepository,
        private readonly UpdateLegalSettingsHandler $updateHandler,
    ) {
    }

    #[Route('/admin/legal', name: 'app_admin_legal_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted(UserRole::SuperAdmin->value);

        return $this->render('identity/legal_settings.html.twig', [
            'settings' => $this->settingsRepository->get(),
        ]);
    }

    #[Route('/admin/legal', name: 'app_admin_legal_update', methods: ['POST'])]
    public function update(Request $request): Response
    {
        $this->denyAccessUnlessGranted(UserRole::SuperAdmin->value);

        if (!$this->isCsrfTokenValid('admin_legal_settings_update', $request->request->getString('_token'))) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }

        try {
            $this->updateHandler->handle(new UpdateLegalSettingsCommand(
                actor: $this->actorProvider->requireCurrentActor(),
                organizationName: $request->request->getString('organization_name'),
                streetAddress: $request->request->getString('street_address'),
                postalCodeCity: $request->request->getString('postal_code_city'),
                country: $request->request->getString('country'),
                authorizedRepresentative: $request->request->getString('authorized_representative'),
                contactEmail: $request->request->getString('contact_email'),
                contactPhone: $request->request->getString('contact_phone'),
                registryInfo: $request->request->getString('registry_info'),
                dataProtectionOfficerContact: $request->request->getString('data_protection_officer_contact'),
                hostingProviderName: $request->request->getString('hosting_provider_name'),
                hostingProviderDetails: $request->request->getString('hosting_provider_details'),
                retentionWorkTimeNote: $request->request->getString('retention_work_time_note'),
                additionalImpressumNote: $request->request->getString('additional_impressum_note'),
                additionalPrivacyNote: $request->request->getString('additional_privacy_note'),
            ));

            $this->addFlash('success', 'Rechtliche Angaben fuer Impressum und Datenschutzerklaerung wurden gespeichert.');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_legal_index');
    }
}
