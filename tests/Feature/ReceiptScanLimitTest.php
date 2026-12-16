<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\OpenRouterReceiptScanner;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReceiptScanLimitTest extends TestCase
{
    public function test_one_user_can_scan_consecutive_batches_without_a_per_minute_limit(): void
    {
        config(['services.openrouter.api_key' => 'local-test']);
        $this->mock(OpenRouterReceiptScanner::class)
            ->shouldReceive('scan')->times(61)->andReturn(['isReceipt' => true]);
        $scan = fn () => $this->postJson('/api/receipt-scans', [
            'images' => [['base64' => 'test', 'mimeType' => 'image/jpeg']],
        ]);
        Sanctum::actingAs((new User)->forceFill(['id' => 1]));
        for ($i = 0; $i < 61; $i++) {
            $scan()->assertOk();
        }
    }
}
