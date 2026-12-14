<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Http;

use App\Contracts\Facility\FacilityTypeDirectoryInterface;
use App\Contracts\Security\Permission;
use App\Facility\Application\ManageFacilityTypes\CreateFacilityTypeCommand;
use App\Facility\Application\ManageFacilityTypes\CreateFacilityTypeHandler;
use App\Facility\Application\ManageFacilityTypes\DeleteFacilityTypeCommand;
use App\Facility\Application\ManageFacilityTypes\DeleteFacilityTypeHandler;
use App\Facility\Application\ManageFacilityTypes\FacilityTypeNotFoundException;
use App\Facility\Application\ManageFacilityTypes\SetDefaultFacilityTypeCommand;
use App\Facility\Application\ManageFacilityTypes\SetDefaultFacilityTypeHandler;
use App\Facility\Application\ManageFacilityTypes\UpdateFacilityTypeCommand;
use App\Facility\Application\ManageFacilityTypes\UpdateFacilityTypeHandler;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class FacilityTypeController extends AbstractController
{
    public function __construct(
        private readonly FacilityTypeDirectoryInterface $facilityTypeDirectory,
        private readonly CreateFacilityTypeHandler $createHandler,
        private readonly UpdateFacilityTypeHandler $updateHandler,
        private readonly SetDefaultFacilityTypeHandler $setDefaultHandler,
        private readonly DeleteFacilityTypeHandler $deleteHandler,
    ) {
    }

    #[Route('/admin/facility-types', name: 'app_admin_facility_types_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted(Permission::CarrierManage->value);

        $facilityTypes = $this->facilityTypeDirectory->listAll();
        $defaultType = $this->facilityTypeDirectory->getDefault();

        return $this->render('facility/types.html.twig', [
            'facilityTypes' => $facilityTypes,
            'defaultType' => $defaultType,
        ]);
    }

    #[Route('/admin/facility-types/create', name: 'app_admin_facility_types_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::CarrierManage->value);
        $this->assertValidCsrfToken('facility_type_create', $request->request->getString('_token'));

        $rawCode = trim($request->request->getString('code'));
        $rawSortOrder = trim($request->request->getString('sort_order'));
        $sortOrder = $rawSortOrder !== '' ? (int) $rawSortOrder : 0;

        try {
            $created = $this->createHandler->handle(new CreateFacilityTypeCommand(
                name: $request->request->getString('name'),
                code: $rawCode !== '' ? $rawCode : null,
                sortOrder: $sortOrder,
            ));

            $this->addFlash('success', sprintf('Einrichtungstyp "%s" (%s) wurde angelegt.', $created->getName(), $created->getCode()));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_facility_types_index');
    }

    #[Route('/admin/facility-types/{id}/update', name: 'app_admin_facility_types_update', methods: ['POST'])]
    public function update(string $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::CarrierManage->value);
        $this->assertValidCsrfToken('facility_type_update_'.$id, $request->request->getString('_token'));

        try {
            $updated = $this->updateHandler->handle(new UpdateFacilityTypeCommand(
                facilityTypeId: $id,
                name: $request->request->getString('name'),
                sortOrder: $request->request->getInt('sort_order', 0),
            ));

            $this->addFlash('success', sprintf('Einrichtungstyp "%s" wurde aktualisiert.', $updated->getName()));
        } catch (FacilityTypeNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_facility_types_index');
    }

    #[Route('/admin/facility-types/{id}/set-default', name: 'app_admin_facility_types_set_default', methods: ['POST'])]
    public function setDefault(string $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::CarrierManage->value);
        $this->assertValidCsrfToken('facility_type_default_'.$id, $request->request->getString('_token'));

        try {
            $updated = $this->setDefaultHandler->handle(new SetDefaultFacilityTypeCommand($id));
            $this->addFlash('success', sprintf('"%s" ist jetzt der aktive Standard-/Fallback-Typ.', $updated->getName()));
        } catch (FacilityTypeNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->redirectToRoute('app_admin_facility_types_index');
    }

    #[Route('/admin/facility-types/{id}/delete', name: 'app_admin_facility_types_delete', methods: ['POST'])]
    public function delete(string $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::CarrierManage->value);
        $this->assertValidCsrfToken('facility_type_delete_'.$id, $request->request->getString('_token'));

        try {
            $result = $this->deleteHandler->handle(new DeleteFacilityTypeCommand($id));
            if ($result['reassignedCount'] > 0) {
                $this->addFlash('success', sprintf(
                    'Einrichtungstyp "%s" wurde geloescht. %d betroffene Einrichtung(en) wurden automatisch auf den Fallback-Typ "%s" umgestellt.',
                    $result['deletedName'],
                    $result['reassignedCount'],
                    $result['fallbackName'],
                ));
            } else {
                $this->addFlash('success', sprintf('Einrichtungstyp "%s" wurde geloescht.', $result['deletedName']));
            }
        } catch (FacilityTypeNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (\DomainException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_facility_types_index');
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
