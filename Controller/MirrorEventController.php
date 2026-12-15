<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEvent;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEventRepository;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorSubevent;
use MauticPlugin\MauticMaisaMirrorBundle\MessageHandler\MirrorSmsMessageHandler;
use MauticPlugin\MauticMaisaMirrorBundle\Service\EmailMessageRenderer;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorSubeventSender;
use MauticPlugin\MauticMaisaMirrorBundle\Resolver\LocaleConventions;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "+A Mirror > Eventos": what was sent to the Mirror CRM (table maisa_mirror_event), newest first. Same layout as the Dispatches screen of
 * n8n-dispatch: a plain GET filter form (status, date range) so the query string survives the pagination, core's pagination helper.
 */
class MirrorEventController extends CommonController
{
    private const SESSION_VAR    = 'maisamirror.event';
    private const DEFAULT_LIMIT  = 30;
    private const STATUSES       = [MirrorEvent::STATUS_SENT, MirrorEvent::STATUS_PENDING, MirrorEvent::STATUS_FAILED];

    private const CHANNELS    = [MirrorEventSender::CHANNEL_DIALOGHSM, MirrorEventSender::CHANNEL_EMAIL, MirrorEventSender::CHANNEL_SMS];

    public function indexAction(Request $request, EntityManagerInterface $em, CoreParametersHelper $params, TranslatorInterface $translator, int $page = 1): Response
    {
        if (!$this->security->isGranted('plugin:plugins:manage')) {
            return $this->accessDenied();
        }

        // The pagination helper's limit selector sends ?name=<sessionVar>&limit=N; this stores it in the session.
        $this->setListFilters(self::SESSION_VAR);
        $limit = (int) $request->getSession()->get('mautic.'.self::SESSION_VAR.'.limit', self::DEFAULT_LIMIT);
        $limit = $limit > 0 ? $limit : self::DEFAULT_LIMIT;

        $query   = [];
        $filters = [];
        $status  = (string) $request->query->get('status', '');
        if (in_array($status, self::STATUSES, true)) {
            $query['status']   = $status;
            $filters['status'] = $status;
        }
        $channel = (string) $request->query->get('channel', '');
        if (in_array($channel, self::CHANNELS, true)) {
            $query['channel']   = $channel;
            $filters['channel'] = $channel;
        }
        // Dates are typed in the system language's format (core's date picker, data-toggle="date"), in the system time zone
        $timeZone   = new \DateTimeZone((string) ($params->get('default_timezone') ?: 'UTC'));
        $dateFormat = LocaleConventions::dateFormat($translator->getLocale());
        foreach (['from' => '', 'to' => '+1 day'] as $key => $shift) {
            $day = \DateTime::createFromFormat('!'.$dateFormat, trim((string) $request->query->get($key, '')), $timeZone);
            if (false !== $day) {
                $query[$key]   = $day->format($dateFormat);
                $filters[$key] = ('' === $shift ? $day : $day->modify($shift))->setTimezone(new \DateTimeZone('UTC')); // dateAdded is stored in UTC
            }
        }

        /** @var MirrorEventRepository $repo */
        $repo  = $em->getRepository(MirrorEvent::class);
        $total = $repo->countFiltered($filters);
        $page  = max(1, min($page, (int) (ceil($total / $limit) ?: 1)));

        $items = $repo->getPage($filters, ($page - 1) * $limit, $limit);

        return $this->delegateView([
            'viewParameters' => [
                'items'       => $items,
                'current'     => $this->currentSteps($em, $items),
                'contacts'    => $this->contactNames($em, array_map(static fn (MirrorEvent $e): ?int => $e->getLeadId(), $items)),
                'totalItems'  => $total,
                'page'        => $page,
                'limit'       => $limit,
                'tmpl'        => $request->get('tmpl', 'index'),
                'filters'     => $query,
                'dateFormat'  => $dateFormat,
                'hasFilters'  => [] !== $query,
                'queryString' => [] === $query ? '' : '&'.http_build_query($query),
                'statuses'    => self::STATUSES,
                'channels'    => self::CHANNELS,
            ],
            'contentTemplate' => '@MauticMaisaMirror/MirrorEvent/list.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautic_maisamirror_event_index',
                'mauticContent' => 'maisamirror_event',
                'route'         => $this->generateUrl('mautic_maisamirror_event_index', ['page' => $page] + $query),
            ],
        ]);
    }

    /**
     * Body of the details modal: the Disparo (the event) and the history of every step, the send and each status subevent.
     */
    public function detailsAction(EntityManagerInterface $em, int $id): Response
    {
        if (!$this->security->isGranted('plugin:plugins:manage')) {
            return $this->accessDenied();
        }

        $event = $em->getRepository(MirrorEvent::class)->find($id);
        if (!$event instanceof MirrorEvent) {
            return $this->notFound();
        }

        $steps = self::steps($event, $em->getRepository(MirrorSubevent::class)->groupedByWamid([$event->getWamid()])[$event->getWamid()] ?? []);

        return $this->delegateView([
            'viewParameters'  => [
                'event'       => $event,
                'contactName' => $event->getLeadId() ? ($this->contactNames($em, [$event->getLeadId()])[$event->getLeadId()] ?? '#'.$event->getLeadId()) : '',
                'steps'       => $steps,
                'mail'        => self::emailSent($event),
                'sms'         => $this->smsSent($em, $event),
                'current'     => end($steps),
            ],
            'contentTemplate' => '@MauticMaisaMirror/MirrorEvent/details.html.twig',
            'passthroughVars' => ['route' => false],
        ]);
    }

    /**
     * Subject and body of an email event as sent to the Mirror (the "email" block of the stored request), null for other channels.
     *
     * @return array{subject: string, body: string, truncated: bool}|null
     */
    private static function emailSent(MirrorEvent $event): ?array
    {
        if (MirrorEventSender::CHANNEL_EMAIL !== $event->getChannel()) {
            return null;
        }
        $data = json_decode((string) $event->getRequestBody(), true);
        $mail = is_array($data) && is_array($data['email'] ?? null) ? $data['email'] : [];

        $body = (string) ($mail['body'] ?? '');

        return [
            'subject'   => (string) ($mail['subject'] ?? '') ?: (string) $event->getMessage(),
            'body'      => $body,
            'truncated' => mb_strlen($body) >= EmailMessageRenderer::BODY_MAX,
        ];
    }

    /**
     * An sms event: the Infobip message id (read from the Infobip plugin's send row, null when that plugin or the row is missing) and whether it was a test send.
     *
     * @return array{messageId: ?string, test: bool}|null
     */
    private function smsSent(EntityManagerInterface $em, MirrorEvent $event): ?array
    {
        if (MirrorEventSender::CHANNEL_SMS !== $event->getChannel()) {
            return null;
        }
        $messageId = null;
        if (null !== $event->getSmsSendId()) {
            try {
                $found     = $em->getConnection()->fetchOne('SELECT message_id FROM '.(defined('MAUTIC_TABLE_PREFIX') ? MAUTIC_TABLE_PREFIX : '').'infobip_sms_sends WHERE id = ?', [$event->getSmsSendId()]);
                $messageId = false === $found || null === $found ? null : (string) $found;
            } catch (\Throwable) {
                // Infobip plugin not installed: no message id to show
            }
        }

        return ['messageId' => $messageId, 'test' => str_starts_with((string) $event->getMessage(), MirrorSmsMessageHandler::TEST_PREFIX)];
    }

    /** The Mirror's answer as stored, pretty-printed when it is JSON, so the <pre> of the history reads well. */
    private static function prettyJson(?string $text): string
    {
        $text = trim((string) $text);
        $data = '' === $text ? null : json_decode($text, true);

        return is_array($data) ? (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $text;
    }

    /**
     * The Mautic contacts' names (first + last name, else the email, else #id), as the Dispatches screen of n8n-dispatch shows them.
     *
     * @param list<int|null> $leadIds
     *
     * @return array<int, string>
     */
    private function contactNames(EntityManagerInterface $em, array $leadIds): array
    {
        $leadIds = array_values(array_unique(array_filter($leadIds)));
        $names   = [];
        foreach ([] === $leadIds ? [] : $em->getRepository(Lead::class)->findBy(['id' => $leadIds]) as $lead) {
            $name = trim(trim((string) $lead->getFirstname()).' '.trim((string) $lead->getLastname()));
            $names[(int) $lead->getId()] = '' !== $name ? $name : ('' !== trim((string) $lead->getEmail()) ? trim((string) $lead->getEmail()) : '#'.$lead->getId());
        }

        return $names;
    }

    /**
     * Every step the Disparo went through, oldest first: the event is "registered" (cadastrado), each status subevent is the stage that follows.
     * Each step has a stage (what happened: registered, sent, delivered, read, failed) and a status (how the step ended: sent = success, failed, pending).
     *
     * @param list<MirrorSubevent> $subevents
     *
     * @return non-empty-list<array{date: \DateTimeInterface, stage: string, status: string, reason: ?string, request: string, response: string, datetime: ?string}>
     */
    private static function steps(MirrorEvent $event, array $subevents): array
    {
        $steps = [];
        // The Contact Search comes first. No Mirror contact id means it did not end well (or never ran): it carries the event's failure
        if (null === $event->getMirrorContactId()) {
            return [['date' => $event->getDateAdded(), 'stage' => 'search', 'status' => $event->getStatus(), 'reason' => $event->getReason(), 'request' => self::prettyJson($event->getSearchRequest()), 'response' => self::prettyJson($event->getSearchResponse() ?? $event->getResponse()), 'datetime' => null]];
        }
        $skipped = true === (json_decode((string) $event->getSearchRequest(), true)['skipped'] ?? null); // contact id came from the Mautic field
        $steps[] = ['date' => $event->getDateAdded(), 'stage' => 'search', 'status' => $skipped ? 'skipped' : MirrorEvent::STATUS_SENT, 'reason' => null, 'request' => self::prettyJson($event->getSearchRequest()), 'response' => self::prettyJson($event->getSearchResponse()), 'datetime' => null];
        $steps[] = ['date' => $event->getDateAdded(), 'stage' => 'registered', 'status' => $event->getStatus(), 'reason' => $event->getReason(), 'request' => self::prettyJson($event->getRequestBody()), 'response' => self::prettyJson($event->getResponse()), 'datetime' => $event->getEventDatetime()];
        // By stage rank, not by id: webhooks can arrive out of order (the sort is stable)
        $rank = str_starts_with($event->getWamid(), 'sms:') ? MirrorSubeventSender::SMS_STATUS_RANK : MirrorSubeventSender::STATUS_RANK;
        usort($subevents, static fn (MirrorSubevent $a, MirrorSubevent $b): int => ($rank[$a->getMessageStatus()] ?? 0) <=> ($rank[$b->getMessageStatus()] ?? 0));
        foreach ($subevents as $sub) {
            $steps[] = ['date' => $sub->getDateAdded(), 'stage' => $sub->getMessageStatus(), 'status' => $sub->getStatus(), 'reason' => $sub->getReason(), 'request' => self::prettyJson($sub->getRequestBody()), 'response' => self::prettyJson($sub->getResponse()), 'datetime' => $sub->getEventDatetime()];
        }

        return $steps;
    }

    /**
     * The last step of each event of the page, by event id: what the list shows as "Status" and "Status da etapa".
     *
     * @param list<MirrorEvent> $items
     *
     * @return array<int, array<string, mixed>>
     */
    private function currentSteps(EntityManagerInterface $em, array $items): array
    {
        $grouped = $em->getRepository(MirrorSubevent::class)->groupedByWamid(array_map(static fn (MirrorEvent $e): string => $e->getWamid(), $items));
        $current = [];
        foreach ($items as $event) {
            $steps                        = self::steps($event, $grouped[$event->getWamid()] ?? []);
            $current[(int) $event->getId()] = end($steps);
        }

        return $current;
    }
}
