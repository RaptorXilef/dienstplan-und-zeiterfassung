<?php

declare(strict_types=1);

namespace App\Support\Infrastructure\Http;

use App\Contracts\Security\CurrentActorProviderInterface;
use App\Support\Application\SupportTicketService;
use App\Support\Application\SupportTicketValidationException;
use App\Support\Domain\SupportContextRouteSanitizer;
use App\Support\Domain\SupportTicketCategory;
use App\Support\Domain\SupportTicketUrgency;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/support')]
final class SupportController extends AbstractController
{
    public function __construct(
        private readonly SupportTicketService $ticketService,
        private readonly CurrentActorProviderInterface $currentActorProvider,
    ) {
    }

    #[Route('', name: 'app_support_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $actor = $this->currentActorProvider->requireCurrentActor();
        $prefilledRoute = SupportContextRouteSanitizer::sanitize($request->query->getString('from', ''));
        if ($prefilledRoute === '/support') {
            $prefilledRoute = null;
        }

        return $this->render('support/index.html.twig', [
            'actor' => $actor,
            'contextScopeLabel' => $this->ticketService->resolveContextPreview($actor),
            'categories' => SupportTicketCategory::orderedCases(),
            'urgencies' => SupportTicketUrgency::orderedCases(),
            'defaultUrgency' => SupportTicketUrgency::Normal->value,
            'prefilledContextRoute' => $prefilledRoute,
            'myTickets' => $this->ticketService->listForReporter($actor),
        ]);
    }

    #[Route('', name: 'app_support_submit', methods: ['POST'])]
    public function submit(Request $request): Response
    {
        $actor = $this->currentActorProvider->requireCurrentActor();

        if (!$this->isCsrfTokenValid('support_ticket_submit', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheitstoken. Bitte versuchen Sie es erneut.');

            return $this->redirectToRoute('app_support_index');
        }

        try {
            $ticket = $this->ticketService->submitTicket(
                actor: $actor,
                rawCategory: $request->request->getString('category', SupportTicketCategory::Bug->value),
                rawUrgency: $request->request->getString('urgency', SupportTicketUrgency::Normal->value),
                rawSubject: $request->request->getString('subject', ''),
                rawDescription: $request->request->getString('description', ''),
                rawContextRoute: $request->request->getString('context_route', ''),
            );

            $this->addFlash(
                'success',
                sprintf(
                    'Ihre Meldung %s wurde erfolgreich an die Administration uebermittelt.',
                    $ticket->getTicketNumber(),
                ),
            );
        } catch (SupportTicketValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_support_index');
    }
}
