# CDN fallback (Cloudflare → backup server)

Some networks in Egypt sometimes can't reach the Cloudflare stream domain
(`storage_stream_domain`, e.g. `stepsio-stream.org`). Before a video loads, the
player tests Cloudflare and our backup server (`cdn_fallback.backup_domain`,
`streamer.stepsio.com`) and plays the whole video from the one it picked.

The backup is an nginx reverse proxy + cache on a Hetzner server (managed in
Ploi, site `streamer.stepsio.com`). It pulls from `stepsio-stream.org` (R2 behind
Cloudflare) on a cache miss, so students reach it without going through
Cloudflare. It used to be a Bunny pull zone on `stream.stepsio.com`; that
hostname still points to Bunny, so it must not be used as `backup_domain`.

## How it works

Playlists (`index.m3u8`, `vd.m3u8`) and `secret.key` always come from our API.
Only segments (`.ts`), the poster, and direct mp4 files come from the CDN.

1. Before the video loads, the page requests `probe_path` (`cdn-probe.gif`) from
   both CDNs at the same time (`chooseStartCdn` in `_cdn-fallback.blade.php`).
   Any HTTP answer counts, even a 404: it tests that the host can be reached.
   - Cloudflare answers: play from Cloudflare.
   - The backup answers first: Cloudflare gets `thumb_probe_timeout_ms` (2s) more.
     If it still hasn't answered (or it failed), play from the backup.
   - Neither answers within `probe_max_ms` (offline): play from Cloudflare.
2. On the backup:
   - HLS (hls.js and native iOS): the stream url gets `?cdn=backup`. The server then
     writes backup segment links into `vd.m3u8`, and the master carries the param
     to every quality.
   - mp4 and the poster: the host in the url is swapped.
3. After that, playback is the player's own code, as it was before the fallback.
   Nothing watches errors or stalls to switch CDN while playing, and hls.js runs
   with its default settings. Closing the video and opening it again (or opening
   another video) runs the test again. Nothing is remembered on the device.

Custom headers (`Authorization`, `Password`, `Version`) are sent only to our API,
not to CDN hosts. They aren't needed there, and they would force a CORS preflight.

## Reporting

Every time the test picks the backup, the player sends it to `POST /hls/videos/cdn-switch` (route
`hls.videos.cdn-switch`, outside the `web` group). `ReportCdnSwitchJob` then sends it
from the queue as a signed webhook to steps_monitoring `POST /hooks/cdn-switch`
(`X-Autoscaler-Timestamp`, `X-Autoscaler-Signature: sha256=HMAC("<ts>.<body>")`).
If the webhook isn't configured, the event is written to the log instead.

## Configuration (`hls-videos.cdn_fallback`)

| Key | Env | Default |
|---|---|---|
| `enabled` | `HLS_VIDEO_CDN_FALLBACK` | `true` |
| `backup_domain` | `HLS_VIDEO_STREAM_BACKUP_URL` | `streamer.stepsio.com` (empty = off) |
| `thumb_probe_timeout_ms` | `HLS_VIDEO_CDN_PROBE_MS` | `2000` (0 = no test, always Cloudflare) |
| `probe_path` | `HLS_VIDEO_CDN_PROBE_PATH` | `cdn-probe.gif` |
| `probe_max_ms` | `HLS_VIDEO_CDN_PROBE_MAX_MS` | `8000` |
| `report.enabled` | `HLS_VIDEO_CDN_REPORT` | `true` |
| `report.middleware` | – | `['throttle:30,1']`. Never `web`. |
| `report.user_guards` | – | `[]` (base_backend: `['api-client']`) |
| `report.webhook_url` | `HLS_VIDEO_CDN_SWITCH_WEBHOOK_URL` | – |
| `report.webhook_secret` | `HLS_VIDEO_CDN_SWITCH_WEBHOOK_SECRET` | – (same value as steps_monitoring `CDN_SWITCH_WEBHOOK_SECRET`) |
| `report.queue` | `HLS_VIDEO_CDN_SWITCH_QUEUE` | `default` |

With `config:cache`, the app's own `config/hls-videos.php` must contain this section.

## Backup server checklist

The nginx config lives on the server, not in this repo (Ploi → server `cdn` →
site `streamer.stepsio.com` → nginx config).

- Same paths as the R2 public bucket:
  `https://streamer.stepsio.com/<media_folder>/<video>/<quality>/index-0.ts`, the
  thumbnail, and `temp-videos/...` for mp4. nginx proxies everything to
  `https://stepsio-stream.org` with `Host` and SNI set to that name.
- CORS: every response carries `Access-Control-Allow-Origin: *` (hls.js loads
  segments with XHR). The headers are set once at `server` level, so a `location`
  must not use `add_header`, or it drops them all.
- Cache: `proxy_cache hls`, key `$uri` (query strings ignored), segments 30 days,
  playlists 1 hour, 404s 1 minute. `X-Cache` shows HIT/MISS.
- Disk: the cache has its own volume. `/etc/nginx/conf.d/hls-cache.conf`:
  `proxy_cache_path /mnt/HC_Volume_107261624/hls levels=1:2 keys_zone=hls:200m
  max_size=170g min_free=15g inactive=14d use_temp_path=off;`. A volume ~90% full
  is normal: the cache is full and nginx drops the least used files.
- Check: `curl -I https://streamer.stepsio.com/<path to a segment>` twice. Expect
  `200`, `access-control-allow-origin: *`, and `x-cache: MISS` then `HIT`.
- Test: block `stepsio-stream.org` (DevTools → Network request blocking, or
  `/etc/hosts`) and open a video. Expect a single `[CDN] switching primary -> backup`
  in the console about 2s after the page opens, the whole video playing from
  `streamer.stepsio.com`, and one event in steps_monitoring.
