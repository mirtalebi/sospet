<?php

use App\Models\Pet;
use App\Models\PetImage;
use App\Support\Geo\CityResolver;
use Livewire\Component;
use Livewire\WithFileUploads;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

new class extends Component {
    use WithFileUploads;

    public $currentStep = 1;

    public $type = 'lost';
    public $type_selected = false;
    public $pet_type = 'سگ';
    public $title = '';
    public $breed = '';
    public $gender = '';
    public $age = '';
    public $city = '';
    public $latitude = null;
    public $longitude = null;
    public $area = '';
    public $description = '';
    public $phone = '';
    public $photos = [];
    public ?int $petId = null;
    public bool $editing = false;
    public array $existingPhotos = [];
    public array $removedPhotoIds = [];

    public function mount(?Pet $pet = null): void
    {
        if ($pet !== null) {
            abort_unless($pet->user_id === auth()->id(), 404);

            $this->petId = $pet->id;
            $this->editing = true;
            $this->type = $pet->type;
            $this->type_selected = true;
            $this->pet_type = $pet->pet_type;
            $this->title = $pet->title;
            $this->breed = $this->nullableText($pet->breed);
            $this->gender = in_array($pet->gender, ['نر', 'ماده', 'نامشخص'], true) ? $pet->gender : 'نامشخص';
            $this->age = $this->nullableText($pet->age);
            $this->city = $this->nullableText($pet->city);
            $this->latitude = $pet->latitude;
            $this->longitude = $pet->longitude;
            $this->area = $this->nullableText($pet->area);
            $this->description = $this->nullableText($pet->description);
            $this->phone = $this->nullableText($pet->phone);
            $this->existingPhotos = $pet
                ->images()
                ->get(['id', 'image_path'])
                ->map(
                    fn(PetImage $image): array => [
                        'id' => $image->id,
                        'path' => $image->image_path,
                    ],
                )
                ->all();
            $this->currentStep = 1;
        }

        if (request()->query('type')) {
            $this->type = request()->query('type', 'lost');
            $this->type_selected = true;
        }
        if (!$this->editing) {
            $this->phone = auth()->user()->mobile ?? '';
        }
    }

    public function nextStep()
    {
        if ($this->currentStep === 1) {
            $this->validate(
                [
                    'title' => 'required|string|min:5|max:100',
                    'type' => 'required|in:lost,found,adoption',
                    'phone' => 'required|regex:/^09[0-9]{9}$/',
                ],
                [
                    'title.required' => 'عنوان گزارش الزامی است.',
                    'title.min' => 'عنوان باید حداقل ۵ کاراکتر باشد.',
                    'phone.required' => 'شماره تماس الزامی است.',
                    'phone.regex' => 'فرمت شماره موبایل معتبر نیست.',
                ],
            );
        } elseif ($this->currentStep === 2) {
            $this->validate(
                [
                    'latitude' => 'required|numeric',
                    'longitude' => 'required|numeric',
                ],
                [
                    'latitude.required' => 'لطفاً موقعیت خود را روی نقشه انتخاب کنید.',
                    'longitude.required' => 'لطفاً موقعیت خود را روی نقشه انتخاب کنید.',
                ],
            );

            $existingPet = $this->editing ? $this->findOwnedPet() : null;
            $this->city = $this->resolveCityFromCoordinates($existingPet);
        }

        $this->currentStep++;
    }

    public function prevStep()
    {
        $this->currentStep--;
    }

    public function removePhoto(int $index): void
    {
        if (!isset($this->photos[$index])) {
            return;
        }

        unset($this->photos[$index]);
        $this->photos = array_values($this->photos);
    }

    public function removeExistingPhoto(int $imageId): void
    {
        $pet = $this->findOwnedPet();

        if (!$pet->images()->whereKey($imageId)->exists()) {
            return;
        }

        $this->removedPhotoIds[] = $imageId;
        $this->removedPhotoIds = array_values(array_unique($this->removedPhotoIds));
        $this->existingPhotos = array_values(array_filter($this->existingPhotos, fn(array $photo): bool => $photo['id'] !== $imageId));
    }

    private function nullableText(mixed $value): string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return '';
        }

        $value = trim((string) $value);

        return in_array(strtolower($value), ['', 'null'], true) ? '' : $value;
    }

    private function findOwnedPet(): Pet
    {
        abort_unless($this->editing && $this->petId !== null, 404);

        return Pet::query()->whereKey($this->petId)->where('user_id', auth()->id())->firstOrFail();
    }

    private function resolveCityFromCoordinates(?Pet $existingPet = null): string
    {
        if (! is_numeric($this->latitude) || ! is_numeric($this->longitude)) {
            return $this->nullableText($existingPet?->city) ?: 'نامشخص';
        }

        $latitude = (float) $this->latitude;
        $longitude = (float) $this->longitude;

        $coordinatesUnchanged = $existingPet !== null
            && $existingPet->latitude !== null
            && $existingPet->longitude !== null
            && abs($latitude - (float) $existingPet->latitude) < 0.00001
            && abs($longitude - (float) $existingPet->longitude) < 0.00001;

        if ($coordinatesUnchanged && filled($existingPet->city)) {
            return $this->nullableText($existingPet->city);
        }

        return app(CityResolver::class)->resolve($latitude, $longitude) ?? 'نامشخص';
    }

    public function submitReport()
    {
        $this->validate(
            [
                'description' => 'nullable|string|max:1000',
                'photos' => 'nullable|array|max:4',
                'photos.*' => ['bail', 'image', 'mimes:jpg,jpeg,png,webp', 'dimensions:max_width=1600,max_height=1600', 'max:3072'],
            ],
            [
                'photos.max' => 'حداکثر می‌توانید ۴ تصویر آپلود کنید.',
                'photos.*.image' => 'فایل‌های انتخابی باید از نوع تصویر باشند.',
                'photos.*.mimes' => 'فرمت تصویر باید JPG، PNG یا WebP باشد.',
                'photos.*.dimensions' => 'ابعاد تصویر نباید از ۱۶۰۰ پیکسل در هر جهت بیشتر باشد.',
                'photos.*.max' => 'هر تصویر حداکثر می‌تواند ۳ مگابایت باشد.',
            ],
        );

        $remainingExistingCount = count($this->existingPhotos);
        $photoCount = $remainingExistingCount + count($this->photos);

        if ($photoCount < 1) {
            $this->addError('photos', 'حداقل یک تصویر از حیوان الزامی است.');
            return;
        }

        if (count($this->photos) > 4 - $remainingExistingCount) {
            $this->addError('photos', 'مجموع تصاویر قدیمی و جدید نباید بیشتر از ۴ باشد.');
            return;
        }

        $existingPet = $this->editing ? $this->findOwnedPet() : null;
        $resolvedCity = $this->resolveCityFromCoordinates($existingPet);
        $this->city = $resolvedCity;

        $attributes = [
            'type' => $this->type,
            'pet_type' => $this->pet_type,
            'title' => $this->title,
            'breed' => $this->type === 'adoption' ? ($this->nullableText($this->breed) ?: null) : null,
            'gender' => $this->type === 'adoption' ? (in_array($this->gender, ['نر', 'ماده', 'نامشخص'], true) ? $this->gender : 'نامشخص') : null,
            'age' => $this->type === 'adoption' ? ($this->nullableText($this->age) ?: null) : null,
            'city' => $resolvedCity,
            'area' => $this->nullableText($this->area) ?: null,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'description' => $this->nullableText($this->description) ?: null,
            'phone' => $this->nullableText($this->phone),
        ];

        if ($existingPet !== null) {
            $pet = $existingPet;
            $pet->update($attributes);
            $baseSlug = Str::slug($this->title) ?: 'pet';
            $pet->slug = $baseSlug . '-' . $pet->id;
            $pet->saveQuietly();
        } else {
            $pet = Pet::create([
                'user_id' => auth()->id(),
                ...$attributes,
            ]);
        }

        if ($this->editing && $this->removedPhotoIds !== []) {
            $removedImages = $pet->images()->whereKey($this->removedPhotoIds)->get();

            foreach ($removedImages as $image) {
                Storage::disk('public')->delete($image->image_path);
                $image->delete();
            }
        }

        foreach ($this->photos as $index => $photo) {
            $extension = $photo->extension() ?: 'jpg';
            $photoIndex = $remainingExistingCount + $index + 1;
            $path = $photo->storeAs('pets', "{$pet->slug}-" . $photoIndex . '.' . $extension, 'public');
            PetImage::create([
                'pet_id' => $pet->id,
                'image_path' => $path,
            ]);
        }

        session()->flash('success', $this->editing ? 'گزارش شما با موفقیت ویرایش شد! 🐾' : 'گزارش شما با موفقیت ثبت و منتشر شد! 🐾');
        return $this->redirect('/', navigate: true);
    }
};
?>

