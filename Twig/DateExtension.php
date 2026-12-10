<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Twig;

use Mautic\CoreBundle\Helper\DateTimeHelper;
use MauticPlugin\MauticMaisaMirrorBundle\Resolver\LocaleConventions;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * maisamirror_date(): a stored (UTC) date in the user's language and local time zone, as the Dispatches screen of n8n-dispatch does
 * (twin of its StatusExtension::date(), copied on purpose: plugins are independent). Mautic's dateToFullConcat() prints the month in English.
 */
class DateExtension extends AbstractExtension
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('maisamirror_date', [$this, 'date'])];
    }

    public function date(mixed $date): string
    {
        if (!$date instanceof \DateTimeInterface) {
            return '';
        }

        $locale = $this->translator instanceof LocaleAwareInterface ? $this->translator->getLocale() : 'pt_BR';
        $utc    = \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC'));

        return (new DateTimeHelper($utc->format('Y-m-d H:i:s'), 'Y-m-d H:i:s', 'UTC'))->toLocalString(LocaleConventions::dateFormat($locale).' H:i');
    }
}
