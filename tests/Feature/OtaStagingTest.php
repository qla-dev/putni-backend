<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Support\Facades\Storage;

class OtaStagingTest extends TestCase
{
    public function test_staging_is_isolated_and_requires_exact_runtime(): void
    {
        $disk = Storage::fake('ota');
        $this->app->useStoragePath($disk->path(''));
        $headers = [
            'expo-protocol-version' => '1',
            'expo-platform' => 'android',
            'expo-runtime-version' => '1.0.3-selfhost-staging.1',
            'x-putni-ota-channel' => 'staging',
            'Accept' => 'multipart/mixed,application/expo+json,application/json',
        ];
        $get = fn ($change = []) => $this->get('/api/ota/manifest', $change + $headers);
        $get()->assertNoContent();
        $disk->put('app/private/ota-staging/active.json', json_encode([
            'id' => 'test', 'runtimeVersion' => $headers['expo-runtime-version'],
        ]));
        $get()->assertOk()->assertHeader('Content-Type', 'application/expo+json')->assertJsonPath('id', 'test');
        $get(['expo-platform' => 'ios'])->assertNoContent();
        $get(['expo-current-update-id' => 'test'])->assertNoContent();
        $get(['expo-runtime-version' => 'other'])->assertNotFound();
        $get(['x-putni-ota-channel' => 'production'])->assertNotFound();
        $get(['expo-expect-signature' => 'sig'])->assertStatus(406);
        $get(['expo-protocol-version' => '0'])->assertBadRequest();
    }
}