<main class="flex-1 overflow-y-auto no-scrollbar pb-28 bg-bg-secondary">

    <!-- Sticky Centered Top Progress Bar Header -->
    <div class="border-b border-border-custom bg-bg-main sticky top-0 z-30 shadow-sm">
        <div class="max-w-2xl mx-auto px-5 py-3 flex items-center justify-between">
            @if ($currentStep > 1)
                <a href="#" wire:click="prevStep"
                    class="w-9 h-9 rounded-full bg-bg-secondary border border-border-custom flex items-center justify-center text-text-title active:scale-95 transition shrink-0">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                        stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M9 18l6-6-6-6" />
                    </svg>
                </a>
            @else
                <a href="/" wire:navigate
                    class="w-9 h-9 rounded-full bg-bg-secondary border border-border-custom flex items-center justify-center text-text-title active:scale-95 transition shrink-0">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                        stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M9 18l6-6-6-6" />
                    </svg>
                </a>
            @endif
            @if ($type_selected)
                <h1 class="font-bold text-text-title text-sm md:text-base grow px-3">
                    {{ $editing ? 'ویرایش گزارش' : 'ثبت گزارش' }}
                    {{ $type === 'lost' ? 'گم‌شدن' : ($type === 'found' ? 'پیدا شدن' : 'واگذاری') }} حیوان</h1>
            @else
                <h1 class="font-bold text-text-title text-sm md:text-base grow px-3">ثبت گزارش جدید</h1>
            @endif
            <span
                class="text-[11px] font-bold text-primary bg-primary/10 px-3 py-1 rounded-full border border-primary/20 shrink-0">
                مرحله {{ $currentStep }} از ۳
            </span>
        </div>

        <div class="w-full h-1 bg-border-custom flex">
            <div class="h-full bg-primary transition-all duration-300" style="width: {{ ($currentStep / 3) * 100 }}%">
            </div>
        </div>
    </div>

    <!-- Centered Boxed Form Area container wrapper -->
    <div class="max-w-2xl mx-auto px-5 pt-6">
        <div class="bg-bg-main rounded-2xl border border-border-custom p-4 md:p-6 shadow-sm">

            <!-- WIZARD STEP 1 -->
            @if ($currentStep === 1)
                <div class="space-y-5">
                    @if (!$type_selected)
                        <div>
                            <label class="block text-xs font-bold text-text-title mb-2">نوع گزارش چیه؟</label>
                            <div class="grid grid-cols-3 gap-2">
                                <button type="button" wire:click="$set('type', 'lost')"
                                    class="py-3 rounded-xl border text-xs font-bold transition {{ $type === 'lost' ? 'bg-primary text-white border-transparent shadow-sm' : 'bg-bg-main text-text-body border-border-custom hover:bg-bg-secondary' }}">حیوانی
                                    گم کردم</button>
                                <button type="button" wire:click="$set('type', 'found')"
                                    class="py-3 rounded-xl border text-xs font-bold transition {{ $type === 'found' ? 'bg-primary text-white border-transparent shadow-sm' : 'bg-bg-main text-text-body border-border-custom hover:bg-bg-secondary' }}">حیوانی
                                    پیدا کردم</button>
                                <button type="button" wire:click="$set('type', 'adoption')"
                                    class="py-3 rounded-xl border text-xs font-bold transition {{ $type === 'adoption' ? 'bg-primary text-white border-transparent shadow-sm' : 'bg-bg-main text-text-body border-border-custom hover:bg-bg-secondary' }}">درخواست
                                    واگذاری</button>
                            </div>
                        </div>
                    @endif

                    <div>
                        <label class="block text-xs font-bold text-text-title mb-2">چه حیوونیه؟</label>
                        <div class="grid grid-cols-4 gap-2">
                            @foreach (['سگ', 'گربه', 'پرنده', 'سایر'] as $t)
                                <button type="button" wire:click="$set('pet_type', '{{ $t }}')"
                                    class="py-2.5 rounded-xl border text-xs font-bold transition {{ $pet_type === $t ? 'bg-primary text-white border-transparent shadow-sm' : 'bg-bg-main text-text-body border-border-custom hover:bg-bg-secondary' }}">{{ $t }}</button>
                            @endforeach
                        </div>
                    </div>

                    <!-- Split Fields on Desktop Screen -->
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-bold text-text-title mb-1.5">عنوان کوتاه برای آگهی</label>
                            <input type="text" wire:model="title" placeholder="مثال: گربه سفید، سگ هاسکی، ..."
                                class="w-full bg-bg-main border border-border-custom rounded-xl px-4 py-3 text-xs text-text-title outline-none focus:border-primary transition">
                            @error('title')
                                <span
                                    class="text-[11px] text-danger-custom font-medium mt-1 block">{{ $message }}</span>
                            @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-text-title mb-1.5">شماره تماس جهت هماهنگی
                                کاربران</label>
                            <input type="text" wire:model="phone" dir="ltr"
                                class="w-full bg-bg-main border border-border-custom rounded-xl px-4 py-3 text-xs text-text-title text-center outline-none focus:border-primary transition">
                            <span class="text-[10px] text-text-muted mt-1 block text-right">کاربران برای کمک به حیوان با
                                این شماره تماس می‌گیرند.</span>
                            @error('phone')
                                <span
                                    class="text-[11px] text-danger-custom font-medium mt-1 block">{{ $message }}</span>
                            @enderror
                        </div>
                    </div>

                    @if ($type == 'adoption')
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-bold text-text-title mb-1.5">نژاد (اختیاری)</label>
                                <input type="text" wire:model="breed" placeholder="مثال: پرشین، میکس"
                                    class="w-full bg-bg-main border border-border-custom rounded-xl px-4 py-3 text-xs text-text-title outline-none focus:border-primary transition">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-text-title mb-1.5">حدود سن (اختیاری)</label>
                                <input type="text" wire:model="age" placeholder="مثال: ۲ ساله، ۶ ماهه"
                                    class="w-full bg-bg-main border border-border-custom rounded-xl px-4 py-3 text-xs text-text-title outline-none focus:border-primary transition">
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-text-title mb-2">جنسیت حیوان</label>
                            <div class="grid grid-cols-3 gap-2">
                                <button type="button" wire:click="$set('gender', 'نر')"
                                    class="py-2.5 rounded-xl border text-xs font-bold transition {{ $gender === 'نر' ? 'bg-primary/10 text-primary border-primary/30' : 'bg-bg-main text-text-body border-border-custom' }}">نر
                                    ♂</button>
                                <button type="button" wire:click="$set('gender', 'ماده')"
                                    class="py-2.5 rounded-xl border text-xs font-bold transition {{ $gender === 'ماده' ? 'bg-primary/10 text-primary border-primary/30' : 'bg-bg-main text-text-body border-border-custom' }}">ماده
                                    ♀</button>
                                <button type="button" wire:click="$set('gender', 'نامشخص')"
                                    class="py-2.5 rounded-xl border text-xs font-bold transition {{ $gender === 'نامشخص' ? 'bg-primary/10 text-primary border-primary/30' : 'bg-bg-main text-text-body border-border-custom' }}">نامشخص</button>
                            </div>
                        </div>
                    @endif

                    <div class="pt-2">
                        <button type="button" wire:click="nextStep"
                            class="w-full bg-primary text-white font-bold py-3.5 rounded-xl shadow-lg shadow-primary/20 active:scale-[0.99] hover:opacity-95 transition">
                            مرحله بعد: موقعیت و تماس
                        </button>
                    </div>
                </div>
            @endif

            <!-- WIZARD STEP 2 -->
            @if ($currentStep === 2)
                <div class="space-y-5" data-report-section>
                    <div class="space-y-3">
                        <div class="flex items-center justify-between gap-3">
                            <label class="block text-xs font-bold text-text-title">موقعیت را روی نقشه انتخاب کن</label>
                            <span
                                class="text-[10px] font-bold text-primary bg-primary/10 px-2.5 py-1 rounded-full border border-primary/20 shrink-0">انتخاب
                                نقطه الزامی است</span>
                        </div>

                        <button type="button" data-report-current-location
                            class="w-full rounded-xl border border-primary/20 bg-primary/10 px-4 py-3 text-xs font-bold text-primary transition active:scale-[0.99] hover:bg-primary/15">
                            اجازه بده موقعیت فعلی‌ات را پیدا کنم
                        </button>

                        <p class="text-[10px] text-text-muted leading-5" data-report-status>
                            برای نمایش موقعیت فعلی، اجازه دسترسی مرورگر را تایید کن.
                        </p>

                        <!-- Layout Map Box -->
                        <div class="rounded-2xl border border-border-custom bg-bg-main overflow-hidden shadow-sm">
                            <div class="h-64 md:h-80 w-full" wire:ignore data-report-map
                                data-initial-latitude="{{ $latitude ?? 35.6892 }}"
                                data-initial-longitude="{{ $longitude ?? 51.389 }}"></div>
                        </div>

                        <div class="~grid grid-cols-2 gap-3 text-[11px] text-text-body hidden">
                            <div class="rounded-xl border border-border-custom bg-bg-secondary px-3 py-2.5">
                                <span class="block text-text-muted mb-1 text-[10px]">شهر انتخاب‌شده</span>
                                <span class="font-bold text-text-title" data-report-city>{{ $city }}</span>
                            </div>
                            <div class="rounded-xl border border-border-custom bg-bg-secondary px-3 py-2.5">
                                <span class="block text-text-muted mb-1 text-[10px]">مختصات انتخاب‌شده</span>
                                <span class="font-bold text-text-title" data-report-coordinates>انتخاب نشده</span>
                            </div>
                        </div>

                        <input type="hidden" wire:model="latitude" data-report-latitude>
                        <input type="hidden" wire:model="longitude" data-report-longitude>

                        @error('latitude')
                            <span
                                class="text-[11px] text-danger-custom font-medium block text-right">{{ $message }}</span>
                        @enderror
                        @error('longitude')
                            <span
                                class="text-[11px] text-danger-custom font-medium block text-right">{{ $message }}</span>
                        @enderror
                        @error('city')
                            <span
                                class="text-[11px] text-danger-custom font-medium block text-right">{{ $message }}</span>
                        @enderror
                    </div>

                    <div class="grid grid-cols-3 gap-2.5 pt-2">
                        <button type="button" wire:click="prevStep"
                            class="bg-bg-main border border-border-custom text-text-title font-bold py-3.5 rounded-xl hover:bg-bg-secondary transition">قبلی</button>
                        <button type="button" wire:click="nextStep"
                            class="col-span-2 bg-primary text-white font-bold py-3.5 rounded-xl shadow-lg shadow-primary/20 active:scale-[0.99] hover:opacity-95 transition">مرحله
                            بعد: عکس و توضیحات</button>
                    </div>
                </div>
            @endif

            <!-- WIZARD STEP 3 -->
            @if ($currentStep === 3)
                <form x-data="{ expandedPhoto: null }" @keydown.escape.window="expandedPhoto = null"
                    wire:submit.prevent="submitReport" enctype="multipart/form-data" class="space-y-5">
                    @if (filled($city))
                        <div class="flex items-center justify-between gap-2 rounded-xl border border-border-custom bg-bg-secondary px-3.5 py-2.5 text-xs">
                            <span class="text-text-muted">استان تشخیص‌داده‌شده از نقشه</span>
                            <span class="font-bold text-text-title">{{ $city }}</span>
                        </div>
                    @endif
                    <div>
                        <label class="block text-xs font-bold text-text-title mb-2">تصاویر حیوان (حداقل ۱ و حداکثر ۴
                            عکس)</label>
                        <div class="grid grid-cols-4 gap-2.5" data-report-photo-grid>

                            @foreach ($existingPhotos as $photo)
                                <div wire:key="existing-photo-{{ $photo['id'] }}"
                                    class="relative h-16 sm:h-20 bg-bg-main rounded-xl overflow-hidden border border-border-custom shadow-sm"
                                    data-report-existing-photo>
                                    <button type="button" @click="expandedPhoto = $el.querySelector('img').src"
                                        class="block h-full w-full cursor-zoom-in" aria-label="نمایش بزرگ تصویر">
                                        <img src="{{ asset('storage/' . $photo['path']) }}"
                                            class="h-full w-full object-cover" alt="تصویر حیوان">
                                    </button>
                                    <button type="button" wire:click="removeExistingPhoto({{ $photo['id'] }})"
                                        wire:loading.attr="disabled"
                                        class="absolute top-1 left-1 w-6 h-6 rounded-full bg-danger-custom text-white flex items-center justify-center shadow-md active:scale-90 transition"
                                        aria-label="حذف این تصویر" title="حذف تصویر">
                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none"
                                            stroke="currentColor" stroke-width="3" stroke-linecap="round"
                                            stroke-linejoin="round" aria-hidden="true">
                                            <path d="M18 6 6 18M6 6l12 12" />
                                        </svg>
                                    </button>
                                </div>
                            @endforeach

                            @foreach ($photos as $index => $p)
                                <div wire:key="photo-{{ $index }}"
                                    class="relative h-16 sm:h-20 bg-bg-main rounded-xl overflow-hidden border border-border-custom shadow-sm"
                                    data-report-photo-preview>
                                    <button type="button" @click="expandedPhoto = $el.querySelector('img').src"
                                        class="block h-full w-full cursor-zoom-in" aria-label="نمایش بزرگ تصویر">
                                        <img src="{{ $p->temporaryUrl() }}" class="h-full w-full object-cover"
                                            alt="تصویر جدید حیوان">
                                    </button>
                                    <button type="button" wire:click="removePhoto({{ $index }})"
                                        wire:loading.attr="disabled"
                                        class="absolute top-1 left-1 w-6 h-6 rounded-full bg-danger-custom text-white flex items-center justify-center shadow-md active:scale-90 transition"
                                        aria-label="حذف این تصویر" title="حذف تصویر">
                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none"
                                            stroke="currentColor" stroke-width="3" stroke-linecap="round"
                                            stroke-linejoin="round" aria-hidden="true">
                                            <path d="M18 6 6 18M6 6l12 12" />
                                        </svg>
                                    </button>
                                </div>
                            @endforeach

                            @if (count($existingPhotos) + count($photos) < 4)
                                <label
                                    class="h-16 sm:h-20 bg-bg-main border-2 border-dashed border-border-custom rounded-xl flex flex-col items-center justify-center cursor-pointer text-text-body hover:text-primary hover:border-primary/60 transition shadow-sm">
                                    <input type="file" wire:model="photos" multiple class="hidden"
                                        data-report-photo-input accept="image/*">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5">
                                        <line x1="12" y1="5" x2="12" y2="19" />
                                        <line x1="5" y1="12" x2="19" y2="12" />
                                    </svg>
                                    <span class="text-[9px] font-bold mt-1">افزودن</span>
                                </label>
                            @endif
                        </div>
                        <p data-report-photo-status class="hidden text-[11px] text-primary font-medium mt-2 text-right"
                            aria-live="polite"></p>
                        @error('photos')
                            <span
                                class="text-[11px] text-danger-custom font-medium mt-1 block text-right">{{ $message }}</span>
                        @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-text-title mb-1.5">توضیحات تکمیلی یا شرایط
                            خاص</label>
                        <textarea wire:model="description" rows="5"
                            placeholder="مثال: قلاده قرمز دارد، بسیار ترسو است، نیاز به جراحی فوری پا دارد..."
                            class="w-full bg-bg-main border border-border-custom rounded-xl px-4 py-3 text-xs text-text-title outline-none leading-6 focus:border-primary transition"></textarea>
                        @error('description')
                            <span class="text-[11px] text-danger-custom font-medium mt-1 block">{{ $message }}</span>
                        @enderror
                    </div>

                    <div class="grid grid-cols-3 gap-2.5 pt-2">
                        <button type="button" wire:click="prevStep"
                            class="bg-bg-main border border-border-custom text-text-title font-bold py-3.5 rounded-xl hover:bg-bg-secondary transition">قبلی</button>
                        <button type="submit" wire:target="submitReport" wire:loading.attr="disabled"
                            wire:loading.class="cursor-wait opacity-80"
                            class="col-span-2 h-[48px] bg-primary text-white text-sm font-bold rounded-xl shadow-lg shadow-primary/20 active:scale-[0.99] hover:opacity-95 transition flex items-center justify-center">
                            <span wire:loading.remove
                                wire:target="submitReport">{{ $editing ? 'ذخیره تغییرات گزارش' : 'ثبت و انتشار گزارش آگهی' }}</span>
                            <span wire:loading wire:target="submitReport" class="inline-flex items-center gap-2"
                                aria-live="polite">
                                <span class="w-4 h-4 rounded-full border-2 border-white/40 border-t-white animate-spin"
                                    aria-hidden="true"></span>
                                <span>در حال ثبت گزارش...</span>
                            </span>
                        </button>
                    </div>

                    <div x-cloak x-show="expandedPhoto" x-transition.opacity @click.self="expandedPhoto = null"
                        class="fixed inset-0 z-[100] flex items-center justify-center bg-black/85 p-4 backdrop-blur-sm"
                        role="dialog" aria-modal="true" aria-label="نمایش بزرگ تصویر">
                        <button type="button" @click="expandedPhoto = null"
                            class="absolute top-4 right-4 z-10 grid h-11 w-11 place-items-center rounded-full border border-white/20 bg-black/50 text-white shadow-lg transition hover:bg-black/70"
                            aria-label="بستن نمایش تصویر">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none"
                                stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                stroke-linejoin="round" aria-hidden="true">
                                <path d="M18 6 6 18M6 6l12 12" />
                            </svg>
                        </button>
                        <img :src="expandedPhoto" alt="تصویر بزرگ حیوان"
                            class="max-h-[85vh] max-w-full rounded-2xl object-contain shadow-2xl" @click.stop>
                    </div>
                </form>
            @endif

        </div>
    </div>
