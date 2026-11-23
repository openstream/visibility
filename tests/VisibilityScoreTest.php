<?php

declare(strict_types=1);

namespace Openstream\Visibility\Tests;

use Openstream\Visibility\Report\VisibilityScore;
use PHPUnit\Framework\TestCase;

final class VisibilityScoreTest extends TestCase
{
    public function testSplitsReachAndActiveWithoutWeights(): void
    {
        // Zahlen openstream September 2026.
        $r = VisibilityScore::compute([
            'google_impressionen' => 33271, 'bing_ki_zitierungen' => 1638,
            'social_views' => 6775, 'newsletter_zugestellt' => 1005,
            'google_klicks' => 211, 'bing_klicks' => 5,
            'social_interaktionen' => 111, 'profilaufrufe' => 30, 'newsletter_klicks' => 26,
        ]);
        $this->assertSame(42689, $r['reach']);
        $this->assertSame(383, $r['active']);
    }

    public function testUnmeasuredChannelIsNullNotZero(): void
    {
        $r = VisibilityScore::compute(['google_klicks' => 188, 'bing_klicks' => null]);
        $this->assertNull($r['active_components']['bing_klicks']);
        $this->assertSame(188, $r['active']);
        $this->assertNull($r['reach']);
    }

    public function testMeasuredZeroCounts(): void
    {
        $r = VisibilityScore::compute(['newsletter_zugestellt' => 0]);
        $this->assertSame(0, $r['reach_components']['newsletter_zugestellt']);
        $this->assertSame(0, $r['reach']);
    }

    public function testChangeOnlyOverChannelsMeasuredInBothMonths(): void
    {
        // Bing fehlt im Oktober (Collect-Ausfall) → darf den Vergleich nicht drücken.
        $c = VisibilityScore::change(
            ['google_klicks' => 188, 'bing_klicks' => null, 'social_interaktionen' => 48],
            ['google_klicks' => 211, 'bing_klicks' => 5, 'social_interaktionen' => 111],
        );
        $this->assertSame((int) round((236 - 322) / 322 * 100), $c['percent']);
        $this->assertSame(['bing_klicks'], $c['missing']);
    }

    public function testNegativeInputClampedToZero(): void
    {
        $r = VisibilityScore::compute(['google_klicks' => -5, 'social_interaktionen' => 10]);
        $this->assertSame(10, $r['active']);
    }
}
