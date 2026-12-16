<?php

use App\Models\BusinessProfile;
use App\Models\TransactionCategory;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;

test('registration provisions business profile, default categories and dispatches Registered event', function () {
    Event::fake([Registered::class]);

    $response = $this->post(route('register'), [
        'name' => 'Ana Paula Souza',
        'email' => 'ana.paula@exemplo.com',
        'password' => 'SenhaForte123',
        'password_confirmation' => 'SenhaForte123',
        'terms' => true,
    ]);

    $response->assertRedirect(route('dashboard', absolute: false));
    $this->assertAuthenticated();

    $user = User::where('email', 'ana.paula@exemplo.com')->firstOrFail();

    expect($user->terms_accepted_at)->not->toBeNull()
        ->and($user->businessProfile)->toBeInstanceOf(BusinessProfile::class)
        ->and($user->businessProfile->display_name)->toBe('Ana Paula Souza')
        ->and(TransactionCategory::withoutGlobalScopes()->where('user_id', $user->id)->where('type', 'income')->count())->toBe(3)
        ->and(TransactionCategory::withoutGlobalScopes()->where('user_id', $user->id)->where('type', 'expense')->count())->toBe(6);

    Event::assertDispatched(Registered::class, fn (Registered $event) => $event->user->id === $user->id);
});

test('registration requires accepting terms of use', function () {
    $response = $this->post(route('register'), [
        'name' => 'Sem Termos',
        'email' => 'sem.termos@exemplo.com',
        'password' => 'SenhaForte123',
        'password_confirmation' => 'SenhaForte123',
        'terms' => false,
    ]);

    $response->assertSessionHasErrors([
        'terms' => 'É necessário aceitar os termos de uso para prosseguir.',
    ]);

    $this->assertGuest();
    expect(User::where('email', 'sem.termos@exemplo.com')->count())->toBe(0);
});

test('registration rejects duplicate email and weak passwords', function () {
    User::factory()->create(['email' => 'existente@exemplo.com']);

    $this->post(route('register'), [
        'name' => 'Duplicado',
        'email' => 'existente@exemplo.com',
        'password' => 'apenasletras',
        'password_confirmation' => 'apenasletras',
        'terms' => true,
    ])->assertSessionHasErrors(['email', 'password']);

    $this->assertGuest();
});
