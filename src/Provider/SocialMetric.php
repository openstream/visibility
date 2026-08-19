<?php

declare(strict_types=1);

namespace Openstream\Visibility\Provider;

/**
 * Ein normalisierter Social-Media-Messwert der EIGENEN Kunden-Kanäle (eine Zeile in
 * `social_metrics`). measured_at wird beim Schreiben gesetzt (Zeitreihe).
 *
 * viewsTotal ist der kumulierte Lifetime-Zähler der Plattform; die Monats-Views leitet
 * der Report aus der Differenz zweier Stände ab.
 */
final class SocialMetric
{
    public function __construct(
        public readonly string $platform,     // youtube | tiktok | instagram | linkedin
        public readonly string $account,      // Kanal-ID/Handle/URL (Anzeige + Zuordnung)
        public readonly ?int $followers,      // Subscriber/Follower
        public readonly ?int $viewsTotal,     // kumulierte Lifetime-Views (Data API; Monats-Views via Delta)
        public readonly ?int $postsTotal,     // kumulierte Anzahl Videos/Posts (falls verfügbar)
        public readonly string $source,       // youtube_data_api | youtube_analytics | instagram_graph | tiktok_api | linkedin_export
        public readonly ?int $monthlyViews = null, // echte Monats-Views (Analytics/Insights); sonst null
        public readonly ?int $monthlyPosts = null, // im Monat veröffentlichte Posts, wenn die Quelle
                                                   // sie direkt liefert (LinkedIn-Export); sonst null
                                                   // → Report bildet das Delta aus postsTotal
        public readonly ?int $engagements = null,  // Interaktionen im Monat (Likes+Kommentare+Shares)
        public readonly ?int $profileViews = null, // Profilaufrufe im Monat (TikTok-Studio-Export)
    ) {}
}
