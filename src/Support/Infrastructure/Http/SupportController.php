<?php

declare(strict_types=1);

namespace App\Support\Infrastructure\Http;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Support\Application\SupportTicketAccessDeniedException;
use App\Support\Application\SupportTicketNotFoundException;
use App\Support\Application\SupportTicketService;
use App\Support\Application\SupportTicketValidationException;
use App\Support\Domain\SupportContextRouteSanitizer;
use App\Support\Domain\SupportTicketCategory;
use App\Support\Domain\SupportTicketUrgency;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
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
        $activeFilter = $this->normalizeFilter($request->query->getString('filter', 'active'));
        $prefilledRoute = $this->resolveInitialContextRoute($request);

        return $this->renderSupportIndex(
            actor: $actor,
            activeFilter: $activeFilter,
            prefilledContextRoute: $prefilledRoute,
            formValues: [
                'category' => SupportTicketCategory::Bug->value,
                'urgency' => SupportTicketUrgency::Normal->value,
                'subject' => '',
                'description' => '',
                'context_route' => $prefilledRoute ?? '',
            ],
            statusCode: Response::HTTP_OK,
        );
    }

    #[Route('', name: 'app_support_submit', methods: ['POST'])]
    public function submit(Request $request): Response
    {
        $actor = $this->currentActorProvider->requireCurrentActor();
        $activeFilter = $this->normalizeFilter($request->request->getString('filter', 'active'));
        $preservedFrom = SupportContextRouteSanitizer::sanitize($request->request->getString('from', ''));

        if (!$this->isCsrfTokenValid('support_ticket_submit', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheitstoken. Bitte versuchen Sie es erneut.');

            return $this->redirectToRoute('app_support_index');
        }

        $rawCategory = $request->request->getString('category', SupportTicketCategory::Bug->value);
        $rawUrgency = $request->request->getString('urgency', SupportTicketUrgency::Normal->value);
        $rawSubject = $request->request->getString('subject', '');
        $rawDescription = $request->request->getString('description', '');
        $rawContextRoute = $request->request->getString('context_route', '');

        try {
            $ticket = $this->ticketService->submitTicket(
                actor: $actor,
                rawCategory: $rawCategory,
                rawUrgency: $rawUrgency,
                rawSubject: $rawSubject,
                rawDescription: $rawDescription,
                rawContextRoute: $rawContextRoute,
            );

            $this->addFlash(
                'success',
                sprintf(
                    'Ihre Meldung %s wurde erfolgreich an die Administration uebermittelt.',
                    $ticket->getTicketNumber(),
                ),
            );

            return $this->redirectToRoute('app_support_index');
        } catch (SupportTicketValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->renderSupportIndex(
                actor: $actor,
                activeFilter: $activeFilter,
                prefilledContextRoute: $preservedFrom,
                formValues: [
                    'category' => $rawCategory,
                    'urgency' => $rawUrgency,
                    'subject' => $rawSubject,
                    'description' => $rawDescription,
                    'context_route' => $rawContextRoute,
                ],
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }
    }

    #[Route('/{id}/messages', name: 'app_support_message_create', methods: ['POST'])]
    public function createMessage(string $id, Request $request): Response
    {
        $actor = $this->currentActorProvider->requireCurrentActor();
        $activeFilter = $this->normalizeFilter($request->request->getString('filter', 'active'));
        $preservedFrom = SupportContextRouteSanitizer::sanitize($request->request->getString('from', ''));

        if (!$this->isCsrfTokenValid('support_ticket_message_'.$id, $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheitstoken. Bitte versuchen Sie es erneut.');

            return $this->redirectBackToTicket($activeFilter, $preservedFrom, $id);
        }

        try {
            $this->ticketService->postReporterMessage(
                actor: $actor,
                ticketId: $id,
                rawBody: $request->request->getString('body', ''),
            );
            $this->addFlash('success', 'Ihre Antwort wurde an den Support uebermittelt.');
        } catch (SupportTicketNotFoundException $e) {
            throw new NotFoundHttpException('Support-Ticket wurde nicht gefunden.', previous: $e);
        } catch (SupportTicketAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (SupportTicketValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectBackToTicket($activeFilter, $preservedFrom, $id);
    }

    #[Route('/{id}/resolve', name: 'app_support_resolve', methods: ['POST'])]
    public function resolve(string $id, Request $request): Response
    {
        $actor = $this->currentActorProvider->requireCurrentActor();
        $activeFilter = $this->normalizeFilter($request->request->getString('filter', 'active'));
        $preservedFrom = SupportContextRouteSanitizer::sanitize($request->request->getString('from', ''));

        if (!$this->isCsrfTokenValid('support_ticket_resolve_'.$id, $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheitstoken. Bitte versuchen Sie es erneut.');

            return $this->redirectBackToTicket($activeFilter, $preservedFrom, $id);
        }

        try {
            $result = $this->ticketService->resolveByReporter(
                actor: $actor,
                ticketId: $id,
                rawClosingNote: $request->request->getString('closing_note', ''),
            );

            if ($result['alreadyResolved']) {
                $this->addFlash('info', 'Diese Meldung ist bereits als erledigt markiert.');
            } else {
                $this->addFlash(
                    'success',
                    sprintf(
                        'Ihre Meldung %s wurde als erledigt markiert.',
                        $result['ticket']->getTicketNumber(),
                    ),
                );
            }

            $targetFilter = $activeFilter === 'all' ? 'all' : 'resolved';

            return $this->redirectBackToTicket($targetFilter, $preservedFrom, $id);
        } catch (SupportTicketNotFoundException $e) {
            throw new NotFoundHttpException('Support-Ticket wurde nicht gefunden.', previous: $e);
        } catch (SupportTicketAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (SupportTicketValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectBackToTicket($activeFilter, $preservedFrom, $id);
        }
    }

    /**
     * @param array{category: string, urgency: string, subject: string, description: string, context_route: string} $formValues
     */
    private function renderSupportIndex(
        AuthenticatedActorInterface $actor,
        string $activeFilter,
        ?string $prefilledContextRoute,
        array $formValues,
        int $statusCode,
    ): Response {
        $overview = $this->ticketService->buildReporterOverviewData($actor, $activeFilter);

        return $this->render(
            'support/index.html.twig',
            [
                'actor' => $actor,
                'contextScopeLabel' => $this->ticketService->resolveContextPreview($actor),
                'categories' => SupportTicketCategory::orderedCases(),
                'urgencies' => SupportTicketUrgency::orderedCases(),
                'defaultUrgency' => SupportTicketUrgency::Normal->value,
                'prefilledContextRoute' => $prefilledContextRoute,
                'formValues' => $formValues,
                'activeFilter' => $activeFilter,
                'myTickets' => $overview['tickets'],
                'ticketCounts' => $overview['counts'],
                'messagesByTicketId' => $overview['messagesByTicketId'],
                'messageSummariesByTicketId' => $overview['messageSummariesByTicketId'],
                'deletedAuthorLabel' => SupportTicketService::DELETED_REPORTER_LABEL,
            ],
            new Response(status: $statusCode),
        );
    }

    private function resolveInitialContextRoute(Request $request): ?string
    {
        $rawFrom = trim($request->query->getString('from', ''));
        if ($rawFrom !== '') {
            return SupportContextRouteSanitizer::sanitize($rawFrom);
        }

        $referer = trim($request->headers->get('Referer', ''));
        if ($referer === '') {
            return null;
        }

        $parsed = parse_url($referer);
        if (
            !is_array($parsed)
            || !isset($parsed['scheme'], $parsed['host'], $parsed['path'])
            || isset($parsed['user'])
            || isset($parsed['pass'])
        ) {
            return null;
        }

        $refererScheme = strtolower($parsed['scheme']);
        $requestScheme = strtolower($request->getScheme());
        if ($refererScheme !== $requestScheme) {
            return null;
        }

        if (strtolower($parsed['host']) !== strtolower($request->getHost())) {
            return null;
        }

        $refererPort = isset($parsed['port'])
            ? (int) $parsed['port']
            : ($refererScheme === 'https' ? 443 : 80);
        $requestPort = (int) ($request->getPort() ?? ($requestScheme === 'https' ? 443 : 80));
        if ($refererPort !== $requestPort) {
            return null;
        }

        return SupportContextRouteSanitizer::sanitize($parsed['path']);
    }

    private function normalizeFilter(string $rawFilter): string
    {
        $normalized = trim($rawFilter);

        return in_array($normalized, ['active', 'resolved', 'all'], true) ? $normalized : 'active';
    }

    private function redirectBackToTicket(string $filter, ?string $from, string $ticketId): Response
    {
        $params = [
            'filter' => $filter,
            '_fragment' => 'ticket-'.$ticketId,
        ];
        if ($from !== null) {
            $params['from'] = $from;
        }

        return $this->redirectToRoute('app_support_index', $params);
    }
}
