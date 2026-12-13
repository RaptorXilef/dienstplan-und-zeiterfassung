<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Security\Permission;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AuditLogController extends AbstractController
{
    public function __construct(
        private readonly SecurityAuditLogRepositoryInterface $auditLogRepository,
    ) {
    }

    #[Route('/admin/audit-log', name: 'app_admin_audit_log_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::SystemViewAuditLog->value);

        $actionFilter = trim($request->query->getString('action'));
        $entries = $this->auditLogRepository->findLatest(200, $actionFilter !== '' ? $actionFilter : null);

        $actionLabels = [];
        foreach (SecurityAuditAction::cases() as $action) {
            $actionLabels[$action->value] = $action->label();
        }

        return $this->render('identity/audit_log.html.twig', [
            'entries' => $entries,
            'actionFilter' => $actionFilter,
            'actions' => SecurityAuditAction::cases(),
            'actionLabels' => $actionLabels,
        ]);
    }
}
