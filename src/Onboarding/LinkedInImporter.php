<?php

declare(strict_types=1);

namespace Openstream\Visibility\Onboarding;

/**
 * Liest den LinkedIn-Analytics-Export (XLSX) aus dem "Aggregate Analytics"-Download.
 * LinkedIns Analytics-API (organizationPageStatistics) verlangt das Community-Management-
 * Produkt inkl. App-Review (Development- → Standard-Tier) — bis das durch ist, ist der
 * manuelle Export der pragmatische Weg. Struktur analog zum BingAiImporter.
 *
 * Der Export hat mehrere Sheets; wir lesen:
 *  - DISCOVERY  → Impressions + Members reached (Monatssummen)
 *  - ENGAGEMENT → Tageszeitreihe (Datum, Impressions, Engagements) → Tages-Abdeckung
 *  - FOLLOWERS  → "Total followers on <Datum>" + Tageszeitreihe neuer Follower
 *  - TOP POSTS  → im Monat veröffentlichte Beiträge (Publish-Datum im Berichtsmonat)
 *
 * Bewusst ohne PhpSpreadsheet: XLSX ist ein ZIP mit XML, und ext-zip + SimpleXML sind da.
 * Das hält den Stack schlank (s. CLAUDE.md) statt für einen Import eine Suite zu ziehen.
 */
final class LinkedInImporter
{
    /**
     * Liest den Export und liefert die Monatskennzahlen.
     *
     * `posts_published` zählt nur Beiträge, deren Publish-Datum IM Berichtsmonat liegt —
     * die TOP-POSTS-Liste enthält auch ältere Posts, die im Monat noch Impressionen holten.
     *
     * @return array{impressions:?int,members_reached:?int,followers_total:?int,
     *         new_followers:?int,engagements:?int,posts_published:?int,days:int}
     */
    public function monthlyStats(string $xlsxPath, string $month): array
    {
        $sheets = $this->readSheets($xlsxPath);

        $out = [
            'impressions'     => null,
            'members_reached' => null,
            'followers_total' => null,
            'new_followers'   => null,
            'engagements'     => null,
            'posts_published' => null,
            'days'            => 0,
        ];

        // DISCOVERY: "Impressions <n>" / "Members reached <n>" als Label-Wert-Paare.
        foreach ($sheets['DISCOVERY'] ?? [] as $row) {
            $label = strtolower(trim((string) ($row[0] ?? '')));
            $value = $this->toInt($row[1] ?? null);
            if ($value === null) {
                continue;
            }
            if (str_contains($label, 'impression')) {
                $out['impressions'] = $value;
            } elseif (str_contains($label, 'members reached') || str_contains($label, 'reach')) {
                $out['members_reached'] = $value;
            }
        }

        // ENGAGEMENT: Tageszeitreihe. Zählt die abgedeckten Tage (Teilmonat erkennen) und
        // summiert die Engagements; Impressions dienen nur als Fallback für DISCOVERY.
        $imprSum = 0;
        $engSum = 0;
        $haveEng = false;
        foreach ($sheets['ENGAGEMENT'] ?? [] as $row) {
            if ($this->parseDate($row[0] ?? null) === null) {
                continue; // Header-/Leerzeile
            }
            $out['days']++;
            $imprSum += $this->toInt($row[1] ?? null) ?? 0;
            $eng = $this->toInt($row[2] ?? null);
            if ($eng !== null) {
                $engSum += $eng;
                $haveEng = true;
            }
        }
        if ($haveEng) {
            $out['engagements'] = $engSum;
        }
        if ($out['impressions'] === null && $imprSum > 0) {
            $out['impressions'] = $imprSum;
        }

        // FOLLOWERS: Kopfzeile "Total followers on <Datum> <n>", danach Tageszeitreihe.
        $newSum = 0;
        $haveNew = false;
        foreach ($sheets['FOLLOWERS'] ?? [] as $row) {
            $label = strtolower(trim((string) ($row[0] ?? '')));
            if (str_contains($label, 'total followers')) {
                $out['followers_total'] = $this->toInt($row[1] ?? null);
                continue;
            }
            if ($this->parseDate($row[0] ?? null) === null) {
                continue;
            }
            $n = $this->toInt($row[1] ?? null);
            if ($n !== null) {
                $newSum += $n;
                $haveNew = true;
            }
        }
        if ($haveNew) {
            $out['new_followers'] = $newSum;
        }

        // TOP POSTS: zwei Blöcke nebeneinander (nach Engagements / nach Impressions), beide
        // mit Spalte "Post URL | Post Publish Date | …". Über die URL deduplizieren, damit
        // ein Post, der in beiden Blöcken steht, nur einmal zählt.
        $seen = [];
        foreach ($sheets['TOP POSTS'] ?? [] as $row) {
            foreach ([0, 4] as $urlCol) { // Startspalten der beiden Blöcke
                $url = trim((string) ($row[$urlCol] ?? ''));
                if (!str_contains($url, 'linkedin.com')) {
                    continue;
                }
                $date = $this->parseDate($row[$urlCol + 1] ?? null);
                if ($date !== null && str_starts_with($date, $month)) {
                    $seen[$url] = true;
                }
            }
        }
        if ($seen !== []) {
            $out['posts_published'] = count($seen);
        }

        return $out;
    }

