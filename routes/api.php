<?php

use App\Http\Controllers\Api\AllowanceRateController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\LampyrisAuthController;
use App\Http\Controllers\Api\ReceiptScanController;
use App\Http\Controllers\Api\RevenueCatController;
use App\Http\Controllers\Api\TravelOrderController;
use App\Http\Controllers\Api\TravelOrderExportController;
use App\Http\Controllers\Api\UserVehicleController;
use Illuminate\Support\Facades\Route;

Route::get('health', fn () => response()->json([
    'status' => 'ok',
    'timestamp' => now()->toIso8601String(),
]));

Route::get('ota/assets/{hash}', function (string $hash) {
    $dir = storage_path('app/private/ota-staging');
    abort_unless(is_file($dir.'/'.$hash), 404);
    foreach (glob($dir.'/*.json') as $path) {
        $release = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        foreach ([$release['launchAsset'], ...$release['assets']] as $asset) {
            if ($asset['hash'] === $hash) {
                return response()->file($dir.'/'.$hash, [
                    'Content-Type' => $asset['contentType'],
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'public, max-age=31536000, immutable',
                ]);
            }
        }
    }
    abort(404);
})->where('hash', '[A-Za-z0-9_-]{43}');

Route::get('ota/manifest', function (\Illuminate\Http\Request $request) {
    $headers = ['Cache-Control' => 'no-store'];
    if ($request->header('expo-protocol-version') !== '1') {
        return response('', 400, $headers);
    }
    if ($request->header('x-putni-ota-channel') !== 'staging'
        || $request->header('expo-runtime-version') !== '1.0.3-selfhost-staging.1'
        || !in_array($request->header('expo-platform'), ['android', 'ios'], true)) {
        return response('', 404, $headers);
    }

    $headers += [
        'expo-protocol-version' => '1',
        'expo-sfv-version' => '0',
        'Vary' => 'Accept, expo-runtime-version, expo-platform, x-putni-ota-channel',
    ];
    $path = storage_path('app/private/ota-staging/active.json');
    if ($request->header('expo-platform') !== 'android' || !is_file($path)) {
        return response()->noContent(204, $headers);
    }
    $raw = file_get_contents($path);
    $manifest = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if ($manifest['runtimeVersion'] !== $request->header('expo-runtime-version')
        || $manifest['id'] === $request->header('expo-current-update-id')) {
        return response()->noContent(204, $headers);
    }
    $type = $request->prefers(['application/expo+json', 'application/json']);
    if (!$type || $request->hasHeader('expo-expect-signature')) {
        return response('', 406, $headers);
    }
    return response($raw, 200, $headers + ['Content-Type' => $type]);
});

Route::prefix('auth')->group(function () {
    Route::post('google', [AuthController::class, 'google']);
    Route::post('apple', [AuthController::class, 'apple']);

    Route::middleware(['auth:sanctum', 'putni.user'])->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::patch('me', [AuthController::class, 'update']);
        Route::delete('me', [AuthController::class, 'destroy']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('revenuecat/sync-credits', [RevenueCatController::class, 'syncCredits']);
        Route::post('credits/consume', [RevenueCatController::class, 'consumeCredit']);
    });
});

Route::prefix('lampyris/auth')->group(function () {
    Route::post('google', [LampyrisAuthController::class, 'google']);
    Route::post('apple', [LampyrisAuthController::class, 'apple']);

    Route::middleware(['auth:sanctum', 'lampyris.user'])->group(function () {
        Route::get('me', [LampyrisAuthController::class, 'me']);
        Route::post('logout', [LampyrisAuthController::class, 'logout']);
    });
});

Route::middleware(['auth:sanctum', 'putni.user'])->group(function () {
    Route::get('allowance-rates', [AllowanceRateController::class, 'index']);
    Route::get('vehicles/catalog', [UserVehicleController::class, 'catalog']);
    Route::apiResource('vehicles', UserVehicleController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::post('receipt-scans', [ReceiptScanController::class, 'store'])
        // One request per image: allow one full premium order plus retries.
        ->middleware('throttle:60,1,receipt-scans:');
    Route::get('company', [CompanyController::class, 'show']);
    Route::post('company', [CompanyController::class, 'store']);
    Route::patch('company', [CompanyController::class, 'update']);
    Route::post('company/join', [CompanyController::class, 'join']);
    Route::get('company/members/{member}', [CompanyController::class, 'member']);
    Route::delete('company/members/{member}', [CompanyController::class, 'removeMember']);
    Route::get('exports', [TravelOrderExportController::class, 'index']);
    Route::get('travel-orders/stats', [TravelOrderController::class, 'stats']);
    Route::get('travel-orders/{travelOrder}/exports/{exportFormat:name}', [TravelOrderExportController::class, 'show']);
    Route::get('travel-orders/{travelOrder}/receipt-images', [TravelOrderController::class, 'receiptImages']);
    Route::post('travel-orders/{travelOrder}/receipt-images', [TravelOrderController::class, 'storeReceiptImage']);
    Route::delete('travel-orders/{travelOrder}/receipt-images/{imageId}', [TravelOrderController::class, 'destroyReceiptImage']);
    Route::apiResource('travel-orders', TravelOrderController::class)
        ->only(['index', 'show', 'store', 'update', 'destroy']);
});
