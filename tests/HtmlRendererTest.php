<?php

declare(strict_types=1);

namespace Openstream\Visibility\Tests;

use Openstream\Visibility\Report\HtmlRenderer;
use PHPUnit\Framework\TestCase;

final class HtmlRendererTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/vis-html-' . uniqid();
        mkdir($this->dir . '/charts/2026-10', 0775, true);
        file_put_contents($this->dir . '/charts/2026-10/trend.svg', '<?xml version="1.0"?><svg viewBox="0 0 10 10"><rect/></svg>');
    }

    public function testBuildsLinkedTocAtPlaceholderAndInlinesCharts(): void
    {
        $md = "# Titel\n\n**Berichtsmonat:** Oktober 2026\n\n[TOC]\n\n## Zusammenfassung\n\nText\n\n"
            . "## Social Media\n\n### Beiträge und Views je Monat\n\n![Verlauf](charts/2026-10/trend.svg)\n";
        $html = (new HtmlRenderer($this->dir))->render($md, 'Report');

        // Inhaltsverzeichnis nach dem Kopf, vor dem ersten Abschnitt, mit Sprungmarken.
        $this->assertLessThan(strpos($html, '<h2'), strpos($html, 'class="toc-box"'));
        $this->assertGreaterThan(strpos($html, '<h1'), strpos($html, 'class="toc-box"'));
        $this->assertStringContainsString('href="#social-media"', $html);
        $this->assertStringContainsString('id="social-media"', $html);
        // Titel ohne Anker-Symbol, SVG inline statt als Datei-Verweis.
        $this->assertDoesNotMatchRegularExpression('#<h1>.*class="anchor"#s', substr($html, 0, strpos($html, '</h1>') + 5));
        $this->assertStringContainsString('<figure class="chart"', $html);
        $this->assertStringNotContainsString('<img src="charts/', $html);
        $this->assertStringNotContainsString('<?xml', $html);
    }
}
