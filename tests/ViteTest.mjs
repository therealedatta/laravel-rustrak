import assert from 'node:assert/strict';
import { mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { after, before, test } from 'node:test';
import { build } from 'vite';
import { sentryPlugin } from '../resources/js/vite.js';

const root = mkdtempSync(join(tmpdir(), 'rustrak-vite-'));
const cwd = process.cwd();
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
        if (key.startsWith('SENTRY_')) delete process.env[key];
    }
    process.env.HOME = process.env.TMPDIR = root;
    await new Promise((resolve) => receiver.listen(0, '127.0.0.1', resolve));
    origin = 'http://127.0.0.1:' + receiver.address().port;
    writeFileSync('index.html', '<script type="module" src="/main.js"></script>');
    writeFileSync('main.js', 'console.log("app");');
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
        configFile: false, mode, plugins: [sentryPlugin(mode)],
        build: { sourcemap: 'inline' }, logLevel: 'silent',
    });
    const files = readdirSync('dist/assets');
    assert.equal(files.length, 1);
    const js = readFileSync(join('dist/assets', files[0]), 'utf8');
    assert.match(js, /sentry-dbid-[\da-f-]{36}/);
    assert.doesNotMatch(js, /sourceMappingURL|test-upload-token|privateKey|127\.0\.0\.1/);
}

test('skips missing tokens, disabled tunnels and invalid DSNs without falling back', (t) => {
    const warn = t.mock.method(console, 'warn', () => {});
    writeFileSync('.env', `SENTRY_BROWSER_DSN=true\nSENTRY_LARAVEL_DSN=${dsn(3)}`);
    assert.deepEqual(sentryPlugin(), []);
    for (const value of ['', 'false', '(false)', 'null']) {
        configure(value);
        assert.deepEqual(sentryPlugin(), []);
    }
    assert.equal(warn.mock.callCount(), 0);

    for (const value of [dsn(0), dsn(4) + '?key=secret', dsn('4/../3'), 'https://receiver/4', 'bad']) {
        configure(value);
        assert.deepEqual(sentryPlugin(), []);
    }
    configure('true', '');
    assert.deepEqual(sentryPlugin(), []);
    assert.equal(warn.mock.callCount(), 6);
    assert.doesNotMatch(JSON.stringify(warn.mock.calls), /token|privateKey|secret/i);
});

test('does not run in the dev server, SSR or a different build mode', () => {
    configure('true');
    const plugins = sentryPlugin();
    assert.ok(plugins.length);
    for (const plugin of plugins) {
        assert.equal(plugin.apply({}, { command: 'serve', mode: 'production' }), false);
        assert.equal(plugin.apply({}, { command: 'build', mode: 'production', isSsrBuild: true }), false);
        assert.equal(plugin.apply({}, { command: 'build', mode: 'staging' }), false);
    }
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

test('initSentry only allows same-origin credentials when requested', async () => {
    // Capture the options passed to the SDK without making browser requests.
    const sdk = join(root, 'sdk.js');
    writeFileSync(sdk, `
        export const init = options => options;
        export const browserTracingIntegration = () => ({});
        export const isEnabled = () => false;
        export const setUser = () => {};
    `);
    await build({
        configFile: false,
        logLevel: 'silent',
        define: { 'window.location.host': '"app.example.test"' },
        resolve: { alias: { '@sentry/react': sdk } },
        build: {
            lib: {
                entry: join(cwd, 'resources/js/initSentry.js'),
                formats: ['es'],
                fileName: () => 'init.mjs',
            },
        },
    });
    const { initSentry } = await import(join(root, 'dist/init.mjs'));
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
