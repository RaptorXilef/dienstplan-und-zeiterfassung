<?php

declare(strict_types=1);

namespace App\Support\Infrastructure\Http;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Support\Application\Port\SupportTicketFilter;
use App\Support\Application\SupportTicketNotFoundException;
use App\Support\Application\SupportTicketService;
use App\Support\Application\SupportTicketValidationException;
use App\Support\Domain\SupportTicketStatus;
use App\Support\Domain\SupportTicketUrgency;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/admin/support')]
final class AdminSupportController extends AbstractController
{
    public function __construct(
        private readonly SupportTicketService $ticketService,
        private readonly CurrentActorProviderInterface $currentActorProvider,
    ) {
    }

    #[Route('', name: 'app_admin_support_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $actor = $this->requireSystemAdmin();

        $rawStatus = trim($request->query->getString('status', 'active'));
        $allowedStatuses = ['active', 'open', 'in_progress', 'resolved', 'all'];
        $statusFilter = in_array($rawStatus, $allowedStatuses, true) ? $rawStatus : 'active';

        $rawUrgency = trim($request->query->getString('urgency', 'all'));
        $urgencyFilter = $rawUrgency === 'all' || $rawUrgency === ''
            ? null
            : SupportTicketUrgency::tryFrom($rawUrgency);

        $rawAssignee = trim($request->query->getString('assignee', 'all'));
        $assigneeFilter = $rawAssignee === '' ? 'all' : $rawAssignee;

        $rawTags = $request->query->all('tags');
        $selectedTagIds = [];
        foreach ($rawTags as $tagId) {
            if (is_string($tagId) && trim($tagId) !== '') {
                $selectedTagIds[] = trim($tagId);
            }
        }
        $selectedTagIds = array_values(array_unique($selectedTagIds));

        $search = trim($request->query->getString('q', ''));
        $searchValue = $search === '' ? null : $search;

        $filter = new SupportTicketFilter(
            status: $statusFilter,
            urgency: $urgencyFilter,
            assignee: $assigneeFilter,
            tagIds: $selectedTagIds,
            search: $searchValue,
            currentAdminUserId: $actor->getActorUserId(),
        );

        $data = $this->ticketService->buildAdminIndexData($filter);

