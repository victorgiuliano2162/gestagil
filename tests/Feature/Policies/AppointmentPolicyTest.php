<?php

use App\Models\Appointment;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

test('appointment policy allows any user to viewAny and create', function () {
    $user = User::factory()->create();

    expect(Gate::forUser($user)->allows('viewAny', Appointment::class))->toBeTrue()
        ->and(Gate::forUser($user)->allows('create', Appointment::class))->toBeTrue();
});

test('appointment policy allows owner and denies other users for view, update and delete', function (string $ability) {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $client = Client::factory()->create(['user_id' => $owner->id]);
    $appointment = Appointment::factory()->create([
        'user_id' => $owner->id,
        'client_id' => $client->id,
    ]);

    expect(Gate::forUser($owner)->allows($ability, $appointment))->toBeTrue()
        ->and(Gate::forUser($otherUser)->denies($ability, $appointment))->toBeTrue();
})->with(['view', 'update', 'delete']);
