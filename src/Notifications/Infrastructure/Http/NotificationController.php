<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Http;

use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Support\AssignedSupportTicketLookupInterface;
use App\Notifications\Application\NotificationCenterService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/notifications')]
final class NotificationController extends AbstractController
{
    public function __construct(
        private readonly NotificationCenterService $notificationCenterService,
        private readonly CurrentActorProviderInterface $currentActorProvider,
        private readonly ?AssignedSupportTicketLookupInterface $assignedSupportTicketLookup = null,
    ) {
    }

    #[Route('', name: 'app_notifications_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $actor = $this->currentActorProvider->requireCurrentActor();
        $filterParam = $request->query->getString('filter', 'all');
        $filter = $filterParam === 'unread' ? 'unread' : 'all';
        $onlyUnread = $filter === 'unread';

        $notifications = $this->notificationCenterService->listForActor($actor, $onlyUnread, 200);
        $unreadCount = $this->notificationCenterService->countUnreadForActor($actor);
        $readCount = $this->notificationCenterService->countReadForActor($actor);
        $isSystemAdmin = $actor->isSystemAdmin();
        $assignedSupportTickets = $isSystemAdmin && $this->assignedSupportTicketLookup !== null
            ? $this->assignedSupportTicketLookup->findActiveAssignedToAdmin($actor->getActorUserId())
            : [];

        return $this->render('notifications/index.html.twig', [
            'filter' => $filter,
            'notifications' => $notifications,
            'unreadCount' => $unreadCount,
            'readCount' => $readCount,
            'totalCount' => $unreadCount + $readCount,
            'isSystemAdmin' => $isSystemAdmin,
            'assignedSupportTickets' => $assignedSupportTickets,
        ]);
    }

    #[Route('/read-all', name: 'app_notifications_mark_all_read', methods: ['POST'])]
    public function markAllRead(Request $request): RedirectResponse
    {
        $actor = $this->currentActorProvider->requireCurrentActor();
        $filter = $request->request->getString('filter', 'all') === 'unread' ? 'unread' : 'all';

        if (!$this->isCsrfTokenValid('notification_read_all', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheitstoken. Bitte erneut versuchen.');

            return $this->redirectToRoute('app_notifications_index', ['filter' => $filter]);
        }

        $count = $this->notificationCenterService->markAllReadForActor($actor);
        if ($count > 0) {
            $this->addFlash('success', sprintf('%d Benachrichtigung(en) als gelesen markiert.', $count));
        } else {
            $this->addFlash('info', 'Es gibt keine ungelesenen Benachrichtigungen.');
        }

        return $this->redirectToRoute('app_notifications_index', ['filter' => $filter]);
    }

    #[Route('/delete-selected', name: 'app_notifications_delete_selected', methods: ['POST'])]
    public function deleteSelected(Request $request): RedirectResponse
    {
        $actor = $this->currentActorProvider->requireCurrentActor();
        $filter = $request->request->getString('filter', 'all') === 'unread' ? 'unread' : 'all';

        if (!$this->isCsrfTokenValid('notification_delete_selected', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheitstoken. Bitte erneut versuchen.');

            return $this->redirectToRoute('app_notifications_index', ['filter' => $filter]);
        }

        $rawIds = $request->request->all('ids');
        $ids = [];
        foreach ($rawIds as $value) {
            if (is_string($value) && trim($value) !== '') {
                $ids[] = trim($value);
            }
        }

        $deleted = $this->notificationCenterService->deleteManyForActor($actor, $ids);
        if ($deleted > 0) {
            $this->addFlash('success', sprintf('%d ausgewaehlte Benachrichtigung(en) geloescht.', $deleted));
        } else {
            $this->addFlash('info', 'Es wurden keine Benachrichtigungen ausgewaehlt oder geloescht.');
        }

        return $this->redirectToRoute('app_notifications_index', ['filter' => $filter]);
    }

    #[Route('/delete-read', name: 'app_notifications_delete_read', methods: ['POST'])]
    public function deleteRead(Request $request): RedirectResponse
    {
        $actor = $this->currentActorProvider->requireCurrentActor();
        $filter = $request->request->getString('filter', 'all') === 'unread' ? 'unread' : 'all';

        if (!$this->isCsrfTokenValid('notification_delete_read', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheitstoken. Bitte erneut versuchen.');

            return $this->redirectToRoute('app_notifications_index', ['filter' => $filter]);
        }

        $deleted = $this->notificationCenterService->deleteAllReadForActor($actor);
        if ($deleted > 0) {
            $this->addFlash('success', sprintf('%d gelesene Benachrichtigung(en) geloescht.', $deleted));
        } else {
            $this->addFlash('info', 'Es gibt keine gelesenen Benachrichtigungen zum Loeschen.');
        }

        return $this->redirectToRoute('app_notifications_index', ['filter' => $filter]);
    }

    #[Route('/{id}/read', name: 'app_notifications_mark_read', methods: ['POST'])]
    public function markRead(string $id, Request $request): RedirectResponse
    {
        $actor = $this->currentActorProvider->requireCurrentActor();
        $filter = $request->request->getString('filter', 'all') === 'unread' ? 'unread' : 'all';

        if (!$this->isCsrfTokenValid('notification_read_'.$id, $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheitstoken. Bitte erneut versuchen.');

            return $this->redirectToRoute('app_notifications_index', ['filter' => $filter]);
        }

        $this->notificationCenterService->markReadForActor($actor, $id);
        $this->addFlash('success', 'Benachrichtigung als gelesen markiert.');

        return $this->redirectToRoute('app_notifications_index', ['filter' => $filter]);
    }

    #[Route('/{id}/delete', name: 'app_notifications_delete', methods: ['POST'])]
    public function delete(string $id, Request $request): RedirectResponse
    {
        $actor = $this->currentActorProvider->requireCurrentActor();
        $filter = $request->request->getString('filter', 'all') === 'unread' ? 'unread' : 'all';

        if (!$this->isCsrfTokenValid('notification_delete_'.$id, $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheitstoken. Bitte erneut versuchen.');

            return $this->redirectToRoute('app_notifications_index', ['filter' => $filter]);
        }

        $this->notificationCenterService->deleteOneForActor($actor, $id);
        $this->addFlash('success', 'Benachrichtigung geloescht.');

        return $this->redirectToRoute('app_notifications_index', ['filter' => $filter]);
    }
}