        return $this->render('support/admin_index.html.twig', [
            'actor' => $actor,
            'tickets' => $data['tickets'],
            'statusCounts' => $data['statusCounts'],
            'tagsByTicketId' => $data['tagsByTicketId'],
            'allTags' => $data['allTags'],
            'tagCounts' => $data['tagCounts'],
            'activeAdmins' => $data['activeAdmins'],
            'adminNames' => $data['adminNames'],
            'messageSummariesByTicketId' => $data['messageSummariesByTicketId'],
            'urgencies' => SupportTicketUrgency::orderedCases(),
            'filterStatus' => $statusFilter,
            'filterUrgency' => $urgencyFilter->value ?? 'all',
            'filterAssignee' => $assigneeFilter,
            'filterTagIds' => $selectedTagIds,
            'filterSearch' => $search,
            'deletedReporterLabel' => SupportTicketService::DELETED_REPORTER_LABEL,
            'formerAdminLabel' => SupportTicketService::FORMER_ADMIN_LABEL,
        ]);
    }

    #[Route('/{id}', name: 'app_admin_support_show', methods: ['GET'])]
    public function show(string $id): Response
    {
        $actor = $this->requireSystemAdmin();

        try {
            $data = $this->ticketService->buildAdminDetailData($id);
        } catch (SupportTicketNotFoundException $e) {
            throw new NotFoundHttpException('Support-Ticket wurde nicht gefunden.', previous: $e);
        }

        return $this->render('support/admin_detail.html.twig', [
            'actor' => $actor,
            'ticket' => $data['ticket'],
            'selectedTagIds' => $data['selectedTagIds'],
            'ticketTags' => $data['ticketTags'],
            'allTags' => $data['allTags'],
            'activeAdmins' => $data['activeAdmins'],
            'adminNames' => $data['adminNames'],
            'messages' => $data['messages'],
            'statuses' => SupportTicketStatus::orderedCases(),
            'urgencies' => SupportTicketUrgency::orderedCases(),
            'deletedReporterLabel' => SupportTicketService::DELETED_REPORTER_LABEL,
            'formerAdminLabel' => SupportTicketService::FORMER_ADMIN_LABEL,
        ]);
    }

    #[Route('/{id}', name: 'app_admin_support_update', methods: ['POST'])]
    public function update(string $id, Request $request): Response
    {
        $actor = $this->requireSystemAdmin();

        if (!$this->isCsrfTokenValid('admin_support_update_'.$id, $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheitstoken. Bitte versuchen Sie es erneut.');

            return $this->redirectToRoute('app_admin_support_show', ['id' => $id]);
        }

        $rawTagIds = $request->request->all('tag_ids');
        $selectedTagIds = [];
        foreach ($rawTagIds as $tagId) {
            if (is_string($tagId) && trim($tagId) !== '') {
                $selectedTagIds[] = trim($tagId);
            }
        }

        try {
            $ticket = $this->ticketService->updateTicketByAdmin(
                adminActor: $actor,
                ticketId: $id,
                rawStatus: $request->request->getString('status', SupportTicketStatus::Open->value),
                rawUrgency: $request->request->getString('urgency', SupportTicketUrgency::Normal->value),
                rawAssignedAdminUserId: $request->request->getString('assigned_admin_user_id', ''),
                selectedTagIds: array_values(array_unique($selectedTagIds)),
                rawNewTags: $request->request->getString('new_tags', ''),
                internalNote: $request->request->getString('internal_note', ''),
                reporterReply: $request->request->has('reporter_reply')
                    ? $request->request->getString('reporter_reply')
                    : null,
            );

            $this->addFlash(
                'success',
                sprintf(
                    'Support-Ticket %s wurde aktualisiert (%s).',
                    $ticket->getTicketNumber(),
                    $ticket->getStatus()->label(),
                ),
            );
        } catch (SupportTicketNotFoundException $e) {
            throw new NotFoundHttpException('Support-Ticket wurde nicht gefunden.', previous: $e);
        } catch (SupportTicketValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_support_show', ['id' => $id]);
    }

    #[Route('/{id}/messages', name: 'app_admin_support_message_create', methods: ['POST'])]
    public function createMessage(string $id, Request $request): Response
    {
        $actor = $this->requireSystemAdmin();

        if (!$this->isCsrfTokenValid('admin_support_message_'.$id, $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheitstoken. Bitte versuchen Sie es erneut.');

            return $this->redirectToRoute('app_admin_support_show', ['id' => $id, '_fragment' => 'messages']);
        }

        try {
            $this->ticketService->postAdminMessage(
                adminActor: $actor,
                ticketId: $id,
                rawBody: $request->request->getString('body', ''),
            );
            $this->addFlash('success', 'Rueckfrage / Antwort wurde an die meldende Person gesendet.');
        } catch (SupportTicketNotFoundException $e) {
            throw new NotFoundHttpException('Support-Ticket wurde nicht gefunden.', previous: $e);
        } catch (SupportTicketValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_support_show', ['id' => $id, '_fragment' => 'messages']);
    }

    #[Route('/tags/{id}/rename', name: 'app_admin_support_tag_rename', methods: ['POST'])]
    public function renameTag(string $id, Request $request): Response
    {
        $actor = $this->requireSystemAdmin();

        if (!$this->isCsrfTokenValid('admin_support_tag_rename_'.$id, $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheitstoken.');

            return $this->redirectToRoute('app_admin_support_index');
        }

        try {
            $tag = $this->ticketService->renameTag($actor, $id, $request->request->getString('name', ''));
            $this->addFlash('success', sprintf('Tag wurde in "%s" umbenannt.', $tag->getName()));
        } catch (SupportTicketNotFoundException $e) {
            throw new NotFoundHttpException('Tag wurde nicht gefunden.', previous: $e);
        } catch (SupportTicketValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_support_index');
    }

    #[Route('/tags/{id}/delete', name: 'app_admin_support_tag_delete', methods: ['POST'])]
    public function deleteTag(string $id, Request $request): Response
    {
        $actor = $this->requireSystemAdmin();

        if (!$this->isCsrfTokenValid('admin_support_tag_delete_'.$id, $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheitstoken.');

            return $this->redirectToRoute('app_admin_support_index');
        }

        try {
            $this->ticketService->deleteTag($actor, $id);
            $this->addFlash('success', 'Tag wurde dauerhaft geloescht.');
        } catch (SupportTicketNotFoundException $e) {
            throw new NotFoundHttpException('Tag wurde nicht gefunden.', previous: $e);
        }

        return $this->redirectToRoute('app_admin_support_index');
    }

    private function requireSystemAdmin(): AuthenticatedActorInterface
    {
        $actor = $this->currentActorProvider->requireCurrentActor();
        if (!$actor->isSystemAdmin()) {
            throw $this->createAccessDeniedException('Nur System-Administratoren haben Zugriff auf das Support-Ticketsystem.');
        }

        return $actor;
    }
}
