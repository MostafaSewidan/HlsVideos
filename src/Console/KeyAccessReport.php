<?php

namespace HlsVideos\Console;

use HlsVideos\Services\KeyAccessLog;
use HlsVideos\Services\VideoKeyGuard;
use Illuminate\Console\Command;

/**
 *   php artisan hls-videos:key-report
 *   php artisan hls-videos:key-report --days=1 --tenant=52
 *
 * Who asked for playlists and keys while key protection was on, for every tenant
 * at once. Run it before switching "log" to "enforce": each refused row is a
 * request that will get a 403.
 */
class KeyAccessReport extends Command
{
    protected $signature = 'hls-videos:key-report
        {--days=7 : how many days back, today included}
        {--tenant= : only this tenant id}
        {--top=20 : viewers listed by keys asked for}
        {--samples=20 : refused requests listed}';

    protected $description = 'Playlist and key requests: allowed, refused and why, and the viewers asking for the most keys';

    public function handle(): int
    {
        $days = [];
        for ($i = 0; $i < max(1, (int) $this->option('days')); $i++) {
            $days[] = now()->subDays($i)->format('Ymd');
        }
        $tenant = $this->option('tenant');

        $this->info('Mode: '.VideoKeyGuard::mode());

        $rows = array_filter(KeyAccessLog::counts($days), fn ($r) => $tenant === null || $r['tenant'] === (string) $tenant);
        if (! $rows) {
            $this->warn('No requests recorded.');

            return self::SUCCESS;
        }

        $summary = [];
        $refused = [];
        foreach ($rows as $r) {
            $allowed = in_array($r['outcome'], KeyAccessLog::ALLOWED, true);
            $summary[$r['target']][$allowed ? 'allowed' : 'refused'] = ($summary[$r['target']][$allowed ? 'allowed' : 'refused'] ?? 0) + $r['count'];
            if (! $allowed) {
                $refused[] = $r;
            }
        }
        ksort($summary);

        $this->table(['Request', 'Allowed', 'Refused', 'Refused %'], array_map(function ($target, $n) {
            $n += ['allowed' => 0, 'refused' => 0];

            return [$target, $n['allowed'], $n['refused'], round(100 * $n['refused'] / ($n['allowed'] + $n['refused']), 2)];
        }, array_keys($summary), $summary));

        if ($refused) {
            usort($refused, fn ($a, $b) => $b['count'] <=> $a['count']);
            $this->line('');
            $this->info('Refused, by reason');
            $this->table(['Tenant', 'Request', 'Reason', 'Player', 'Count'], array_map(
                fn ($r) => [$r['tenant'], $r['target'], $r['outcome'], $r['player'], $r['count']],
                array_slice($refused, 0, 50)
            ));

            $samples = array_filter(KeyAccessLog::refused($days), fn ($r) => $tenant === null || $r['tenant'] === (string) $tenant);
            $this->line('');
            $this->info('Last refused requests');
            foreach (array_slice($samples, 0, (int) $this->option('samples')) as $r) {
                $this->line("  {$r['at']}  tenant {$r['tenant']}  {$r['target']} {$r['reason']}  video {$r['video']}  ip {$r['ip']}".($r['auth'] ? '  +Authorization' : '')."  {$r['ua']}");
            }
        }

        $viewers = array_filter(
            KeyAccessLog::topViewers($days, $tenant === null ? (int) $this->option('top') : PHP_INT_MAX),
            fn ($member) => $tenant === null || strpos($member, "{$tenant}|") === 0,
            ARRAY_FILTER_USE_KEY
        );
        if ($viewers) {
            $this->line('');
            $this->info('Most keys asked for in one day (s = student, a = admin)');
            $viewers = array_slice($viewers, 0, (int) $this->option('top'), true);
            $this->table(['Tenant', 'Viewer', 'Keys'], array_map(
                fn ($member, $count) => [...explode('|', $member, 2), $count],
                array_keys($viewers),
                $viewers
            ));
        }

        return self::SUCCESS;
    }
}
