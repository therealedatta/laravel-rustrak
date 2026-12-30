import assert from 'node:assert/strict';
import { mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { join } from 'node:path';
import { after, before, test } from 'node:test';
import { build, createServer as createViteServer } from 'vite';
import { sentryPlugin } from '../resources/js/vite.js';

const cwd = process.cwd();
// Keep the fixture next to the package so a bundled vite.config.ts can resolve dependencies.
const root = mkdtempSync(join(cwd, '.rustrak-vite-'));
const token = 'test-upload-token';
const org = '/api/0/organizations/rustrak/';
let origin;
let project;
let uploaded;
let rejectUpload = false;

// Only the source map endpoints in Rustrak 0.41. No release management API.
const receiver = createServer(async (req, res) => {
    const parts = [];
    for await (const part of req) parts.push(part);
    const body = Buffer.concat(parts);
    const send = (data) => res.end(JSON.stringify(data));
    res.setHeader('content-type', 'application/json');
    assert.equal(req.headers.authorization, 'Bearer ' + token);

    if (rejectUpload) {
        res.statusCode = 403;
        return send({ detail: 'Upload denied' });
    }

    switch (req.method + ' ' + req.url) {
        case 'GET ' + org:
            return send({ id: '1', name: 'rustrak', slug: 'rustrak', features: ['artifact-bundles-v2'] });
        case 'GET ' + org + 'chunk-upload/':
            return send({
                url: origin + req.url, chunkSize: 8388608, chunksPerRequest: 64,
                maxRequestSize: 536870912, hashAlgorithm: 'sha1', concurrency: 8,
                compression: [], accept: ['artifact_bundles', 'artifact_bundles_v2'],
            });
        case 'POST ' + org + 'chunk-upload/':
            uploaded = body.length > 0;
            return send({});
        case 'POST ' + org + 'artifactbundle/assemble/': {
            const { projects, chunks } = JSON.parse(body);
            project = projects;
            return send(uploaded
                ? { state: 'ok', missingChunks: [] }
                : { state: 'not_found', missingChunks: chunks });
        }
        default:
            assert.fail('Unexpected request to ' + req.url);
    }
});

before(async () => {
    process.chdir(root);
    for (const key of Object.keys(process.env)) {
        if (key.startsWith('SENTRY_') || key === 'APP_ENV') delete process.env[key];
    }
    process.env.HOME = process.env.TMPDIR = root;
    await new Promise((resolve) => receiver.listen(0, '127.0.0.1', resolve));
    origin = 'http://127.0.0.1:' + receiver.address().port;
    writeFileSync('vite.config.ts', `
        import { sentryPlugin } from '../resources/js/vite.js';
        export default ({ mode }) => ({ plugins: [sentryPlugin(mode)] });
    `);
    writeFileSync('index.html', '<script type="module" src="/main.js"></script>');
    writeFileSync('main.js', 'console.log(import.meta.env.LARAVEL_SENTRY);');
    writeFileSync('sdk.js', `
        export const init = options => options;
        export const browserTracingIntegration = () => ({});
        export const isEnabled = () => false;
        export const setUser = () => {};
    `);
});

after(() => {
    receiver.close();
    process.chdir(cwd);
    rmSync(root, { recursive: true, force: true });
});

const dsn = (id) => origin.replace('://', '://privateKey@') + '/' + id;

function configure(browser, php = dsn(3)) {
    writeFileSync('.env', [
        'SENTRY_AUTH_TOKEN=' + token,
        'SENTRY_LARAVEL_DSN=' + php,
        'SENTRY_BROWSER_DSN=' + browser,
    ].join('\n'));
}

async function compile(mode = 'production') {
    project = undefined;
    uploaded = false;
    await build({
        mode,
        build: { sourcemap: 'inline' }, logLevel: 'silent',
    });
    const files = readdirSync('dist/assets');
    assert.equal(files.length, 1);
    const js = readFileSync(join('dist/assets', files[0]), 'utf8');
    assert.match(js, /sentry-dbid-[\da-f-]{36}/);
    assert.doesNotMatch(js, /sourceMappingURL|test-upload-token|privateKey|127\.0\.0\.1/);
}

async function assertDisabled(mode) {
    const initSentry = await buildHelper(mode);
    assert.equal(initSentry(), undefined);
    assert.equal(uploaded, false);
}

test('disabled and invalid destinations disable browser reporting and never upload maps', async (t) => {
    const warn = t.mock.method(console, 'warn', () => {});
    writeFileSync('.env', `APP_ENV=production\nSENTRY_LARAVEL_DSN=${dsn(3)}`);
    await assertDisabled();
    for (const value of ['', 'false', '(false)', 'null', '(empty)']) {
        configure(value);
        await assertDisabled();
    }
    assert.equal(warn.mock.callCount(), 0);

    const invalid = [
        dsn(0), dsn(4) + '?key=secret', dsn('4/../3'), 'https://receiver/4', 'bad',
        'https://privateKey@receiver..example.test/4', 'https://privateKey@-receiver/4',
    ];
    for (const value of invalid) {
        configure(value);
        await assertDisabled();
    }
    configure('true', '');
    await assertDisabled();
    assert.equal(warn.mock.callCount(), invalid.length + 1);
    assert.doesNotMatch(JSON.stringify(warn.mock.calls), /token|privateKey|secret/i);
});

test('enables reporting on the dev server but skips source maps and SSR', async (t) => {
    configure('false');
    writeFileSync('.env.development', `APP_ENV=local\nSENTRY_BROWSER_DSN=${dsn(4)}`);
    writeFileSync('helper.js', readFileSync(join(cwd, 'resources/js/initSentry.js')));
    const server = await createViteServer({
        configFile: false, plugins: [sentryPlugin()],
        server: { middlewareMode: true, hmr: false, watch: null },
        resolve: { alias: { '@sentry/react': join(root, 'sdk.js') } },
        optimizeDeps: { noDiscovery: true },
    });
    t.after(() => server.close());
    assert.deepEqual(JSON.parse(server.config.define['import.meta.env.LARAVEL_SENTRY']), { environment: 'local' });
    const { code } = await server.transformRequest('/helper.js');
    assert.match(code, /LARAVEL_SENTRY.*local/);
    assert.doesNotMatch(code, /test-upload-token|privateKey|127\.0\.0\.1/);
    const { initSentry } = await server.ssrLoadModule('/helper.js');
    assert.equal(initSentry(), undefined);
});

test('limits source map uploads to client builds in the configured mode', () => {
    configure('true');
    const [browser, ...uploads] = sentryPlugin();
    assert.ok(uploads.length);
    for (const build of [
        { command: 'serve', mode: 'production' },
        { command: 'build', mode: 'production', isSsrBuild: true },
    ]) {
        const labels = browser.config({}, build).define['import.meta.env.LARAVEL_SENTRY'];
        assert.equal(labels, build.isSsrBuild ? 'false' : '{}');
        assert.ok(uploads.every(plugin => !plugin.apply({}, build)));
    }
    assert.ok(uploads.every(plugin => !plugin.apply({}, { command: 'build', mode: 'staging' })));
});

test('uploads to the PHP project and keeps maps and credentials out of public assets', async () => {
    configure('true');
    await compile();
    assert.ok(uploaded);
    assert.deepEqual(project, ['3']);
});

test('uses the separate browser project from the active build mode', async () => {
    configure('true');
    writeFileSync('.env.staging', `SENTRY_BROWSER_DSN=${dsn(4)}/`);
    await compile('staging');
    assert.ok(uploaded);
    assert.deepEqual(project, ['4']);
});

test('warns without breaking the build or publishing maps if the receiver refuses uploads', async (t) => {
    const warn = t.mock.method(console, 'warn', () => {});
    t.mock.method(console, 'error', () => {});
    writeFileSync('.env', `SENTRY_AUTH_TOKEN=${token}\nSENTRY_DSN=${dsn(3)}\nSENTRY_BROWSER_DSN=true`);
    rejectUpload = true;
    await compile();
    assert.ok(warn.mock.calls.some(({ arguments: args }) => args[0].includes('Source map upload failed')));
    assert.equal(uploaded, false);
    rejectUpload = false;
});

// Compile the actual helper and inspect the options passed to the SDK.
async function buildHelper(mode = 'production', plugins = sentryPlugin()) {
    uploaded = false;
    const result = await build({
        configFile: false, mode, plugins,
        logLevel: 'silent',
        define: { 'window.location.host': '"app.example.test"' },
        resolve: { alias: { '@sentry/react': join(root, 'sdk.js') } },
        build: {
            write: false,
            lib: {
                entry: join(cwd, 'resources/js/initSentry.js'),
                formats: ['es'],
                fileName: 'init',
            },
        },
    });
    const { code } = (Array.isArray(result) ? result[0] : result).output[0];
    assert.doesNotMatch(code, /sourceMappingURL|test-upload-token|privateKey|127\.0\.0\.1/);
    return (await import('data:text/javascript;base64,' + Buffer.from(code).toString('base64'))).initSentry;
}

test('a development build follows the DSN even without a token or release', async (t) => {
    const previous = process.env.NODE_ENV;
    process.env.NODE_ENV = 'development';
    t.after(() => {
        if (previous === undefined) delete process.env.NODE_ENV;
        else process.env.NODE_ENV = previous;
    });
    writeFileSync('.env', `APP_ENV=local\nSENTRY_BROWSER_DSN=true\nSENTRY_LARAVEL_DSN=${dsn(3)}`);
    const initSentry = await buildHelper();
    assert.equal(initSentry().environment, 'local');
    assert.equal(initSentry().dsn, 'https://public@app.example.test/1');
    assert.ok(!('release' in initSentry()));
    assert.equal(uploaded, false);
    writeFileSync('.env', 'SENTRY_BROWSER_DSN=false');
    await assertDisabled();
});

test('Laravel can disable the same browser bundle per page, with or without the plugin', async (t) => {
    writeFileSync('.env', `SENTRY_BROWSER_DSN=${dsn(4)}`);
    const helpers = [await buildHelper(), await buildHelper('production', [])];
    let disabled = true;
    globalThis.document = {
        querySelector(selector) {
            assert.equal(selector, 'script[data-sentry-test-disabled]');
            return disabled ? {} : null;
        },
    };
    t.after(() => { delete globalThis.document; });

    for (const initSentry of helpers) {
        disabled = true;
        assert.equal(initSentry(), undefined);
        disabled = false;
        assert.equal(initSentry().tunnel, '/monitoring');
    }
});

test('browser-only builds use public labels and allow explicit overrides', async () => {
    writeFileSync('.env', `APP_ENV=testing\nSENTRY_BROWSER_DSN=${dsn(4)}\nSENTRY_RELEASE=abc123`);
    const initSentry = await buildHelper();
    assert.equal(initSentry().environment, 'testing');
    assert.equal(initSentry().release, 'abc123');
    const custom = initSentry({ environment: 'preview', release: 'other' });
    assert.equal(custom.environment, 'preview');
    assert.equal(custom.release, 'other');
});

test('allows Docker hostnames and IPv6 destinations without exposing them', async () => {
    for (const host of ['receiver_api', '[::1]']) {
        writeFileSync('.env', `SENTRY_BROWSER_DSN=http://privateKey@${host}:9000/7`);
        const initSentry = await buildHelper();
        assert.equal(initSentry().tunnel, '/monitoring');
    }
});

test('uses the active Vite mode for reporting and respects an empty Laravel DSN', async (t) => {
    const warn = t.mock.method(console, 'warn', () => {});
    writeFileSync('.env', `SENTRY_BROWSER_DSN=true\nSENTRY_DSN=${dsn(3)}`);
    writeFileSync('.env.test', 'SENTRY_LARAVEL_DSN=');
    const enabled = await buildHelper();
    assert.equal(enabled().tunnel, '/monitoring');
    assert.ok(!('environment' in enabled()));
    await assertDisabled('test');
    assert.equal(warn.mock.callCount(), 1);
});

test('initSentry works without the plugin and only allows same-origin credentials when requested', async () => {
    writeFileSync('.env', 'SENTRY_BROWSER_DSN=false');
    const initSentry = await buildHelper('production', []);
    assert.equal(initSentry().transportOptions.fetchOptions.credentials, 'omit');

    for (const [credentials, expected] of [
        ['same-origin', 'same-origin'],
        ['omit', 'omit'],
        ['include', 'omit'],
        [undefined, 'omit'],
    ]) {
        const fetchOptions = { credentials, referrerPolicy: 'origin', cache: 'no-store' };
        const options = initSentry({ transportOptions: { fetchOptions } });
        assert.equal(options.tunnel, '/monitoring');
        assert.deepEqual(options.transportOptions.fetchOptions, {
            credentials: expected,
            referrerPolicy: 'no-referrer',
            cache: 'no-store',
        });
    }
});
