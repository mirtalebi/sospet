<?php

use App\Models\Pet;
use App\Models\User;
use App\Support\Geo\CityResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('resolver detects Iranian provinces from coordinates and returns null outside Iran', function (float $lat, float $lng, ?string $expected) {
    $resolver = new CityResolver;

    expect($resolver->resolve($lat, $lng))->toBe($expected);
})->with([
    'Tehran' => [35.6892, 51.3890, 'تهران'],
    'Shiraz (Fars)' => [29.5918, 52.5837, 'فارس'],
    'Mashhad (Khorasan Razavi)' => [36.2605, 59.6168, 'خراسان رضوی'],
    'Isfahan' => [32.6539, 51.6660, 'اصفهان'],
    'Borujerd (Lorestan)' => [33.8973, 48.7516, 'لرستان'],
    'Outside Iran' => [25.0000, 40.0000, null],
]);

test('resolver supports multipolygons and excludes polygon holes', function () {
    $tempPath = tempnam(sys_get_temp_dir(), 'sospet-geo-');

    file_put_contents($tempPath, json_encode([
        [
            'id' => 1,
            'name' => 'استان نمونه',
            'geometry' => 'MULTIPOLYGON (((0 0, 10 0, 10 10, 0 10, 0 0), (3 3, 7 3, 7 7, 3 7, 3 3)), ((20 0, 30 0, 30 10, 20 10, 20 0)))',
        ],
    ], JSON_UNESCAPED_UNICODE));

    try {
        $resolver = new CityResolver($tempPath);

        expect($resolver->resolve(2.0, 2.0))->toBe('نمونه')
            ->and($resolver->resolve(5.0, 5.0))->toBeNull()
            ->and($resolver->resolve(5.0, 25.0))->toBe('نمونه');
    } finally {
        @unlink($tempPath);
    }
});

test('creating a pet report detects the province from coordinates', function () {
    Storage::fake('public');

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('report-pet')
        ->set('title', 'گربه گمشده در شیراز')
        ->set('phone', '09123456789')
        ->call('nextStep')
        ->set('latitude', 29.5918)
        ->set('longitude', 52.5837)
        ->call('nextStep')
        ->assertSet('currentStep', 3)
        ->assertSet('city', 'فارس')
        ->set('photos', [UploadedFile::fake()->image('cat.jpg', 800, 800)])
        ->call('submitReport')
        ->assertRedirect('/');

    $pet = Pet::query()->firstOrFail();

    expect($pet->city)->toBe('فارس');
});

test('creating a pet report outside province polygons does not default to Tehran', function () {
    Storage::fake('public');

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('report-pet')
        ->set('title', 'سگ گمشده در موقعیت نامشخص')
        ->set('phone', '09123456789')
        ->call('nextStep')
        ->set('latitude', 25.0)
        ->set('longitude', 40.0)
        ->call('nextStep')
        ->assertSet('city', 'نامشخص')
        ->set('photos', [UploadedFile::fake()->image('dog.jpg', 800, 800)])
        ->call('submitReport')
        ->assertRedirect('/');

    expect(Pet::query()->firstOrFail()->city)->toBe('نامشخص');
});

test('editing a pet keeps existing city when coordinates do not change and updates it when moved', function () {
    Storage::fake('public');

    $user = User::factory()->create();
    $pet = Pet::factory()->for($user)->create([
        'title' => 'سگ گمشده آزمایشی',
        'city' => 'کرج',
        'latitude' => 35.6892,
        'longitude' => 51.3890,
    ]);

    Livewire::actingAs($user)
        ->test('report-pet', ['pet' => $pet])
        ->set('description', 'توضیح به‌روز شده')
        ->set('photos', [UploadedFile::fake()->image('dog-1.jpg', 800, 800)])
        ->call('submitReport')
        ->assertRedirect('/');

    expect($pet->fresh()->city)->toBe('کرج');

    Livewire::actingAs($user)
        ->test('report-pet', ['pet' => $pet->fresh()])
        ->set('latitude', 32.6539)
        ->set('longitude', 51.6660)
        ->set('photos', [UploadedFile::fake()->image('dog-2.jpg', 800, 800)])
        ->call('submitReport')
        ->assertRedirect('/');

    expect($pet->fresh()->city)->toBe('اصفهان');
});
