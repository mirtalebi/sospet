<?php

use App\Models\Pet;
use App\Models\PetImage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('owner can open and update a report', function () {
    Storage::fake('public');

    $user = User::factory()->create();
    $pet = Pet::factory()->for($user)->create([
        'title' => 'گربه گمشده',
        'description' => 'توضیح قدیمی',
    ]);
    PetImage::create([
        'pet_id' => $pet->id,
        'image_path' => 'pets/existing.jpg',
    ]);

    $this->actingAs($user)
        ->get(route('report.edit', $pet))
        ->assertOk();

    Livewire::actingAs($user)
        ->test('report-pet', ['pet' => $pet])
        ->set('title', 'گربه پیدا شده')
        ->set('description', 'توضیح جدید')
        ->set('area', 'پونک')
        ->set('photos', [UploadedFile::fake()->image('cat.jpg', 800, 800)])
        ->call('submitReport')
        ->assertRedirect('/');

    $pet->refresh();

    expect($pet->title)->toBe('گربه پیدا شده');
    expect($pet->description)->toBe('توضیح جدید');
    expect($pet->area)->toBe('پونک');
    expect($pet->images()->count())->toBe(2);
});

test('lost report does not store adoption-only null fields as visible values', function () {
    $user = User::factory()->create();
    $pet = Pet::factory()->for($user)->create([
        'type' => 'lost',
        'gender' => 'نر',
        'breed' => 'ژرمن شپرد',
        'age' => '۲ ساله',
    ]);

    Livewire::actingAs($user)
        ->test('report-pet', ['pet' => $pet])
        ->set('type', 'lost')
        ->set('gender', 'ماده')
        ->set('breed', 'پرشین')
        ->set('age', '۶ ماهه')
        ->set('photos', [UploadedFile::fake()->image('lost-pet.jpg', 800, 800)])
        ->call('submitReport')
        ->assertRedirect('/');

    $pet->refresh();

    expect($pet->gender)->toBeNull();
    expect($pet->breed)->toBeNull();
    expect($pet->age)->toBeNull();
});

test('pet details renders the stored location on a map', function () {
    $pet = Pet::factory()->create([
        'latitude' => 35.6892,
        'longitude' => 51.3890,
    ]);

    $this->get(route('pet-details', $pet))
        ->assertOk()
        ->assertSee('data-pet-location-map', false)
        ->assertSee('data-latitude="35.6892"', false)
        ->assertSee('data-longitude="51.389"', false);
});

test('user cannot edit another users report', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $pet = Pet::factory()->for($owner)->create();

    $this->actingAs($otherUser)
        ->get(route('report.edit', $pet))
        ->assertNotFound();
});
