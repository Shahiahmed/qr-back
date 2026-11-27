<?php

namespace App\Filament\Actions;

use App\Models\Establishment;
use App\Support\MenuCopier;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * «Copy the menu from another venue» — for an owner with several branches: one
 * filled menu is copied onto this venue instead of re-typing it. The owner's
 * own venues are listed first; any venue can be found by search.
 */
class CopyMenuAction
{
    public static function make(string $name = 'copyMenu'): Action
    {
        return Action::make($name)
            ->label('Скопировать меню из…')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('gray')
            ->modalHeading(fn (Establishment $record): string => "Скопировать меню в «{$record->name}»")
            ->modalDescription(function (Establishment $record): string {
                $categories = $record->categories()->count();
                $dishes = $record->dishes()->count();

                return 'Разделы, блюда, цены, описания, фото и стоп-лист скопируются из выбранного заведения. '
                    .($dishes || $categories
                        ? "Текущее меню этого заведения ({$categories} разд. · {$dishes} блюд) будет удалено."
                        : 'Сейчас меню этого заведения пустое.')
                    .' Название, адрес, оформление и QR не меняются.';
            })
            ->modalSubmitActionLabel('Скопировать меню')
            ->schema([
                Select::make('source_id')
                    ->label('Откуда копировать')
                    ->required()
                    ->native(false)
                    ->searchable()
                    ->options(fn (Establishment $record): array => self::options(
                        Establishment::query()->where('user_id', $record->user_id)->whereKeyNot($record->id),
                    ))
                    ->getSearchResultsUsing(fn (string $search, Establishment $record): array => self::options(
                        Establishment::query()
                            ->whereKeyNot($record->id)
                            ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('slug', 'like', "%{$search}%"))
                            ->limit(30),
                    ))
                    ->getOptionLabelUsing(fn ($value): ?string => ($venue = Establishment::query()->withCount(['categories', 'dishes'])->find($value))
                        ? self::label($venue)
                        : null)
                    ->helperText('Сначала показаны другие заведения этого же владельца; поиск — по всем.'),
            ])
            ->action(function (array $data, Establishment $record): void {
                $source = Establishment::query()->findOrFail($data['source_id']);
                $counts = MenuCopier::copy($source, $record);

                Notification::make()
                    ->title("Меню скопировано из «{$source->name}»")
                    ->body("{$counts['categories']} разд. · {$counts['dishes']} блюд · {$counts['photos']} фото")
                    ->success()
                    ->send();
            });
    }

    /** @return array<int, string> */
    private static function options($query): array
    {
        return $query->withCount(['categories', 'dishes'])
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Establishment $venue): array => [$venue->id => self::label($venue)])
            ->all();
    }

    private static function label(Establishment $venue): string
    {
        return "{$venue->name} — /m/{$venue->slug} · {$venue->categories_count} разд. · {$venue->dishes_count} блюд";
    }
}
