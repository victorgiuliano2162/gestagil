<?php

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

test('transaction policy allows any user to viewAny and create', function () {
    $user = User::factory()->create();

    expect(Gate::forUser($user)->allows('viewAny', Transaction::class))->toBeTrue()
        ->and(Gate::forUser($user)->allows('create', Transaction::class))->toBeTrue();
});

test('transaction policy allows owner and denies other users for view, update and delete', function (string $ability) {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $transaction = Transaction::factory()->create([
        'user_id' => $owner->id,
        'category_id' => null,
    ]);

    expect(Gate::forUser($owner)->allows($ability, $transaction))->toBeTrue()
        ->and(Gate::forUser($otherUser)->denies($ability, $transaction))->toBeTrue();
})->with(['view', 'update', 'delete']);
