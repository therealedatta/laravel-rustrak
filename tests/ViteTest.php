<?php

namespace TheRealEdatta\Rustrak\Tests;

use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\File;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class ViteTest extends TestCase
{
    private function vite(): Vite
    {
        $public = sys_get_temp_dir().'/rustrak-'.bin2hex(random_bytes(8));
        File::makeDirectory($public.'/build', 0755, true);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($public));
        $this->app->usePublicPath($public);
        File::put($public.'/build/manifest.json', '{"app.js":{"src":"app.js","file":"assets/app.js"}}');

        return app(Vite::class);
    }

    public function test_browser_reporting_is_off_unless_a_test_opts_in_before_rendering(): void
    {
        $vite = $this->vite()->useScriptTagAttributes(['data-custom' => 'kept']);

        $html = $vite('app.js')->toHtml();
        $this->assertStringContainsString('data-sentry-test-disabled', $html);
        $this->assertStringContainsString('data-custom="kept"', $html);

        config(['rustrak.report_during_tests' => true]);
        $this->assertStringNotContainsString('data-sentry-test-disabled', $vite('app.js')->toHtml());
    }

    public function test_the_dev_server_also_marks_test_pages(): void
    {
        $vite = $this->vite();
        File::put(public_path('hot'), 'http://localhost:5173');

        $html = $vite('app.js')->toHtml();
        $this->assertStringContainsString('http://localhost:5173/app.js', $html);
        $this->assertStringContainsString('data-sentry-test-disabled', $html);
    }

    protected function production($app): void
    {
        $app->instance('env', 'production');
    }

    #[DefineEnvironment('production')]
    public function test_normal_pages_have_no_test_attribute(): void
    {
        $vite = $this->vite();
        $this->assertStringNotContainsString('data-sentry-test-disabled', $vite('app.js')->toHtml());
    }
}
