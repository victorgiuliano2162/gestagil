<?php

use App\Models\Receipt;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

test('receipt policy allows any user to viewAny and create', function () {
    $user = User::factory()->create();

    expect(Gate::forUser($user)->allows('viewAny', Receipt::class))->toBeTrue()
        ->and(Gate::forUser($user)->allows('create', Receipt::class))->toBeTrue();
});

test('receipt policy allows owner and denies other users for view, update and delete', function (string $ability) {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $transaction = Transaction::factory()->income()->create([
        'user_id' => $owner->id,
        'category_id' => null,
    ]);
    $receipt = Receipt::factory()->create([
        'user_id' => $owner->id,
        'transaction_id' => $transaction->id,
    ]);

    expect(Gate::forUser($owner)->allows($ability, $receipt))->toBeTrue()
        ->and(Gate::forUser($otherUser)->denies($ability, $receipt))->toBeTrue();
})->with(['view', 'update', 'delete']);
