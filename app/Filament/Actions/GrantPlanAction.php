<?php

namespace App\Filament\Actions;

use App\Models\Establishment;
use App\Models\Plan;
use App\Support\SubscriptionService;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

/**
 * Give a menu a plan by hand — paid in cash or by transfer, a gift, a partner —
 * without the owner filing a request. Goes through SubscriptionService so the
 * old grant closes and the guest cache drops exactly as on an approval. Shared
 * by the venues table and the edit page.
 */
class GrantPlanAction
{
    public static function grant(string $name = 'grantPlan'): Action
    {
        return Action::make($name)
            ->label(fn (Establishment $record): string => $record->accessSource() === 'subscription'
                ? 'Сменить тариф'
                : 'Выдать тариф')
            ->icon(Heroicon::OutlinedCreditCard)
            ->color('success')
            ->modalHeading(fn (Establishment $record): string => "Тариф для «{$record->name}»")
            ->modalDescription(fn (Establishment $record): ?string => self::currentLine($record))
            ->modalSubmitActionLabel('Выдать тариф')
            ->fillForm(function (Establishment $record): array {
                $plan = $record->currentSubscription?->plan ?? self::plans()->firstWhere('price', '>', 0);

                return [
                    'plan_id' => $plan?->id,
                    'unlimited' => false,
                    'ends_at' => SubscriptionService::periodEnd($plan)->startOfMinute()->format('Y-m-d H:i:s'),
                ];
            })
            ->schema([
                Select::make('plan_id')
                    ->label('Тариф')
                    ->options(fn (): array => self::plans()
                        ->mapWithKeys(fn (Plan $plan): array => [$plan->id => self::planLabel($plan)])
                        ->all())
                    ->required()
                    ->native(false)
                    ->live()
                    ->afterStateUpdated(function (?string $state, Set $set): void {
                        $plan = $state ? Plan::find($state) : null;
                        $set('ends_at', SubscriptionService::periodEnd($plan)->startOfMinute()->format('Y-m-d H:i:s'));
                    }),
                Toggle::make('unlimited')
                    ->label('Бессрочно')
                    ->live(),
                DateTimePicker::make('ends_at')
                    ->label('Действует до')
                    ->helperText('Подставляется по сроку тарифа от сегодня — можно поменять.')
                    ->seconds(false)
                    // Midnight, not now(): with minute steps the browser only
                    // accepts min + N minutes, so a min with seconds (18:57:11)
                    // rejects every round time.
                    ->minDate(fn (): string => now()->startOfDay()->format('Y-m-d H:i:s'))
                    ->hidden(fn (Get $get): bool => (bool) $get('unlimited'))
                    ->required(fn (Get $get): bool => ! $get('unlimited')),
            ])
            ->action(function (array $data, Establishment $record): void {
                $plan = Plan::findOrFail($data['plan_id']);
                $endsAt = ($data['unlimited'] ?? false) ? null : Carbon::parse($data['ends_at']);

                SubscriptionService::grant($record, $plan, $endsAt);
                $record->unsetRelation('currentSubscription');

                Notification::make()
                    ->title("Тариф «{$plan->name_ru}» выдан")
                    ->body($endsAt ? 'До '.$endsAt->format('d.m.Y H:i') : 'Бессрочно')
                    ->success()
                    ->send();
            });
    }

    public static function revoke(string $name = 'revokePlan'): Action
    {
        return Action::make($name)
            ->label('Отключить тариф')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Establishment $record): bool => $record->accessSource() === 'subscription')
            ->requiresConfirmation()
            ->modalHeading(fn (Establishment $record): string => "Отключить тариф у «{$record->name}»?")
            ->modalDescription(fn (Establishment $record): string => $record->trial_ends_at?->isFuture()
                ? 'Меню вернётся на пробный период до '.$record->trial_ends_at->format('d.m.Y').'.'
                : ($record->trial_ends_at
                    ? 'Пробный период уже закончился — гости перестанут видеть меню.'
                    : 'Меню останется доступным без ограничений (заведение создано до пробных периодов).'))
            ->modalSubmitActionLabel('Отключить')
            ->action(function (Establishment $record): void {
                SubscriptionService::revoke($record);
                $record->unsetRelation('currentSubscription');

                Notification::make()->title('Тариф отключён')->success()->send();
            });
    }

    /** All plans, hidden ones too — the admin may grant an off-sale tier. */
    private static function plans()
    {
        return Plan::query()->orderBy('sort')->orderBy('id')->get();
    }

    private static function planLabel(Plan $plan): string
    {
        $period = match ($plan->period) {
            'year' => 'год',
            'halfyear' => '6 мес.',
            default => 'месяц',
        };
        $price = $plan->price > 0
            ? number_format(intdiv($plan->price, 100), 0, '', ' ').' ₸'
            : 'бесплатно';
        $hidden = $plan->is_active ? '' : ' · скрыт';

        return "{$plan->name_ru} — {$period}, {$price}{$hidden}";
    }

    private static function currentLine(Establishment $record): ?string
    {
        $sub = $record->currentSubscription;

        if ($record->accessSource() !== 'subscription' || ! $sub) {
            return null;
        }

        $until = $sub->ends_at ? 'до '.$sub->ends_at->format('d.m.Y') : 'бессрочно';

        return 'Сейчас: «'.($sub->plan?->name_ru ?? 'тариф').'» '.$until.'. Новый тариф заменит его.';
    }
}