    /**
     * Liest alle Sheets eines XLSX als Zeilen-Arrays (Sheet-Name → Zeilen → Zellen).
     * Zellwerte werden über sharedStrings aufgelöst; Zahlen bleiben Rohstrings.
     *
     * @return array<string,array<int,array<int,string>>>
     */
    private function readSheets(string $xlsxPath): array
    {
        if (!is_file($xlsxPath)) {
            throw new \RuntimeException("LinkedIn-Export nicht gefunden: {$xlsxPath}");
        }
        $zip = new \ZipArchive();
        if ($zip->open($xlsxPath) !== true) {
            throw new \RuntimeException("LinkedIn-Export ist keine lesbare XLSX-Datei: {$xlsxPath}");
        }

        try {
            // sharedStrings: XLSX legt Texte zentral ab, Zellen referenzieren sie per Index.
            $shared = [];
            $ssXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($ssXml !== false) {
                $ss = simplexml_load_string($ssXml);
                foreach ($ss->si ?? [] as $si) {
                    // <si><t>text</t></si> oder aufgeteilt in <si><r><t>…</t></r>…</si>
                    $text = (string) ($si->t ?? '');
                    if ($text === '' && isset($si->r)) {
                        foreach ($si->r as $r) {
                            $text .= (string) $r->t;
                        }
                    }
                    $shared[] = $text;
                }
            }

            // Sheet-Namen stehen in workbook.xml, die Dateien heissen sheetN.xml in Reihenfolge.
            $names = [];
            $wbXml = $zip->getFromName('xl/workbook.xml');
            if ($wbXml !== false) {
                $wb = simplexml_load_string($wbXml);
                foreach ($wb->sheets->sheet ?? [] as $s) {
                    $names[] = (string) $s['name'];
                }
            }

            $sheets = [];
            foreach ($names as $i => $name) {
                $xml = $zip->getFromName(sprintf('xl/worksheets/sheet%d.xml', $i + 1));
                if ($xml === false) {
                    continue;
                }
                $sheets[strtoupper($name)] = $this->parseSheet($xml, $shared);
            }
            return $sheets;
        } finally {
            $zip->close();
        }
    }

    /**
     * Parst ein Sheet-XML zu Zeilen. Zellen werden über ihre Spaltenreferenz (A1, B1, …)
     * positioniert, damit leere Zellen die Spaltenzuordnung nicht verschieben — im
     * TOP-POSTS-Sheet stehen zwei Blöcke nebeneinander, getrennt durch eine Leerspalte.
     *
     * @param array<int,string> $shared
     * @return array<int,array<int,string>>
     */
    private function parseSheet(string $xml, array $shared): array
    {
        $sheet = simplexml_load_string($xml);
        if ($sheet === false) {
            return [];
        }
        $rows = [];
        foreach ($sheet->sheetData->row ?? [] as $row) {
            $cells = [];
            foreach ($row->c ?? [] as $c) {
                $idx = $this->columnIndex((string) $c['r']);
                $type = (string) $c['t'];
                if ($type === 's') {
                    $v = $shared[(int) $c->v] ?? '';
                } elseif ($type === 'inlineStr') {
                    $v = (string) ($c->is->t ?? '');
                } else {
                    $v = (string) $c->v;
                }
                $cells[$idx] = $v;
            }
            if ($cells === []) {
                continue;
            }
            // Lücken auffüllen, damit numerische Indizes durchgehend sind.
            $max = max(array_keys($cells));
            $full = [];
            for ($i = 0; $i <= $max; $i++) {
                $full[$i] = $cells[$i] ?? '';
            }
            $rows[] = $full;
        }
        return $rows;
    }

    /** Spaltenindex aus einer Zellreferenz wie "C7" → 2 (0-basiert). */
    private function columnIndex(string $ref): int
    {
        if (!preg_match('/^([A-Z]+)/', strtoupper($ref), $m)) {
            return 0;
        }
        $n = 0;
        foreach (str_split($m[1]) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n - 1;
    }

    /** Zahl aus einer Zelle (Tausendertrenner/Prozent tolerieren). */
    private function toInt(mixed $v): ?int
    {
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }
        $s = str_replace(["'", ',', ' '], '', $s);
        return is_numeric($s) ? (int) round((float) $s) : null;
    }

    /**
     * Datum aus einer Zelle → Y-m-d. LinkedIn exportiert "7/17/2026" (US-Format) als Text;
     * je nach Export kann es auch eine Excel-Seriennummer sein.
     */
    private function parseDate(mixed $v): ?string
    {
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $s, $m)) {
            return sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[1], (int) $m[2]);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return $s;
        }
        // Excel-Seriennummer (Tage seit 1899-12-30). Nur plausible Werte akzeptieren.
        if (ctype_digit($s) && (int) $s > 20000 && (int) $s < 80000) {
            return date('Y-m-d', strtotime('1899-12-30 +' . (int) $s . ' days'));
        }
        return null;
    }
}
