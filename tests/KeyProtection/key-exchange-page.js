// node key-exchange-page.js {the script of components/_key-exchange.blade.php}
//
// Used by KeyExchangeTest. Runs the page's script with a stand-in for hls.js: prints the key url the page asks for, reads the server's reply
// (base64) from stdin, and prints what hls.js ends up with.
const page = { location: { href: 'https://acme.test/' }, crypto: process.env.NO_SUBTLE ? {} : globalThis.crypto };
const script = require('fs').readFileSync(process.argv[2], 'utf8');
const HlsKeyExchange = new Function('window', 'document', script + '\nreturn HlsKeyExchange;')(page, {});

const asked = [];
class Loader {
    load(context, config, callbacks) {
        this.context = context;
        this.callbacks = callbacks;
        asked.push(this);
        if (asked.length === 1) console.log(context.url);
    }
    abort() {
        if (this.callbacks && this.callbacks.onAbort) this.callbacks.onAbort({}, this.context, null);
    }
    destroy() {}
}

const hls = { config: { loader: Loader } };
HlsKeyExchange.attach(hls);

const context = { url: 'https://acme.test/api/vd/1/stream/720/secret.key?kt=a.b', frag: { type: 'main' } };
const result = { key: null, sameContext: false, others: 'changed', aborted: 0 };

function finish() {
    const segment = { url: 'https://cdn.test/index-1.ts' };
    const loader = new hls.config.loader();
    loader.load(segment, {}, {});
    if (loader.context === segment) result.others = 'untouched';

    // Aborted before the request left: told once, and nothing is sent afterwards.
    const before = asked.length;
    const early = new hls.config.loader();
    early.load(context, {}, { onAbort: () => result.aborted++ });
    early.abort();
    setTimeout(() => {
        if (asked.length !== before) result.aborted = 'sent anyway';
        console.log(JSON.stringify(result));
    }, 50);
}

new hls.config.loader().load(context, {}, {
    onSuccess: (response, stats, ctx) => {
        result.key = Buffer.from(response.data).toString();
        result.sameContext = ctx === context;
        finish();
    },
    onError: (error) => {
        result.key = error.text;
        finish();
    }
});

require('readline').createInterface({ input: process.stdin }).once('line', (line) => {
    const data = Uint8Array.from(Buffer.from(line, 'base64')).buffer;
    asked[0].callbacks.onSuccess({ data }, {}, asked[0].context, null);
});
