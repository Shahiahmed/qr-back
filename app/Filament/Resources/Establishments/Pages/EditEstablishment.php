<?php

namespace App\Filament\Resources\Establishments\Pages;

use App\Filament\Actions\BlockMenuAction;
use App\Filament\Actions\CopyMenuAction;
use App\Filament\Actions\ExtendTrialAction;
use App\Filament\Actions\GrantPlanAction;
use App\Filament\Resources\Establishments\EstablishmentResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditEstablishment extends EditRecord
{
    protected static string $resource = EstablishmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            GrantPlanAction::grant(),
            GrantPlanAction::revoke(),
            ExtendTrialAction::make(),
            CopyMenuAction::make(),
            BlockMenuAction::block(),
            BlockMenuAction::unblock(),
            DeleteAction::make(),
        ];
    }
}
