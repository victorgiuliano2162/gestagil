<?php

use App\Models\TransactionCategory;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

test('transaction category policy allows any user to viewAny and create', function () {
    $user = User::factory()->create();

    expect(Gate::forUser($user)->allows('viewAny', TransactionCategory::class))->toBeTrue()
        ->and(Gate::forUser($user)->allows('create', TransactionCategory::class))->toBeTrue();
});

test('transaction category policy allows owner and denies other users for view, update and delete', function (string $ability) {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $category = TransactionCategory::factory()->create(['user_id' => $owner->id]);

    expect(Gate::forUser($owner)->allows($ability, $category))->toBeTrue()
        ->and(Gate::forUser($otherUser)->denies($ability, $category))->toBeTrue();
})->with(['view', 'update', 'delete']);
