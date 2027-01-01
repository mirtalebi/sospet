<?php

use App\Models\User;
use App\Support\Sms\SmsIrClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component {
    public $isOpen = false;
    public $step = 1; // مرحله ۱: ورود موبایل | مرحله ۲: ورود OTP | مرحله ۳: مشخصات فردی

    public $mobile = '';
    public $otp = '';
    public $first_name = '';
    public $last_name = '';

    public bool $otpVerified = false;

    public function mount(): void
    {
        $this->isOpen = request()->boolean('login') && ! auth()->check();
    }

    #[On('open-auth')]
    public function openModal(): void
    {
        $this->isOpen = true;
        $this->step = 1;
        $this->otpVerified = false;
    }

    public function closeModal(): void
    {
        $this->isOpen = false;
    }

    public function otpLength(): int
    {
        $length = (int) config('services.sms_ir.otp_length', 5);

        return max(4, min(8, $length));
    }

    public function sendOtp(SmsIrClient $smsClient): void
    {
        $this->validate(
            [
                'mobile' => 'required|regex:/^09[0-9]{9}$/',
            ],
            [
                'mobile.required' => 'شماره موبایل الزامی است.',
                'mobile.regex' => 'فرمت شماره موبایل معتبر نیست.',
            ],
        );

        $cooldownKey = $this->cooldownKey($this->mobile);

        if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
            $seconds = RateLimiter::availableIn($cooldownKey);
            $this->addError('mobile', "لطفاً {$seconds} ثانیه دیگر برای ارسال مجدد صبر کنید.");

            return;
        }

        $code = $this->generateOtpCode();

        if (! $smsClient->sendVerify($this->mobile, $code)) {
            $this->addError('mobile', 'ارسال کد تایید ناموفق بود. لطفاً دوباره تلاش کنید.');

            return;
        }

        Cache::put($this->otpCacheKey($this->mobile), Hash::make($code), now()->addMinutes(2));
        Cache::forget($this->attemptsCacheKey($this->mobile));
        RateLimiter::hit($cooldownKey, 60);

        $this->otp = '';
        $this->otpVerified = false;
        $this->resetErrorBag('otp');
        $this->step = 2;
    }

    public function verifyOtp(): mixed
    {
        $length = $this->otpLength();

        $this->validate(
            [
                'otp' => ['required', "digits:{$length}"],
            ],
            [
                'otp.required' => 'کد تایید الزامی است.',
                'otp.digits' => "کد تایید باید {$length} رقم باشد.",
            ],
        );

        $cacheKey = $this->otpCacheKey($this->mobile);
        $attemptsKey = $this->attemptsCacheKey($this->mobile);
        $cachedHash = Cache::get($cacheKey);

        if (! is_string($cachedHash) || $cachedHash === '') {
            $this->addError('otp', 'کد تایید منقضی شده است. لطفاً دوباره درخواست دهید.');

            return null;
        }

        $attempts = (int) Cache::get($attemptsKey, 0);

        if ($attempts >= 5) {
            Cache::forget($cacheKey);
            Cache::forget($attemptsKey);
            $this->addError('otp', 'تعداد تلاش‌های ناموفق زیاد بود. لطفاً کد جدید دریافت کنید.');

            return null;
        }

        if (! Hash::check($this->otp, $cachedHash)) {
            Cache::put($attemptsKey, $attempts + 1, now()->addMinutes(2));
            $this->addError('otp', 'کد تایید اشتباه است.');

            return null;
        }

        Cache::forget($cacheKey);
        Cache::forget($attemptsKey);

        $user = User::where('mobile', $this->mobile)->first();

        if ($user) {
            auth()->login($user, remember: true);
            $this->dispatch('user-logged-in');
            $this->closeModal();

            return $this->redirect('/', navigate: true);
        }

        $this->otpVerified = true;
        $this->step = 3;

        return null;
    }

    public function register(): mixed
    {
        if (! $this->otpVerified) {
            $this->step = 1;
            $this->addError('mobile', 'ابتدا شماره موبایل خود را تایید کنید.');

            return null;
        }

        $this->validate(
            [
                'first_name' => 'required|string|min:2',
                'last_name' => 'required|string|min:2',
            ],
            [
                'first_name.required' => 'نام الزامی است.',
                'last_name.required' => 'نام خانوادگی الزامی است.',
            ],
        );

        $user = User::create([
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'mobile' => $this->mobile,
        ]);

        $this->otpVerified = false;
        auth()->login($user, remember: true);
        $this->dispatch('user-logged-in');
        $this->closeModal();

        return $this->redirect('/', navigate: true);
    }

    private function generateOtpCode(): string
    {
        $length = $this->otpLength();
        $max = (10 ** $length) - 1;

        return str_pad((string) random_int(0, $max), $length, '0', STR_PAD_LEFT);
    }

    private function otpCacheKey(string $mobile): string
    {
        return "auth.otp.{$mobile}";
    }

    private function attemptsCacheKey(string $mobile): string
    {
        return "auth.otp-attempts.{$mobile}";
    }

    private function cooldownKey(string $mobile): string
    {
        return "auth.otp-cooldown.{$mobile}";
    }
};
?>

