<?php

declare(strict_types=1);

namespace Openstream\Visibility\Command;

use Openstream\Visibility\App;
use Openstream\Visibility\Database\ClientRepository;
use Openstream\Visibility\Onboarding\LinkedInImporter;
use Openstream\Visibility\Provider\SocialMetric;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Yaml\Yaml;

/**
 * Importiert den LinkedIn-Analytics-Export (XLSX) in `social_metrics`. LinkedIns
 * Analytics-API verlangt das Community-Management-Produkt inkl. App-Review
 * (Development- → Standard-Tier, mehrere Wochen) — bis das durch ist, ist der
 * manuelle Export der pragmatische Weg (analog Bing AI).
 *
 * Export: linkedin.com → Analytics → Zeitraum wählen → "Export". Datei ablegen unter
 * storage/raw/<slug>/linkedin/ ; der Monat wird über --month zugeordnet.
 *
 * Mapping auf social_metrics: LinkedIn liefert Impressionen (keine "Views" im
 * YouTube-Sinn) — die zählen als monthly_views, weil sie die Sichtkontakte des Monats
 * sind und genau so in den OVS gehören.
 */
#[AsCommand(name: 'import-linkedin', description: 'LinkedIn-Analytics-Export (XLSX) in social_metrics importieren')]
final class ImportLinkedInCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('client', null, InputOption::VALUE_REQUIRED, 'Kunden-Slug');
        $this->addOption('month', null, InputOption::VALUE_REQUIRED, 'Berichtsmonat (Y-m), Default aktueller Monat');
        $this->addOption('file', null, InputOption::VALUE_REQUIRED, 'XLSX-Pfad (überschreibt die Auto-Erkennung)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $app = App::get();

        $slug = $input->getOption('client');
        if (!$slug) {
            $io->error('--client=<slug> erforderlich.');
            return Command::INVALID;
        }
        $month = $input->getOption('month') ?: date('Y-m');
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $io->error('--month muss das Format Y-m haben (z.B. 2026-07).');
            return Command::INVALID;
        }

        $cfgFile = $app->configPath("clients/{$slug}.yaml");
        if (!is_file($cfgFile)) {
            $io->error("Konfiguration nicht gefunden: {$cfgFile}");
            return Command::FAILURE;
        }
        $cfg = Yaml::parseFile($cfgFile);

        $repo = new ClientRepository();
        try {
            $clientId = $repo->upsertFromConfig($cfg);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $io->title("LinkedIn-Import: {$slug} — {$month}");

        $dir = $app->storagePath("raw/{$slug}/linkedin");
        $file = $input->getOption('file') ?: $this->findExport($dir, $month);
        if (!$file || !is_file($file)) {
            $io->error("Kein LinkedIn-Export für {$month} in {$dir} gefunden.");
            $io->note('Export unter linkedin.com → Analytics → Zeitraum wählen → "Export". '
                . 'Datei in den Ordner legen; der Monat wird über --month zugeordnet.');
            return Command::FAILURE;
        }

        // Kanal-Label aus der Config (linkedin: "@handle" o.ä.), sonst aus dem Dateinamen.
        $account = $this->accountLabel($cfg, $file);

        $io->section('Verwendete Datei');
        $io->listing([basename($file) . "  → Kanal: {$account}"]);

        try {
            $stats = (new LinkedInImporter())->monthlyStats($file, $month);
        } catch (\Throwable $e) {
            $io->error('Export nicht lesbar: ' . $e->getMessage());
            return Command::FAILURE;
        }

        if ($stats['impressions'] === null && $stats['followers_total'] === null) {
            $io->error('Im Export standen weder Impressionen noch Follower — falsche Datei?');
            return Command::FAILURE;
        }

        // LinkedIn-Impressionen = Sichtkontakte des Monats → monthlyViews (echter Monatswert,
        // kein Lifetime-Delta nötig). postsTotal bleibt null: der Export liefert die im Monat
        // veröffentlichten Beiträge direkt (monthlyPosts), keinen kumulativen Zähler.
        $measuredAt = date('Y-m-t', strtotime($month . '-01'));
        $repo->saveSocialMetrics($clientId, [
            new SocialMetric(
                platform: 'linkedin',
                account: $account,
                followers: $stats['followers_total'],
                viewsTotal: null,
                postsTotal: null,
                source: 'linkedin_export',
                monthlyViews: $stats['impressions'],
                monthlyPosts: $stats['posts_published'],
                engagements: $stats['engagements'],
            ),
        ], $measuredAt);

        $io->success(sprintf(
            'LinkedIn importiert: %s Impressionen, %s erreichte Mitglieder, %s Follower '
            . '(+%s im Monat), %s Interaktionen, %s Beiträge im Monat, Stand %s.',
            $this->fmt($stats['impressions']),
            $this->fmt($stats['members_reached']),
            $this->fmt($stats['followers_total']),
            $this->fmt($stats['new_followers']),
            $this->fmt($stats['engagements']),
            $this->fmt($stats['posts_published']),
            $measuredAt,
        ));

        // Der Export ist eine Tageszeitreihe → weniger Tage als der Monat hat heisst Teilmonat.
        $daysInMonth = (int) date('t', strtotime($month . '-01'));
        if ($stats['days'] > 0 && $stats['days'] < $daysInMonth) {
            $io->warning(sprintf(
                'Der Export deckt nur %d von %d Tagen im %s ab — die Zahlen sind entsprechend '
                . 'zu niedrig. Für den vollen Monat neu exportieren.',
                $stats['days'],
                $daysInMonth,
                $month,
            ));
        }

        return Command::SUCCESS;
    }

    /** Neuester XLSX-Export im Ordner; Dateien mit dem Monat im Namen zuerst. */
    private function findExport(string $dir, string $month): ?string
    {
        if (!is_dir($dir)) {
            return null;
        }
        [$y, $m] = explode('-', $month);
        $matches = [];
        foreach (glob("{$dir}/*.xlsx") ?: [] as $path) {
            $base = basename($path);
            // LinkedIn benennt nach Zeitraum: "..._2026-07-01_2026-07-31.xlsx"
            $score = (stripos($base, "{$y}-{$m}") !== false || stripos($base, "{$m}.{$y}") !== false) ? 1 : 0;
            $matches[] = ['path' => $path, 'score' => $score, 'mtime' => filemtime($path)];
        }
        if (!$matches) {
            return null;
        }
        usort($matches, static fn($a, $b) => [$b['score'], $b['mtime']] <=> [$a['score'], $a['mtime']]);
        return $matches[0]['path'];
    }

    /**
     * Anzeigename des Kanals: bevorzugt aus der Kunden-Config (`social.linkedin`), sonst
     * aus dem Dateinamen ("AggregateAnalytics_Nick Weisser_2026-07-01_…" → "Nick Weisser").
     * @param array<string,mixed> $cfg
     */
    private function accountLabel(array $cfg, string $file): string
    {
        $fromCfg = $cfg['social']['linkedin'] ?? null;
        if (is_array($fromCfg)) {
            $fromCfg = $fromCfg[0] ?? null;
        }
        if (is_string($fromCfg) && trim($fromCfg) !== '') {
            return trim($fromCfg);
        }
        if (preg_match('/^AggregateAnalytics_(.+?)_\d{4}-\d{2}-\d{2}/', basename($file), $m)) {
            return trim($m[1]);
        }
        return 'LinkedIn';
    }

    private function fmt(?int $n): string
    {
        return $n === null ? '—' : number_format($n, 0, ',', '\'');
    }
}
