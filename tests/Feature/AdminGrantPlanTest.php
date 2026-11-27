<?php

use App\Filament\Resources\Establishments\Pages\EditEstablishment;
use App\Filament\Resources\Establishments\Pages\ListEstablishments;
use App\Models\Establishment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin);

    $this->owner = User::factory()->create();
    $this->venue = Establishment::factory()->for($this->owner)->create();
    $this->plan = Plan::factory()->create(['period' => 'year', 'price' => 2_500_000]);
});

it('grants a plan by hand from the venues table', function () {
    $ends = Carbon::now()->addMonths(3)->startOfMinute();

    Livewire::test(ListEstablishments::class)
        ->callTableAction('grantPlan', $this->venue, [
            'plan_id' => $this->plan->id,
            'unlimited' => false,
            'ends_at' => $ends->format('Y-m-d H:i:s'),
        ])
        ->assertHasNoTableActionErrors();

    $sub = $this->venue->subscriptions()->sole();
    expect($sub->status)->toBe(Subscription::STATUS_ACTIVE)
        ->and($sub->plan_id)->toBe($this->plan->id)
        ->and($sub->user_id)->toBe($this->owner->id)
        ->and($sub->request_id)->toBeNull()
        ->and($sub->ends_at->equalTo($ends))->toBeTrue()
        ->and($this->venue->fresh()->accessSource())->toBe('subscription');
});

it('replaces the active grant and can be open-ended', function () {
    $old = $this->venue->subscriptions()->forceCreate([
        'user_id' => $this->owner->id,
        'plan_id' => $this->plan->id,
        'status' => Subscription::STATUS_ACTIVE,
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
    ]);

    Livewire::test(EditEstablishment::class, ['record' => $this->venue->getRouteKey()])
        ->callAction('grantPlan', ['plan_id' => $this->plan->id, 'unlimited' => true])
        ->assertHasNoActionErrors();

    expect($old->fresh()->status)->toBe(Subscription::STATUS_CANCELLED);
    $venue = $this->venue->fresh();
    expect($venue->accessSource())->toBe('subscription')
        ->and($venue->accessEndsAt())->toBeNull();
});

it('revokes the plan and the menu falls back to its trial', function () {
    $this->venue->forceFill(['trial_ends_at' => now()->addDays(3)])->save();
    $this->venue->subscriptions()->forceCreate([
        'user_id' => $this->owner->id,
        'plan_id' => $this->plan->id,
        'status' => Subscription::STATUS_ACTIVE,
        'starts_at' => now(),
        'ends_at' => now()->addYear(),
    ]);

    Livewire::test(ListEstablishments::class)
        ->assertTableActionVisible('revokePlan', $this->venue)
        ->callTableAction('revokePlan', $this->venue)
        ->assertHasNoTableActionErrors();

    expect($this->venue->fresh()->accessSource())->toBe('trial');
});

it('hides «revoke» when the menu has no paid plan', function () {
    Livewire::test(ListEstablishments::class)
        ->assertTableActionHidden('revokePlan', $this->venue)
        ->assertTableActionVisible('grantPlan', $this->venue);
});
