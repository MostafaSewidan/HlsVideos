{{-- CDN fallback (Cloudflare -> our backup server), shared by the Plyr and Video.js players. --}}
@php
    $cdnFallback = config('hls-videos.cdn_fallback', []);
    $cdnConfig = [
        'enabled' => ($cdnFallback['enabled'] ?? true) && filled($cdnFallback['backup_domain'] ?? null),
        'hosts' => [
            'primary' => config('hls-videos.storage_stream_domain'),
            'backup' => $cdnFallback['backup_domain'] ?? null,
        ],
        'probeTimeoutMs' => (int) ($cdnFallback['thumb_probe_timeout_ms'] ?? 2000),
        'probePath' => ltrim((string) ($cdnFallback['probe_path'] ?? 'cdn-probe.gif'), '/'),
        'probeMaxMs' => (int) ($cdnFallback['probe_max_ms'] ?? 8000),
        'reportUrl' => ($cdnFallback['report']['enabled'] ?? true) && \Illuminate\Support\Facades\Route::has('hls.videos.cdn-switch')
            ? route('hls.videos.cdn-switch')
            : null,
        'videoId' => isset($video) ? $video->id : null,
        'authToken' => isset($authToken) ? $authToken : null,
    ];
@endphp
<script>
    /*
     * CDN fallback: Cloudflare (primary) -> our backup server (backup).
     * Both CDNs serve the same paths, so using the backup is just swapping the host.
     * The CDN is picked once, before the video loads (chooseStartCdn), and stays
     * for the whole page. Nothing switches CDN while the video plays. Opening the
     * video again (or another video) runs the test again.
     */
    const CdnFallback = (function(cfg) {
        let current = 'primary';

        // Older versions remembered the backup on the device. Drop that.
        try {
            localStorage.removeItem('hls_cdn_preference');
        } catch (e) {}

        function hostOf(url) {
            try {
                return new URL(url, window.location.href).host;
            } catch (e) {
                return null;
            }
        }

        function isCdnUrl(url) {
            const host = hostOf(url);
            return !!host && (host === cfg.hosts.primary || host === cfg.hosts.backup);
        }

        // Point a CDN url at the CDN currently in use. Other urls are returned as-is.
        function rewrite(url) {
            if (!cfg.enabled || !isCdnUrl(url)) return url;
            const target = cfg.hosts[current];
            const host = hostOf(url);
            if (host === target) return url;
            const parsed = new URL(url, window.location.href);
            parsed.host = target;
            return parsed.toString();
        }

        // Our own playlist urls (master / vd.m3u8): add ?cdn=backup so the server
        // writes backup segment links. Used by the native (iOS) player.
        function withCdnParam(url) {
            if (!cfg.enabled || !url) return url;
            try {
                const parsed = new URL(url, window.location.href);
                if (current === 'backup') parsed.searchParams.set('cdn', 'backup');
                else parsed.searchParams.delete('cdn');
                return parsed.toString();
            } catch (e) {
                return url;
            }
        }

        // Moves to the backup, once (only chooseStartCdn calls it). Returns false
        // when already on it.
        function switchCdn(details) {
            if (window.PlayerLog) PlayerLog.add(canSwitch() ? 'cdn.switch' : 'cdn.switch_refused', details || null);
            if (!canSwitch()) return false;
            current = 'backup';
            console.warn('[CDN] switching primary -> backup', details);
            report('primary', 'backup', details || {});
            return true;
        }

        function canSwitch() {
            return cfg.enabled && current === 'primary';
        }

        function report(from, to, details) {
            if (!cfg.reportUrl || !cfg.videoId) return;
            const headers = {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            };
            if (cfg.authToken) headers['Authorization'] = cfg.authToken;
            try {
                fetch(cfg.reportUrl, {
                    method: 'POST',
                    headers: headers,
                    keepalive: true,
                    body: JSON.stringify({
                        video_id: cfg.videoId,
                        from_cdn: from,
                        to_cdn: to,
                        reason: details.reason || 'unknown',
                        http_status: details.httpStatus ?? null,
                        failed_url: details.url || null,
                        player: details.player || 'hlsjs',
                        position_seconds: details.position ?? null
                    })
                }).catch(function() {});
            } catch (e) {}
        }

        if (window.PlayerLog) {
            PlayerLog.add('cdn.config', {
                enabled: cfg.enabled,
                primary: cfg.hosts.primary,
                backup: cfg.hosts.backup,
                probeTimeoutMs: cfg.probeTimeoutMs,
                reports: !!cfg.reportUrl
            });
        }

        return {
            enabled: cfg.enabled,
            config: cfg,
            current: function() {
                return current;
            },
            isCdnUrl: isCdnUrl,
            rewrite: rewrite,
            withCdnParam: withCdnParam,
            switchCdn: switchCdn,
            canSwitch: canSwitch
        };
    })(@json($cdnConfig));

    // Picks the CDN for this page, before the video loads: probePath is requested
    // from both CDNs at the same time.
    // - Cloudflare answers                              -> start on Cloudflare,
    // - the backup answers, and Cloudflare doesn't
    //   within probeTimeoutMs after it (or fails)        -> start on the backup (the one switch),
    // - neither answers within probeMaxMs (offline)     -> start on Cloudflare as usual.
    // Any HTTP answer counts, even a 404: this tests that the host is reachable.
    // fetch + abort, not an <img>: a request to a blocked host hangs for minutes,
    // and an image still loading keeps the page from finishing loading.
    // The poster is set only after this, on the CDN chosen (setPoster), so the
    // page never waits on a Cloudflare image either. player = 'hlsjs' | 'native' | 'mp4'.
    function chooseStartCdn(posterUrl, player, setPoster) {
        const cfg = CdnFallback.config;
        const showPoster = function() {
            if (posterUrl) setPoster(CdnFallback.rewrite(posterUrl));
        };
        if (!CdnFallback.enabled || !cfg.probeTimeoutMs || !cfg.probePath || typeof fetch !== 'function') {
            if (window.PlayerLog) PlayerLog.add('cdn.probe_skipped', { enabled: CdnFallback.enabled, probePath: cfg.probePath || null, fetch: typeof fetch === 'function' });
            showPoster();
            return Promise.resolve();
        }

        const bucket = Math.floor(Date.now() / 60000); // new url every minute: no cached answer

        function probe(which) {
            const url = 'https://' + cfg.hosts[which] + '/' + cfg.probePath + '?m=' + bucket;
            const controller = typeof AbortController === 'function' ? new AbortController() : null;
            const started = Date.now();
            const promise = fetch(url, {
                mode: 'no-cors',
                cache: 'no-store',
                credentials: 'omit',
                signal: controller ? controller.signal : undefined
            }).then(function() {
                return { ok: true, ms: Date.now() - started };
            }, function(e) {
                return { ok: false, ms: Date.now() - started, error: e && e.name };
            }).then(function(result) {
                if (window.PlayerLog) PlayerLog.add('cdn.probe', Object.assign({ cdn: which, url: url }, result));
                return result;
            });

            return {
                url: url,
                promise: promise,
                abort: function() {
                    if (controller) controller.abort();
                }
            };
        }

        return new Promise(function(resolve) {
            const primary = probe('primary');
            const backup = probe('backup');
            let done = false;
            let primaryFailed = false;
            let backupOk = false;
            let graceTimer = null;

            function finish(cdn, reason) {
                if (done) return;
                done = true;
                clearTimeout(graceTimer);
                clearTimeout(maxTimer);
                if (window.PlayerLog) PlayerLog.add('cdn.probe_result', { start: cdn, reason: reason });
                if (cdn === 'backup') {
                    primary.abort();
                    CdnFallback.switchCdn({
                        reason: 'probe_' + reason,
                        player: player,
                        url: primary.url,
                        httpStatus: null,
                        position: 0
                    });
                }
                showPoster();
                resolve();
            }

            const maxTimer = setTimeout(function() {
                primary.abort();
                backup.abort();
                finish('primary', 'no_answer');
            }, Math.max(cfg.probeMaxMs, cfg.probeTimeoutMs));

            primary.promise.then(function(r) {
                if (r.ok) return finish('primary', 'primary_ok');
                primaryFailed = true;
                if (backupOk) finish('backup', 'primary_failed');
            });
            backup.promise.then(function(r) {
                if (!r.ok) {
                    if (primaryFailed) finish('primary', 'both_failed');
                    return;
                }
                backupOk = true;
                if (primaryFailed) return finish('backup', 'primary_failed');
                graceTimer = setTimeout(function() {
                    finish('backup', 'primary_slow');
                }, cfg.probeTimeoutMs);
            });
        });
    }
</script>
