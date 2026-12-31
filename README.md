# Laravel Rustrak

[Rustrak](https://github.com/rustrak/rustrak) is a self-hosted error tracker that works with Sentry SDKs.

Laravel Rustrak filters PHP and browser error reports in Laravel and forwards browser reports to your private Rustrak receiver. The browser only needs access to your application. A build server that uploads source maps also needs access to Rustrak.

## Installation

```bash
composer require therealedatta/laravel-rustrak
```

For PHP reports, install and configure the [Laravel Sentry SDK](https://docs.sentry.io/platforms/php/guides/laravel/) (`sentry/sentry-laravel` `^4.5`). The privacy filter runs automatically even when the browser tunnel is off. Browser-only projects can skip the Laravel SDK.

## Environment variables

Choose [one of the four configurations](#minimum-configuration-by-project-type) below. Keep the real DSNs on the server. The [React module](#react-with-vite) builds a placeholder from the current host and sends reports to Laravel. Laravel selects the destination.

| Variable | Read by | If omitted | Purpose |
|---|---|---|---|
| `SENTRY_LARAVEL_DSN` | Laravel and Vite plugin | Uses `SENTRY_DSN` if set | Private destination for PHP errors and for browser reports when sharing a project. |
| `SENTRY_BROWSER_DSN` | Laravel and Vite plugin | `false` | Set to `true` to share the PHP project or supply a full private DSN for a separate browser project. |
| `SENTRY_USER_ID` | Laravel Rustrak | `true` | Include the [authenticated user's ID](#php-user-ids) in PHP errors on HTTP routes. |
| `APP_ENV` | Laravel and Vite plugin | SDK default in React | Browser environment label. Laravel also uses its environment to detect [browser tests](#laravel-browser-tests). |
| `SENTRY_RELEASE` | Laravel Sentry SDK and Vite plugin | No release supplied by the helper | Optional version of your application, such as a Git commit. |
| `SENTRY_AUTH_TOKEN` | Vite plugin | Off | Private Rustrak API token for [source map uploads](#optional-source-maps-with-vite). |
| `VITE_SENTRY_TRACES_SAMPLE_RATE` | React | `0` | Optional fraction of browser traces to collect, from `0` to `1`. Error reporting works with tracing off. |
| `RUSTRAK_PRIVACY` | Laravel Rustrak | `true` | Limit [PHP data collection](#php-data-collection) and apply the [privacy filter](#privacy) to both SDKs. |
| `RUSTRAK_REQUESTS_PER_MINUTE` | Laravel Rustrak | `60` | Limit [browser requests](#browser-delivery) per application and IP. |

## Minimum configuration by project type

Copy one block into your application's `.env`. Replace the example keys, receiver address, port and project IDs with your own. For cases 2–4, also [initialize the React SDK](#react-with-vite).

### 1. Laravel only

Use this for server-side exceptions and failed jobs. Without a browser SDK, Laravel cannot see a JavaScript error that occurs entirely in the browser.

```dotenv
SENTRY_LARAVEL_DSN=http://serverKey@receiver.example.test:9000/1
```

### 2. Laravel and React sharing one project

Both SDKs report to project 1. Use the unquoted Laravel boolean `true`.

```dotenv
SENTRY_LARAVEL_DSN=http://serverKey@receiver.example.test:9000/1
SENTRY_BROWSER_DSN=true
```

### 3. Laravel and React using separate projects

PHP reports go to project 1 and browser reports go to project 7. Use the browser project's own key. If you upload browser source maps, upload them to project 7.

```dotenv
SENTRY_LARAVEL_DSN=http://serverKey@receiver.example.test:9000/1
SENTRY_BROWSER_DSN=http://browserKey@receiver.example.test:9000/7
```

### 4. React only, with Laravel as the tunnel

Laravel forwards browser reports to project 7. The PHP Sentry SDK and a PHP DSN are optional.

```dotenv
SENTRY_BROWSER_DSN=http://browserKey@receiver.example.test:9000/7
```

## Browser configuration

Laravel always registers `POST /monitoring`. If `SENTRY_BROWSER_DSN` is omitted, empty or `false`, the controller returns `404` without forwarding. With `true`, Laravel reads `SENTRY_LARAVEL_DSN` and falls back to `SENTRY_DSN` if the former is unset. If forwarding is enabled, a missing or invalid destination returns `404` and logs a warning on use. A broken private browser DSN never falls back to the PHP project.

After changing a server DSN, refresh Laravel's cached configuration if applicable and restart long-running workers. Switching between valid destinations takes effect on the server. Rebuild the frontend when turning reporting on or off, changing browser labels or uploading maps to a new project.

## React with Vite

For cases 2–4, the package includes an optional [`initSentry` function](resources/js/initSentry.js) for the [React SDK](https://docs.sentry.io/platforms/javascript/guides/react/). PHP-only applications can skip this section.

### Quick start

Install the SDK in your application. Run Composer before building the frontend so the module is available in `vendor/`.

```bash
npm install @sentry/react@^11
```

Add [`sentryPlugin()`](resources/js/vite.js) last in `vite.config.ts` so Laravel and React use the same DSN settings. It works without a source map token or upload dependency.

```ts
import { defineConfig } from 'vite';
import { sentryPlugin } from './vendor/therealedatta/laravel-rustrak/resources/js/vite.js';

export default defineConfig({
    plugins: [
        // Keep your existing Laravel and frontend plugins here.
        sentryPlugin(),
    ],
});
```

In `resources/js/app.tsx`, call `initSentry()` once before starting React. The import path assumes the standard Laravel directory layout. For strict TypeScript projects, use TypeScript 5.4 or later and enable `"allowJs": true` in `tsconfig.json` so TypeScript can read the module's JSDoc types.

```ts
import { initSentry } from '../../vendor/therealedatta/laravel-rustrak/resources/js/initSentry.js';

initSentry();
```

Run `npm run dev` or `npm run build` from the application root. If your application already calls `Sentry.init()`, replace that call or keep your own setup.

### When React reports errors

With the plugin, `initSentry()` starts the SDK when a valid browser destination is configured, except during [Laravel browser tests](#laravel-browser-tests). A PHP DSN alone keeps React off. Use `SENTRY_BROWSER_DSN=true` with a valid PHP DSN, or set a full browser DSN. An invalid destination prints a warning and leaves the SDK off.

Reporting works on the Vite dev server and in compiled builds, regardless of `NODE_ENV`. To keep local development quiet, leave `SENTRY_BROWSER_DSN` unset or set it to `false`. To try reporting locally, use a test project and open the Laravel site with Vite running so `/monitoring` reaches Laravel.

Vite reads the active mode's settings at startup or **build time**. Restart the dev server or rebuild after changing them. Supply the DSNs during CI builds that should report errors. Source map uploads remain limited to client builds.

**Without the plugin**, the helper cannot read Laravel's DSNs. Outside Laravel browser tests, it starts the SDK whenever you call it in a browser. Guard the call yourself or install the plugin.

### Laravel browser tests

Since 1.4, `initSentry()` skips the browser SDK by default when Laravel renders the page in its `testing` environment. **Rebuild your assets once after upgrading** or restart the Vite dev server. You can then reuse the same JavaScript for development and tests. No new environment variable is required.

When `app()->runningUnitTests()` is true, Laravel adds `data-sentry-test-disabled` to scripts rendered by `@vite`. The helper sees that attribute and returns `undefined`, even with a valid DSN. This also works without the Vite plugin. Keep React's default error handlers when the helper returns `undefined`.

To test browser reporting, opt in before opening a fresh page in the same Laravel application.

```php
config(['rustrak.report_during_tests' => true]);
```

This restores normal initialization for that page. It cannot enable a build compiled with reporting off. Use a test destination or fake the upstream HTTP request. With a separate application server, configure the setting in that server's Laravel process. If a deployed site uses `APP_ENV=testing`, set `'report_during_tests' => true` in its `config/rustrak.php` to keep browser reporting on.

The switch only affects this package's browser helper. PHP reporting (including Inertia SSR failures), the tunnel and build-time source map uploads retain their own settings. For HTML without `@vite` or a custom `Sentry.init()` call, disable reporting separately.

### Environment and release

The plugin uses `APP_ENV` as the browser environment and includes `SENTRY_RELEASE` when supplied. Both labels are public. The plugin keeps the private DSNs and upload token out of the bundle. You can omit both labels and still report errors and upload source maps.

To tag PHP and React errors with the same commit, optionally run this in the deployment script after checking out the code and before building the frontend and caching Laravel configuration.

```bash
export SENTRY_RELEASE="$(git rev-parse --short HEAD)"
```

You can remove `VITE_SENTRY_ENVIRONMENT` and `VITE_SENTRY_RELEASE` if you also remove any application code that reads them. Use the return value of `initSentry()` to decide whether to install custom React error handlers. It returns `undefined` when it skips initialization, so you can keep React's default handlers in tests.

The helper limits data collection by default and sets the DSN and tunnel. It posts reports to `/monitoring` on the current origin without a referrer. It omits credentials by default. Laravel selects the private destination. Inertia applications can [track user IDs](#optional-user-ids-with-inertia). Your application handles React root errors.

### Custom setup

Pass SDK options to the same function. For example, if your application defines a `filterSensitiveData` callback, replace the empty call above with this one.

```ts
initSentry({
    maxBreadcrumbs: 0,
    beforeSend: filterSensitiveData,
});
```

Explicit `environment` and `release` options override the labels supplied by the plugin.

**HTTP Basic authentication.** If your site protects `/monitoring` with HTTP Basic authentication, enable same-origin credentials only in builds for that site. No additional environment variables are required.

```ts
initSentry({
    transportOptions: {
        fetchOptions: { credentials: 'same-origin' },
    },
});
```

With `same-origin`, the browser can send HTTP credentials and cookies to your application. Laravel does not forward these request headers to Rustrak. The helper treats any other value, including `include`, as `omit` and always sets `referrerPolicy` to `no-referrer`.

**Privacy overrides.** The helper merges `dataCollection` at the top level only. A nested object replaces the entire default for that key. Set every field you need to restrict, as the SDK may collect omitted fields. For example, to allow AI inputs while keeping outputs private, use `genAI: { inputs: true, outputs: false }`. When overriding `httpHeaders`, specify both `request` and `response`. Omit keys you want to keep at the helper's defaults. Passing `undefined` can restore SDK defaults.

**Browser tracing** is off by default. To include [browser tracing](https://docs.sentry.io/platforms/javascript/guides/react/tracing/) and sample about 10% of page loads, set `VITE_SENTRY_TRACES_SAMPLE_RATE=0.1` before building. This lets Vite exclude the tracing code from error-only builds. Rebuild after changing the variable or updating the module through Composer.

Use `beforeSend` to filter error events and `beforeSendSpan` to redact individual spans. The SDK's `tracesSampleRate` option overrides the rate. If you enable tracing entirely in code or supply your own `integrations` list, include `Sentry.browserTracingIntegration()` in that list.

### Optional source maps with Vite

[Source maps](https://rustrak.dev/usage/source-maps/) let Rustrak show the original file and line for minified JavaScript errors. They can contain the original frontend code. Upload them only from a trusted build machine with access to the private receiver.

Use the [Vite plugin from the quick start](#quick-start) and install the upload dependency in your application. Replace any other Sentry Vite plugin to avoid uploading twice.

```bash
npm install --save-dev @sentry/bundler-plugins@^11.29.0
```

Use the same DSNs as the application. Add just one build secret, `SENTRY_AUTH_TOKEN`, from **Rustrak → Settings → API Tokens**. Grant only `source-maps:create` for the browser project. Keep the token out of Git and never give it a `VITE_` prefix. Do not reuse a Sentry Cloud token.

- With `SENTRY_BROWSER_DSN=true`, the helper reads `SENTRY_LARAVEL_DSN` and falls back to `SENTRY_DSN` only if the former is unset. A separate browser DSN selects its own server, port and project ID.
- An empty or missing token or a disabled tunnel skips uploads. An invalid destination warns and skips the upload. A failed upload warns and lets the build finish.
- Uploads default to Vite's production mode. For `vite build --mode staging`, use `defineConfig(({ mode }) => ({ plugins: [sentryPlugin(mode)] }))` to upload maps in that mode. Browser reporting always reads the active build mode.

Leave `build.sourcemap` unset. During an enabled build, the helper requests hidden maps and removes them from the public build. If the upload fails, the upstream plugin may keep a copy in the build machine’s temporary directory. It disables plugin telemetry, release creation and commit tracking. It passes through `SENTRY_RELEASE` when supplied. Rustrak matches frames by debug ID.

**Receiver access.** If the receiver normally accepts only events, allow build machines to use the following routes. The helper uses the fixed organization slug `rustrak`. Rustrak accepts any organization slug.

| Method | Path |
|---|---|
| GET | `/api/0/organizations/rustrak/` |
| GET, POST | `/api/0/organizations/rustrak/chunk-upload/` |
| POST | `/api/0/organizations/rustrak/artifactbundle/assemble/` |

The chunk upload URL returned by Rustrak must be reachable from the build machine. Allow enough space for multipart uploads on that route. The event tunnel's 1 MiB limit still applies to browser reports.

Check the build log for a successful upload and verify that no `.map` files remain in `public/build`. Trigger a new error in compiled application code to check the original file and line in Rustrak. Code typed into the browser console has no source map.

### Using your own SDK setup

If you call `Sentry.init()` directly, include these options in your existing browser setup.

```ts
Sentry.init({
    // Keep your privacy settings and other SDK options here.
    dsn: `https://public@${window.location.host}/1`,
    tunnel: '/monitoring',
});
```

The SDK needs a valid DSN even with a [tunnel](https://docs.sentry.io/platforms/javascript/guides/react/configuration/options/#tunnel). Here, `public` and `1` are placeholders. The SDK posts to `/monitoring` on the current origin. Laravel ignores the envelope DSN when routing the report. Review the [module's privacy settings](resources/js/initSentry.js) when configuring your own SDK.

### Disabling browser reporting

With the plugin, unset `SENTRY_BROWSER_DSN` or set it to `false` for both Laravel and the build, refresh cached configuration and rebuild. Without the plugin, also remove or guard the SDK initialization. An old bundle can still post to a disabled tunnel and receive `404`. Leaving the tunnel enabled keeps it open even if the SDK is off.

### Inertia server-side rendering

The browser SDK stays off while JavaScript renders on the server. It can still start in the browser when React takes over. If rendering fails on the server, Inertia can fall back to rendering in the browser without throwing a Laravel exception. A working page can hide an SSR failure.

When Inertia dispatches [`SsrRenderFailed`](https://inertiajs.com/docs/v3/advanced/server-side-rendering), Laravel Rustrak sends one error through the Laravel Sentry SDK to the **PHP project**, even if browser reporting is off. This uses the existing PHP DSN, callbacks and privacy filter. No additional dependency or environment variable is required. Applications without that event or without a configured PHP SDK have nothing to set up.

The report includes the component, error message and source location when available. The listener does not attach the Inertia page, its props or the raw JavaScript stack. Avoid sensitive data in error messages. If `inertia.ssr.throw_on_error` is enabled, the listener leaves reporting to Laravel's exception handler.

**Avoid duplicate reports.** `php artisan inertia:start-ssr` can also report errors written to stderr by the Node renderer. If the command or your own listener already reports the same failures, set `'report_ssr_failures' => false` in `config/rustrak.php`. Run `php artisan vendor:publish --tag=rustrak-config` if you need that file. This disables only the package's Inertia listener.

Each failed render can generate a PHP event. The browser tunnel's rate limit does not apply. Use the PHP SDK's sampling or callbacks to limit volume. Errors outside Inertia's rendering process require separate monitoring.

### Optional user IDs with Inertia

If your app uses Inertia 3, pass its router and initial page to `trackSentryUser`. The module has no Inertia dependency. Call the helper once when starting the app so each listener is registered once. In an existing `createInertiaApp` call, keep your other options and add the tracking call to `withApp`.

```ts
import { createInertiaApp, router } from '@inertiajs/react';
import {
    initSentry,
    trackSentryUser,
} from '../../vendor/therealedatta/laravel-rustrak/resources/js/initSentry.js';

initSentry();

void createInertiaApp({
    // Keep your existing page resolver and other options.
    withApp(app, { page }) {
        trackSentryUser(router, page);
        return app;
    },
});
```

If you use `setup({ el, App, props })`, call `trackSentryUser(router, props.initialPage)` there instead. The helper skips server-side rendering and does nothing when Sentry is disabled.

By default, the helper reads `page.props.auth?.user?.id`. For a different page structure, replace the tracking call with your own ID selector.

```ts
trackSentryUser(router, page, page => page.props.currentUser?.id);
```

Return only an [internal user ID](#privacy) or `null` / `undefined` for a guest. The helper sets the ID as a string on the initial page and updates it on `beforeUpdate` and `navigate`, including same-URL visits and history navigation. When the ID is missing, the helper calls `Sentry.setUser(null)` to clear the previous user without a page reload.

## Privacy

The default filter runs automatically. You can leave `RUSTRAK_PRIVACY` unset.

- Removes standard user fields except the internal user ID, cookies, request bodies, URL query strings and fragments, frame variables and SQL bindings. The only request header retained in the report is `User-Agent` when provided by the SDK. It can help diagnose browser and operating system issues.
- Redacts common email addresses, credentials including those in JSON text, JWTs, password reset links, UI selector labels, the SQL appended to Laravel database exceptions, duplicate entry values and common SQL literals.
- Keeps useful diagnostic data including redacted messages, breadcrumbs, source lines, fingerprints, source map references, routes, job names, timings, numeric AI token counts and parameterized SQL descriptions. In PostgreSQL and SQLite, the filter preserves common quoted table names but may mask column names in the SELECT list.
- Processes JSON object items including errors, transactions, SDK 11 span batches, PHP cron check-ins, sessions, logs and metrics. Discards attachments, profiles, replays and opaque items. Keeps only a valid event ID and send timestamp from the envelope header. Recalculates byte lengths and preserves the media type and batch count.

**User ID.** The filter sends user IDs as strings so Rustrak can count affected users. It accepts nonnegative integer IDs, digit strings, UUIDs and ULIDs. It applies the same rule to `user.id` and `sentry.user.id` attributes. Unsupported IDs, including email addresses, are dropped so different users never share a placeholder ID.

Only supply an internal ID. A phone number made entirely of digits also passes the format check. An ID is still personal data. If you manage user IDs yourself, call `Sentry.setUser({ id: String(id) })` after login and `Sentry.setUser(null)` on logout. For PHP, the filter keeps only the internal ID from the SDK's user data.

### PHP user IDs

**New default in 1.6.** On matched HTTP routes, Laravel Rustrak adds the authenticated user's internal ID to PHP errors and messages. Set `SENTRY_USER_ID=false` before upgrading to keep automatic IDs off. To enable them, omit the variable or use the unquoted value `true`. Values such as `1` leave them off. Check that your authentication identifier is safe to send. Even a numeric ID can identify a person.

The package reads only `getAuthIdentifier()` from a user the active Laravel guard has already loaded. It validates the ID before your `before_send` callback runs, even with `RUSTRAK_PRIVACY=false`. The callback can change or remove it. The package leaves an existing Sentry user untouched.

Guests, errors before authentication and errors after logout get no automatic ID. Neither do console commands, queue workers, transactions, Sentry structured logs or metrics. Jobs running synchronously within the HTTP request and log entries reported as Sentry errors can include the ID. [React user tracking](#optional-user-ids-with-inertia) is independent.

**Upgrading from 1.5.** Remove `'data_collection' => ['user_info' => true]` if you enabled it just for IDs. You can delete `config/sentry.php` if that was its only setting. Refresh any cached configuration and restart long-running workers.

`SENTRY_USER_ID` controls only the ID added by this package. The SDK's `user_info` setting stays off by default. Enabling it separately can expose email, username and IP to callbacks. Setting `SENTRY_USER_ID=false` leaves user data supplied by your application or the SDK subject to the usual privacy filter.

### PHP data collection

Since 1.5, Laravel Rustrak limits what [`sentry/sentry-laravel` 4.29+](https://github.com/getsentry/sentry-laravel/releases/tag/4.29.0) collects before your callbacks run. The envelope filter still runs afterwards. No extra environment variable or published config is required.

By default the PHP SDK collects only `User-Agent` from request headers and no response headers. It skips automatic user details, cookies, HTTP bodies, query parameters, AI inputs and outputs, database bindings, queued job arguments and stack frame variables. You still get errors, source context and any tracing you have enabled.

**Upgrading from 1.4.** The package fills gaps in partial `data_collection` arrays with the restrictive defaults above. Custom filters also receive less data by default. Opt in to the fields they need.

You can override `http_headers.request`, `http_headers.response`, `gen_ai.inputs` and `gen_ai.outputs` independently. Specify `mode` when writing rules for cookies, headers, query parameters or stack frame variables. If you supply only `terms`, the SDK treats them as a deny list and collects everything else. A rule replaces the entire list of terms. An empty rule (`[]`) keeps the package default.

Use `['mode' => 'off']` for cookies, headers and query parameters. For example, use `'http_headers' => ['request' => ['mode' => 'off']]` to omit even `User-Agent`. These settings affect PHP collection only. Allowing a field here does not bypass the envelope filter.

With no `data_collection` array, the package preserves legacy collection if you explicitly enabled `send_default_pii` or disabled source context with `context_lines => null`. Adding a `data_collection` array overrides `context_lines => null` and includes at least the failing source line. A prebuilt `DataCollectionOptions` object keeps its own settings.

On `sentry/sentry-laravel` 4.5–4.28 the SDK's collection settings stay unchanged. Omit `data_collection` and keep `send_default_pii` set to `false`. [PHP user IDs](#php-user-ids) work on these versions too.

**Failed queries.** The filter replaces the connection details and SQL that Laravel appends to database errors with `[SQL]`, even when the SDK truncates the query. The database driver's own message can still contain values. Successful parameterized queries remain available in spans and breadcrumbs. The failed query itself does not.

**Review what your application sends.** Filtering runs on the Laravel server, after the browser has sent its request. Patterns can miss personal data and secrets in free text, custom fields, SQL, file paths and URL segments. Names, phone numbers, identifiers and IP addresses may remain. Keep sensitive data out of logs and telemetry at the source. This package alone cannot guarantee anonymity or GDPR compliance.

The package wraps the HTTP client on Laravel's `Sentry\ClientBuilder`. Your SDK callbacks such as `before_send` still run first. The PHP SDK uses its own DSN, even without a browser DSN. Clients created outside the container, custom transports that bypass that HTTP client and other outputs such as Spotlight are outside the filter.

### Replacing or disabling the filter

To replace the filter for **both** SDKs, publish the configuration and set `privacy_filter` in `config/rustrak.php` to an invokable class such as `App\Support\ErrorPrivacy::class`.

```bash
php artisan vendor:publish --tag=rustrak-config
```

Laravel resolves the class from the container. It receives each original decoded JSON object and its item type. Return a JSON object or `null` to drop the item. This example reuses the built-in redaction, removes extra fields and discards logs.

```php
namespace App\Support;

use stdClass;
use TheRealEdatta\Rustrak\Privacy\Redactor;

final class ErrorPrivacy
{
    public function __construct(private readonly Redactor $redact) {}

    public function __invoke(stdClass $payload, string $type): ?stdClass
    {
        if ($type === 'log') {
            return null;
        }

        $clean = ($this->redact)($payload, $type);
        unset($clean->extra);

        return $clean;
    }
}
```

A replacement filter takes responsibility for all payload redaction. Envelope header and item restrictions still apply. If the class cannot be resolved or filtering fails, the package discards the envelope and issues a generic warning. It never retries with the original content.

Set `RUSTRAK_PRIVACY=false` in `.env` to disable redaction, including any replacement class. This also leaves the PHP SDK's data collection settings unchanged. PHP envelopes pass through unchanged. Browser reports can now include personal data, attachments and the placeholder DSN with the application host. The tunnel still validates the envelope structure and removes browser cron check-ins. Use the unquoted Laravel values `true` or `false`. Invalid settings keep filtering enabled and trigger a warning.

## Browser delivery

Since 1.5, the package adds `/monitoring` to the Laravel Sentry SDK's effective `ignore_transactions` list, preserving existing exclusions. This avoids recording an extra PHP performance transaction for each browser report. The SDK matches the exact transaction name regardless of HTTP method, even with privacy or forwarding disabled. This leaves error reporting and browser forwarding unchanged.

When enabled, `POST /monitoring` is public, even if the site never loads the JavaScript SDK. Anyone can submit reports to the configured project. The placeholder DSN provides no authentication. The route runs outside the `web` middleware group and needs no session or CSRF token. Laravel builds the destination URL and query string itself. It forwards the envelope and its gzip encoding when applicable, discarding incoming cookies, authorization headers and client IP headers.

The tunnel always drops `check_in` items so browser reports cannot update cron monitors. Other valid items in the same envelope are still processed. PHP check-ins continue to work.

The tunnel accepts up to 1 MiB per request, including after decompression and filtering. The package imposes no such limit on PHP SDK reports. The receiver may impose its own limits. Each browser request occupies a PHP worker during delivery. The connection timeout is one second and the total timeout is three seconds. The package makes one attempt and follows no redirects.

The tunnel allows 60 requests per minute per application and IP by default. Change `RUSTRAK_REQUESTS_PER_MINUTE` to a positive integer if you need more capacity, for example when many browsers share an IP and stream spans. Invalid values use the default. The limiter uses Laravel's cache, `APP_URL` and the IP Laravel resolves for the request. Configure trusted proxies and use a persistent cache. Set a distinct application URL or cache prefix for applications that share a cache.

| Status | Meaning |
|---|---|
| `204` | No items left after filtering |
| `400` | Empty body, malformed envelope or gzip decoding failure |
| `404` | Tunnel disabled, invalid receiver configuration or unknown route |
| `405` | Wrong HTTP method |
| `413` | Body exceeds the size limit |
| `415` | Unsupported content encoding |
| `429` | Local or upstream rate limit reached |
| `502` | Connection failure or an upstream redirect |
| `503` | Filter unavailable or failed |

Other receiver responses keep their original status. The browser receives an empty response with only `Retry-After` and `X-Sentry-Rate-Limits` relayed from upstream. For browser and PHP reports, the package logs an error on connection failures and on receiver responses with status `3xx`, `401`, `403`, `404` or `5xx`. Local tunnel rejections and `429` rate limits do not trigger this delivery error. Log messages are limited to one per category per application per hour using the limiter cache. They omit DSNs, payloads and exception details.

## Checking the installation

```bash
php artisan route:list --name=rustrak
curl -i --data-binary '{}' https://app.example.test/monitoring
```

The route is always registered. An empty JSON object returns `204` when forwarding is enabled and `404` when disabled or misconfigured. Neither response sends an event or checks connectivity to Rustrak. For an end-to-end check, capture a test exception in staging and verify that it appears in the intended Rustrak project.

## Requirements

- PHP 8.1 or later, subject to the PHP requirements of the Laravel version.
- Laravel 10, 11, 12 or 13.
- Network access from the application server to the receiver.
- PHP zlib for gzip requests.

## Testing

```bash
composer install
vendor/bin/phpunit
vendor/bin/pint --test
```

Tests use Orchestra Testbench, a serialized Sentry browser SDK 11.29 span batch and local HTTP fakes. No live Rustrak server is required. CI also runs the full suite on PHP 8.1 and Laravel 10 with `sentry/sentry-laravel` 4.5.0 and `sentry/sentry` 4.7.0.

To test the React helper and the optional Vite plugin, use Node.js 24. The tests compile a fixture with Vite and upload only to a temporary loopback HTTP server.

```bash
npm install --prefix . --ignore-scripts --no-save --no-package-lock vite@8 @sentry/bundler-plugins@11.29.0
node --test tests/ViteTest.mjs
```

## License

[MIT](LICENSE)
