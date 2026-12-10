<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Controller\CommonController;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEvent;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEventRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "+A Mirror > Eventos": what was sent to the Mirror CRM (table maisa_mirror_event), newest first. Same layout as the Dispatches screen of
 * n8n-dispatch: a plain GET filter form (status, date range) so the query string survives the pagination, core's pagination helper.
 */
class MirrorEventController extends CommonController
{
    private const SESSION_VAR    = 'maisamirror.event';
    private const DEFAULT_LIMIT  = 30;
    private const STATUSES       = [MirrorEvent::STATUS_SENT, MirrorEvent::STATUS_FAILED];

    public function indexAction(Request $request, EntityManagerInterface $em, int $page = 1): Response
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
        foreach (['from' => '', 'to' => '+1 day'] as $key => $shift) {
            $value = (string) $request->query->get($key, '');
            if (1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                $query[$key]   = $value;
                $filters[$key] = new \DateTime($value.' 00:00:00 '.$shift, new \DateTimeZone('UTC'));
            }
        }

        /** @var MirrorEventRepository $repo */
        $repo  = $em->getRepository(MirrorEvent::class);
        $total = $repo->countFiltered($filters);
        $page  = max(1, min($page, (int) (ceil($total / $limit) ?: 1)));

        return $this->delegateView([
            'viewParameters' => [
                'items'       => $repo->getPage($filters, ($page - 1) * $limit, $limit),
                'totalItems'  => $total,
                'page'        => $page,
                'limit'       => $limit,
                'tmpl'        => $request->get('tmpl', 'index'),
                'filters'     => $query,
                'hasFilters'  => [] !== $query,
                'queryString' => [] === $query ? '' : '&'.http_build_query($query),
                'statuses'    => self::STATUSES,
            ],
            'contentTemplate' => '@MauticMaisaMirror/MirrorEvent/list.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautic_maisamirror_event_index',
                'mauticContent' => 'maisamirror_event',
                'route'         => $this->generateUrl('mautic_maisamirror_event_index', ['page' => $page] + $query),
            ],
        ]);
    }
}
