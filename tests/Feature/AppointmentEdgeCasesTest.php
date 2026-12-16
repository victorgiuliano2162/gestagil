<?php

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('guest cannot access appointment routes', function () {
    $appointment = Appointment::factory()->create();

    $this->get(route('appointments.index'))->assertRedirect(route('login'));
    $this->get(route('appointments.create'))->assertRedirect(route('login'));
    $this->post(route('appointments.store'), [])->assertRedirect(route('login'));
    $this->get(route('appointments.show', $appointment))->assertRedirect(route('login'));
    $this->get(route('appointments.edit', $appointment))->assertRedirect(route('login'));
    $this->put(route('appointments.update', $appointment), [])->assertRedirect(route('login'));
    $this->patch(route('appointments.status', $appointment), [])->assertRedirect(route('login'));
    $this->delete(route('appointments.destroy', $appointment))->assertRedirect(route('login'));
});

test('appointment index filters by status and search term across service and client name', function () {
    $user = User::factory()->create();
    $clientAna = Client::factory()->create(['user_id' => $user->id, 'name' => 'Ana Beatriz']);
    $clientBruno = Client::factory()->create(['user_id' => $user->id, 'name' => 'Bruno Costa']);

    Appointment::factory()->inProgress()->create([
        'user_id' => $user->id,
        'client_id' => $clientAna->id,
        'service_description' => 'Limpeza de ar condicionado',
    ]);

    Appointment::factory()->completed()->create([
        'user_id' => $user->id,
        'client_id' => $clientBruno->id,
        'service_description' => 'Troca de compressor',
    ]);

    $this->actingAs($user)
        ->get(route('appointments.index', ['status' => 'completed']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('appointments.data', 1)
            ->where('appointments.data.0.service_description', 'Troca de compressor')
        );

    $this->actingAs($user)
        ->get(route('appointments.index', ['search' => 'Ana Beatriz']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('appointments.data', 1)
            ->where('appointments.data.0.service_description', 'Limpeza de ar condicionado')
        );

    $this->actingAs($user)
        ->get(route('appointments.index', ['search' => 'compressor']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('appointments.data', 1)
            ->where('appointments.data.0.client.name', 'Bruno Costa')
        );
});

test('appointment create and edit pages render expected inertia props', function () {
    $user = User::factory()->withDefaultCategories()->create();
    $client = Client::factory()->create(['user_id' => $user->id]);
    $appointment = Appointment::factory()->inProgress()->create([
        'user_id' => $user->id,
        'client_id' => $client->id,
        'expected_amount_cents' => 15050,
    ]);

    $this->actingAs($user)
        ->get(route('appointments.create', ['client_id' => $client->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Appointments/Create')
            ->where('selectedClientId', $client->id)
            ->has('incomeCategories', 3)
            ->has('paymentMethods', 4)
        );

    $this->actingAs($user)
        ->get(route('appointments.edit', $appointment))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Appointments/Edit')
            ->where('appointment.id', $appointment->id)
            ->where('appointment.expected_amount', 150.5)
        );
});

test('appointment update converts formatted expected_amount and clears it when omitted', function () {
    $user = User::factory()->create();
    $client = Client::factory()->create(['user_id' => $user->id]);
    $appointment = Appointment::factory()->inProgress()->create([
        'user_id' => $user->id,
        'client_id' => $client->id,
        'expected_amount_cents' => 10000,
    ]);

    $this->actingAs($user)
        ->put(route('appointments.update', $appointment), [
            'client_id' => $client->id,
            'service_description' => 'Revisão completa',
            'service_at' => '2026-06-15 14:00:00',
            'expected_amount' => '1.250,50',
            'technical_notes' => 'Peças originais',
        ])
        ->assertRedirect(route('appointments.show', $appointment));

    $appointment->refresh();
    expect($appointment->service_description)->toBe('Revisão completa')
        ->and($appointment->expected_amount_cents)->toBe(125050)
        ->and($appointment->technical_notes)->toBe('Peças originais');

    $this->actingAs($user)
        ->put(route('appointments.update', $appointment), [
            'client_id' => $client->id,
            'service_description' => 'Orçamento a definir',
            'service_at' => '2026-06-15 14:00:00',
        ])
        ->assertRedirect(route('appointments.show', $appointment));

    expect($appointment->refresh()->expected_amount_cents)->toBeNull();
});

test('appointment status handles cancellation with reason, rejects invalid status and locks canceled state', function () {
    $user = User::factory()->create();
    $client = Client::factory()->create(['user_id' => $user->id]);
    $appointment = Appointment::factory()->inProgress()->create([
        'user_id' => $user->id,
        'client_id' => $client->id,
    ]);

    $this->actingAs($user)
        ->patch(route('appointments.status', $appointment), ['status' => 'desconhecido'])
        ->assertSessionHasErrors(['status' => 'Status inválido.']);

    $this->actingAs($user)
        ->patch(route('appointments.status', $appointment), [
            'status' => 'canceled',
            'cancel_reason' => 'Cliente desistiu do serviço',
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $appointment->refresh();
    expect($appointment->status)->toBe(AppointmentStatus::Canceled)
        ->and($appointment->canceled_at)->not->toBeNull()
        ->and($appointment->cancel_reason)->toBe('Cliente desistiu do serviço');

    $this->actingAs($user)
        ->patch(route('appointments.status', $appointment), ['status' => 'completed'])
        ->assertSessionHasErrors(['status']);

    expect($appointment->refresh()->status)->toBe(AppointmentStatus::Canceled);
});

test('appointment store validates completed_and_paid rules, category ownership and soft-deleted clients', function () {
    $user = User::factory()->withDefaultCategories()->create();
    $otherUser = User::factory()->withDefaultCategories()->create();
    $expenseCategory = $user->categories()->where('type', 'expense')->first();
    $otherIncomeCategory = $otherUser->categories()->where('type', 'income')->first();

    $deletedClient = Client::factory()->create(['user_id' => $user->id]);
    $deletedClient->delete();

    $activeClient = Client::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->post(route('appointments.store'), [
        'client_id' => $deletedClient->id,
        'service_description' => 'Serviço com cliente excluído',
        'service_at' => '2026-06-15 10:00:00',
        'is_completed_and_paid' => true,
        'expected_amount' => '0',
        'category_id' => $expenseCategory->id,
    ])->assertSessionHasErrors([
        'client_id' => 'O cliente selecionado não foi encontrado.',
        'expected_amount' => 'O valor recebido deve ser maior que zero.',
        'payment_method' => 'Selecione a forma de pagamento.',
        'category_id',
    ]);

    $this->actingAs($user)->post(route('appointments.store'), [
        'client_id' => $activeClient->id,
        'service_description' => 'Categoria de outro usuário',
        'service_at' => '2026-06-15 10:00:00',
        'category_id' => $otherIncomeCategory->id,
    ])->assertSessionHasErrors(['category_id']);

    expect(Appointment::where('user_id', $user->id)->count())->toBe(0);
});
