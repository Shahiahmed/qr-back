<?php

use App\Filament\Resources\Establishments\Pages\EditEstablishment;
use App\Filament\Resources\Establishments\Pages\ListEstablishments;
use App\Models\Dish;
use App\Models\Establishment;
use App\Models\MenuCategory;
use App\Models\User;
use App\Support\MenuCopier;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('public');

    $this->admin = User::factory()->create(['is_admin' => true]);
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin);

    $this->owner = User::factory()->create();
    $this->source = Establishment::factory()->for($this->owner)->create();
    $this->target = Establishment::factory()->for($this->owner)->create();

    // Whatever the target had (starter or not) is replaced.
    MenuCategory::query()->where('establishment_id', $this->source->id)->delete();
    MenuCategory::query()->where('establishment_id', $this->target->id)->delete();

    $hot = MenuCategory::factory()->create(['establishment_id' => $this->source->id, 'name_ru' => 'Горячее', 'name_kk' => 'Ыстық', 'position' => 0]);
    $drinks = MenuCategory::factory()->create(['establishment_id' => $this->source->id, 'name_ru' => 'Напитки', 'position' => 1, 'is_visible' => false]);

    $this->photo = "{$this->source->storageFolder()}/dishes/1/photo-abc.webp";
    Storage::disk('public')->put($this->photo, 'img');

    Dish::factory()->create([
        'establishment_id' => $this->source->id, 'menu_category_id' => $hot->id,
        'name_ru' => 'Плов', 'price' => 249000, 'position' => 0, 'image_path' => $this->photo,
    ]);
    Dish::factory()->create([
        'establishment_id' => $this->source->id, 'menu_category_id' => $hot->id,
        'name_ru' => 'Манты', 'price' => 189000, 'position' => 1, 'is_available' => false,
    ]);
    Dish::factory()->create([
        'establishment_id' => $this->source->id, 'menu_category_id' => $drinks->id,
        'name_ru' => 'Чай', 'price' => 99000,
    ]);

    $old = MenuCategory::factory()->create(['establishment_id' => $this->target->id, 'name_ru' => 'Старое']);
    $this->oldPhoto = "{$this->target->storageFolder()}/dishes/9/photo-old.webp";
    Storage::disk('public')->put($this->oldPhoto, 'old');
    Dish::factory()->create(['establishment_id' => $this->target->id, 'menu_category_id' => $old->id, 'image_path' => $this->oldPhoto]);
});

it('copies sections, dishes, prices and photos onto another venue', function () {
    Livewire::test(ListEstablishments::class)
        ->callTableAction('copyMenu', $this->target, ['source_id' => $this->source->id])
        ->assertHasNoTableActionErrors();

    $categories = MenuCategory::query()->where('establishment_id', $this->target->id)->orderBy('position')->get();
    expect($categories->pluck('name_ru')->all())->toBe(['Горячее', 'Напитки'])
        ->and($categories[0]->name_kk)->toBe('Ыстық')
        ->and($categories[1]->is_visible)->toBeFalse();

    $dishes = Dish::query()->where('establishment_id', $this->target->id)->get()->keyBy('name_ru');
    expect($dishes->keys()->sort()->values()->all())->toBe(['Манты', 'Плов', 'Чай'])
        ->and($dishes['Плов']->price)->toBe(249000)
        ->and($dishes['Плов']->menu_category_id)->toBe($categories[0]->id)
        ->and($dishes['Чай']->menu_category_id)->toBe($categories[1]->id)
        ->and($dishes['Манты']->is_available)->toBeFalse();

    // Its own file in its own folder; the source's photo is untouched.
    $copy = $dishes['Плов']->image_path;
    expect($copy)->toStartWith($this->target->storageFolder().'/dishes/'.$dishes['Плов']->id.'/')
        ->and($copy)->not->toBe($this->photo);
    Storage::disk('public')->assertExists([$copy, $this->photo]);

    // The target's old menu and its photo are gone; the source is unchanged.
    Storage::disk('public')->assertMissing($this->oldPhoto);
    expect(MenuCategory::query()->where('establishment_id', $this->target->id)->where('name_ru', 'Старое')->exists())->toBeFalse()
        ->and(Dish::query()->where('establishment_id', $this->source->id)->count())->toBe(3);

    $this->getJson("/api/public/menu/{$this->target->slug}")
        ->assertOk()
        ->assertJsonFragment(['name_ru' => 'Плов', 'price' => 249000]);
});

it('works from the venue edit page too', function () {
    Livewire::test(EditEstablishment::class, ['record' => $this->target->getRouteKey()])
        ->callAction('copyMenu', ['source_id' => $this->source->id])
        ->assertHasNoActionErrors();

    expect(Dish::query()->where('establishment_id', $this->target->id)->count())->toBe(3);
});

it('refuses to copy a venue onto itself', function () {
    expect(fn () => MenuCopier::copy($this->source, $this->source))
        ->toThrow(InvalidArgumentException::class);
});
