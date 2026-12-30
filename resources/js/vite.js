import { sentryVitePlugin } from '@sentry/bundler-plugins/vite';
import { loadEnv } from 'vite';

/**
 * @param {string} [mode] Pass Vite's mode when using a custom build mode.
 * @returns {import('vite').Plugin[]}
 */
export function sentryPlugin(mode = 'production') {
    const env = loadEnv(mode, process.cwd(), 'SENTRY_');
    const token = env.SENTRY_AUTH_TOKEN?.trim();
    const browser = env.SENTRY_BROWSER_DSN;
    const disabled = ['false', '(false)', 'null', '(null)'];

    if (!token || !browser || disabled.includes(browser.toLowerCase())) {
        return [];
    }

    const dsn = /^(?:true|\(true\))$/i.test(browser)
        ? env.SENTRY_LARAVEL_DSN ?? env.SENTRY_DSN
        : browser;

    // Validate before URL normalization so /4/../3 cannot silently change the project.
    const match = /^https?:\/\/[\w-]+@(?:[\w.-]+|\[[\da-fA-F:]+\])(?::\d+)?\/([1-9]\d*)\/?$/.exec(dsn);
    if (!match || !URL.canParse(dsn)) {
        console.warn('[laravel-rustrak] Invalid browser destination. Skipping source map upload.');
        return [];
    }

    const plugins = sentryVitePlugin({
        url: new URL(dsn).origin,
        org: 'rustrak',
        project: match[1],
        authToken: token,
        telemetry: false,
        injectModuleVersions: false,
        sourcemaps: { delete: true },
        // Only upload maps. The application owns its releases and commit history.
        release: {
            name: env.SENTRY_RELEASE,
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
    const apply = (_, build) =>
        build.command === 'build' && !build.isSsrBuild && build.mode === mode;

    // Inline source maps cannot be deleted after upload. Emit hidden maps instead.
    return [
        {
            name: 'laravel-rustrak-source-maps',
            apply,
            config: () => ({ build: { sourcemap: 'hidden' } }),
        },
        ...plugins.map((plugin) => ({ ...plugin, apply })),
    ];
}
