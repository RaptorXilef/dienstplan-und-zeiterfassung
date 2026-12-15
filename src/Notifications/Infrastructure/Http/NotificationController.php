<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Http;

use App\Contracts\Security\CurrentActorProviderInterface;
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
    ) {
    }

    #[Route('', name: 'app_notifications_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $actor = $this->currentActorProvider->requireCurrentActor();
        $filterParam = $request->query->getString('filter', 'unread');
        $filter = $filterParam === 'all' ? 'all' : 'unread';
        $onlyUnread = $filter === 'unread';

        $notifications = $this->notificationCenterService->listForActor($actor, $onlyUnread);
        $unreadCount = $this->notificationCenterService->countUnreadForActor($actor);

        return $this->render('notifications/index.html.twig', [
            'filter' => $filter,
            'notifications' => $notifications,
            'unreadCount' => $unreadCount,
        ]);
    }

    #[Route('/{id}/read', name: 'app_notifications_mark_read', methods: ['POST'])]
    public function markRead(string $id, Request $request): RedirectResponse
    {
        $actor = $this->currentActorProvider->requireCurrentActor();
        $filter = $request->request->getString('filter', 'unread') === 'all' ? 'all' : 'unread';

        if (!$this->isCsrfTokenValid('notification_read_'.$id, $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheitstoken. Bitte erneut versuchen.');

            return $this->redirectToRoute('app_notifications_index', ['filter' => $filter]);
        }

        $this->notificationCenterService->markReadForActor($actor, $id);
        $this->addFlash('success', 'Benachrichtigung als gelesen markiert.');

        return $this->redirectToRoute('app_notifications_index', ['filter' => $filter]);
    }

    #[Route('/read-all', name: 'app_notifications_mark_all_read', methods: ['POST'])]
    public function markAllRead(Request $request): RedirectResponse
    {
        $actor = $this->currentActorProvider->requireCurrentActor();
        $filter = $request->request->getString('filter', 'unread') === 'all' ? 'all' : 'unread';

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
}
