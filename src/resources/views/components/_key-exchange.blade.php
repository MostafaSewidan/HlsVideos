{{--
    Browser side of HlsVideos\Services\VideoKeyExchange, shared by the Plyr and Video.js
    players. $keySecret: the page's secret from the Video component, null = no exchange.
    Include it before the player's script.
--}}
<script>
    /*
     * Asks for the video key in a way only this page can read the answer:
     * HlsKeyExchange.attach(hls) makes hls.js send a one-time public key with every
     * secret.key request, and decrypts the reply.
     * A browser that can't (no crypto.subtle) sends the page's secret instead and
     * gets the plain key. So does the browser's own HLS player: nativeUrl(url).
     */
    const HlsKeyExchange = (function(secret) {
        // Out of the page before anyone looks at its elements.
        if (document.currentScript) document.currentScript.remove();

        const PUBLIC_KEY = 65, IV = 12, PLAIN_KEY = 16;
        const subtle = window.crypto && window.crypto.subtle;
        const bytes = function(text) {
            return new TextEncoder().encode(text);
        };

        function base64url(buffer) {
            return btoa(String.fromCharCode.apply(null, new Uint8Array(buffer)))
                .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
        }

        function withQuery(url, params) {
            const parsed = new URL(url, window.location.href);
            Object.keys(params).forEach(function(name) {
                parsed.searchParams.set(name, params[name]);
            });
            return parsed.toString();
        }

        function isKeyUrl(url) {
            return /\/secret\.key(\?|$)/.test(url);
        }

        // One exchange: what to add to the key url, and how to read the reply.
        async function start() {
            try {
                const pair = await subtle.generateKey({ name: 'ECDH', namedCurve: 'P-256' }, false, ['deriveBits']);
                const own = new Uint8Array(await subtle.exportKey('raw', pair.publicKey));
                const ck = base64url(own);
                const hmac = await subtle.importKey('raw', bytes(secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
                return {
                    params: { ck: ck, cp: base64url(await subtle.sign('HMAC', hmac, bytes(ck))) },
                    read: function(reply) {
                        return decrypt(pair.privateKey, own, new Uint8Array(reply));
                    }
                };
            } catch (e) {
                if (window.PlayerLog) PlayerLog.add('key.exchange_unavailable', { error: e && e.name, message: e && e.message });
                return {
                    params: { cs: secret },
                    read: function(reply) {
                        return Promise.resolve(reply);
                    }
                };
            }
        }

        async function decrypt(privateKey, own, reply) {
            // The server may answer with the plain key.
            if (reply.length === PLAIN_KEY) return reply.buffer;

            const theirs = reply.slice(0, PUBLIC_KEY);
            const salt = new Uint8Array(own.length + theirs.length);
            salt.set(own);
            salt.set(theirs, own.length);

            const peer = await subtle.importKey('raw', theirs, { name: 'ECDH', namedCurve: 'P-256' }, false, []);
            const shared = await subtle.deriveBits({ name: 'ECDH', public: peer }, privateKey, 256);
            const hkdf = await subtle.importKey('raw', shared, 'HKDF', false, ['deriveKey']);
            const key = await subtle.deriveKey({ name: 'HKDF', hash: 'SHA-256', salt: salt, info: bytes('hls-video-key') },
                hkdf, { name: 'AES-GCM', length: 256 }, false, ['decrypt']);
            return subtle.decrypt({ name: 'AES-GCM', iv: reply.slice(PUBLIC_KEY, PUBLIC_KEY + IV) }, key, reply.slice(PUBLIC_KEY + IV));
        }

        // hls.js makes one loader per request, from hls.config.loader.
        function attach(hls) {
            if (!secret || !hls) return;
            const Loader = hls.config.loader;

            hls.config.loader = class extends Loader {
                load(context, config, callbacks) {
                    if (!isKeyUrl(context.url)) return super.load(context, config, callbacks);

                    this.context = context; // hls.js reads it to choose which loaders to abort
                    this.waiting = callbacks;
                    start().then((exchange) => {
                        if (this.stopped) return;
                        this.waiting = null;
                        const request = Object.assign({}, context, { url: withQuery(context.url, exchange.params) });
                        // hls.js gets its own context back: it finds the key by that url.
                        super.load(request, config, Object.assign({}, callbacks, {
                            onSuccess: (response, stats, _, details) => {
                                exchange.read(response.data).then((key) => {
                                    if (this.stopped) return;
                                    response.data = key;
                                    callbacks.onSuccess(response, stats, context, details);
                                }).catch((e) => {
                                    if (this.stopped) return;
                                    callbacks.onError({ code: 0, text: 'could not decrypt the key: ' + (e && e.name) }, context, details, stats);
                                });
                            },
                            onError: (error, _, details, stats) => callbacks.onError(error, context, details, stats),
                            onTimeout: (stats, _, details) => callbacks.onTimeout(stats, context, details),
                            onAbort: (stats, _, details) => callbacks.onAbort && callbacks.onAbort(stats, context, details)
                        }));
                    });
                }

                abort() {
                    this.stopped = true;
                    super.abort();
                    // Not sent yet: hls.js still has to hear that it was aborted.
                    if (this.waiting && this.waiting.onAbort) this.waiting.onAbort(this.stats, this.context, null);
                    this.waiting = null;
                }

                destroy() {
                    this.stopped = true;
                    super.destroy();
                }
            };
        }

        return {
            attach: attach,
            // The stream url for the browser's own HLS player, which can't run any of this.
            nativeUrl: function(url) {
                return secret ? withQuery(url, { cs: secret }) : url;
            },
            // Same test as Hls.isSupported(), for a page without the Hls global.
            hasMse: function() {
                const source = window.ManagedMediaSource || window.MediaSource || window.WebKitMediaSource;
                return !!source && ['avc1.42E01E,mp4a.40.2', 'av01.0.01M.08', 'vp09.00.50.08'].some(function(codec) {
                    return source.isTypeSupported('video/mp4;codecs=' + codec);
                });
            }
        };
    })(@json($keySecret ?? null));
</script>
