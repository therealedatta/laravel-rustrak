import * as Sentry from '@sentry/react';

/** @param {Omit<Parameters<typeof Sentry.init>[0], 'dsn' | 'tunnel'>} [options] */
export function initSentry(options = {}) {
    // The Vite plugin sets false for a disabled tunnel. Without it, the app decides when to call us.
    const settings = import.meta.env.LARAVEL_SENTRY;
    if (
        import.meta.env.SSR ||
        settings === false ||
        globalThis.document?.querySelector('script[data-sentry-test-disabled]')
    ) {
        return;
    }

    const fetchOptions = options.transportOptions?.fetchOptions;
    const rate = Number(import.meta.env.VITE_SENTRY_TRACES_SAMPLE_RATE || 0);
    const traceBrowser = rate > 0 && options.tracesSampleRate !== 0;

    return Sentry.init({
        ...settings,
        integrations: traceBrowser ? [Sentry.browserTracingIntegration()] : [],
        tracesSampleRate: rate,
        ...options,
        dsn: `https://public@${window.location.host}/1`,
        tunnel: '/monitoring',
        dataCollection: {
            userInfo: false,
            cookies: false,
            httpHeaders: {
                request: { allow: ['User-Agent'] },
                response: false,
            },
            httpBodies: [],
            urlQueryParams: false,
            databaseQueryData: false,
            stackFrameVariables: false,
            genAI: { inputs: false, outputs: false },
            ...options.dataCollection,
        },
        transportOptions: {
            ...options.transportOptions,
            fetchOptions: {
                ...fetchOptions,
                credentials: fetchOptions?.credentials === 'same-origin' ? 'same-origin' : 'omit',
                referrerPolicy: 'no-referrer',
            },
        },
    });
}

/**
 * @template {{ props: Record<string, any> }} Page
 * @param {{ on(
 *     name: 'beforeUpdate' | 'navigate',
 *     callback: (event: { detail: { page: NoInfer<Page> } }) => void
 * ): void }} router
 * @param {Page} initialPage
 * @param {(page: Page) => string | number | null | undefined} [getUserId]
 */
export function trackSentryUser(
    router,
    initialPage,
    getUserId = (page) => page.props.auth?.user?.id,
) {
    if (import.meta.env.SSR || !Sentry.isEnabled()) {
        return;
    }

    /** @param {Page} page */
    function sync(page) {
        const id = getUserId(page);
        Sentry.setUser(id == null ? null : { id: String(id) });
    }

    sync(initialPage);
    router.on('beforeUpdate', ({ detail }) => sync(detail.page));
    router.on('navigate', ({ detail }) => sync(detail.page));
}
