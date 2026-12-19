<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\v1\Provider\AppointmentProviderController;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Type;
use App\Services\PointsService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ClientNotesRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        static $publicKey;
        $publicKey ??= openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 2048]))['key'];
        config(['passport.public_key' => $publicKey, 'app.key' => 'base64:'.base64_encode(str_repeat('t', 32))]);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'activitylog.enabled' => false]);
        DB::purge('sqlite');
        Carbon::setTestNow('2026-10-16 12:00:00');
        Schema::create('types', function (Blueprint $t) { $t->id(); $t->string('booking_type'); $t->string('name_en')->default(''); });
        Schema::create('provider_types', function (Blueprint $t) {
            $t->id(); $t->integer('provider_id'); $t->integer('type_id'); $t->integer('status'); $t->integer('activate');
        });
        Schema::create('appointments', function (Blueprint $t) {
            $t->id(); $t->integer('provider_type_id'); $t->integer('appointment_status'); $t->dateTime('date'); $t->integer('number_of_hours')->nullable();
            $t->integer('user_id')->default(3); $t->integer('number')->default(100);
            $t->string('appointment_type')->default('scheduled');
            $t->string('note')->nullable(); $t->string('reason_of_cancel')->nullable(); $t->timestamps();
        });
        foreach (['providers', 'users'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id(); $t->integer('activate')->default(1); $t->string('fcm_token')->nullable(); $t->timestamps();
            });
        }
        Schema::create('provider_ratings', function (Blueprint $t) {
            $t->id(); $t->integer('provider_type_id'); $t->integer('user_id'); $t->integer('rating');
        });
        Schema::create('provider_favourites', function (Blueprint $t) {
            $t->id(); $t->integer('provider_type_id'); $t->integer('user_id');
        });
        Schema::create('notifications', function (Blueprint $t) {
            $t->id(); $t->string('title'); $t->text('body'); $t->integer('type'); $t->integer('user_id')->nullable(); $t->integer('provider_id')->nullable(); $t->timestamps();
        });
        DB::table('providers')->insert(['id' => 4, 'activate' => 1]);
        DB::table('users')->insert(['id' => 3, 'activate' => 1]);
        (require database_path('migrations/2026_12_04_000001_enable_instant_makeup_bookings.php'))->up();
        (require database_path('migrations/2026_12_04_000002_add_provider_notification_cursor.php'))->up();
        (require database_path('migrations/2026_12_04_000003_track_appointment_reminder_delivery.php'))->up();
        DB::table('types')->insert(['id' => 1, 'booking_type' => 'hourly']);
        DB::table('provider_types')->insert(['id' => 10, 'provider_id' => 4, 'type_id' => 1, 'status' => 1, 'activate' => 1]);
    }

    public function test_reset_requires_recent_single_use_sms_for_the_same_role_and_phone(): void
    {
        config(['cache.default' => 'array', 'hashing.bcrypt.rounds' => 4]);
        $sms = new class extends \App\Services\PhoneVerification {
            public string $code;
            protected function sendSms(string $phone, string $code): void { $this->code = $code; }
        };
        $this->app->instance(\App\Services\PhoneVerification::class, $sms);
        $phone = '790000001';
        foreach (['user', 'provider'] as $role) {
            $table = $role.'s';
            Schema::table($table, function (Blueprint $t) {
                $t->string('phone')->nullable();
                $t->string('password')->nullable();
            });
            DB::table($table)->update(['phone' => $phone, 'password' => 'original']);
            DB::table($table)->insert(['id' => 33, 'phone' => '790000002']);
        }
        foreach (['user', 'provider'] as $role) {
            $path = "/api/v1/$role/check-phone";
            $reset = "/api/v1/$role/update-password";
            $other = '/api/v1/'.($role === 'user' ? 'provider' : 'user');
            $payload = ['phone' => $phone, 'password' => 'new-test-password'];
            $this->postJson($reset, $payload)->assertJsonPath('status', false);
            $send = ['phone' => $phone, 'action' => 'send', 'purpose' => 'reset'];
            $res = $this->postJson($path, $send)->assertJsonPath('status', true);
            $this->assertSame(['challenge'], array_keys($res->json('data')));
            $this->postJson($path, $send)->assertJsonPath('status', false);
            $verify = ['action' => 'verify', 'challenge' => $res->json('data.challenge'), 'code' => $sms->code] + $send;
            $this->postJson($path, ['code' => '0000'] + $verify)->assertJsonPath('status', false);
            $this->postJson($other.'/check-phone', $verify)->assertJsonPath('status', false);
            $this->postJson($path, ['purpose' => 'auth'] + $verify)->assertJsonPath('status', false);
            $proof = $this->postJson($path, $verify)->assertJsonPath('status', true)->json('data.reset_token');
            $this->postJson($path, $verify)->assertJsonPath('status', false);
            $payload['reset_token'] = $proof;
            $this->postJson($other.'/update-password', $payload)->assertJsonPath('status', false);
            $this->postJson($reset, ['phone' => '790000002'] + $payload)->assertJsonPath('status', false);
            $this->assertDatabaseHas($role.'s', ['phone' => $phone, 'password' => 'original']);
            $this->postJson($reset, $payload)->assertJsonPath('status', true);
            $this->assertTrue(\Illuminate\Support\Facades\Hash::check($payload['password'], DB::table($role.'s')->where('phone', $phone)->value('password')));
            $this->postJson($reset, $payload)->assertJsonPath('status', false);
            $this->travel(46)->seconds();
            $verify['challenge'] = $this->postJson($path, $send)->assertJsonPath('status', true)->json('data.challenge');
            $verify['code'] = $sms->code;
            for ($i = 0; $i < 5; ++$i) {
                $this->postJson($path, ['code' => '0000'] + $verify)->assertJsonPath('status', false);
            }
            $this->postJson($path, $verify)->assertJsonPath('status', false);
            $this->travel(46)->seconds();
            $verify['challenge'] = $this->postJson($path, $send)->assertJsonPath('status', true)->json('data.challenge');
            $verify['code'] = $sms->code;
            $this->travel(301)->seconds();
            $this->postJson($path, $verify)->assertJsonPath('status', false);
        }
    }

    public function test_admin_can_open_and_save_an_appointment_without_changing_wallet_state(): void
    {
        Schema::table('appointments', function (Blueprint $t) {
            $t->integer('payment_status')->default(2);
            $t->string('payment_type')->default('wallet');
        });
        DB::table('appointments')->insert(['id' => 64, 'number' => 63, 'provider_type_id' => 10,
            'appointment_status' => 5, 'date' => '2026-12-21 04:01:12']);
        $controller = app(\App\Http\Controllers\Admin\AppointmentController::class);
        $view = $controller->edit(64);
        $this->assertSame('admin.appointments.edit', $view->name());
        $template = file_get_contents($view->getPath());
        $html = \Illuminate\Support\Facades\Blade::render(
            str_replace("@extends('layouts.admin')", "", $template)."\n@yield('content')",
            $view->getData() + ['errors' => new \Illuminate\Support\ViewErrorBag()]
        );
        $this->assertStringContainsString(route('appointments.update', 64), $html);
        $this->assertStringContainsString('#63', $html);
        $this->assertStringContainsString('2026-12-21T04:01:12', $html);
        $request = \Illuminate\Http\Request::create(route('appointments.update', 64), 'PUT', [
            'appointment_status' => '5', 'payment_status' => '2', 'date' => '2026-12-21T04:01:12',
        ]);
        $this->assertSame(route('appointments.show', 64), $controller->update($request, 64)->getTargetUrl());
        $this->assertDatabaseHas('appointments', ['id' => 64, 'appointment_status' => 5, 'payment_status' => 2]);
    }

    public function test_password_changes_require_the_current_password_for_each_account_type(): void
    {
        foreach (['user' => \App\Models\User::find(3), 'provider' => Provider::find(4)] as $role => $account) {
            Schema::table($account->getTable(), function (Blueprint $table) {
                $table->string('password')->nullable();
            });
            $account->password = bcrypt('current-password');
            $account->save();
            $this->actingAs($account, $role . '-api');
            $path = "/api/v1/{$role}/change-password";
            $this->postJson($path, ['current_password' => 'incorrect', 'password' => 'next-password'])
                ->assertJsonPath('status', false);
            $this->postJson($path, ['current_password' => 'current-password', 'password' => 'next-password'])
                ->assertJsonPath('status', true);
            $this->assertTrue(password_verify('next-password', $account->fresh()->password));
        }
    }

    public function test_wallet_history_filters_each_role_and_direction(): void
    {
        DB::statement('CREATE TABLE wallet_transactions (id INTEGER PRIMARY KEY, user_id INTEGER, provider_id INTEGER, type_of_transaction INTEGER, amount INTEGER, created_at TEXT)');
        DB::statement('INSERT INTO wallet_transactions VALUES (1,6,NULL,1,4,NULL),(2,6,NULL,2,1,NULL),(3,NULL,5,1,7,NULL),(4,NULL,5,2,2,NULL),(5,7,NULL,1,8,NULL),(6,NULL,8,2,3,NULL)');
        $this->actingAs((new \App\Models\User)->forceFill(['id' => 6]), 'user-api');
        auth('provider-api')->setUser((new Provider)->forceFill(['id' => 5]));
        $controllers = [
            new \App\Http\Controllers\Api\v1\User\WalletController,
            new \App\Http\Controllers\Api\v1\Provider\WalletProviderController,
        ];
        foreach ($controllers as $role => $controller) {
            foreach ([0, 1, 2] as $type) {
                $request = new \Illuminate\Http\Request($type ? ['type' => $type] : []);
                $data = $controller->getTransactions($request)->getData(true)['data'];
                $expected = $type ? [2 * $role + $type] : [2 * $role + 1, 2 * $role + 2];
                $this->assertEqualsCanonicalizing($expected, array_column($data['transactions']['data'], 'id'));
            }
        }
    }

    public function test_discount_is_visible_on_its_first_and_last_calendar_days(): void
    {
        foreach ([
            ['2026-10-16', '2026-10-17', true],
            ['2026-10-15', '2026-10-16', true],
            ['2026-10-17', '2026-10-18', false],
            ['2026-10-14', '2026-10-15', false],
        ] as [$start, $end, $active]) {
            $discount = new \App\Models\Discount([
                'is_active' => true,
                'start_date' => $start,
                'end_date' => $end,
            ]);

            $this->assertSame($active, $discount->isCurrentlyActive());
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_pausing_hourly_requests_preserves_scheduled_booking_only(): void
    {
        $type = new ProviderType(['activate' => 1, 'status' => 2]);
        $type->setRelation('provider', new Provider(['activate' => 1]));
        $type->setRelation('type', new Type(['booking_type' => 'hourly']));
        $this->assertTrue($type->canAcceptBooking('scheduled'));
        $this->assertFalse($type->canAcceptBooking('instant'));
        $type->provider->activate = 2;
        $this->assertFalse($type->canAcceptBooking('scheduled'));
        $type->provider->activate = 1;
        $type->type->booking_type = 'service';
        $this->assertFalse($type->canAcceptBooking('scheduled'));
    }

    /** @dataProvider bookingIntervals */
    public function test_instant_listing_excludes_only_overlapping_active_bookings(string $date, int $hours, int $status, bool $available): void
    {
        DB::table('appointments')->insert(['provider_type_id' => 10, 'appointment_status' => $status, 'date' => $date, 'number_of_hours' => $hours]);
        $this->assertSame($available, ProviderType::availableForInstantBooking()->exists());
    }

    public function bookingIntervals(): array
    {
        return [
            'pending reservation' => ['2026-10-16 11:30:00', 2, 1, false],
            'work in progress' => ['2026-10-16 11:00:00', 3, 6, false],
            'crosses midnight' => ['2026-10-15 23:00:00', 14, 2, false],
            'ends at boundary' => ['2026-10-16 11:00:00', 1, 2, true],
            'later today' => ['2026-10-16 17:00:00', 2, 2, true],
            'tomorrow' => ['2026-10-17 12:00:00', 2, 2, true],
            'completed' => ['2026-10-16 12:00:00', 2, 4, true],
            'cancelled' => ['2026-10-16 12:00:00', 2, 5, true],
        ];
    }

    public function test_salon_arrival_and_work_can_progress_and_closed_appointments_cannot_reopen(): void
    {
        $controller = new AppointmentProviderController(app(PointsService::class));
        $method = new \ReflectionMethod($controller, 'isValidStatusTransition');
        $method->setAccessible(true);
        foreach ([[2, 7], [7, 6], [6, 4], [2, 5], [1, 5], [3, 6]] as [$from, $to]) {
            $this->assertTrue($method->invoke($controller, $from, $to));
        }
        foreach ([[4, 2], [5, 4], [1, 4], [7, 2]] as [$from, $to]) {
            $this->assertFalse($method->invoke($controller, $from, $to));
        }
    }

    public function test_provider_can_record_arrival_start_work_and_cancel_over_http(): void
    {
        $this->actingAs(Provider::find(4), 'provider-api');
        DB::table('appointments')->insert(['id' => 20, 'provider_type_id' => 10, 'appointment_status' => 2, 'date' => now(), 'number_of_hours' => 2]);
        foreach ([7, 6, 5] as $status) {
            $this->postJson('/api/v1/provider/appointments/20/status', ['status' => (string) $status, 'reason_of_cancel' => 'Test cancellation'])
                ->assertOk()->assertJsonPath('status', true)->assertJsonPath('data.appointment.appointment_status', $status);
            $this->assertDatabaseHas('appointments', ['id' => 20, 'appointment_status' => $status]);
        }
        $this->assertDatabaseCount('notifications', 3);
        $this->postJson('/api/v1/provider/appointments/20/status', ['status' => 5])->assertOk()->assertJsonPath('status', true);
        $this->assertDatabaseCount('notifications', 3);
        $this->postJson('/api/v1/provider/appointments/20/status', ['status' => 2])->assertJsonPath('status', false);
    }

    public function test_provider_cannot_change_another_providers_appointment(): void
    {
        DB::table('providers')->insert(['id' => 5]);
        $this->actingAs(Provider::find(5), 'provider-api');
        DB::table('appointments')->insert(['id' => 20, 'provider_type_id' => 10, 'appointment_status' => 2, 'date' => now()]);
        $this->postJson('/api/v1/provider/appointments/20/status', ['status' => 5])->assertJsonPath('status', false);
        $this->assertDatabaseHas('appointments', ['id' => 20, 'appointment_status' => 2]);
    }

    public function test_token_refresh_transfers_device_to_current_account_even_while_pending_approval(): void
    {
        DB::table('providers')->where('id', 4)->update(['activate' => 3]);
        DB::table('users')->where('id', 3)->update(['fcm_token' => 'device-token']);
        $this->actingAs(Provider::find(4), 'provider-api');
        $this->postJson('/api/v1/provider/fcm-token', ['fcm_token' => 'device-token'])->assertOk()->assertJsonPath('status', true);
        $this->assertDatabaseHas('providers', ['id' => 4, 'fcm_token' => 'device-token']);
        $this->assertDatabaseHas('users', ['id' => 3, 'fcm_token' => null]);
        $this->actingAs(Provider::find(4), 'provider-api');
        $this->postJson('/api/v1/provider/fcm-token', ['fcm_token' => 'device-token'])->assertJsonPath('status', true);
        $this->assertDatabaseHas('providers', ['id' => 4, 'fcm_token' => 'device-token']);
    }

    public function test_chat_notification_is_stored_when_recipient_has_no_push_token(): void
    {
        $this->actingAs(Provider::find(4), 'provider-api');
        $this->postJson('/api/v1/provider/notifications', ['user_id' => 3, 'title' => 'New message', 'body' => 'Test message'])
            ->assertOk()->assertJsonPath('status', true)->assertJsonPath('data.push_sent', false);
        $this->assertDatabaseHas('notifications', ['user_id' => 3, 'title' => 'New message']);
    }
    private function prepareSalonBooking(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('name')->nullable();
            $t->string('phone')->nullable();
        });
        Schema::table('appointments', function (Blueprint $t) {
            foreach (['delivery_fee', 'total_prices', 'total_discounts', 'coupon_discount', 'points_discount_amount', 'original_total_price', 'discount_percentage', 'discount_amount', 'fine_amount'] as $field) {
                $t->decimal($field, 12, 2)->default(0);
            }
            foreach (['address_id', 'coupon_id', 'discount_id'] as $field) {
                $t->integer($field)->nullable();
            }
            $t->integer('points_redeemed')->default(0);
            $t->integer('has_discount')->default(2);
            $t->integer('payment_status')->default(2);
            $t->integer('fine_applied')->default(2);
            $t->string('payment_type')->default('cash');
        });
        Schema::create('user_addresses', function (Blueprint $t) {
            $t->id(); $t->integer('user_id'); $t->string('address');
        });
        Schema::create('services', function (Blueprint $t) {
            $t->id(); $t->string('name_en'); $t->string('name_ar');
        });
        Schema::create('provider_services', function (Blueprint $t) {
            $t->id(); $t->integer('provider_type_id'); $t->integer('service_id');
            $t->decimal('price', 12, 2); $t->integer('is_active');
        });
        Schema::create('appointment_services', function (Blueprint $t) {
            $t->id(); $t->integer('appointment_id'); $t->integer('service_id');
            $t->integer('customer_count'); $t->integer('person_number'); $t->string('person_name')->nullable();
            foreach (['service_price', 'total_price', 'original_service_price', 'service_discount_percentage', 'service_discount_amount'] as $field) {
                $t->decimal($field, 12, 2)->default(0);
            }
            $t->integer('has_service_discount'); $t->timestamps();
        });
        Schema::create('discounts', function (Blueprint $t) {
            $t->id(); $t->integer('provider_type_id'); $t->string('discount_type');
            $t->integer('is_active'); $t->dateTime('start_date'); $t->dateTime('end_date');
        });
        DB::table('users')->where('id', 3)->update(['name' => 'Isolated test customer', 'phone' => '+962700000000']);
        DB::table('types')->where('id', 1)->update(['booking_type' => 'service']);
        DB::table('user_addresses')->insert(['id' => 30, 'user_id' => 3, 'address' => 'Test address']);
        DB::table('services')->insert([
            ['id' => 101, 'name_en' => 'Haircut', 'name_ar' => 'Haircut'],
            ['id' => 102, 'name_en' => 'Makeup', 'name_ar' => 'Makeup'],
        ]);
        DB::table('provider_services')->insert([
            ['id' => 201, 'provider_type_id' => 10, 'service_id' => 101, 'price' => 12, 'is_active' => 1],
            ['id' => 202, 'provider_type_id' => 10, 'service_id' => 102, 'price' => 15, 'is_active' => 1],
        ]);
        $this->actingAs(\App\Models\User::find(3), 'user-api');
    }

    private function createSalonAppointment(string $method = 'cash'): int
    {
        $response = $this->postJson('/api/v1/user/appointments', [
            'provider_type_id' => 10, 'date' => '2026-10-17 14:00:00',
            'address_id' => 30, 'payment_type' => $method, 'appointment_type' => 'scheduled',
            'services' => [['service_id' => 101, 'customer_count' => 1, 'person_number' => 1, 'person_name' => 'Test person']],
        ]);
        $response->assertOk();
        $this->assertTrue($response->json('status'), $response->getContent());
        return $response->json('data.appointment.id');
    }

    private function prepareWalletBooking(): void
    {
        $this->prepareSalonBooking();
        foreach (['users', 'providers'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->decimal('balance', 12, 2)->default(0));
        }
        Schema::table('appointments', function (Blueprint $t) {
            $t->integer('settlement_status')->default(1);
            $t->dateTime('canceled_at')->nullable();
        });
        Schema::create('admins', fn (Blueprint $t) => $t->id());
        DB::table('admins')->insert(['id' => 1]);
        Schema::create('settings', function (Blueprint $t) { $t->string('key'); $t->string('value'); });
        DB::table('settings')->insert(['key' => 'commission_of_admin', 'value' => '10']);
        foreach (['*_create_wallet_transactions_table.php', '*_create_fine_discounts_table.php', '*_track_appointment_wallet_payments.php'] as $migration) {
            (require glob(database_path('migrations/'.$migration))[0])->up();
        }
        DB::table('users')->where('id', 3)->update(['balance' => 40]);
    }

    public function test_wallet_checkout_edits_and_completion_post_exactly_once(): void
    {
        $this->prepareWalletBooking();
        $id = $this->createSalonAppointment('wallet');
        $this->assertDatabaseHas('users', ['id' => 3, 'balance' => 28]);
        $this->assertDatabaseHas('appointments', ['id' => $id, 'payment_status' => 1, 'wallet_charged_amount' => 12]);
        $this->assertDatabaseHas('providers', ['id' => 4, 'balance' => 0]);
        $replacement = ['services' => [['service_id' => 102, 'customer_count' => 1]]];
        for ($i = 0; $i < 2; $i++) {
            $this->putJson("/api/v1/user/appointments/$id", $replacement)->assertJsonPath('status', true);
        }
        $this->assertDatabaseHas('users', ['id' => 3, 'balance' => 25]);
        $this->assertDatabaseCount('wallet_transactions', 2);
        $this->actingAs(Provider::find(4), 'provider-api');
        foreach ([7, 6, 4, 4] as $status) {
            $response = $this->postJson("/api/v1/provider/appointments/$id/status", ['status' => $status]);
            $this->assertTrue($response->json('status'), $response->getContent());
        }
        $this->assertDatabaseHas('users', ['id' => 3, 'balance' => 25]);
        $this->assertDatabaseHas('providers', ['id' => 4, 'balance' => 13.5]);
        $this->assertDatabaseHas('wallet_transactions', ['admin_id' => 1, 'amount' => 1.5, 'type_of_transaction' => 1]);
        $this->assertDatabaseHas('appointments', ['id' => $id, 'settlement_status' => 2]);
        $this->assertDatabaseCount('wallet_transactions', 4);
        $this->actingAs(Provider::find(4), 'provider-api');
        $this->getJson('/api/v1/provider/wallet/transactions')->assertOk()->assertJsonPath('data.transactions.total', 1);
        $this->actingAs(\App\Models\User::find(3), 'user-api');
        $this->getJson('/api/v1/user/wallet/transactions')->assertOk()->assertJsonPath('data.transactions.total', 2);
    }

    public function test_wallet_payment_changes_and_failed_edits_preserve_balances(): void
    {
        $this->prepareWalletBooking();
        $id = $this->createSalonAppointment('wallet');
        $this->putJson("/api/v1/user/appointments/$id", ['services' => [['service_id' => 102, 'customer_count' => 4]]])
            ->assertJsonPath('status', false);
        $this->assertDatabaseHas('appointments', ['id' => $id, 'total_prices' => 12]);
        $this->assertDatabaseHas('users', ['id' => 3, 'balance' => 28]);
        foreach (['cash', 'cash', 'wallet', 'wallet'] as $method) {
            $this->putJson("/api/v1/user/appointments/$id", ['payment_type' => $method])->assertJsonPath('status', true);
        }
        $this->postJson("/api/v1/user/appointments/$id/status", ['status' => 5])->assertJsonPath('status', true);
        $this->assertDatabaseHas('users', ['id' => 3, 'balance' => 40]);
        $this->assertDatabaseHas('appointments', ['id' => $id, 'payment_status' => 2]);
        $this->assertDatabaseCount('wallet_transactions', 4);
    }

    public function test_late_cancellation_returns_charge_and_applies_existing_fine_once(): void
    {
        $this->prepareWalletBooking();
        $id = $this->createSalonAppointment('wallet');
        Carbon::setTestNow('2026-10-17 12:00:00');
        DB::table('appointments')->where('id', $id)->update(['updated_at' => now()]);
        $response = $this->postJson("/api/v1/user/appointments/$id/status", ['status' => 5]);
        $this->assertTrue($response->json('status'), $response->getContent());
        $this->assertDatabaseHas('users', ['id' => 3, 'balance' => 38.2]);
        $this->assertDatabaseHas('fine_discounts', ['appointment_id' => $id, 'amount' => 1.8]);
        $this->postJson("/api/v1/user/appointments/$id/status", ['status' => 5])->assertJsonPath('status', false);
        $this->assertDatabaseCount('wallet_transactions', 3);
    }

    public function test_pending_wallet_booking_refunds_once_on_timeout(): void
    {
        $this->prepareWalletBooking();
        $id = $this->createSalonAppointment('wallet');
        DB::table('appointments')->where('id', $id)->update(['appointment_status' => 1]);
        $job = new \App\Jobs\AutoCancelAppointment($id, 3, 4);
        $job->handle();
        $job->handle();
        $this->assertDatabaseHas('users', ['id' => 3, 'balance' => 40]);
        $this->assertDatabaseHas('appointments', ['id' => $id, 'appointment_status' => 5]);
        $this->assertDatabaseCount('wallet_transactions', 2);
    }

    public function test_admin_completion_and_refund_use_the_original_wallet_postings(): void
    {
        $this->prepareWalletBooking();
        $id = $this->createSalonAppointment('wallet');
        $admin = app(\App\Http\Controllers\Admin\AppointmentController::class);
        foreach ([4, 4, 5, 5] as $status) {
            $request = \Illuminate\Http\Request::create('/admin/appointments/'.$id, 'PUT', [
                'date' => '2026-10-17 14:00:00', 'appointment_status' => $status, 'payment_status' => 1,
            ]);
            $admin->update($request, $id);
            $this->assertDatabaseHas('appointments', ['id' => $id, 'appointment_status' => $status]);
            if ($status === 4) {
                $this->assertDatabaseHas('providers', ['id' => 4, 'balance' => 10.8]);
                DB::table('settings')->update(['value' => 20]);
            }
        }
        $this->assertDatabaseHas('providers', ['id' => 4, 'balance' => 0]);
        $this->assertDatabaseHas('users', ['id' => 3, 'balance' => 40]);
        $this->assertDatabaseHas('wallet_transactions', ['admin_id' => 1, 'amount' => 1.2, 'type_of_transaction' => 2]);
        $this->assertDatabaseCount('wallet_transactions', 6);
    }

    public function test_legacy_unpaid_booking_collects_only_when_completion_can_succeed(): void
    {
        $this->prepareWalletBooking();
        $id = $this->createSalonAppointment();
        DB::table('appointments')->where('id', $id)->update(['payment_type' => 'wallet', 'appointment_status' => 6]);
        DB::table('users')->where('id', 3)->update(['balance' => 5]);
        $this->actingAs(Provider::find(4), 'provider-api');
        $this->postJson("/api/v1/provider/appointments/$id/status", ['status' => 4])->assertJsonPath('status', false);
        $this->assertDatabaseHas('appointments', ['id' => $id, 'appointment_status' => 6, 'payment_status' => 2]);
        $this->assertDatabaseCount('wallet_transactions', 0);
        DB::table('users')->where('id', 3)->update(['balance' => 40]);
        $this->postJson("/api/v1/provider/appointments/$id/status", ['status' => 4])->assertJsonPath('status', true);
        $this->assertDatabaseHas('users', ['id' => 3, 'balance' => 28]);
        $this->assertDatabaseHas('providers', ['id' => 4, 'balance' => 10.8]);
        $this->assertDatabaseCount('wallet_transactions', 3);
    }

    public function test_legacy_paid_bookings_require_matching_debit_and_credit_before_refunding(): void
    {
        $this->prepareWalletBooking();
        $id = $this->createSalonAppointment();
        DB::table('appointments')->where('id', $id)->update(['payment_type' => 'wallet', 'payment_status' => 1]);
        $this->actingAs(Provider::find(4), 'provider-api');
        $this->postJson("/api/v1/provider/appointments/$id/status", ['status' => 5])->assertJsonPath('status', false);
        $this->assertDatabaseHas('users', ['id' => 3, 'balance' => 40]);
        $this->assertDatabaseHas('appointments', ['id' => $id, 'appointment_status' => 2]);
        $this->assertDatabaseCount('wallet_transactions', 0);

        $number = DB::table('appointments')->where('id', $id)->value('number');
        DB::table('users')->where('id', 3)->update(['balance' => 28]);
        DB::table('providers')->where('id', 4)->update(['balance' => 10.8]);
        DB::table('wallet_transactions')->insert(['user_id' => 3, 'amount' => 12, 'type_of_transaction' => 2,
            'note' => "Payment for appointment #$number"]);
        DB::table('wallet_transactions')->insert(['provider_id' => 4, 'amount' => 10.8, 'type_of_transaction' => 1,
            'note' => "Payment from wallet appointment #$number"]);
        DB::table('wallet_transactions')->insert(['admin_id' => 1, 'amount' => 1.2, 'type_of_transaction' => 1,
            'note' => "Commission from wallet appointment #$number"]);
        $this->postJson("/api/v1/provider/appointments/$id/status", ['status' => 5])->assertJsonPath('status', true);
        $this->assertDatabaseHas('users', ['id' => 3, 'balance' => 40]);
        $this->assertDatabaseHas('providers', ['id' => 4, 'balance' => 0]);
        $this->assertDatabaseCount('wallet_transactions', 6);
    }

    public function test_public_listing_loads_each_cards_status_without_per_card_queries(): void
    {
        $this->actingAs(\App\Models\User::find(3), 'user-api');
        Schema::create('vip_subscriptions', function (Blueprint $t) {
            $t->id(); $t->integer('provider_type_id'); $t->integer('status'); $t->date('start_date'); $t->date('end_date');
        });
        DB::table('provider_types')->insert(['id' => 11, 'provider_id' => 4, 'type_id' => 1, 'status' => 2, 'activate' => 1]);
        DB::table('vip_subscriptions')->insert(['provider_type_id' => 10, 'status' => 1, 'start_date' => '2026-10-01', 'end_date' => '2026-10-31']);
        DB::table('provider_favourites')->insert(['provider_type_id' => 11, 'user_id' => 3]);
        DB::table('provider_ratings')->insert(['provider_type_id' => 10, 'user_id' => 3, 'rating' => 4]);
        DB::enableQueryLog();
        try {
            $list = ProviderType::withListingStatus()->orderBy('id')->get()->map(fn ($profile) => [
                (bool) $profile->instant_available, (bool) $profile->active_vip_subscription_exists,
                $profile->is_favourite, $profile->avg_rating,
            ])->all();
            $this->assertEquals([[true, true, false, 4], [false, false, true, 0]], $list);
            $this->assertCount(1, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_new_booking_stores_the_provider_notification_without_a_push_token(): void
    {
        $this->prepareSalonBooking();
        $id = $this->createSalonAppointment();
        $this->assertDatabaseHas('appointments', ['id' => $id, 'appointment_status' => 2, 'total_prices' => 12]);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', ['provider_id' => 4, 'title' => 'New Appointment Request', 'type' => 4]);
    }

    public function test_editing_services_replaces_old_rows_and_repeating_an_edit_does_not_duplicate_them(): void
    {
        $this->prepareSalonBooking();
        $id = $this->createSalonAppointment();
        $replacement = ['services' => [['service_id' => 102, 'customer_count' => 1, 'person_number' => 1, 'person_name' => 'Test person']]];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $response = $this->putJson("/api/v1/user/appointments/{$id}", $replacement);
            $response->assertOk();
            $this->assertTrue($response->json('status'), $response->getContent());
            $this->assertDatabaseCount('appointment_services', 1);
            $this->assertDatabaseMissing('appointment_services', ['appointment_id' => $id, 'service_id' => 101]);
            $this->assertDatabaseHas('appointment_services', ['appointment_id' => $id, 'service_id' => 102, 'total_price' => 15]);
            $this->assertDatabaseHas('appointments', ['id' => $id, 'total_prices' => 15]);
        }
    }


    public function test_overlapping_instant_requests_and_cross_profile_requests_are_blocked(): void
    {
        $this->prepareSalonBooking();
        DB::table('types')->where('id', 1)->update(['booking_type' => 'hourly']);
        DB::table('provider_types')->insert(['id' => 11, 'provider_id' => 4, 'type_id' => 1, 'activate' => 1, 'status' => 1]);
        $payload = ['provider_type_id' => 10, 'address_id' => 30, 'date' => '2026-10-16 18:00', 'number_of_hours' => 2,
            'appointment_type' => 'instant', 'payment_type' => 'cash'];
        $this->postJson('/api/v1/user/appointments', $payload)->assertJsonPath('status', true);
        $this->assertDatabaseHas('appointments', ['date' => '2026-10-16 13:00:00']);
        Carbon::setTestNow('2026-10-16 12:01:00');
        $this->assertFalse(ProviderType::availableForInstantBooking()->exists());
        foreach ([10, 11] as $profileId) {
            $payload['provider_type_id'] = $profileId;
            $this->postJson('/api/v1/user/appointments', $payload)->assertJsonPath('status', false);
        }
        $payload['appointment_type'] = 'scheduled';
        $payload['date'] = '2026-10-16 14:59:00';
        $this->postJson('/api/v1/user/appointments', $payload)->assertJsonPath('status', false);
        $payload['date'] = '2026-10-16 15:00:00';
        $this->postJson('/api/v1/user/appointments', $payload)->assertJsonPath('status', true);
        $this->assertDatabaseCount('appointments', 2);
    }

    public function test_makeup_accepts_instant_service_pricing_and_keeps_scheduled_bookings(): void
    {
        $this->prepareSalonBooking();
        $payload = ['provider_type_id' => 10, 'address_id' => 30, 'date' => '2026-10-16 12:00:00',
            'appointment_type' => 'instant', 'payment_type' => 'cash', 'services' => [['service_id' => 102, 'customer_count' => 1]]];
        $this->postJson('/api/v1/user/appointments', $payload)->assertJsonPath('status', false);
        DB::table('types')->where('id', 1)->update(['instant_service' => true]);
        $this->assertTrue(ProviderType::availableForInstantBooking()->exists());
        $this->postJson('/api/v1/user/appointments', $payload)->assertJsonPath('status', true);
        $this->assertDatabaseHas('appointments', ['appointment_type' => 'instant', 'total_prices' => 15]);
        $this->assertFalse(ProviderType::availableForInstantBooking()->exists());
        $payload['date'] = '2026-10-17 12:00:00';
        $payload['appointment_type'] = 'scheduled';
        $this->postJson('/api/v1/user/appointments', $payload)->assertJsonPath('status', true);
    }

    public function test_reading_provider_inbox_only_clears_displayed_visible_notifications(): void
    {
        $this->actingAs(Provider::find(4), 'provider-api');
        $url = '/api/v1/provider/notifications';
        foreach ([[0, null], [2, null], [4, 4], [4, 8], [4, 4]] as [$type, $providerId]) {
            DB::table('notifications')->insert(['type' => $type, 'provider_id' => $providerId, 'title' => 'Test', 'body' => 'Test']);
        }
        $this->getJson("$url/unread-count")->assertJsonPath('data.count', 4);
        $this->postJson("$url/read", ['through_id' => 4])->assertJsonPath('status', false);
        $this->postJson("$url/read", ['through_id' => 3])->assertJsonPath('status', true);
        $this->postJson("$url/read", ['through_id' => 1])->assertJsonPath('status', true);
        $this->actingAs(Provider::find(4), 'provider-api');
        $this->getJson("$url/unread-count")->assertJsonPath('data.count', 1);
    }

    public function test_dismissal_suppresses_only_the_selected_appointments_prompt(): void
    {
        $this->prepareSalonBooking();
        Schema::table('appointments', fn (Blueprint $t) => $t->integer('cancel_rating')->default(2));
        $id = $this->createSalonAppointment();
        DB::table('appointments')->where('id', $id)->update(['appointment_status' => 4]);
        $this->postJson('/api/v1/user/appointments/enable-cancel-rating', ['appointment_id' => $id])->assertJsonPath('status', true);
        $this->getJson('/api/v1/user/pending-rating')->assertJsonPath('status', true)->assertJsonPath('data', null);
        $this->assertDatabaseHas('appointments', ['id' => $id, 'cancel_rating' => 1]);
    }

    public function test_scheduled_reminders_reach_both_inboxes_once_without_device_tokens(): void
    {
        $this->prepareSalonBooking();
        $id = $this->createSalonAppointment();
        Carbon::setTestNow('2026-10-17 13:29:00');
        $this->artisan('appointments:send-reminders')->assertExitCode(0);
        $this->assertDatabaseMissing('notifications', ['title' => 'Appointment Reminder']);
        Carbon::setTestNow('2026-10-17 13:30:00');
        for ($i = 0; $i < 2; $i++) {
            $this->artisan('appointments:send-reminders')->assertExitCode(0);
        }
        $reminders = DB::table('notifications')->where('title', 'Appointment Reminder');
        $this->assertSame(2, $reminders->count());
        $this->assertDatabaseHas('notifications', ['title' => 'Appointment Reminder', 'user_id' => 3]);
        $this->assertDatabaseHas('notifications', ['title' => 'Appointment Reminder', 'provider_id' => 4]);

        $this->artisan('appointments:check-hourly-status')->assertExitCode(0);
        $this->assertEquals(0, DB::table('notifications')->where('title', 'like', '%Action Required%')->count());
        Carbon::setTestNow('2026-10-17 14:01:00');
        $this->artisan('appointments:check-hourly-status')->assertExitCode(0);
        $this->artisan('appointments:check-hourly-status')->assertExitCode(0);
        $this->assertEquals(1, DB::table('notifications')->where('title', 'like', '%Action Required%')->count());
    }

    public function test_stock_is_checked_at_cart_and_checkout_and_counted_once_at_delivery(): void
    {
        $this->prepareSalonBooking();
        foreach (['warehouses', 'coupons', 'categories'] as $table) {
            Schema::create($table, fn (Blueprint $t) => $t->id());
        }
        Schema::create('products', function (Blueprint $t) {
            $t->id(); $t->decimal('price'); $t->decimal('tax'); $t->integer('category_id')->default(1); $t->timestamps();
        });
        foreach (['create_orders_table', 'create_order_products_table', 'create_carts_table', 'create_note_vouchers_table', 'create_voucher_products_table'] as $name) {
            (require glob(database_path("migrations/*_{$name}.php"))[0])->up();
        }
        DB::table('products')->insert(['id' => 1, 'price' => 14, 'tax' => 0]);
        DB::table('categories')->insert(['id' => 1]);
        $this->getJson('/api/v1/user/categories/1')->assertJsonPath('data.0.products', []);
        $this->getJson('/api/v1/user/product/search')->assertJsonPath('data', []);
        $this->getJson('/api/v1/user/products/1')->assertNotFound();
        $item = ['product_id' => 1, 'quantity' => 1];
        $this->postJson('/api/v1/user/cart', $item)->assertJsonPath('status', false);
        $voucher = function (int $type, int $qty, ?int $orderId = null) {
            $id = DB::table('note_vouchers')->insertGetId(['type' => $type, 'number' => 1, 'date_note_voucher' => '2026-10-16', 'order_id' => $orderId]);
            DB::table('voucher_products')->insert(['product_id' => 1, 'quantity' => $qty, 'note_voucher_id' => $id]);
        };
        $voucher(1, 3);
        $voucher(2, 2);
        $this->postJson('/api/v1/user/cart', $item)->assertJsonPath('status', true);
        $this->postJson('/api/v1/user/cart', $item)->assertJsonPath('status', false);
        $checkout = ['address_id' => 30, 'payment_type' => 'cash'];
        $order = $this->postJson('/api/v1/user/orders', $checkout)->assertJsonPath('status', true)->json('data.order.id');
        $this->assertFalse(\App\Models\Product::inStock()->exists());
        $this->postJson("/api/v1/user/orders/$order/cancel")->assertJsonPath('status', true);
        $this->assertTrue(\App\Models\Product::inStock()->exists());
        $this->postJson('/api/v1/user/cart', $item)->assertJsonPath('status', true);
        $voucher(2, 1);
        $this->postJson('/api/v1/user/orders', $checkout)->assertJsonPath('status', false);
        $this->assertDatabaseCount('orders', 1);
        $voucher(1, 2);
        $order = $this->postJson('/api/v1/user/orders', $checkout)->assertJsonPath('status', true)->json('data.order.id');
        $voucher(2, 1, $order);
        DB::table('orders')->where('id', $order)->update(['order_status' => 4]);
        $this->assertTrue(\App\Models\Product::inStock(1)->exists());
        $this->assertFalse(\App\Models\Product::inStock(2)->exists());
    }
    public function test_reminder_retries_failed_push_without_duplicating_the_inbox_item(): void
    {
        $sender = $this->getMockBuilder(\App\Services\NotificationService::class)->onlyMethods(['notifyProvider'])->getMock();
        $sender->expects($this->exactly(2))->method('notifyProvider')->willReturnOnConsecutiveCalls(false, true);
        $provider = Provider::find(4);
        $provider->fcm_token = 'test-device';
        for ($i = 0; $i < 3; $i++) {
            $sender->appointmentReminder($provider, 'example:10', 'Reminder', 'Appointment starts soon', []);
        }
        $this->assertDatabaseCount('notifications', 1);
        $this->assertNotNull(DB::table('notifications')->value('push_sent_at'));
    }
}
