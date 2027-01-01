<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'services.sms_ir.api_key' => 'test-api-key',
        'services.sms_ir.template_id' => 123456,
        'services.sms_ir.parameter_name' => 'Code',
        'services.sms_ir.endpoint' => 'https://api.sms.ir/v1/send/verify',
        'services.sms_ir.otp_length' => 5,
    ]);

    Cache::flush();
    RateLimiter::clear('auth.otp-cooldown.09120000000');
});

test('login page redirects to the OTP modal on the home page', function () {
    $this->get(route('login'))->assertRedirect(route('home', ['login' => 1]));
});

test('guests hitting a protected page are sent to the OTP modal', function () {
    $this->get('/profile')->assertRedirect(route('home', ['login' => 1]));
});

test('existing users can log in with a random OTP sent via SMS.ir', function () {
    $sentCode = null;

    Http::fake(function (Request $request) use (&$sentCode) {
        $sentCode = $request['parameters'][0]['value'] ?? null;

        return Http::response([
            'status' => 1,
            'message' => 'موفق',
            'data' => [
                'messageId' => 89545112,
                'cost' => 1,
            ],
        ]);
    });

    $user = User::factory()->create(['mobile' => '09120000000']);

    $component = Livewire::test('auth-modal')
        ->set('mobile', '09120000000')
        ->call('sendOtp')
        ->assertSet('step', 2)
        ->assertHasNoErrors();

    expect($sentCode)->toMatch('/^[0-9]{5}$/');

    Http::assertSent(function (Request $request) use ($sentCode): bool {
        return $request->url() === 'https://api.sms.ir/v1/send/verify'
            && $request->hasHeader('x-api-key', 'test-api-key')
            && $request['mobile'] === '9120000000'
            && $request['templateId'] === 123456
            && $request['parameters'] === [
                [
                    'name' => 'Code',
                    'value' => $sentCode,
                ],
            ];
    });

    $component
        ->set('otp', $sentCode)
        ->call('verifyOtp')
        ->assertHasNoErrors();

    $this->assertAuthenticatedAs($user);
});

test('new users verify OTP before registering', function () {
    $sentCode = null;

    Http::fake(function (Request $request) use (&$sentCode) {
        $sentCode = $request['parameters'][0]['value'] ?? null;

        return Http::response([
            'status' => 1,
            'message' => 'موفق',
            'data' => ['messageId' => 123, 'cost' => 1],
        ]);
    });

    Livewire::test('auth-modal')
        ->set('mobile', '09120000000')
        ->call('sendOtp')
        ->set('otp', $sentCode)
        ->call('verifyOtp')
        ->assertSet('step', 3)
        ->set('first_name', 'علی')
        ->set('last_name', 'رضایی')
        ->call('register')
        ->assertHasNoErrors();

    $user = User::where('mobile', '09120000000')->first();

    expect($user)->not->toBeNull();
    expect($user->first_name)->toBe('علی');
    expect($user->last_name)->toBe('رضایی');
    $this->assertAuthenticatedAs($user);
});

test('wrong OTP does not log in', function () {
    $sentCode = null;

    Http::fake(function (Request $request) use (&$sentCode) {
        $sentCode = $request['parameters'][0]['value'] ?? null;

        return Http::response([
            'status' => 1,
            'message' => 'موفق',
            'data' => ['messageId' => 123, 'cost' => 1],
        ]);
    });

    User::factory()->create(['mobile' => '09120000000']);

    $component = Livewire::test('auth-modal')
        ->set('mobile', '09120000000')
        ->call('sendOtp');

    $wrongCode = $sentCode === '00000' ? '11111' : '00000';

    $component
        ->set('otp', $wrongCode)
        ->call('verifyOtp')
        ->assertHasErrors('otp');

    $this->assertGuest();
});

test('failed SMS.ir response keeps user on step 1 with error', function () {
    Http::fake([
        'https://api.sms.ir/v1/send/verify' => Http::response([
            'status' => 0,
            'message' => 'خطا در ارسال',
        ], 200),
    ]);

    Livewire::test('auth-modal')
        ->set('mobile', '09120000000')
        ->call('sendOtp')
        ->assertSet('step', 1)
        ->assertHasErrors('mobile');
});

test('register is blocked when OTP has not been verified', function () {
    Livewire::test('auth-modal')
        ->set('mobile', '09120000000')
        ->set('first_name', 'علی')
        ->set('last_name', 'رضایی')
        ->call('register')
        ->assertSet('step', 1)
        ->assertHasErrors('mobile');

    $this->assertDatabaseMissing('users', ['mobile' => '09120000000']);
    $this->assertGuest();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('logout'));

    $response->assertRedirect(route('home'));

    $this->assertGuest();
});
