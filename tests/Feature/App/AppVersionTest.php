<?php

namespace Tests\Feature\App;

use Tests\TestCase;

class AppVersionTest extends TestCase
{
    public function test_app_version_is_public_and_reports_the_configured_values(): void
    {
        config(['services.android_app' => [
            'min_version_code' => 4, 'latest_version_code' => 4,
            'latest_version_name' => '1.3', 'download_url' => 'https://starupworld.com/app.apk',
        ]]);

        $this->getJson('/api/v1/app-version')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.min_version_code', 4)
            ->assertJsonPath('data.latest_version_name', '1.3')
            ->assertJsonPath('data.download_url', 'https://starupworld.com/app.apk');
    }

    public function test_no_forced_update_by_default(): void
    {
        config(['services.android_app.min_version_code' => 0]);

        $this->getJson('/api/v1/app-version')->assertOk()->assertJsonPath('data.min_version_code', 0);
    }
}
