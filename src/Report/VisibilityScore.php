<?php

declare(strict_types=1);

namespace Openstream\Visibility\Report;

/**
 * Sichtbarkeit im Überblick — zwei Monatszahlen mit je EINER sauberen Einheit, statt
 * einer Summe ungleicher Dinge:
 *
 *   Reichweite      = wie oft wurde das Unternehmen ANGEZEIGT (Einblendungen):
 *                     Google-Impressionen, Zitierungen in Copilot/Bing-KI, Social-Views,
 *                     zugestellte Newsletter.
 *   Aktive Kontakte = wie oft hat ein Mensch GEHANDELT: Website-Besuche aus Google/Bing,
 *                     Social-Interaktionen (Likes, Kommentare, Shares), Profilaufrufe,
 *                     Newsletter-Leser mit Klick (ohne Mail-Scanner, s. SendyProvider).
 *
 * Bis 20.11.2026 war das der OVS («aktive Sichtkontakte»), eine Summe aus Klicks, Views,
 * Newsletter-Öffnungen und 2-fach gewichteten KI-Nennungen. Verworfen, weil die Teile
 * nicht dasselbe messen: Ein Social-View zählt beim Videostart (auch Autoplay), LinkedIn
 * liefert Impressionen, Newsletter-Öffnungen löst Apple Mail Privacy Protection selbst aus,
 * KI-Nennungen zählten unsere Testfragen statt Menschen, und «Impressionen × Klickrate»
 * ergab nochmals die Klicks. Social machte so ~90 % der Zahl aus.
 *
 * KEINE Gewichte. Ein Kanal ohne Erhebung ist null (Report: «–»), nicht 0 — so wird ein
 * Datenloch nicht als Einbruch gelesen. GEO (Nennungsquote in KI-Antworten) bleibt eine
 * Quote und wird nicht addiert. Reine Klasse → voll testbar.
 */
final class VisibilityScore
{
    public const REACH = ['google_impressionen', 'bing_ki_zitierungen', 'social_views', 'newsletter_zugestellt'];
    public const ACTIVE = ['google_klicks', 'bing_klicks', 'social_interaktionen', 'profilaufrufe', 'newsletter_klicks'];

    /**
     * @param array<string,int|null> $in Schlüssel aus REACH/ACTIVE; fehlend oder null = nicht erhoben
     * @return array{reach:?int, active:?int, reach_components:array<string,?int>, active_components:array<string,?int>}
     */
    public static function compute(array $in): array
    {
        $reach = self::pick($in, self::REACH);
        $active = self::pick($in, self::ACTIVE);
        return [
            'reach'             => self::total($reach),
            'active'            => self::total($active),
            'reach_components'  => $reach,
            'active_components' => $active,
        ];
    }

    /**
     * Veränderung gegenüber dem Vormonat, nur über Kanäle, die in BEIDEN Monaten erhoben
     * wurden. Sonst sähe ein Datenloch (z.B. Bing im Okt 2026 wegen Collect-Ausfall) wie
     * ein Rückgang aus.
     *
     * @param array<string,?int> $now
     * @param array<string,?int> $prev
     * @return array{percent:?int, missing:array<int,string>}
     */
    public static function change(array $now, array $prev): array
    {
        $sumNow = $sumPrev = 0;
        $missing = [];
        foreach (array_unique(array_merge(array_keys($now), array_keys($prev))) as $key) {
            $a = $now[$key] ?? null;
            $b = $prev[$key] ?? null;
            if ($a === null || $b === null) {
                if ($a !== null || $b !== null) {
                    $missing[] = $key;
                }
                continue;
            }
            $sumNow += $a;
            $sumPrev += $b;
        }
        $percent = $sumPrev > 0 ? (int) round(($sumNow - $sumPrev) / $sumPrev * 100) : null;
        return ['percent' => $percent, 'missing' => $missing];
    }

    /** Menschenlesbares Label je Kanal-Schlüssel (für den Report). */
    public static function label(string $key): string
    {
        return match ($key) {
            'google_impressionen'   => 'Google-Impressionen',
            'bing_ki_zitierungen'   => 'Zitierungen in Copilot/Bing-KI',
            'social_views'          => 'Social-Media-Views',
            'newsletter_zugestellt' => 'Newsletter zugestellt',
            'google_klicks'         => 'Website-Besuche aus Google',
            'bing_klicks'           => 'Website-Besuche aus Bing',
            'social_interaktionen'  => 'Social-Interaktionen (Likes, Kommentare, Shares)',
            'profilaufrufe'         => 'Profilaufrufe (Social)',
            'newsletter_klicks'     => 'Newsletter-Leser mit Klick',
            default                 => $key,
        };
    }

    /**
     * @param array<string,mixed> $in
     * @param array<int,string> $keys
     * @return array<string,?int>
     */
    private static function pick(array $in, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $v = $in[$k] ?? null;
            $out[$k] = $v === null ? null : max(0, (int) $v);
        }
        return $out;
    }

    /** @param array<string,?int> $parts Summe der erhobenen Kanäle; null, wenn keiner erhoben. */
    private static function total(array $parts): ?int
    {
        $measured = array_filter($parts, static fn($v) => $v !== null);
        return $measured ? array_sum($measured) : null;
    }
}
