<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Service;

use MauticPlugin\MauticMaisaMirrorBundle\Service\Changelog;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class ChangelogTest extends TestCase
{
    public function testGroupsItemsPerDayInFileOrder(): void
    {
        $md = "# Changelog\n\n- before any day\n\n## 2026-12-09\n- a\n- b\n\n## 2026-12-08\n- c\n";

        $this->assertSame(
            [['date' => '2026-12-09', 'items' => ['a', 'b']], ['date' => '2026-12-08', 'items' => ['c']]],
            Changelog::parse($md)
        );
    }

    public function testChangesUnderAnotherHeadingAreNotTheDaysOwn(): void
    {
        $md = "## 2026-12-09\n- a\n\n## Unreleased\n- hidden\n\n### Sub\n- still hidden\n";
        $days = Changelog::parse($md);

        $this->assertSame(['a'], $days[0]['items']);
    }

    public function testMissingFileGivesNoDaysInsteadOfFailing(): void
    {
        $this->assertSame([], Changelog::days('/nonexistent/CHANGELOG.md'));
    }

    public function testShippedChangelogParsesToDatedDaysWithItems(): void
    {
        $days = Changelog::days();

        $this->assertNotEmpty($days);
        foreach ($days as $day) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $day['date']);
            $this->assertNotEmpty($day['items'], $day['date']);
        }
    }
}
