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
 * "+A Mirror > Eventos": what was sent to the Mirror CRM (table maisa_mirror_event), newest first.
 */
class MirrorEventController extends CommonController
{
    private const LIMIT = 30;

    public function indexAction(Request $request, EntityManagerInterface $em, int $page = 1): Response
    {
        if (!$this->security->isGranted('plugin:plugins:manage')) {
            return $this->accessDenied();
        }

        /** @var MirrorEventRepository $repo */
        $repo  = $em->getRepository(MirrorEvent::class);
        $total = $repo->countAll();
        $page  = max(1, min($page, (int) max(1, ceil($total / self::LIMIT))));

        return $this->delegateView([
            'viewParameters'  => ['items' => $repo->getPage(($page - 1) * self::LIMIT, self::LIMIT), 'total' => $total, 'page' => $page, 'pages' => (int) max(1, ceil($total / self::LIMIT))],
            'contentTemplate' => '@MauticMaisaMirror/MirrorEvent/list.html.twig',
            'passthroughVars' => ['activeLink' => '#mautic_maisamirror_event_index', 'mauticContent' => 'maisamirror_event', 'route' => $this->generateUrl('mautic_maisamirror_event_index', ['page' => $page])],
        ]);
    }
}
