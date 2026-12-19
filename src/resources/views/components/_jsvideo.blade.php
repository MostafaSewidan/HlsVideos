{{-- First, so a player script that fails to load is logged too. --}}
@include('hls-videos::components._player-debug')
{{-- Pinned: @latest changed hls.js for every student, untested, on each release. --}}
<script src="{{ rtrim(config('hls-videos.npm_cdn', 'https://unpkg.com'), '/') }}/hls.js@1.7.3/dist/hls.min.js"></script>
<script src="https://cdn.plyr.io/3.7.8/plyr.polyfilled.js"></script>

@include('hls-videos::components._cdn-fallback')

{{-- Defines HlsKeyExchange. --}}
@include('hls-videos::components._key-exchange')
@php
    $videoType = isset($videoType) ? $videoType : 'hls';
@endphp
<script>
    const videoType = '{{ $videoType }}';
    const AUTOPLAY = @json((bool) config('hls-videos.autoplay', true));

    // Plays as soon as there is something to play. The WebView may refuse without
    // a tap (autoplay policy): then the student presses play as before.
    function autoplayWhenReady(video) {
        if (!AUTOPLAY) return;
        let tried = false;

        function tryPlay() {
            if (tried || !video.paused) return;
            tried = true;
            const result = video.play();
            if (result && result.then) {
                result.then(function() {
                    PlayerLog.add('player.autoplay', { ok: true, t: video.currentTime });
                }, function(e) {
                    PlayerLog.add('player.autoplay', { ok: false, error: e && e.name, message: e && e.message });
                });
            }
        }
        video.addEventListener('canplay', tryPlay, { once: true });
        if (video.readyState >= 3) tryPlay();
    }

    async function parseM3U8Manifest(url) {
        try {
            const response = await fetch(url);
            const manifestText = await response.text();

            const qualities = [];
            const lines = manifestText.split('\n');

            for (let i = 0; i < lines.length; i++) {
                const line = lines[i].trim();

                // Look for stream info lines
                if (line.startsWith('#EXT-X-STREAM-INF:')) {
                    // Extract resolution
                    const resolutionMatch = line.match(/RESOLUTION=(\d+)x(\d+)/);
                    // Extract bandwidth for sorting
                    const bandwidthMatch = line.match(/BANDWIDTH=(\d+)/);

                    if (resolutionMatch) {
                        const width = parseInt(resolutionMatch[1]);
                        const height = parseInt(resolutionMatch[2]);
                        const bandwidth = bandwidthMatch ? parseInt(bandwidthMatch[1]) : 0;

                        // Get the variant URL (next non-comment line)
                        let variantUrl = '';
                        for (let j = i + 1; j < lines.length; j++) {
                            if (!lines[j].trim().startsWith('#')) {
                                variantUrl = lines[j].trim();
                                break;
                            }
                        }

                        // Make absolute URL if needed
                        if (variantUrl && !variantUrl.startsWith('http')) {
                            const baseUrl = url.substring(0, url.lastIndexOf('/') + 1);
                            variantUrl = baseUrl + variantUrl;
                        }

                        qualities.push({
                            height: height,
                            width: width,
                            bandwidth: bandwidth,
                            url: variantUrl
                        });
                    }
                }
            }

            // Sort by height (quality) descending
            qualities.sort((a, b) => b.height - a.height);

            // Remove duplicates based on height
            const uniqueQualities = qualities.filter((q, index, self) =>
                index === self.findIndex((t) => t.height === q.height)
            );

            return uniqueQualities;
        } catch (error) {
            console.error('Error parsing M3U8:', error);
            return [];
        }
    }

    function shouldUseWorker() {
        // 1. هل يدعم المتصفح Web Workers؟
        if (typeof Worker === 'undefined') return false;

        // 2. عدد الأنوية إن كانت متوفرة (heuristic)
        const cores = navigator.hardwareConcurrency || 1;
        if (cores >= 3) return true; // أجهزة حديثة غالبًا

        // 3. userAgent heuristics للـ Android WebView / أجهزة قديمة
        const ua = navigator.userAgent || '';
        // علامات WebView القديمة: "wv" أو "Version/<android_version>" أو قديمة Android 4/5
        const isAndroid = /Android/.test(ua);
        const isWV = /\bwv\b/i.test(ua); // Android WebView has "wv"
        const androidOld = /Android\s([0-9])/.exec(ua);
        const androidMajor = androidOld ? parseInt(androidOld[1], 10) : 999;

        if (isAndroid && (isWV || androidMajor <= 5)) {
            return false; // منع استخدام workers في WebView القديمة / اندرويد القديم
        }

        // 4. كخيار افتراضي: استخدم worker لو لم يظهر سبب لرفضه
        return true;
    }

    async function videoPlayerIoRun(source = null) {
        const video = document.getElementById("player");
        if (!video) return;

        // The CDN is picked once, before playing (chooseStartCdn). On the backup the
        // master url carries ?cdn=backup, and the server writes backup segment links
        // into every quality playlist. Nothing below switches CDN while playing.
        const videoSource = CdnFallback.withCdnParam(source ?? video.dataset.src ?? video.querySelector("source").src);
        video.removeAttribute("data-src");

        // Try HLS.js first (works in most WebViews)
        if (Hls.isSupported()) {

            @if (auth('admin')->check())
                const hls = new Hls();
            @else
                const hls = new Hls({
                    xhrSetup: function(xhr, url) {
                        // Segments on the CDN get no custom headers: they would force a
                        // CORS preflight the CDN may refuse.
                        if (CdnFallback.isCdnUrl(url)) return;
                        @if (isset($authToken))
                            xhr.setRequestHeader("Authorization",
                                "{{ isset($authToken) ? $authToken : null }}");
                        @endif
                        @if (isset($password))
                            xhr.setRequestHeader("Password",
                                "{{ isset($password) ? $password : null }}");
                        @endif
                        @if (isset($version))
                            xhr.setRequestHeader("Version", "{{ isset($version) ? $version : null }}");
                        @endif
                        xhr.setRequestHeader("Accept", "application/json");
                    }
                });
            @endif
            HlsKeyExchange.attach(hls);
            PlayerLog.attachHls(hls, 'plyr');

            hls.loadSource(videoSource);
            hls.attachMedia(video);

            hls.on(Hls.Events.MANIFEST_PARSED, function() {
                const availableQualities = hls.levels
                    .map(l => l.height)
                    .filter((v, i, a) => a.indexOf(v) === i)
                    .sort((a, b) => b - a);

                initPlyr(availableQualities, hls, null);
            });

            hls.on(Hls.Events.ERROR, function(event, data) {
                if (data.fatal) {
                    console.error('Fatal HLS error, falling back to native:', data);
                    fallbackToNative(HlsKeyExchange.nativeUrl(videoSource));
                }
            });
        }
        // Native HLS with manual quality parsing
        else if (video.canPlayType("application/vnd.apple.mpegurl")) {
            PlayerLog.add('player.native', { reason: 'no_hlsjs_support' });

            // Parse manifest to get quality levels
            const nativeSource = HlsKeyExchange.nativeUrl(videoSource);
            const qualities = await parseM3U8Manifest(nativeSource);

            // Set initial source
            video.src = nativeSource;

            // once: a quality change loads a new src (and fires this again), and
            // must not set up the player a second time.
            video.addEventListener("loadedmetadata", () => {
                const qualityHeights = qualities.map(q => q.height);
                initPlyr(qualityHeights, null, qualities);
            }, {
                once: true
            });
        }
    }

    async function fallbackToNative(videoSource) {
        const video = document.getElementById("player");
        PlayerLog.add('player.native', { reason: 'hlsjs_fatal_error' });

        if (video.canPlayType("application/vnd.apple.mpegurl")) {

            const qualities = await parseM3U8Manifest(videoSource);

            video.src = videoSource;

            // once: a quality change loads a new src (and fires this again), and
            // must not set up the player a second time.
            video.addEventListener("loadedmetadata", () => {
                const qualityHeights = qualities.map(q => q.height);
                initPlyr(qualityHeights, null, qualities);
            }, {
                once: true
            });
        }
    }

    function isIOS() {
        return /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;
    }

    function initNativePlayer() {
        const video = document.getElementById("player");
        const loader = document.getElementById("video-loader");
        const isIos = isIOS();

        const i18n_ar = {
            restart: "إعادة التشغيل",
            rewind: "رجوع 10 ثواني",
            play: "تشغيل",
            pause: "إيقاف مؤقت",
            fastForward: "تقديم 10 ثواني",
            seek: "تخطي",
            seekLabel: "{seektime} ثانية",
            played: "تم التشغيل",
            buffered: "تم التحميل المؤقت",
            currentTime: "الوقت الحالي",
            duration: "المدة",
            volume: "الصوت",
            mute: "كتم الصوت",
            unmute: "إلغاء الكتم",
            enableCaptions: "تشغيل الترجمة",
            disableCaptions: "إيقاف الترجمة",
            download: "تحميل",
            enterFullscreen: "ملء الشاشة",
            exitFullscreen: "الخروج من ملء الشاشة",
            frameTitle: "مشغل للفيديو",
            captions: "الترجمة",
            settings: "الإعدادات",
            menuBack: "رجوع",
            speed: "السرعة",
            normal: "عادي",
            quality: "الجودة",
            loop: "تشغيل متكرر",
            auto: "تلقائي",
        };

        const controls = [
            "play-large",
            "rewind",
            "play",
            "fast-forward",
            "progress",
            "current-time",
            "duration",
            "mute",
            "volume",
            "settings"
        ];

        // Add fullscreen based on your condition
        @if ((isset($fullScreenStatus) && $fullScreenStatus == 'on') || !isset($fullScreenStatus))
            controls.push("fullscreen");
        @endif

        settingsOptions = ["speed", "captions"];

        let data = {
            i18n: "{{ app()->getLocale() }}" === "ar" ? i18n_ar : {},
            controls: controls,
            settings: settingsOptions,
            tooltips: {
                controls: true,
                seek: true
            }
        };

        const player = new Plyr(video, data);
        PlayerLog.attachPlyr(player);

        player.on('ready', (event) => {
            if (loader) {
                loader.style.display = "none";
            }
        });

        @if (isset($fullScreenStatus) && $fullScreenStatus == 'off')
            if (isIOS()) {
                document.querySelector('.plyr').style.height = "100%";
            } else {
                document.querySelector('.plyr').style.height = "95%";
            }
            document.addEventListener('dblclick', function(event) {
                player.fullscreen.exit();
            });
            player.on('enterfullscreen', () => {
                if (player.fullscreen.active) {
                    player.fullscreen.exit();
                }
            });
            player.on('play', function() {
                if (window.PlayerState) PlayerState.postMessage('Playing');
            });

            player.on('pause', function() {
                if (window.PlayerState) PlayerState.postMessage('Paused');
            });
            player.on('controlsshown', (event) => {
                if (window.Controls) Controls.postMessage('controlsshown');
            });
            player.on('controlshidden', (event) => {
                if (window.Controls) Controls.postMessage('controlshidden');
            });
        @endif
    }

    function adjustContainerForPortrait(video) {
        if (video.videoHeight > video.videoWidth) {
            const container = video.closest('.video-container');
            if (container) {
                container.style.aspectRatio = `${video.videoWidth} / ${video.videoHeight}`;
            }
        }
    }

    document.addEventListener("DOMContentLoaded", function() {
        const video = document.getElementById("player");
        if (video) {

            video.addEventListener('loadedmetadata', function() {
                adjustContainerForPortrait(video);
            });

            PlayerLog.attachMedia(video, 'plyr');
            PlayerLog.add('player.start', {
                player: 'plyr',
                videoType: videoType,
                hlsLoaded: typeof Hls !== 'undefined',
                hlsVersion: typeof Hls !== 'undefined' ? Hls.version : null,
                hlsSupported: typeof Hls !== 'undefined' ? Hls.isSupported() : null,
                plyrLoaded: typeof Plyr !== 'undefined',
                poster: video.dataset.poster || null,
                autoplay: AUTOPLAY
            });

            const isHls = videoType === 'hls';
            const player = isHls ? (Hls.isSupported() ? 'hlsjs' : 'native') : 'mp4';

            // Test both CDNs first and pick the one to play from. This is the only
            // CDN decision: playback itself never switches.
            chooseStartCdn(video.dataset.poster || null, player, function(url) {
                video.poster = url;
            }).then(function() {
                autoplayWhenReady(video);
                if (isHls) {
                    videoPlayerIoRun();
                } else {
                    startMp4(video);
                }
            });
        }
    });

    // Direct mp4 from the CDN: plays from the CDN picked by chooseStartCdn.
    function startMp4(video) {
        const mp4Source = video.querySelector('source');
        if (mp4Source && CdnFallback.isCdnUrl(mp4Source.src)) {
            const preferred = CdnFallback.rewrite(mp4Source.src);
            if (preferred !== mp4Source.src) {
                mp4Source.src = preferred;
                video.load();
            }
        }
        initNativePlayer();
    }

    function initPlyr(availableQualities, hls, nativeQualities) {
        const video = document.getElementById("player");
        const loader = document.getElementById("video-loader");
        const isIos = isIOS();

        const i18n_ar = {
            restart: "إعادة التشغيل",
            rewind: "رجوع 10 ثواني",
            play: "تشغيل",
            pause: "إيقاف مؤقت",
            fastForward: "تقديم 10 ثواني",
            seek: "تخطي",
            seekLabel: "{seektime} ثانية",
            played: "تم التشغيل",
            buffered: "تم التحميل المؤقت",
            currentTime: "الوقت الحالي",
            duration: "المدة",
            volume: "الصوت",
            mute: "كتم الصوت",
            unmute: "إلغاء الكتم",
            enableCaptions: "تشغيل الترجمة",
            disableCaptions: "إيقاف الترجمة",
            download: "تحميل",
            enterFullscreen: "ملء الشاشة",
            exitFullscreen: "الخروج من ملء الشاشة",
            frameTitle: "مشغل للفيديو",
            captions: "الترجمة",
            settings: "الإعدادات",
            menuBack: "رجوع",
            speed: "السرعة",
            normal: "عادي",
            quality: "الجودة",
            loop: "تشغيل متكرر",
            auto: "تلقائي",
        };

        const controls = [
            "play-large",
            "rewind",
            "play",
            "fast-forward",
            "progress",
            "current-time",
            "duration",
            "mute",
            "volume",
            "settings"
        ];

        // Add fullscreen based on your condition
        @if ((isset($fullScreenStatus) && $fullScreenStatus == 'on') || !isset($fullScreenStatus))
            controls.push("fullscreen");
        @endif

        const hasQualities = availableQualities && availableQualities.length > 0;
        const settingsOptions = hasQualities ? ["quality", "speed", "captions"] : ["speed", "captions"];

        const player = new Plyr(video, {
            i18n: "{{ app()->getLocale() }}" === "ar" ? i18n_ar : {},
            controls: controls,
            settings: settingsOptions,
            tooltips: {
                controls: true,
                seek: true
            },
            quality: hasQualities ? {
                default: availableQualities[0] || 720,
                options: availableQualities,
                forced: true,
                onChange: newQuality => {
                    PlayerLog.add('player.quality_change', { to: newQuality, hls: !!hls, t: video.currentTime });
                    const currentTime = video.currentTime;
                    const wasPlaying = !video.paused;

                    if (hls) {
                        // HLS.js quality switching
                        const level = hls.levels.findIndex(l => l.height === newQuality);
                        if (level !== -1) {
                            hls.currentLevel = level;
                        }
                    } else if (nativeQualities) {
                        // Native quality switching - change source
                        const quality = nativeQualities.find(q => q.height === newQuality);
                        if (quality && quality.url) {

                            // A new src starts at 0 and can't seek until its metadata
                            // is in: go back to the same second (and play) only then.
                            video.addEventListener("loadedmetadata", () => {
                                video.currentTime = currentTime;
                                if (wasPlaying) {
                                    video.play().catch(e => console.error('Play error:', e));
                                }
                            }, {
                                once: true
                            });
                            video.src = quality.url;
                        }
                    }
                }
            } : {}
        });

        PlayerLog.attachPlyr(player);

        player.on('ready', (event) => {
            if (loader) {
                loader.style.display = "none";
            }
        });

        // Store current quality for reference
        if (nativeQualities && hasQualities) {
            player.currentQuality = availableQualities[0];
        }

        @if (isset($fullScreenStatus) && $fullScreenStatus == 'off')
            if (isIOS()) {
                document.querySelector('.plyr').style.height = "100%";
            } else {
                document.querySelector('.plyr').style.height = "95%";
            }
            document.addEventListener('dblclick', function(event) {
                player.fullscreen.exit();
            });
            player.on('enterfullscreen', () => {
                if (player.fullscreen.active) {
                    player.fullscreen.exit();
                }
            });
            player.on('play', function() {
                if (window.PlayerState) PlayerState.postMessage('Playing');
            });

            player.on('pause', function() {
                if (window.PlayerState) PlayerState.postMessage('Paused');
            });
            player.on('controlsshown', (event) => {
                if (window.Controls) Controls.postMessage('controlsshown');
            });
            player.on('controlshidden', (event) => {
                if (window.Controls) Controls.postMessage('controlshidden');
            });
        @endif
    }
</script>
