<?php

use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\Transaction;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('guest cannot access reports page', function () {
    $this->get(route('reports.index'))->assertRedirect(route('login'));
});

test('unknown report tab falls back to revenue report and groups uncategorized transactions', function () {
    $this->travelTo('2026-06-15 12:00:00');

    $user = User::factory()->create();

    Transaction::create([
        'user_id' => $user->id,
        'category_id' => null,
        'type' => 'income',
        'amount_cents' => 25000,
        'occurred_on' => '2026-06-10',
        'description' => 'Serviço avulso',
        'payment_method' => PaymentMethod::Pix,
    ]);

    // Out of date range (must be excluded)
    Transaction::create([
        'user_id' => $user->id,
        'category_id' => null,
        'type' => 'income',
        'amount_cents' => 90000,
        'occurred_on' => '2026-05-01',
        'description' => 'Mês anterior',
        'payment_method' => PaymentMethod::Pix,
    ]);

    $this->actingAs($user)
        ->get(route('reports.index', [
            'tab' => 'desconhecida',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-30',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Index')
            ->where('report.income_cents', 25000)
            ->where('report.by_category.0.category_name', 'Sem Categoria')
            ->where('report.by_category.0.total_cents', 25000)
        );
});

test('clients report enforces RN-12 recurrent clients threshold of two completed appointments', function () {
    $this->travelTo('2026-06-15 12:00:00');

    $user = User::factory()->create();
    $recurrentClient = Client::factory()->create(['user_id' => $user->id, 'name' => 'Cliente Fiel']);
    $singleClient = Client::factory()->create(['user_id' => $user->id, 'name' => 'Cliente Único']);

    Appointment::factory()->completed()->count(2)->create([
        'user_id' => $user->id,
        'client_id' => $recurrentClient->id,
        'service_at' => '2026-06-10 10:00:00',
    ]);

    // 1 completed + 1 in_progress + 1 canceled must NOT qualify as recurrent (>= 2 completed)
    Appointment::factory()->completed()->create([
        'user_id' => $user->id,
        'client_id' => $singleClient->id,
        'service_at' => '2026-06-11 10:00:00',
    ]);
    Appointment::factory()->inProgress()->create([
        'user_id' => $user->id,
        'client_id' => $singleClient->id,
        'service_at' => '2026-06-12 10:00:00',
    ]);
    Appointment::factory()->canceled()->create([
        'user_id' => $user->id,
        'client_id' => $singleClient->id,
        'service_at' => '2026-06-13 10:00:00',
    ]);

    $this->actingAs($user)
        ->get(route('reports.index', [
            'tab' => 'clientes',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-30',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('activeTab', 'clientes')
            ->has('report.recurrent_clients', 1)
            ->where('report.recurrent_clients.0.name', 'Cliente Fiel')
            ->where('report.recurrent_clients.0.completed_appointments_count', 2)
        );
});
