@php($vjs = rtrim(config('hls-videos.npm_cdn', 'https://unpkg.com'), '/') . '/@videojs/cdn@' . config('hls-videos.videojs.version'))

{{-- First, so a player script that fails to load is logged too. --}}
@include('hls-videos::components._player-debug')

{{-- Defines CdnFallback and chooseStartCdn (shared with Plyr). --}}
@include('hls-videos::components._cdn-fallback')

{{-- Defines HlsKeyExchange (shared with Plyr). --}}
@include('hls-videos::components._key-exchange')

{{-- Every Video.js file must come from the same version (shared chunks). --}}
<script type="module" src="{{ $vjs }}/i18n.js"></script>
@if (app()->getLocale() === 'ar')
    <script type="module" src="{{ $vjs }}/locales/ar.js"></script>
@endif
<script type="module" src="{{ $vjs }}/{{ $videojsSkin['bundle'] }}"></script>
@if ($videoType === 'hls')
    <script type="module" src="{{ $vjs }}/media/hlsjs-video.js"></script>
@endif

<script>
    (function() {
        const playerEl = document.getElementById('hls-vjs-player');
        const media = document.getElementById('player');
        if (!playerEl || !media) return;

        const isHls = media.tagName.toLowerCase() === 'hlsjs-video';
        const sourceUrl = media.dataset.src;
        media.removeAttribute('data-src');
        const AUTOPLAY = @json((bool) config('hls-videos.autoplay', true));

        // Plays as soon as there is something to play. The WebView may refuse
        // without a tap (autoplay policy): then the student presses play as before.
        function autoplayWhenReady() {
            if (!AUTOPLAY) return;
            let tried = false;

            function tryPlay() {
                if (tried || !media.paused) return;
                tried = true;
                const result = media.play();
                if (result && result.then) {
                    result.then(function() {
                        PlayerLog.add('player.autoplay', { ok: true });
                    }, function(e) {
                        PlayerLog.add('player.autoplay', { ok: false, error: e && e.name, message: e && e.message });
                    });
                }
            }
            media.addEventListener('canplay', tryPlay, { once: true });
            if (media.readyState >= 3) tryPlay();
        }

        PlayerLog.attachMedia(media, 'videojs');
        PlayerLog.add('player.start', {
            player: 'videojs',
            tag: media.tagName.toLowerCase(),
            mse: !!(window.MediaSource || window.ManagedMediaSource),
            poster: playerEl.dataset.poster || null,
            autoplay: AUTOPLAY
        });
        customElements.whenDefined('hlsjs-video').then(function() {
            PlayerLog.add('player.hlsjs_video_defined', null);
        });
        const fullScreenAllowed = @json($fullScreenStatus !== 'off');

        // Portrait videos: let the container follow the video's shape.
        media.addEventListener('loadedmetadata', function() {
            if (media.videoHeight > media.videoWidth) {
                const container = playerEl.closest('.hls-vjs-container');
                if (container) container.style.aspectRatio = media.videoWidth + ' / ' + media.videoHeight;
            }
        });

        // Test both CDNs first and pick the one to play from. This is the only
        // CDN decision: playback itself never switches.
        const hasMse = !!(window.MediaSource || window.ManagedMediaSource);
        chooseStartCdn(playerEl.dataset.poster || null, isHls ? (hasMse ? 'hlsjs' : 'native') : 'mp4',
            function(url) {
                playerEl.setAttribute('poster', url);
            }).then(function() {
                autoplayWhenReady();
            if (isHls) {
                startHls();
            } else {
                startMp4();
            }
        });
        startPlayerBridge();

        /* ------------------------------------------------------------------ */
        /* HLS                                                                */
        /* ------------------------------------------------------------------ */

        function startHls() {
            const hlsJsConfig = {
                xhrSetup: function(xhr, url) {
                    // Segments on the CDN get no custom headers: they would force a
                    // CORS preflight the CDN may refuse.
                    if (CdnFallback.isCdnUrl(url)) return;
                    @if (! auth('admin')->check())
                        @if (isset($authToken))
                            xhr.setRequestHeader("Authorization", "{{ $authToken }}");
                        @endif
                        @if (isset($password))
                            xhr.setRequestHeader("Password", "{{ $password }}");
                        @endif
                        @if (isset($version))
                            xhr.setRequestHeader("Version", "{{ $version }}");
                        @endif
                        xhr.setRequestHeader("Accept", "application/json");
                    @endif
                }
            };

            // Before hls.js asks for anything: "loadstart" comes right after it is made.
            const hooked = new WeakSet();

            function hookEngine() {
                const hls = media.engine;
                if (!hls || hooked.has(hls)) return;
                hooked.add(hls);
                HlsKeyExchange.attach(hls);
                PlayerLog.attachHls(hls, 'videojs');
            }

            customElements.whenDefined('hlsjs-video').then(function() {
                media.addEventListener('loadstart', hookEngine);

                // On the backup the url carries ?cdn=backup, and the server writes
                // backup segment links into every quality playlist.
                const src = CdnFallback.withCdnParam(sourceUrl);
                media.source = {
                    src: HlsKeyExchange.hasMse() ? src : HlsKeyExchange.nativeUrl(src),
                    // The stream url has no .m3u8 extension.
                    type: 'application/x-mpegURL',
                    preferPlayback: 'mse',
                    engine: {
                        hlsJs: hlsJsConfig
                    }
                };
                hookEngine();
            });
        }

        /* ------------------------------------------------------------------ */
        /* MP4                                                                */
        /* ------------------------------------------------------------------ */

        function startMp4() {
            media.src = CdnFallback.rewrite(sourceUrl);
        }

        /* ------------------------------------------------------------------ */
        /* Player state: poster, app bridge, fullscreen off                    */
        /* ------------------------------------------------------------------ */

        function startPlayerBridge() {
            const skin = playerEl.querySelector('.hls-vjs-skin');

            Promise.all([
                customElements.whenDefined('video-player'),
                customElements.whenDefined(skin.tagName.toLowerCase())
            ]).then(function() {
                const store = playerEl.store;
                if (!store) return;

                trimSkin(skin);
                blockPipAndCasting(store);

                if (fullScreenAllowed) return;

                // Same messages the Plyr player sends to the app (only when the app
                // keeps the player inline, full_screen = off).
                const last = {
                    paused: store.paused,
                    controlsVisible: store.controlsVisible
                };

                function post(channel, message) {
                    try {
                        if (window[channel] && window[channel].postMessage) window[channel].postMessage(message);
                    } catch (e) {}
                }

                store.subscribe(function() {
                    if (store.isFullscreen) store.exitFullscreen().catch(function() {});

                    if (store.paused !== last.paused) {
                        last.paused = store.paused;
                        post('PlayerState', store.paused ? 'Paused' : 'Playing');
                    }
                    if (store.controlsVisible !== last.controlsVisible) {
                        last.controlsVisible = store.controlsVisible;
                        post('Controls', store.controlsVisible ? 'controlsshown' : 'controlshidden');
                    }
                });
            });
        }

        // The skin renders its controls inside its own shadow root, out of reach of
        // page CSS. Add our rules there: no PiP / cast / AirPlay buttons, and no
        // fullscreen button when the app keeps the player inline. Also drop the
        // "i" (PiP) keyboard shortcut.
        function trimSkin(skin) {
            const root = skin.shadowRoot;
            if (!root) return;

            const hidden = ['media-pip-button', 'media-cast-button', 'media-airplay-button'];
            if (!fullScreenAllowed) hidden.push('media-fullscreen-button');

            try {
                const sheet = new CSSStyleSheet();
                sheet.replaceSync(hidden.join(',') + '{display:none!important}');
                root.adoptedStyleSheets = root.adoptedStyleSheets.concat([sheet]);
            } catch (e) {
                const style = document.createElement('style');
                style.textContent = hidden.join(',') + '{display:none!important}';
                root.appendChild(style);
            }

            function dropPipHotkeys() {
                root.querySelectorAll('media-hotkey[action="togglePictureInPicture"]').forEach(function(el) {
                    el.remove();
                });
            }
            dropPipHotkeys();
            new MutationObserver(dropPipHotkeys).observe(root, {
                childList: true,
                subtree: true
            });
        }

        // Picture-in-picture and casting are also off on the media element itself.
        // If either still starts somehow, leave PiP / pause the cast right away.
        function blockPipAndCasting(store) {
            store.subscribe(function() {
                if (store.isPictureInPicture) store.exitPictureInPicture().catch(function() {});
                if (store.remotePlaybackState && store.remotePlaybackState !== 'disconnected' && !store.paused) {
                    store.pause();
                }
            });
        }
    })();
</script>
