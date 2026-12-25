<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Http;

use App\Contracts\Facility\OrganizationTerminology;
use App\Contracts\Facility\TerminologyCatalogInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\UserRole;
use App\Facility\Application\ManageTerminology\ManageTerminologyCatalogHandler;
use App\Facility\Application\ManageTerminology\TerminologyItemNotFoundException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class TerminologyAdminController extends AbstractController
{
    public function __construct(
        private readonly TerminologyCatalogInterface $catalog,
        private readonly ManageTerminologyCatalogHandler $handler,
        private readonly CurrentActorProviderInterface $actorProvider,
    ) {
    }

    #[Route('/admin/terminology', name: 'app_admin_terminology_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted(UserRole::SuperAdmin->value);

        return $this->render('facility/terminology_admin.html.twig', [
            'presets' => $this->catalog->listPresets(),
            'termsByLevel' => $this->catalog->listTermsByLevel(),
            'levelLabels' => [
                OrganizationTerminology::LEVEL_ORG => OrganizationTerminology::levelLabel(OrganizationTerminology::LEVEL_ORG),
                OrganizationTerminology::LEVEL_REGION => OrganizationTerminology::levelLabel(OrganizationTerminology::LEVEL_REGION),
                OrganizationTerminology::LEVEL_UNIT => OrganizationTerminology::levelLabel(OrganizationTerminology::LEVEL_UNIT),
            ],
            'defaultTerminology' => OrganizationTerminology::default(),
        ]);
    }

    #[Route('/admin/terminology/presets/create', name: 'app_admin_terminology_preset_create', methods: ['POST'])]
    public function createPreset(Request $request): Response
    {
        $this->denyAccessUnlessGranted(UserRole::SuperAdmin->value);
        $this->assertValidCsrfToken('terminology_preset_create', $request->request->getString('_token'));

        $rawCode = trim($request->request->getString('code'));
        $rawSortOrder = trim($request->request->getString('sort_order'));
        $sortOrder = $rawSortOrder !== '' ? (int) $rawSortOrder : 50;

        try {
            $created = $this->handler->createPreset(
                label: $request->request->getString('label'),
                rawCode: $rawCode !== '' ? $rawCode : null,
                orgSingular: $request->request->getString('org_singular'),
                orgPlural: $request->request->getString('org_plural'),
                regionSingular: $request->request->getString('region_singular'),
                regionPlural: $request->request->getString('region_plural'),
                unitSingular: $request->request->getString('unit_singular'),
                unitPlural: $request->request->getString('unit_plural'),
                sortOrder: $sortOrder,
                actor: $this->actorProvider->requireCurrentActor(),
            );

            $this->addFlash('success', sprintf('Vorlage "%s" wurde angelegt.', $created->getLabel()));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_terminology_index');
    }

    #[Route('/admin/terminology/presets/{id}/update', name: 'app_admin_terminology_preset_update', methods: ['POST'])]
    public function updatePreset(string $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(UserRole::SuperAdmin->value);
        $this->assertValidCsrfToken('terminology_preset_update_'.$id, $request->request->getString('_token'));

        try {
            $updated = $this->handler->updatePreset(
                id: $id,
                label: $request->request->getString('label'),
                orgSingular: $request->request->getString('org_singular'),
                orgPlural: $request->request->getString('org_plural'),
                regionSingular: $request->request->getString('region_singular'),
                regionPlural: $request->request->getString('region_plural'),
                unitSingular: $request->request->getString('unit_singular'),
                unitPlural: $request->request->getString('unit_plural'),
                sortOrder: $request->request->getInt('sort_order', 0),
                actor: $this->actorProvider->requireCurrentActor(),
            );

            $this->addFlash('success', sprintf('Vorlage "%s" wurde aktualisiert.', $updated->getLabel()));
        } catch (TerminologyItemNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_terminology_index');
    }

    #[Route('/admin/terminology/presets/{id}/delete', name: 'app_admin_terminology_preset_delete', methods: ['POST'])]
    public function deletePreset(string $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(UserRole::SuperAdmin->value);
        $this->assertValidCsrfToken('terminology_preset_delete_'.$id, $request->request->getString('_token'));

        try {
            $deleted = $this->handler->deletePreset($id, $this->actorProvider->requireCurrentActor());
            $this->addFlash('success', sprintf('Vorlage "%s" wurde geloescht.', $deleted->getLabel()));
        } catch (TerminologyItemNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (\DomainException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_terminology_index');
    }

    #[Route('/admin/terminology/terms/create', name: 'app_admin_terminology_term_create', methods: ['POST'])]
    public function createTerm(Request $request): Response
    {
        $this->denyAccessUnlessGranted(UserRole::SuperAdmin->value);
        $this->assertValidCsrfToken('terminology_term_create', $request->request->getString('_token'));

        $rawSortOrder = trim($request->request->getString('sort_order'));
        $sortOrder = $rawSortOrder !== '' ? (int) $rawSortOrder : 100;

        try {
            $created = $this->handler->createTerm(
                level: $request->request->getInt('level', 3),
                singular: $request->request->getString('singular'),
                plural: $request->request->getString('plural'),
                sortOrder: $sortOrder,
                actor: $this->actorProvider->requireCurrentActor(),
            );

            $this->addFlash('success', sprintf('Begriff "%s / %s" wurde zum Katalog hinzugefuegt.', $created->getSingular(), $created->getPlural()));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_terminology_index');
    }

    #[Route('/admin/terminology/terms/{id}/update', name: 'app_admin_terminology_term_update', methods: ['POST'])]
    public function updateTerm(string $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(UserRole::SuperAdmin->value);
        $this->assertValidCsrfToken('terminology_term_update_'.$id, $request->request->getString('_token'));

        try {
            $updated = $this->handler->updateTerm(
                id: $id,
                singular: $request->request->getString('singular'),
                plural: $request->request->getString('plural'),
                sortOrder: $request->request->getInt('sort_order', 0),
                actor: $this->actorProvider->requireCurrentActor(),
            );

            $this->addFlash('success', sprintf('Begriff "%s / %s" wurde aktualisiert.', $updated->getSingular(), $updated->getPlural()));
        } catch (TerminologyItemNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_terminology_index');
    }

    #[Route('/admin/terminology/terms/{id}/delete', name: 'app_admin_terminology_term_delete', methods: ['POST'])]
    public function deleteTerm(string $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(UserRole::SuperAdmin->value);
        $this->assertValidCsrfToken('terminology_term_delete_'.$id, $request->request->getString('_token'));

        try {
            $deleted = $this->handler->deleteTerm($id, $this->actorProvider->requireCurrentActor());
            $this->addFlash('success', sprintf('Begriff "%s" wurde geloescht.', $deleted->getSingular()));
        } catch (TerminologyItemNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (\DomainException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_terminology_index');
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
