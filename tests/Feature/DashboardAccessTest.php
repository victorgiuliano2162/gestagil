<?php

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Models\BusinessProfile;
use App\Models\Client;
use App\Models\Transaction;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('guest is redirected to login when accessing dashboard', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

test('dashboard metrics only aggregate current month active records for authenticated user', function () {
    $this->travelTo('2026-06-15 12:00:00');

    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $client = Client::factory()->create(['user_id' => $user->id]);

    // Current month income & expense
    Transaction::create([
        'user_id' => $user->id,
        'type' => 'income',
        'amount_cents' => 40000,
        'occurred_on' => '2026-06-10',
        'description' => 'Receita junho',
        'payment_method' => PaymentMethod::Pix,
    ]);

    Transaction::create([
        'user_id' => $user->id,
        'type' => 'expense',
        'amount_cents' => 12000,
        'occurred_on' => '2026-06-12',
        'description' => 'Despesa junho',
        'payment_method' => PaymentMethod::Cash,
    ]);

    // Soft-deleted transaction (must be ignored)
    $deleted = Transaction::create([
        'user_id' => $user->id,
        'type' => 'income',
        'amount_cents' => 99999,
        'occurred_on' => '2026-06-14',
        'description' => 'Excluída',
        'payment_method' => PaymentMethod::Pix,
    ]);
    $deleted->delete();

    // Previous month transaction (must be ignored in monthly metrics)
    Transaction::create([
        'user_id' => $user->id,
        'type' => 'income',
        'amount_cents' => 50000,
        'occurred_on' => '2026-05-20',
        'description' => 'Maio',
        'payment_method' => PaymentMethod::Pix,
    ]);

    // Other user's transaction (must be ignored)
    Transaction::create([
        'user_id' => $otherUser->id,
        'type' => 'income',
        'amount_cents' => 88888,
        'occurred_on' => '2026-06-15',
        'description' => 'Outro usuário',
        'payment_method' => PaymentMethod::Pix,
    ]);

    Appointment::factory()->inProgress()->create([
        'user_id' => $user->id,
        'client_id' => $client->id,
    ]);
    Appointment::factory()->completed()->create([
        'user_id' => $user->id,
        'client_id' => $client->id,
    ]);
    Appointment::factory()->canceled()->create([
        'user_id' => $user->id,
        'client_id' => $client->id,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('metrics.store_name', 'Minha Loja')
            ->where('metrics.month_income_cents', 40000)
            ->where('metrics.month_expense_cents', 12000)
            ->where('metrics.month_balance_cents', 28000)
            ->where('metrics.in_progress_appointments', 1)
            ->where('checklist.store_profile_completed', false)
            ->where('checklist.first_client_added', true)
            ->where('checklist.first_transaction_recorded', true)
        );
});

test('dashboard falls back to display_name when store_name is empty', function () {
    $user = User::factory()->create();

    BusinessProfile::create([
        'user_id' => $user->id,
        'display_name' => 'Carlos Eletricista MEI',
        'store_name' => null,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('metrics.store_name', 'Carlos Eletricista MEI')
            ->where('checklist.store_profile_completed', false)
        );
});
