<?php

use App\Models\Pet;
use App\Models\PetImage;
use App\Support\Geo\CityResolver;
use App\Support\Seo\SeoManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function filterPet(array $attributes = []): Pet
{
    $pet = Pet::factory()->create($attributes);

    PetImage::create([
        'pet_id' => $pet->id,
        'image_path' => 'pets/filter-'.$pet->id.'.jpg',
    ]);

    return $pet;
}

test('city resolver lists all 31 normalized Iranian provinces', function () {
    $provinces = (new CityResolver)->provinces();

    expect($provinces)->toHaveCount(31)
        ->and($provinces)->toContain('تهران', 'فارس', 'اصفهان', 'خراسان رضوی', 'یزد')
        ->and($provinces)->not->toContain('استان تهران');
});

test('home page filters pets by province, search term, type keyword, and clears filters', function () {
    filterPet([
        'type' => 'lost',
        'city' => 'تهران',
        'pet_type' => 'گربه',
        'breed' => 'پرشین',
        'area' => 'نیاوران',
        'title' => 'گربه سفید نیاوران',
        'description' => 'قلاده قرمز دارد',
    ]);

    filterPet([
        'type' => 'found',
        'city' => 'فارس',
        'pet_type' => 'سگ',
        'breed' => 'هاسکی',
        'area' => 'معالی‌آباد',
        'title' => 'هاسکی پیدا شده شیراز',
        'description' => 'آرام و مهربان',
    ]);

    Livewire::test('home')
        ->assertSee('گربه سفید نیاوران')
        ->assertSee('هاسکی پیدا شده شیراز')
        ->call('setProvince', 'فارس')
        ->assertSet('province', 'فارس')
        ->assertSee('هاسکی پیدا شده شیراز')
        ->assertDontSee('گربه سفید نیاوران')
        ->call('setProvince', '')
        ->set('search', 'قلاده قرمز')
        ->assertSee('نتایج جست‌وجو برای «قلاده قرمز»')
        ->assertSee('1 مورد')
        ->assertDontSee('به ساس‌پت خوش اومدی')
        ->assertSee('گربه سفید نیاوران')
        ->assertDontSee('هاسکی پیدا شده شیراز')
        ->set('search', 'پیدا شده')
        ->assertSee('هاسکی پیدا شده شیراز')
        ->assertDontSee('گربه سفید نیاوران')
        ->call('clearFilters')
        ->assertSet('search', '')
        ->assertSet('province', '')
        ->assertSee('گربه سفید نیاوران')
        ->assertSee('هاسکی پیدا شده شیراز');
});

test('home page ignores invalid province cookie values and restores valid ones', function () {
    filterPet(['type' => 'found', 'city' => 'اصفهان', 'title' => 'سگ اصفهان']);
    filterPet(['type' => 'found', 'city' => 'تهران', 'title' => 'گربه تهران']);

    $this->withCookie('sospet_city', '8')
        ->get(route('home'))
        ->assertOk()
        ->assertSee('سگ اصفهان')
        ->assertSee('گربه تهران');

    $this->withCookie('sospet_city', 'اصفهان')
        ->get(route('home'))
        ->assertOk()
        ->assertSee('سگ اصفهان')
        ->assertDontSee('گربه تهران');
});

test('home page marks filtered urls as noindex', function () {
    filterPet(['type' => 'found', 'city' => 'تهران', 'title' => 'سگ تهران']);

    $this->get(route('home', ['province' => 'تهران']))
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex,follow">', false);

    $this->get(route('home', ['search' => 'سگ']))
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex,follow">', false);
});

test('listing page supports search and province filtering and marks dynamic filters noindex', function () {
    filterPet([
        'type' => 'lost',
        'city' => 'تهران',
        'pet_type' => 'سگ',
        'breed' => 'ژرمن',
        'title' => 'ژرمن تهران',
    ]);

    filterPet([
        'type' => 'lost',
        'city' => 'فارس',
        'pet_type' => 'گربه',
        'breed' => 'اسکاتیش',
        'title' => 'اسکاتیش فارس',
    ]);

    $this->get(route('lost-pets.index', ['province' => 'فارس']))
        ->assertOk()
        ->assertSee('اسکاتیش فارس')
        ->assertDontSee('ژرمن تهران')
        ->assertSee('<meta name="robots" content="noindex,follow">', false);

    $this->get(route('lost-pets.index', ['search' => 'ژرمن']))
        ->assertOk()
        ->assertSee('ژرمن تهران')
        ->assertDontSee('اسکاتیش فارس')
        ->assertSee('<meta name="robots" content="noindex,follow">', false);

    $seo = app(SeoManager::class);
    $cityUrl = route('lost-pets.city', ['city' => $seo->citySlug('فارس')]);

    $this->get($cityUrl)
        ->assertOk()
        ->assertSee('اسکاتیش فارس')
        ->assertDontSee('ژرمن تهران')
        ->assertSee('<meta name="robots" content="index,follow,max-image-preview:large">', false);
});

test('listing page on city route renders city in province dropdown and filters by route city', function () {
    filterPet(['type' => 'lost', 'city' => 'تهران', 'title' => 'سگ تهران']);
    filterPet(['type' => 'lost', 'city' => 'فارس', 'title' => 'گربه فارس']);

    $seo = app(SeoManager::class);
    $cityUrl = route('lost-pets.city', ['city' => $seo->citySlug('تهران')]);

    $this->get($cityUrl)
        ->assertOk()
        ->assertSee('سگ تهران')
        ->assertDontSee('گربه فارس')
        ->assertSee('همه استان‌ها')
        ->assertSee('فارس');
});
