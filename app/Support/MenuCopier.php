<?php

namespace App\Support;

use App\Models\Dish;
use App\Models\Establishment;
use App\Models\MenuCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Copies one venue's whole menu — sections, dishes, prices, descriptions, stop
 * list, visibility, order and photos — onto another venue, replacing what the
 * target had. For an owner with several branches: fill one, copy to the rest.
 *
 * Photos are copied as files into the target's own folder, never shared: a
 * photo replaced in one branch deletes its old file, which must not blank the
 * same dish in another branch.
 */
class MenuCopier
{
    private const DISK = 'public';

    /**
     * @return array{categories: int, dishes: int, photos: int}
     */
    public static function copy(Establishment $from, Establishment $to): array
    {
        if ($from->is($to)) {
            throw new \InvalidArgumentException('Source and target are the same venue.');
        }

        $disk = Storage::disk(self::DISK);
        $copiedFiles = [];
        $oldFiles = [];
        $counts = ['categories' => 0, 'dishes' => 0, 'photos' => 0];

        try {
            DB::transaction(function () use ($from, $to, $disk, &$copiedFiles, &$oldFiles, &$counts): void {
                // Out with the target's menu (usually the untouched starter).
                // Files are deleted only after the commit, so a failure keeps them.
                $oldFiles = $to->dishes()->whereNotNull('image_path')->pluck('image_path')->all();
                $to->dishes()->delete();
                MenuCategory::query()->where('establishment_id', $to->id)->delete();

                $categories = MenuCategory::query()
                    ->where('establishment_id', $from->id)
                    ->orderBy('position')->orderBy('id')
                    ->with('dishes')
                    ->get();

                foreach ($categories as $category) {
                    $newCategory = $to->categories()->create([
                        'name_ru' => $category->name_ru,
                        'name_kk' => $category->name_kk,
                        'position' => $category->position,
                        'is_visible' => $category->is_visible,
                    ]);
                    $counts['categories']++;

                    foreach ($category->dishes as $dish) {
                        /** @var Dish $newDish */
                        $newDish = $to->dishes()->create([
                            'menu_category_id' => $newCategory->id,
                            'name_ru' => $dish->name_ru,
                            'name_kk' => $dish->name_kk,
                            'description_ru' => $dish->description_ru,
                            'description_kk' => $dish->description_kk,
                            'price' => $dish->price,
                            'position' => $dish->position,
                            'is_visible' => $dish->is_visible,
                            'is_available' => $dish->is_available,
                        ]);
                        $counts['dishes']++;

                        if ($dish->image_path && $disk->exists($dish->image_path)) {
                            $ext = pathinfo($dish->image_path, PATHINFO_EXTENSION) ?: 'webp';
                            $path = "{$to->storageFolder()}/dishes/{$newDish->id}/photo-".Str::random(16).".{$ext}";
                            $disk->copy($dish->image_path, $path);
                            $copiedFiles[] = $path;
                            Dish::query()->whereKey($newDish->id)->update(['image_path' => $path]);
                            $counts['photos']++;
                        }
                    }
                }
            });
        } catch (\Throwable $e) {
            // The rows rolled back; don't leave their photo copies behind.
            $disk->delete($copiedFiles);

            throw $e;
        }

        $disk->delete($oldFiles);
        PublicMenu::forget($to->slug);

        return $counts;
    }
}
