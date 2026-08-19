<?php

declare(strict_types=1);

namespace Openstream\Visibility\Command;

use Openstream\Visibility\App;
use Openstream\Visibility\Database\ClientRepository;
use Openstream\Visibility\Onboarding\TikTokStudioImporter;
use Openstream\Visibility\Provider\SocialMetric;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Yaml\Yaml;

/**
 * Importiert den TikTok-Studio-CSV-Export in `social_metrics`. Die Display API liefert
 * nur kumulierte Lifetime-Views (Monatswert nur als Delta schätzbar) und gar keine
 * Interaktionen — dieser Export hat die echten Tageswerte inkl. Profilaufrufen, Likes,
 * Kommentaren und Shares.
 *
 * Export: TikTok Studio → Analytics → Übersicht → "Daten herunterladen".
 * Datei ablegen unter storage/raw/<slug>/tiktok_studio/ ; Monat über --month.
 */
#[AsCommand(name: 'import-tiktok', description: 'TikTok-Studio-CSV (echte Monats-Views) in social_metrics importieren')]
final class ImportTikTokCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('client', null, InputOption::VALUE_REQUIRED, 'Kunden-Slug');
        $this->addOption('month', null, InputOption::VALUE_REQUIRED, 'Berichtsmonat (Y-m), Default aktueller Monat');
        $this->addOption('file', null, InputOption::VALUE_REQUIRED, 'CSV-Pfad (überschreibt die Auto-Erkennung)');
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

        $io->title("TikTok-Import: {$slug} — {$month}");

        $dir = $app->storagePath("raw/{$slug}/tiktok_studio");
        $file = $input->getOption('file') ?: $this->findExport($dir, $month);
        if (!$file || !is_file($file)) {
            $io->error("Kein TikTok-Studio-Export für {$month} in {$dir} gefunden.");
            $io->note('Export in TikTok Studio → Analytics → Übersicht → "Daten herunterladen". '
                . 'Datei in den Ordner legen; der Monat wird über --month zugeordnet.');
            return Command::FAILURE;
        }

        $account = $this->accountLabel($cfg);

        $io->section('Verwendete Datei');
        $io->listing([basename($file) . "  → Kanal: {$account}"]);

        try {
            $stats = (new TikTokStudioImporter())->monthlyStats($file, $month);
        } catch (\Throwable $e) {
            $io->error('Export nicht lesbar: ' . $e->getMessage());
            return Command::FAILURE;
        }

        if ($stats['views'] === null) {
            $io->error("Im Export standen keine Tageszeilen für {$month} — falscher Monat oder falsche Datei?");
            return Command::FAILURE;
        }

        // Echte Monats-Views aus dem Export: überschreiben die Delta-Schätzung der Display API
        // (COALESCE in saveSocialMetrics lässt Follower/views_total der API-Zeile bestehen).
        $measuredAt = date('Y-m-t', strtotime($month . '-01'));
        $repo->saveSocialMetrics($clientId, [
            new SocialMetric(
                platform: 'tiktok',
                account: $account,
                followers: null,
                viewsTotal: null,
                postsTotal: null,
                source: 'tiktok_studio_csv',
                monthlyViews: $stats['views'],
                engagements: $stats['engagements'],
                profileViews: $stats['profile_views'],
            ),
        ], $measuredAt);

        $io->success(sprintf(
            'TikTok importiert: %s Views, %s Profilaufrufe, %s Interaktionen '
            . '(%s Likes, %s Kommentare, %s Shares), Stand %s.',
            $this->fmt($stats['views']),
            $this->fmt($stats['profile_views']),
            $this->fmt($stats['engagements']),
            $this->fmt($stats['likes']),
            $this->fmt($stats['comments']),
            $this->fmt($stats['shares']),
            $measuredAt,
        ));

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

    /** Neuester CSV-Export im Ordner; Dateien mit dem Monat im Namen zuerst. */
    private function findExport(string $dir, string $month): ?string
    {
        if (!is_dir($dir)) {
            return null;
        }
        $matches = [];
        foreach (glob("{$dir}/*.csv") ?: [] as $path) {
            // TikTok benennt nach Start-Datum: "Overview_2026-07-01_….csv"
            $score = stripos(basename($path), $month) !== false ? 1 : 0;
            $matches[] = ['path' => $path, 'score' => $score, 'mtime' => filemtime($path)];
        }
        if (!$matches) {
            return null;
        }
        usort($matches, static fn($a, $b) => [$b['score'], $b['mtime']] <=> [$a['score'], $a['mtime']]);
        return $matches[0]['path'];
    }

    /** Handle aus der Kunden-Config; muss zur API-Zeile passen, damit beide dieselbe DB-Zeile treffen. */
    private function accountLabel(array $cfg): string
    {
        $h = $cfg['social']['tiktok'] ?? null;
        if (is_array($h)) {
            $h = $h[0] ?? null;
        }
        return is_string($h) && trim($h) !== '' ? trim($h) : 'TikTok';
    }

    private function fmt(?int $n): string
    {
        return $n === null ? '—' : number_format($n, 0, ',', '\'');
    }
}