<div>
    <div x-data="{ show: $wire.entangle('isOpen') }" x-show="$wire.isOpen" @click="$wire.closeModal()"
        class="fixed inset-0 bg-ink/40 backdrop-blur-sm z-50 transition-opacity max-w-md mx-auto" style="display: none;">
    </div>

    <div class="fixed inset-x-0 bottom-0 max-w-md mx-auto bg-sand rounded-t-[2.5rem] shadow-2xl z-50 transform transition-transform duration-300 pb-8 px-6 pt-4 border-t border-ink/5"
        x-show="$wire.isOpen" x-transition:enter="translate-y-full" x-transition:enter-end="translate-y-0"
        x-transition:leave="translate-y-0" x-transition:leave-end="translate-y-full" style="display: none;">

        <div class="w-12 h-1 bg-ink/10 rounded-full mx-auto mb-6"></div>

        @if ($step === 1)
            <div class="text-center mb-5">
                <h3 class="font-display text-xl text-ink">ورود یا ثبت‌نام</h3>
                <p class="text-xs text-ink-soft mt-1">شماره موبایل خود را وارد کنید تا کد تایید ارسال شود.</p>
            </div>
            <form wire:submit.prevent="sendOtp" class="flex flex-col gap-4">
                <div>
                    <input type="text" wire:model="mobile" placeholder="مثال: ۰۹۱۲۳۴۵۶۷۸۹" dir="ltr"
                        inputmode="tel"
                        class="w-full bg-white border border-ink/10 rounded-xl px-4 py-3 text-sm text-ink text-center outline-none focus:border-saffron-500">
                    @error('mobile')
                        <span class="text-xs text-coral-dark font-medium mt-1 block text-right">{{ $message }}</span>
                    @enderror
                </div>
                <button type="submit" wire:loading.attr="disabled" wire:target="sendOtp"
                    class="w-full bg-saffron-500 text-white font-bold py-3 rounded-xl shadow-md hover:bg-saffron-600 transition-colors disabled:opacity-60">
                    ارسال کد تایید
                </button>
            </form>
        @endif

        @if ($step === 2)
            @php($otpLength = $this->otpLength())
            <div class="text-center mb-5">
                <h3 class="font-display text-xl text-ink">تایید شماره موبایل</h3>
                <p class="text-xs text-ink-soft mt-1">کد {{ $otpLength }} رقمی ارسال شده به شماره <span class="font-bold"
                        dir="ltr">{{ $mobile }}</span> را وارد کنید.</p>
            </div>
            <form wire:submit.prevent="verifyOtp" class="flex flex-col gap-4">
                <div>
                    <input type="text" wire:model="otp" placeholder="کد {{ $otpLength }} رقمی" dir="ltr"
                        inputmode="numeric" autocomplete="one-time-code" maxlength="{{ $otpLength }}"
                        class="w-full bg-white border border-ink/10 rounded-xl px-4 py-3 text-sm text-ink text-center tracking-[0.5em] font-bold outline-none focus:border-saffron-500">
                    @error('otp')
                        <span class="text-xs text-coral-dark font-medium mt-1 block text-right">{{ $message }}</span>
                    @enderror
                </div>
                <button type="submit" wire:loading.attr="disabled" wire:target="verifyOtp"
                    class="w-full bg-saffron-500 text-white font-bold py-3 rounded-xl shadow-md hover:bg-saffron-600 transition-colors disabled:opacity-60">
                    بررسی و ورود
                </button>
                <div class="flex items-center justify-between text-xs font-semibold text-ink-soft">
                    <button type="button" wire:click="sendOtp" wire:loading.attr="disabled" wire:target="sendOtp"
                        class="hover:text-ink transition-colors disabled:opacity-60">
                        ارسال مجدد کد
                    </button>
                    <button type="button" wire:click="$set('step', 1)"
                        class="hover:text-ink transition-colors">
                        تغییر شماره موبایل
                    </button>
                </div>
            </form>
        @endif

        @if ($step === 3)
            <div class="text-center mb-5">
                <h3 class="font-display text-xl text-ink">تکمیل مشخصات</h3>
                <p class="text-xs text-ink-soft mt-1">به ساس‌پت خوش اومدی! برای اولین ورود نام خودت را وارد کن.</p>
            </div>
            <form wire:submit.prevent="register" class="flex flex-col gap-4">
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <input type="text" wire:model="first_name" placeholder="نام"
                            class="w-full bg-white border border-ink/10 rounded-xl px-3 py-3 text-sm text-ink outline-none focus:border-saffron-500">
                        @error('first_name')
                            <span
                                class="text-xs text-coral-dark font-medium mt-1 block text-right">{{ $message }}</span>
                        @enderror
                    </div>
                    <div>
                        <input type="text" wire:model="last_name" placeholder="نام خانوادگی"
                            class="w-full bg-white border border-ink/10 rounded-xl px-3 py-3 text-sm text-ink outline-none focus:border-saffron-500">
                        @error('last_name')
                            <span
                                class="text-xs text-coral-dark font-medium mt-1 block text-right">{{ $message }}</span>
                        @enderror
                    </div>
                </div>
                <button type="submit" wire:loading.attr="disabled" wire:target="register"
                    class="w-full bg-saffron-500 text-white font-bold py-3 rounded-xl shadow-md hover:bg-saffron-600 transition-colors disabled:opacity-60">
                    ساخت حساب و ورود
                </button>
            </form>
        @endif
    </div>
</div>
