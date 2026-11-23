<?php

declare(strict_types=1);

namespace Openstream\Visibility\Report;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\Extension\TableOfContents\TableOfContentsExtension;
use League\CommonMark\MarkdownConverter;

/**
 * Macht aus dem Markdown des ReportBuilder eine EINZELNE, eigenständige HTML-Datei:
 * Inhaltsverzeichnis mit Sprungmarken (Platzhalter [TOC]), SVG-Diagramme inline statt als
 * Datei-Verweis (damit die Datei als Mail-Anhang allein funktioniert), schlichtes CSS mit
 * Druckansicht. Seit 23.11.2026 das Ausgabeformat des Reports (vorher .md).
 */
final class HtmlRenderer
{
    public function __construct(private readonly string $reportDir) {}

    public function render(string $markdown, string $title): string
    {
        $env = new Environment([
            'html_input' => 'allow', // der Builder nutzt <span> für graue Hinweise
            'allow_unsafe_links' => false,
            'heading_permalink' => [
                'html_class' => 'anchor', 'symbol' => '#', 'insert' => 'after',
                'id_prefix' => '', 'fragment_prefix' => '', 'title' => 'Link zu diesem Abschnitt',
                'min_heading_level' => 2, 'max_heading_level' => 3,
            ],
            'table_of_contents' => [
                'position' => 'placeholder', 'placeholder' => '[TOC]',
                'min_heading_level' => 2, 'max_heading_level' => 3,
                'style' => 'ordered', 'normalize' => 'relative', 'html_class' => 'toc',
            ],
        ]);
        $env->addExtension(new CommonMarkCoreExtension());
        $env->addExtension(new GithubFlavoredMarkdownExtension());
        $env->addExtension(new HeadingPermalinkExtension());
        $env->addExtension(new TableOfContentsExtension());

        $body = (string) (new MarkdownConverter($env))->convert($markdown);
        $body = $this->inlineSvgs($body);
        $body = preg_replace('#<ol class="toc">#', '<nav class="toc-box"><p class="toc-title">Inhalt</p><ol class="toc">', $body, 1) ?? $body;
        $body = preg_replace('#(<nav class="toc-box">.*?</ol>)(\s*)(?=<h2)#s', '$1</nav>$2', $body, 1) ?? $body;

        return "<!doctype html>\n<html lang=\"de-CH\">\n<head>\n<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . '<title>' . htmlspecialchars($title) . "</title>\n<style>" . self::CSS . "</style>\n"
            . "</head>\n<body>\n<main>\n{$body}\n</main>\n</body>\n</html>\n";
    }

    /** Ersetzt <img src="charts/…svg"> durch das SVG selbst (eigenständige Datei). */
    private function inlineSvgs(string $html): string
    {
        return preg_replace_callback('#<img src="(charts/[^"]+\.svg)" alt="([^"]*)"\s*/?>#', function (array $m): string {
            $file = rtrim($this->reportDir, '/') . '/' . $m[1];
            if (!is_file($file)) {
                return $m[0];
            }
            $svg = preg_replace('#^<\?xml[^>]*>\s*#', '', (string) file_get_contents($file));
            return '<figure class="chart" role="img" aria-label="' . $m[2] . '">' . $svg . '</figure>';
        }, $html) ?? $html;
    }

    private const CSS = <<<'CSS'
:root{--ink:#1d2430;--muted:#6b7380;--line:#e3e6ea;--soft:#f5f6f8;--accent:#1f5fa8}
*{box-sizing:border-box}
body{margin:0;background:#fff;color:var(--ink);font:16px/1.55 -apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}
main{max-width:880px;margin:0 auto;padding:40px 24px 80px}
h1{font-size:1.9rem;line-height:1.2;margin:0 0 .6rem}
h2{font-size:1.4rem;margin:2.8rem 0 .8rem;padding-top:1.2rem;border-top:1px solid var(--line)}
h3{font-size:1.1rem;margin:1.8rem 0 .6rem}
h2 .anchor,h3 .anchor{margin-left:.4rem;color:var(--line);text-decoration:none;font-weight:400}
h2:hover .anchor,h3:hover .anchor{color:var(--muted)}
a{color:var(--accent)}
p,ul,ol{margin:.5rem 0 .9rem}
li{margin:.25rem 0}
table{border-collapse:collapse;width:100%;margin:.6rem 0 1rem;font-size:.95rem;display:block;overflow-x:auto}
th,td{padding:.45rem .6rem;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}
th{background:var(--soft);font-weight:600}
td[align="right"],th[align="right"]{text-align:right;font-variant-numeric:tabular-nums}
.toc-box{background:var(--soft);border-radius:8px;padding:14px 20px;margin:1.4rem 0 1rem}
.toc-title{font-weight:600;margin:0 0 .3rem}
.toc-box ol{margin:.2rem 0;padding-left:1.4rem}
.toc-box li{margin:.15rem 0}
.toc-box a{text-decoration:none}
figure.chart{margin:1rem 0 1.4rem}
figure.chart svg{max-width:100%;height:auto}
hr{border:0;border-top:1px solid var(--line);margin:2rem 0}
@media print{main{max-width:none;padding:0}h2{break-before:page;border-top:0}.anchor{display:none}a{color:inherit;text-decoration:none}table{display:table}figure.chart,table{break-inside:avoid}}
CSS;
}
