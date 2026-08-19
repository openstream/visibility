<?php

declare(strict_types=1);

namespace Openstream\Visibility\Onboarding;

/**
 * Liest den CSV-Export aus dem TikTok Studio ("Analytics → Übersicht → Daten
 * herunterladen"). Die Display API liefert nur kumulierte Lifetime-Views, aus denen
 * wir den Monatswert schätzen müssten; dieser Export enthält die ECHTEN Tageswerte
 * plus Interaktionen (Profilaufrufe, Likes, Kommentare, Shares).
 *
 * Format: "Date","Video Views","Profile Views","Likes","Comments","Shares" mit
 * deutschen Datumsangaben ("1. Juli"). Das Jahr steht NICHT in der Datei — es kommt
 * aus dem Berichtsmonat, den der Aufrufer mitgibt.
 *
 * Kommentar-Spalten können negativ sein (gelöschte Kommentare); die Summe wird
 * deshalb auf ≥0 geklemmt.
 */
final class TikTokStudioImporter
{
    /** Deutsche Monatsnamen → Nummer (der Export ist auf die UI-Sprache lokalisiert). */
    private const MONTHS_DE = [
        'januar' => 1, 'februar' => 2, 'märz' => 3, 'maerz' => 3, 'april' => 4,
        'mai' => 5, 'juni' => 6, 'juli' => 7, 'august' => 8, 'september' => 9,
        'oktober' => 10, 'november' => 11, 'dezember' => 12,
    ];

    /** Englische Monatsnamen, falls der Export auf Englisch gezogen wurde. */
    private const MONTHS_EN = [
        'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5,
        'june' => 6, 'july' => 7, 'august' => 8, 'september' => 9, 'october' => 10,
        'november' => 11, 'december' => 12,
    ];

    /**
     * Summiert die Tageswerte des Exports zu Monatskennzahlen.
     *
     * `days` zählt nur Zeilen, die in den Berichtsmonat fallen — deckt der Export
     * weniger Tage ab als der Monat hat, ist er unvollständig.
     *
     * @return array{views:?int,profile_views:?int,likes:?int,comments:?int,
     *         shares:?int,engagements:?int,days:int}
     */
    public function monthlyStats(string $csvPath, string $month): array
    {
        if (!is_file($csvPath)) {
            throw new \RuntimeException("TikTok-Export nicht gefunden: {$csvPath}");
        }
        [$year, $mon] = array_map('intval', explode('-', $month));

        $sum = ['views' => 0, 'profile_views' => 0, 'likes' => 0, 'comments' => 0, 'shares' => 0];
        $have = false;
        $days = 0;

        $fh = fopen($csvPath, 'r');
        if ($fh === false) {
            throw new \RuntimeException("TikTok-Export nicht lesbar: {$csvPath}");
        }
        try {
            $header = null;
            while (($row = fgetcsv($fh)) !== false) {
                if ($row === [null] || $row === []) {
                    continue;
                }
                // BOM der ersten Zelle entfernen, sonst matcht der Header nicht.
                $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($row[0] ?? ''));
                if ($header === null) {
                    $header = array_map(static fn($h) => strtolower(trim((string) $h)), $row);
                    continue;
                }
                $date = $this->parseDate($row[0] ?? '', $year);
                // Nur Zeilen des Berichtsmonats zählen (der Export kann Randtage enthalten).
                if ($date === null || (int) substr($date, 5, 2) !== $mon || (int) substr($date, 0, 4) !== $year) {
                    continue;
                }
                $days++;
                $have = true;
                foreach ([
                    'views'         => ['video views', 'views', 'videoaufrufe'],
                    'profile_views' => ['profile views', 'profilaufrufe'],
                    'likes'         => ['likes', 'gefällt mir'],
                    'comments'      => ['comments', 'kommentare'],
                    'shares'        => ['shares', 'geteilt'],
                ] as $key => $needles) {
                    $idx = $this->findColumn($header, $needles);
                    if ($idx !== null && isset($row[$idx])) {
                        $sum[$key] += (int) round((float) str_replace(["'", ','], '', trim((string) $row[$idx])));
                    }
                }
            }
        } finally {
            fclose($fh);
        }

        if (!$have) {
            return ['views' => null, 'profile_views' => null, 'likes' => null,
                'comments' => null, 'shares' => null, 'engagements' => null, 'days' => 0];
        }

        // Gelöschte Kommentare erscheinen als negative Tageswerte → Summe nicht unter 0.
        foreach ($sum as $k => $v) {
            $sum[$k] = max(0, $v);
        }

        return [
            'views'         => $sum['views'],
            'profile_views' => $sum['profile_views'],
            'likes'         => $sum['likes'],
            'comments'      => $sum['comments'],
            'shares'        => $sum['shares'],
            'engagements'   => $sum['likes'] + $sum['comments'] + $sum['shares'],
            'days'          => $days,
        ];
    }

    /**
     * Findet den Spaltenindex, dessen Header einen der Kandidaten enthält.
     * @param array<int,string> $header
     * @param array<int,string> $needles
     */
    private function findColumn(array $header, array $needles): ?int
    {
        foreach ($header as $i => $h) {
            foreach ($needles as $n) {
                if (str_contains($h, $n)) {
                    return $i;
                }
            }
        }
        return null;
    }

    /**
     * "1. Juli" / "1 July" / "2026-07-01" → Y-m-d. Das Jahr fehlt im Export und wird
     * aus dem Berichtsmonat übernommen.
     */
    private function parseDate(string $raw, int $year): ?string
    {
        $s = trim($raw);
        if ($s === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return $s;
        }
        // "1. Juli" oder "1 July"
        if (preg_match('/^(\d{1,2})\.?\s+(\p{L}+)$/u', $s, $m)) {
            $name = mb_strtolower($m[2]);
            $mon = self::MONTHS_DE[$name] ?? self::MONTHS_EN[$name] ?? null;
            if ($mon !== null) {
                return sprintf('%04d-%02d-%02d', $year, $mon, (int) $m[1]);
            }
        }
        return null;
    }
}