</main>

@script
    <script>
        (() => {
            if (window.__reportPetPhotoCompressionInstalled) {
                return;
            }
            window.__reportPetPhotoCompressionInstalled = true;

            const MAX_WIDTH = 1600;
            const MAX_HEIGHT = 1600;
            const QUALITY = 0.82;

            const setStatus = (message) => {
                document.querySelectorAll('[data-report-photo-status]').forEach((status) => {
                    status.textContent = message;
                    status.classList.toggle('hidden', !message);
                });
            };

            const canvasToFile = (canvas, fileName, quality = QUALITY) =>
                new Promise((resolve, reject) => {
                    canvas.toBlob((blob) => {
                        if (!blob) {
                            reject(new Error('تصویر قابل پردازش نیست.'));
                            return;
                        }
                        resolve(new File([blob], fileName, {
                            type: 'image/jpeg',
                            lastModified: Date.now(),
                        }));
                    }, 'image/jpeg', quality);
                });

            const loadImage = (file) => new Promise((resolve, reject) => {
                const url = URL.createObjectURL(file);
                const image = new Image();

                image.onload = () => {
                    URL.revokeObjectURL(url);
                    resolve(image);
                };
                image.onerror = () => {
                    URL.revokeObjectURL(url);
                    reject(new Error('این فرمت تصویر توسط مرورگر پشتیبانی نمی‌شود.'));
                };
                image.src = url;
            });

            const compressImage = async (file) => {
                if (!file.type.startsWith('image/')) {
                    throw new Error('فایل انتخابی باید تصویر باشد.');
                }

                let image;
                try {
                    image = await loadImage(file);
                } catch (error) {
                    throw error;
                }

                const sourceWidth = image.naturalWidth || image.width;
                const sourceHeight = image.naturalHeight || image.height;
                if (!sourceWidth || !sourceHeight) {
                    throw new Error('اطلاعات تصویر قابل خواندن نیست.');
                }

                const scale = Math.min(1, MAX_WIDTH / sourceWidth, MAX_HEIGHT / sourceHeight);
                const width = Math.max(1, Math.round(sourceWidth * scale));
                const height = Math.max(1, Math.round(sourceHeight * scale));
                const canvas = document.createElement('canvas');
                canvas.width = width;
                canvas.height = height;

                const context = canvas.getContext('2d', {
                    alpha: false
                });
                if (!context) {
                    throw new Error('پردازش تصویر در مرورگر ممکن نیست.');
                }
                context.fillStyle = '#ffffff';
                context.fillRect(0, 0, width, height);
                context.drawImage(image, 0, 0, width, height);

                const baseName = (file.name || 'pet-photo').replace(/\.[^/.]+$/, '') || 'pet-photo';
                let compressed = await canvasToFile(canvas, `${baseName}.jpg`);

                if (compressed.size > 1800 * 1024) {
                    compressed = await canvasToFile(canvas, `${baseName}.jpg`, 0.68);
                }

                return compressed;
            };

            document.addEventListener('change', async (event) => {
                const input = event.target.closest('[data-report-photo-input]');
                if (!input) {
                    return;
                }

                if (input.dataset.compressedChange === 'true') {
                    input.dataset.compressedChange = 'false';
                    return;
                }

                event.preventDefault();
                event.stopImmediatePropagation();

                const submitButton = input.closest('form')?.querySelector('button[type="submit"]');
                submitButton?.setAttribute('disabled', '');

                const selectedFiles = Array.from(input.files || []);
                if (!selectedFiles.length) {
                    submitButton?.removeAttribute('disabled');
                    return;
                }

                setStatus('در حال فشرده‌سازی تصاویر...');

                try {
                    const compressedFiles = [];
                    const photoGrid = input.closest('[data-report-photo-grid]');
                    const existingPhotoCount = photoGrid ?
                        photoGrid.querySelectorAll(
                            '[data-report-existing-photo], [data-report-photo-preview]').length :
                        0;
                    const remainingSlots = Math.max(0, 4 - existingPhotoCount);

                    if (remainingSlots === 0) {
                        throw new Error('حداکثر ۴ تصویر می‌توانید آپلود کنید.');
                    }

                    for (const file of selectedFiles.slice(0, remainingSlots)) {
                        compressedFiles.push(await compressImage(file));
                    }

                    const transfer = new DataTransfer();
                    compressedFiles.forEach((file) => transfer.items.add(file));
                    input.files = transfer.files;
                    input.dataset.compressedChange = 'true';
                    input.dispatchEvent(new Event('change', {
                        bubbles: true
                    }));

                    setStatus(`${compressedFiles.length} تصویر فشرده و آماده ارسال شد.`);
                    submitButton?.removeAttribute('disabled');
                } catch (error) {
                    setStatus(error.message || 'فشرده‌سازی تصاویر انجام نشد.');
                    input.value = '';
                    submitButton?.removeAttribute('disabled');
                }
            }, true);
        })();
    </script>
@endscript
