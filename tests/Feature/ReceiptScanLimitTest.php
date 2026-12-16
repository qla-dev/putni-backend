<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\OpenRouterReceiptScanner;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReceiptScanLimitTest extends TestCase
{
    public function test_full_premium_batch_and_retries_are_allowed_but_still_limited(): void
    {
        config(['services.openrouter.api_key' => 'local-test']);
        $this->mock(OpenRouterReceiptScanner::class)
            ->shouldReceive('scan')->times(61)->andReturn(['isReceipt' => true]);
        $scan = fn () => $this->postJson('/api/receipt-scans', [
            'images' => [['base64' => 'test', 'mimeType' => 'image/jpeg']],
        ]);
        Sanctum::actingAs((new User)->forceFill(['id' => 1]));
        for ($i = 0; $i < 60; $i++) {
            $scan()->assertOk();
        }
        $scan()->assertStatus(429);
        Sanctum::actingAs((new User)->forceFill(['id' => 2]));
        $scan()->assertOk();
    }
}
