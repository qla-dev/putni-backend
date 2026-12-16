<?php

namespace Tests\Feature;

use App\Models\TravelOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class TravelOrderCrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_create_list_update_and_delete_an_order(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $created = $this->withToken($token)
            ->postJson('/api/travel-orders', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.order.id', 'order-client-1')
            ->assertJsonPath('data.order.isRoundTrip', true)
            ->assertJsonPath('data.remainingAiOrders', 4);

        $this->assertSame(4, $user->refresh()->ai_order_credits);

        $this->withToken($token)
            ->getJson('/api/travel-orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.orderNumber', 'PN-2026-001');

        $this->withToken($token)
            ->patchJson('/api/travel-orders/order-client-1', ['status' => 'poslano', 'isRoundTrip' => false])
            ->assertOk()
            ->assertJsonPath('data.status', 'poslano')
            ->assertJsonPath('data.isRoundTrip', false);

        $this->withToken($token)
            ->deleteJson('/api/travel-orders/order-client-1')
            ->assertNoContent();

        $this->assertDatabaseCount('travel_orders', 0);
    }

    public function test_discount_lines_survive_creation_and_subsequent_full_expense_updates(): void
    {
        $user = User::factory()->create();
        $this->withToken($user->createToken('test')->plainTextToken);
        $payload = $this->payloadWithImages(1);
        $expense = $payload['expenses'][0];
        $expense['amountInEur'] = $expense['originalAmount'] = $expense['subtotal'] = 8.55;
        $expense['items'] = [
            ['name' => 'Stavka', 'quantity' => 1, 'unitPrice' => 10, 'total' => 10],
            ['name' => 'KORTING 40%', 'quantity' => 1, 'unitPrice' => -0.88, 'total' => -0.88],
            ['name' => 'Popust', 'quantity' => 1, 'unitPrice' => -0.06, 'total' => -0.06],
            ['name' => 'Popust', 'quantity' => 1, 'unitPrice' => -0.30, 'total' => -0.30],
            ['name' => 'Popust', 'quantity' => 1, 'unitPrice' => -0.21, 'total' => -0.21],
        ];
        $payload['expenses'] = [$expense];
        $this->postJson('/api/travel-orders', $payload)->assertCreated()
            ->assertJsonPath('data.order.expenses.0.items.1.unitPrice', -0.88)
            ->assertJsonPath('data.order.expenses.0.originalAmount', 8.55);

        $uri = '/api/travel-orders/order-client-1';
        $next = $this->payloadWithImages(1)['expenses'][0];
        $next['id'] = 'receipt-2';
        $this->patchJson($uri, ['expenses' => [$expense, $next]])->assertOk();
        $this->getJson($uri)->assertOk()->assertJsonCount(2, 'data.expenses')
            ->assertJsonPath('data.expenses.0.items.4.total', -0.21)
            ->assertJsonPath('data.expenses.0.amountInEur', 8.55);

        $invalid = $expense;
        $invalid['items'][1]['total'] = 0.88;
        $this->patchJson($uri, ['expenses' => [$invalid]])->assertUnprocessable()
            ->assertJsonValidationErrors('expenses.0.items.1.total');

        $expense['amountInEur'] = $expense['originalAmount'] = $expense['subtotal'] = -1;
        $expense['items'][1]['quantity'] = -1;
        $this->patchJson($uri, ['expenses' => [$expense]])->assertUnprocessable()
            ->assertJsonValidationErrors(['expenses.0.amountInEur', 'expenses.0.originalAmount',
                'expenses.0.subtotal', 'expenses.0.items.1.quantity']);
        $this->getJson($uri)->assertJsonCount(2, 'data.expenses');
    }

    public function test_premium_receipt_image_limit_is_persisted_and_enforced(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;
        $payload = $this->payloadWithImages(11);

        $this->withToken($token)
            ->postJson('/api/travel-orders', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('receiptImages');

        array_pop($payload['receiptImages']);
        $this->withToken($token)
            ->postJson('/api/travel-orders', $payload)
            ->assertCreated()
            ->assertJsonPath('data.order.premiumReceiptImages', false);

        $upload = [
            'id' => 'image-11',
            'expenseId' => 'receipt-1',
            'image' => UploadedFile::fake()->image('receipt.png'),
        ];
        $this->withToken($token)
            ->post('/api/travel-orders/order-client-1/receipt-images', $upload, ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        $this->withToken($token)
            ->patchJson('/api/travel-orders/order-client-1', ['premiumReceiptImages' => true])
            ->assertOk()
            ->assertJsonPath('data.premiumReceiptImages', true);
        $this->assertSame(0, $user->refresh()->ai_order_credits);

        $response = $this->withToken($token)
            ->post('/api/travel-orders/order-client-1/receipt-images', $upload, ['Accept' => 'application/json'])
            ->assertCreated();
        $path = parse_url($response->json('data.imageUri'), PHP_URL_PATH);
        File::delete(public_path(ltrim((string) $path, '/')));

        $this->assertDatabaseHas('travel_orders', [
            'client_id' => 'order-client-1',
            'premium_receipt_images' => true,
        ]);

        $this->withToken($token)
            ->getJson('/api/travel-orders/order-client-1')
            ->assertOk()
            ->assertJsonPath('data.premiumReceiptImages', true);

        $this->withToken($token)
            ->getJson('/api/travel-orders')
            ->assertOk()
            ->assertJsonPath('data.0.premiumReceiptImages', true);

        $this->withToken($token)
            ->getJson('/api/travel-orders/order-client-1/receipt-images')
            ->assertOk()
            ->assertJsonCount(11, 'data');
    }

    public function test_premium_creation_costs_five_and_allows_exactly_fifty_images(): void
    {
        $user = User::factory()->create(['ai_order_credits' => 5]);
        $this->withToken($user->createToken('test')->plainTextToken);
        $payload = $this->payloadWithImages(51);
        $payload['premiumReceiptImages'] = true;
        $this->postJson('/api/travel-orders', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('receiptImages');
        $this->assertSame(5, $user->refresh()->ai_order_credits);

        array_pop($payload['receiptImages']);
        $this->postJson('/api/travel-orders', $payload)
            ->assertCreated()
            ->assertJsonPath('data.remainingAiOrders', 0)
            ->assertJsonPath('data.order.premiumReceiptImages', true);

        $uri = '/api/travel-orders/order-client-1/receipt-images';
        $upload = [
            'id' => 'image-51',
            'expenseId' => 'receipt-1',
            'image' => UploadedFile::fake()->image('receipt.png'),
        ];
        $this->post($uri, $upload, ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('image');

        $upload['id'] = 'image-50';
        $response = $this->post($uri, $upload, ['Accept' => 'application/json'])->assertCreated();
        File::delete(public_path(ltrim($response->json('data.imageUri'), '/')));
        $this->getJson($uri)->assertOk()->assertJsonCount(50, 'data');
        $this->assertSame(0, $user->refresh()->ai_order_credits);
    }

    public function test_upgrade_costs_four_once_even_with_retries_and_stale_updates(): void
    {
        $user = User::factory()->create(['ai_order_credits' => 5]);
        $this->withToken($user->createToken('test')->plainTextToken);
        $this->postJson('/api/travel-orders', $this->payloadWithImages(10))
            ->assertCreated()->assertJsonPath('data.remainingAiOrders', 4);

        $uri = '/api/travel-orders/order-client-1';
        $upgrade = ['premiumReceiptImages' => true];
        $this->patchJson($uri, $upgrade + ['receiptImages' => $this->payloadWithImages(51)['receiptImages']])
            ->assertUnprocessable()->assertJsonValidationErrors('receiptImages');
        $this->assertSame(4, $user->refresh()->ai_order_credits);

        $this->patchJson($uri, $upgrade + ['receiptImages' => $this->payloadWithImages(49)['receiptImages']])
            ->assertOk()->assertJsonPath('data.premiumReceiptImages', true);
        $this->assertSame(0, $user->refresh()->ai_order_credits);
        $this->patchJson($uri, ['premiumReceiptImages' => false, 'notes' => 'Updated'])
            ->assertOk()->assertJsonPath('data.premiumReceiptImages', true);
        $this->patchJson($uri, $upgrade)
            ->assertOk()->assertJsonPath('data.premiumReceiptImages', true);

        $response = $this->post($uri.'/receipt-images', [
            'id' => 'image-50',
            'expenseId' => 'receipt-1',
            'image' => UploadedFile::fake()->image('receipt.png'),
        ], ['Accept' => 'application/json'])->assertCreated();
        File::delete(public_path(ltrim($response->json('data.imageUri'), '/')));
        $this->getJson($uri.'/receipt-images')->assertOk()->assertJsonCount(50, 'data');
        $this->assertSame(0, $user->refresh()->ai_order_credits);
    }

    public function test_insufficient_credits_cannot_create_or_upgrade_a_premium_order(): void
    {
        $user = User::factory()->create(['ai_order_credits' => 4]);
        $this->withToken($user->createToken('test')->plainTextToken);
        $this->postJson('/api/travel-orders', $this->payload() + ['premiumReceiptImages' => true])
            ->assertUnprocessable();
        $this->assertDatabaseCount('travel_orders', 0);
        $this->assertSame(4, $user->refresh()->ai_order_credits);

        $this->postJson('/api/travel-orders', $this->payload())->assertCreated();
        $this->patchJson('/api/travel-orders/order-client-1', [
            'premiumReceiptImages' => true,
            'receiptImages' => $this->payloadWithImages(11)['receiptImages'],
        ])->assertUnprocessable();
        $order = TravelOrder::query()->sole();
        $this->assertFalse($order->premium_receipt_images);
        $this->assertEmpty($order->receipt_images);
        $this->assertSame(3, $user->refresh()->ai_order_credits);
    }

    public function test_android_build_16_prepays_four_credits_then_syncs_the_full_order(): void
    {
        $user = User::factory()->create(['ai_order_credits' => 5]);
        $this->withToken($user->createToken('android')->plainTextToken);
        $payload = $this->payloadWithImages(10);
        $order = $this->postJson('/api/travel-orders', $payload)
            ->assertCreated()->assertJsonPath('data.remainingAiOrders', 4)
            ->json('data.order');

        foreach ([3, 2, 1, 0] as $remaining) {
            $this->post('/api/auth/credits/consume', [], ['Accept' => 'application/json'])
                ->assertOk()->assertJsonPath('data.user.remainingAiOrders', $remaining);
        }
        $this->assertSame(0, $user->refresh()->ai_order_credits);
        $this->assertDatabaseHas('premium_upgrade_prepayments', [
            'user_id' => $user->id, 'account_id' => $user->id, 'credits' => 4,
        ]);

        $uri = '/api/travel-orders/order-client-1';
        $order['premiumReceiptImages'] = true;
        $this->patchJson($uri, $order)->assertOk()->assertJsonPath('data.premiumReceiptImages', true);
        $this->patchJson($uri, $order)->assertOk()->assertJsonPath('data.premiumReceiptImages', true);
        $this->assertDatabaseCount('premium_upgrade_prepayments', 0);
        app('auth')->forgetGuards();
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.remainingAiOrders', 0);
        $this->patchJson($uri, ['receiptImages' => $this->payloadWithImages(50)['receiptImages']])
            ->assertOk();
        $this->getJson($uri.'/receipt-images')->assertOk()->assertJsonCount(50, 'data');
    }

    public function test_partial_prepayments_are_applied_only_once_after_a_failed_sync(): void
    {
        $user = User::factory()->create(['ai_order_credits' => 10]);
        $this->withToken($user->createToken('test')->plainTextToken);
        $this->postJson('/api/travel-orders', $this->payload())->assertCreated();
        $this->postJson('/api/auth/credits/consume')->assertOk();
        $this->postJson('/api/auth/credits/consume')->assertOk();

        $uri = '/api/travel-orders/order-client-1';
        $upgrade = ['premiumReceiptImages' => true];
        $this->patchJson($uri, $upgrade + ['receiptImages' => $this->payloadWithImages(51)['receiptImages']])
            ->assertUnprocessable();
        $this->assertSame(7, $user->refresh()->ai_order_credits);
        $this->assertDatabaseHas('premium_upgrade_prepayments', ['user_id' => $user->id, 'credits' => 2]);
        $this->patchJson($uri, $upgrade)->assertOk();
        $this->assertSame(5, $user->refresh()->ai_order_credits);
        $this->assertDatabaseCount('premium_upgrade_prepayments', 0);
    }

    public function test_prepaid_credits_are_capped_and_cannot_be_redeemed_by_a_teammate(): void
    {
        $owner = User::factory()->create(['ai_order_credits' => 10]);
        $member = User::factory()->create();
        $company = $owner->ownedCompany()->create([
            'name' => 'Shared Team', 'invite_code' => 'TEAM01', 'share_ai_tokens' => true,
        ]);
        $company->members()->attach($member->id, ['role' => 'member']);
        $ownerToken = $owner->createToken('test')->plainTextToken;
        $this->withToken($ownerToken)->postJson('/api/travel-orders', $this->payload())->assertCreated();
        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/auth/credits/consume')->assertOk();
        }
        $this->assertSame(5, $owner->refresh()->ai_order_credits);

        app('auth')->forgetGuards();
        $this->withToken($member->createToken('test')->plainTextToken);
        $this->postJson('/api/travel-orders', ['id' => 'member-order'] + $this->payload())->assertCreated();
        $this->patchJson('/api/travel-orders/member-order', ['premiumReceiptImages' => true])->assertOk();
        $this->assertSame(0, $owner->refresh()->ai_order_credits);
        $this->assertSame(5, $member->refresh()->ai_order_credits);
        app('auth')->forgetGuards();
        $this->withToken($ownerToken)->patchJson('/api/travel-orders/order-client-1', [
            'premiumReceiptImages' => true,
        ])->assertOk();
        $this->assertDatabaseCount('premium_upgrade_prepayments', 0);
    }

    public function test_premium_upgrade_uses_the_shared_company_credit_balance(): void
    {
        $owner = User::factory()->create(['ai_order_credits' => 5]);
        $member = User::factory()->create(['ai_order_credits' => 80]);
        $company = $owner->ownedCompany()->create([
            'name' => 'Shared Team', 'invite_code' => 'TEST01', 'share_ai_tokens' => true,
        ]);
        $company->members()->attach($member->id, ['role' => 'member']);
        $this->withToken($member->createToken('test')->plainTextToken);
        $this->postJson('/api/travel-orders', $this->payload())->assertCreated();
        $this->assertSame(4, $owner->refresh()->ai_order_credits);
        $this->patchJson('/api/travel-orders/order-client-1', ['premiumReceiptImages' => true])
            ->assertOk()->assertJsonPath('data.premiumReceiptImages', true);
        $this->assertSame(0, $owner->refresh()->ai_order_credits);
        $this->assertSame(80, $member->refresh()->ai_order_credits);
    }

    public function test_legacy_images_count_towards_the_premium_limit_without_double_counting(): void
    {
        $user = User::factory()->create();
        $this->withToken($user->createToken('test')->plainTextToken);
        $payload = $this->payloadWithImages(50);
        $payload['premiumReceiptImages'] = true;
        $payload['expenses'][0]['imageData'] = 'image-data-1';
        $this->postJson('/api/travel-orders', $payload)->assertCreated();

        $payload['expenses'][0]['imageData'] = 'additional-image';
        $this->patchJson('/api/travel-orders/order-client-1', ['expenses' => $payload['expenses']])
            ->assertUnprocessable()->assertJsonValidationErrors('receiptImages');
        $this->getJson('/api/travel-orders/order-client-1/receipt-images')->assertJsonCount(50, 'data');
    }

    public function test_user_without_credits_cannot_create_an_order(): void
    {
        $user = User::factory()->create(['ai_order_credits' => 0]);
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/travel-orders', $this->payload())
            ->assertUnprocessable()
            ->assertJsonPath('message', 'No AI order credits remain.');

        $this->assertDatabaseCount('travel_orders', 0);
        $this->assertSame(0, $user->refresh()->ai_order_credits);
    }

    public function test_user_can_filter_and_paginate_orders_by_status(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->postJson('/api/travel-orders', $this->payload())->assertCreated();
        $template = TravelOrder::query()->firstOrFail();

        foreach (range(2, 7) as $index) {
            $order = $template->replicate();
            $order->client_id = "order-client-{$index}";
            $order->order_number = "PN-2026-00{$index}";
            $order->save();
        }

        foreach (range(8, 9) as $index) {
            $order = $template->replicate();
            $order->client_id = "order-client-{$index}";
            $order->order_number = "PN-2026-00{$index}";
            $order->status = 'poslano';
            $order->save();
        }

        $response = $this->withToken($token)
            ->getJson('/api/travel-orders?status=nacrt&limit=3&page=2')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 3);

        $this->assertSame(['nacrt'], array_values(array_unique($response->json('data.*.status'))));

        $this->withToken($token)
            ->getJson('/api/travel-orders?status=unknown')
            ->assertUnprocessable();
    }

    public function test_optional_profile_and_inclusion_fields_may_be_omitted_or_null(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;
        $payload = $this->payload();

        unset(
            $payload['employeeTitle'],
            $payload['employeeOib'],
            $payload['employeeIban'],
            $payload['lunchIncluded'],
            $payload['dinnerIncluded'],
            $payload['hotelIncluded'],
            $payload['residenceDistanceKm'],
        );
        $payload['breakfastIncluded'] = null;

        $this->withToken($token)
            ->postJson('/api/travel-orders', $payload)
            ->assertCreated()
            ->assertJsonPath('data.order.employeeTitle', null)
            ->assertJsonPath('data.order.breakfastIncluded', null);

        $this->assertDatabaseHas('travel_orders', [
            'client_id' => 'order-client-1',
            'employee_title' => null,
            'employee_oib' => null,
            'employee_iban' => null,
            'breakfast_included' => null,
        ]);
    }

    public function test_user_cannot_change_another_users_order(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $ownerToken = $owner->createToken('owner')->plainTextToken;
        $otherToken = $other->createToken('other')->plainTextToken;

        $this->withToken($ownerToken)->postJson('/api/travel-orders', $this->payload())->assertCreated();
        app('auth')->forgetGuards();
        $this->flushHeaders()->withToken($otherToken)
            ->getJson('/api/auth/me')
            ->assertJsonPath('user.id', $other->id);
        $this->withToken($otherToken)
            ->patchJson('/api/travel-orders/order-client-1', ['status' => 'odobreno'])
            ->assertNotFound();
        $this->withToken($otherToken)
            ->getJson('/api/travel-orders/order-client-1')
            ->assertNotFound();
    }

    public function test_expense_without_scanned_items_is_returned_with_an_editable_item(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;
        $payload = $this->payload();
        $payload['expenses'] = [[
            'id' => 'ticket-1',
            'category' => 'Avionska karta',
            'description' => 'Avionska karta',
            'vendor' => null,
            'receiptNumber' => null,
            'date' => '2026-07-20',
            'amountInEur' => 0,
            'originalAmount' => 0,
            'paymentMethod' => 'Nije prepoznato',
            'currency' => 'EUR',
            'imageData' => 'base64-receipt-image',
        ]];

        $this->withToken($token)
            ->postJson('/api/travel-orders', $payload)
            ->assertCreated()
            ->assertJsonPath('data.order.expenses.0.items.0.name', 'Avionska karta')
            ->assertJsonPath('data.order.expenses.0.items.0.quantity', 1)
            ->assertJsonPath('data.order.expenses.0.items.0.unitPrice', 0)
            ->assertJsonPath('data.order.expenses.0.items.0.total', 0);

        $storedTicket = TravelOrder::query()->where('client_id', 'order-client-1')->firstOrFail()->expenses[0];
        $this->assertSame('Avionska karta', $storedTicket['items'][0]['name']);
        $this->assertSame(0, $storedTicket['items'][0]['unitPrice']);

        $this->withToken($token)
            ->getJson('/api/travel-orders')
            ->assertOk()
            ->assertJsonPath('data.0.receiptCount', 1)
            ->assertJsonMissingPath('data.0.expenses')
            ->assertJsonMissingPath('data.0.imageData');

        $this->withToken($token)
            ->getJson('/api/travel-orders/order-client-1')
            ->assertOk()
            ->assertJsonPath('data.expenses.0.items.0.name', 'Avionska karta')
            ->assertJsonMissingPath('data.expenses.0.imageData')
            ->assertJsonMissingPath('data.receiptImages');

        $this->withToken($token)
            ->getJson('/api/travel-orders/order-client-1/receipt-images')
            ->assertOk()
            ->assertJsonPath('data.0.imageData', 'base64-receipt-image');

        $payload['expenses'][0]['amountInEur'] = 149.90;
        $payload['expenses'][0]['originalAmount'] = 149.90;
        $payload['expenses'][0]['items'] = [[
            'name' => 'Avionska karta',
            'quantity' => 1,
            'unitPrice' => 149.90,
            'total' => 149.90,
        ]];

        $this->withToken($token)
            ->patchJson('/api/travel-orders/order-client-1', ['expenses' => $payload['expenses']])
            ->assertOk()
            ->assertJsonPath('data.expenses.0.amountInEur', 149.90)
            ->assertJsonPath('data.expenses.0.items.0.unitPrice', 149.90);
    }

    public function test_multiple_images_can_be_attached_to_one_receipt(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;
        $payload = $this->payload();
        $payload['receiptImages'] = [
            ['id' => 'image-1', 'expenseId' => 'receipt-1', 'imageData' => 'first', 'imageMimeType' => 'image/jpeg'],
            ['id' => 'image-2', 'expenseId' => 'receipt-1', 'imageData' => 'second', 'imageMimeType' => 'image/png'],
        ];

        $this->withToken($token)
            ->postJson('/api/travel-orders', $payload)
            ->assertCreated()
            ->assertJsonMissingPath('data.order.receiptImages');

        $this->withToken($token)
            ->getJson('/api/travel-orders/order-client-1/receipt-images')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.expenseId', 'receipt-1')
            ->assertJsonPath('data.1.id', 'image-2');

        $this->withToken($token)
            ->getJson('/api/travel-orders')
            ->assertOk()
            ->assertJsonPath('data.0.receiptCount', 2);

        $this->assertCount(2, TravelOrder::query()->firstOrFail()->receipt_images);
    }

    public function test_additional_receipt_image_survives_patch_and_later_fetch(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;
        $payload = $this->payload();
        $payload['expenses'] = [[
            'id' => 'receipt-1',
            'category' => 'Smještaj',
            'description' => 'Hotel',
            'vendor' => 'Hotel',
            'receiptNumber' => 'H-1',
            'date' => '2026-07-20',
            'amountInEur' => 100,
            'paymentMethod' => 'Kartica',
            'imageData' => 'main-image',
            'imageMimeType' => 'image/jpeg',
        ]];
        $this->withToken($token)->postJson('/api/travel-orders', $payload)->assertCreated();

        $this->withToken($token)
            ->patchJson('/api/travel-orders/order-client-1', [
                'receiptImages' => [
                    [
                        'id' => 'image-additional',
                        'expenseId' => 'receipt-1',
                        'imageData' => 'additional-image',
                        'imageMimeType' => 'image/png',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonMissingPath('data.receiptImages');

        $this->withToken($token)
            ->getJson('/api/travel-orders/order-client-1/receipt-images')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.expenseId', 'receipt-1')
            ->assertJsonPath('data.1.imageData', 'additional-image');

        $this->assertCount(1, TravelOrder::query()->firstOrFail()->receipt_images);
    }

    public function test_receipt_image_is_uploaded_compressed_and_loaded_separately(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;
        $payload = $this->payload();
        $payload['expenses'] = [[
            'id' => 'receipt-1',
            'category' => 'Smještaj',
            'description' => 'Hotel',
            'vendor' => 'Hotel',
            'receiptNumber' => 'H-1',
            'date' => '2026-07-20',
            'amountInEur' => 100,
            'paymentMethod' => 'Kartica',
        ]];
        $this->withToken($token)->postJson('/api/travel-orders', $payload)->assertCreated();

        $endpoint = '/api/travel-orders/order-client-1/receipt-images';
        $response = $this->withToken($token)->post($endpoint.'?thumbnails=1', [
            'id' => 'uploaded-image',
            'expenseId' => 'receipt-1',
            'image' => UploadedFile::fake()->image('receipt.png', 2200, 1600),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('data.id', 'uploaded-image')
            ->assertJsonPath('data.expenseId', 'receipt-1')
            ->assertJsonPath('data.imageMimeType', 'image/jpeg')
            ->assertJsonMissingPath('data.imageData');
        $this->assertStringStartsWith('/uploads/receipts/', $response->json('data.imageUri'));
        $path = parse_url($response->json('data.imageUri'), PHP_URL_PATH);
        $absolutePath = public_path(ltrim((string) $path, '/'));
        $this->assertFileExists($absolutePath);
        $this->assertLessThanOrEqual(350 * 1024, File::size($absolutePath));
        $hash = hash_file('sha256', $absolutePath);
        $preview = $response->json('data.thumbnailUri');
        $this->assertSame(substr($path, 0, -4).'-thumb.jpg', $preview);
        $previewPath = public_path($preview);
        $this->assertSame([160, 160], array_slice(getimagesize($previewPath), 0, 2));
        File::delete($previewPath);

        $this->withToken($token)
            ->getJson('/api/travel-orders/order-client-1')
            ->assertOk()
            ->assertJsonMissingPath('data.receiptImages');
        $this->withToken($token)
            ->getJson('/api/travel-orders/order-client-1/receipt-images')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'uploaded-image')
            ->assertJsonMissingPath('data.0.thumbnailUri');
        $this->assertFileDoesNotExist($previewPath);
        $this->getJson($endpoint.'?thumbnails=1')->assertOk()
            ->assertJsonPath('data.0.thumbnailUri', $preview)
            ->assertJsonPath('data.0.imageUri', $path);
        $this->assertFileExists($previewPath);
        $this->assertSame($hash, hash_file('sha256', $absolutePath));

        $this->deleteJson($endpoint.'/uploaded-image')->assertNoContent();
        $this->assertFileDoesNotExist($absolutePath);
        $this->assertFileDoesNotExist($previewPath);
    }

    public function test_embedded_receipts_get_small_previews_and_invalid_images_do_not_break_the_order(): void
    {
        $token = User::factory()->create()->createToken('test')->plainTextToken;
        $payload = $this->payloadWithImages(2);
        $encoded = base64_encode(UploadedFile::fake()->image('ticket.jpg', 600, 900)->get());
        $payload['receiptImages'][0]['imageData'] = $encoded;
        $this->withToken($token)->postJson('/api/travel-orders', $payload)->assertCreated();
        $response = $this->getJson('/api/travel-orders/order-client-1/receipt-images?thumbnails=1')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.imageData', $encoded)
            ->assertJsonMissingPath('data.1.thumbnailUri');
        $preview = $response->json('data.0.thumbnailUri');
        $this->assertStringStartsWith('data:image/jpeg;base64,', $preview);
        $jpeg = base64_decode(explode(',', $preview, 2)[1], true);
        $this->assertSame([160, 160], array_slice(getimagesizefromstring($jpeg), 0, 2));
    }

    private function payloadWithImages(int $count): array
    {
        $payload = $this->payload();
        $payload['expenses'] = [[
            'id' => 'receipt-1',
            'category' => 'Smještaj',
            'description' => 'Hotel',
            'vendor' => null,
            'receiptNumber' => null,
            'date' => '2026-07-20',
            'amountInEur' => 0,
            'paymentMethod' => 'Kartica',
        ]];
        $payload['receiptImages'] = array_map(
            fn (int $index): array => [
                'id' => "image-{$index}",
                'expenseId' => 'receipt-1',
                'imageData' => "image-data-{$index}",
            ],
            range(1, $count),
        );

        return $payload;
    }

    private function payload(): array
    {
        return [
            'id' => 'order-client-1',
            'orderNumber' => 'PN-2026-001',
            'status' => 'nacrt',
            'employeeName' => 'Test Employee',
            'employeeTitle' => 'Komercijalista',
            'employeeOib' => '12345678901',
            'employeeIban' => 'HR1223600001101234565',
            'companyName' => 'Test d.o.o.',
            'companyOib' => '98765432109',
            'route' => 'Sarajevo – Zagreb',
            'startLocation' => 'Sarajevo',
            'destinationCountry' => 'Hrvatska',
            'purpose' => 'Sastanak',
            'departureTime' => '2026-07-20T08:00:00+02:00',
            'arrivalTime' => '2026-07-21T18:00:00+02:00',
            'routeStopTimes' => [],
            'totalHours' => 34,
            'transportType' => 'Automobil',
            'totalKm' => 800,
            'totalKmCost' => 200,
            'dailyAllowanceRateEur' => 30,
            'totalAllowanceCost' => 42.5,
            'breakfastIncluded' => false,
            'lunchIncluded' => false,
            'dinnerIncluded' => false,
            'hotelIncluded' => false,
            'residenceDistanceKm' => 0,
            'expenses' => [],
            'totalExpensesCost' => 0,
            'advancementPaid' => 0,
            'grandTotal' => 242.5,
            'balanceToPay' => 242.5,
        ];
    }
}
