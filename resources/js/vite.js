import { createRequire } from 'node:module';
import { loadEnv } from 'vite';

// URL.canParse checks IPv6 but accepts broken DNS labels that Laravel rejects.
/** @param {string} host */
function validHost(host) {
    if (host.startsWith('[')) return true;

    return host.replace(/\.$/, '').split('.').every(label =>
        /^[a-z0-9](?:[\w-]{0,61}[a-z0-9])?$/i.test(label)
    );
}

/** @param {Record<string, string>} env */
function destination(env) {
    const browser = env.SENTRY_BROWSER_DSN;
    const disabled = ['false', '(false)', 'null', '(null)', 'empty', '(empty)'];
    if (!browser || disabled.includes(browser.toLowerCase())) {
        return;
    }

    const dsn = /^(?:true|\(true\))$/i.test(browser)
        ? env.SENTRY_LARAVEL_DSN ?? env.SENTRY_DSN
        : browser;

    // Validate before URL normalization so /4/../3 cannot silently change the project.
    const match = /^https?:\/\/[\w-]+@([\w.-]+|\[[\da-fA-F:]+\])(?::\d+)?\/([1-9]\d*)\/?$/.exec(dsn);
    if (!match || !URL.canParse(dsn) || !validHost(match[1])) {
        console.warn('[laravel-rustrak] Invalid browser destination. Skipping browser reporting and source map upload.');
        return;
    }

    return { url: new URL(dsn).origin, project: match[2] };
}

/** @param {string} mode */
function settings(mode) {
    const env = loadEnv(mode, process.cwd(), ['APP_ENV', 'SENTRY_']);
    const target = destination(env);
    const release = env.SENTRY_RELEASE?.trim() || undefined;

    return {
        target,
        token: env.SENTRY_AUTH_TOKEN?.trim(),
        release,
        // Only these public labels may reach the browser. The DSN stays in Laravel.
        browser: target ? { environment: env.APP_ENV?.trim() || undefined, release } : false,
    };
}

/** @param {import('vite').ConfigEnv} build */
function browserBuild(build) {
    return build.command === 'build' && !build.isSsrBuild;
}

/**
 * @param {string} [mode] Pass Vite's mode to upload source maps in a custom build mode.
 * @returns {import('vite').Plugin[]}
 */
export function sentryPlugin(mode = 'production') {
    const config = settings(mode);
    const { target, token, release } = config;

    /** @type {import('vite').Plugin} */
    const browser = {
        name: 'laravel-rustrak-browser',
        config(_, build) {
            const active = build.mode === mode ? config : settings(build.mode);
            const labels = browserBuild(build) && active.browser;
            return { define: { 'import.meta.env.LARAVEL_SENTRY': JSON.stringify(labels) } };
        },
    };

    if (!target || !token) {
        return [browser];
    }

    // Only projects uploading maps need the bundler dependency.
    const { sentryVitePlugin } = createRequire(import.meta.url)('@sentry/bundler-plugins/vite');
    /** @type {import('vite').Plugin[]} */
    const plugins = sentryVitePlugin({
        ...target,
        org: 'rustrak',
        authToken: token,
        telemetry: false,
        injectModuleVersions: false,
        sourcemaps: { delete: true },
        // Only upload maps. The application owns its releases and commit history.
        release: {
            name: release,
            create: false,
            finalize: false,
            inject: false,
            setCommits: false,
        },
        errorHandler: () => {
            console.warn('[laravel-rustrak] Source map upload failed. Continuing the build.');
        },
    });

    /** @type {import('vite').Plugin['apply']} */
    const apply = (_, build) => browserBuild(build) && build.mode === mode;

    // Inline source maps cannot be deleted after upload. Emit hidden maps instead.
    return [
        browser,
        {
            name: 'laravel-rustrak-source-maps',
            apply,
            config: () => ({ build: { sourcemap: 'hidden' } }),
        },
        ...plugins.map((plugin) => ({ ...plugin, apply })),
    ];
}
