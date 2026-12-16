<?php

use App\Models\Client;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('guest cannot access client endpoints', function () {
    $client = Client::factory()->create();

    $this->get(route('clients.index'))->assertRedirect(route('login'));
    $this->get(route('clients.create'))->assertRedirect(route('login'));
    $this->post(route('clients.store'), ['name' => 'Teste'])->assertRedirect(route('login'));
    $this->postJson(route('clients.quick-store'), ['name' => 'Teste'])->assertUnauthorized();
    $this->get(route('clients.show', $client))->assertRedirect(route('login'));
    $this->get(route('clients.edit', $client))->assertRedirect(route('login'));
    $this->put(route('clients.update', $client), ['name' => 'Teste'])->assertRedirect(route('login'));
    $this->delete(route('clients.destroy', $client))->assertRedirect(route('login'));
});

test('authenticated user can view client create and edit pages', function () {
    $user = User::factory()->create();
    $client = Client::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)
        ->get(route('clients.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Clients/Create'));

    $this->actingAs($user)
        ->get(route('clients.edit', $client))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Clients/Edit')
            ->where('client.id', $client->id)
        );
});

test('client store normalizes search_name and phone_e164 and preserves international prefix', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('clients.store'), [
        'name' => 'João Ávila',
        'phone_e164' => '(81) 99999-8888',
        'document_type' => 'cpf',
        'document_number' => '123.456.789-01',
        'email' => 'joao@exemplo.com',
        'notes' => 'Cliente preferencial',
    ]);

    $client = Client::where('user_id', $user->id)->where('name', 'João Ávila')->first();

    expect($client)->not->toBeNull()
        ->and($client->search_name)->toBe('joao avila')
        ->and($client->phone_e164)->toBe('81999998888')
        ->and($client->uuid)->not->toBeEmpty();

    $response->assertRedirect(route('clients.show', $client))
        ->assertSessionHas('success');

    $this->actingAs($user)->post(route('clients.store'), [
        'name' => 'Maria Internacional',
        'phone_e164' => '+55 (81) 98888-7777',
    ])->assertRedirect();

    $intlClient = Client::where('user_id', $user->id)->where('name', 'Maria Internacional')->first();
    expect($intlClient->phone_e164)->toBe('+5581988887777');
});

test('client store rejects invalid fields with clear validation messages', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('clients.store'), [
        'name' => '',
        'phone_e164' => '123',
        'document_number' => '12345',
        'email' => 'invalido',
    ])->assertSessionHasErrors([
        'name' => 'O nome do cliente é obrigatório.',
        'phone_e164' => 'Informe um celular/telefone válido com DDD (ex: (81) 99999-8888).',
        'document_number' => 'Informe um CPF (000.000.000-00) ou CNPJ (00.000.000/0000-00) válido.',
        'email' => 'Informe um e-mail válido.',
    ]);

    expect(Client::where('user_id', $user->id)->count())->toBe(0);
});

test('client index filters by search_name, document_number and phone_e164', function () {
    $user = User::factory()->create();

    Client::create([
        'user_id' => $user->id,
        'name' => 'João Ávila',
        'phone_e164' => '81999990001',
        'document_number' => '11122233344',
    ]);

    Client::create([
        'user_id' => $user->id,
        'name' => 'Carla Mendes',
        'phone_e164' => '81988887777',
        'document_number' => '99988877766',
    ]);

    $this->actingAs($user)
        ->get(route('clients.index', ['search' => 'Avila']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('clients.data', 1)
            ->where('clients.data.0.name', 'João Ávila')
        );

    $this->actingAs($user)
        ->get(route('clients.index', ['search' => '99988877766']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('clients.data', 1)
            ->where('clients.data.0.name', 'Carla Mendes')
        );

    $this->actingAs($user)
        ->get(route('clients.index', ['search' => '988887777']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('clients.data', 1)
            ->where('clients.data.0.name', 'Carla Mendes')
        );
});

test('authenticated user can update and soft delete a client', function () {
    $user = User::factory()->create();
    $client = Client::factory()->create([
        'user_id' => $user->id,
        'name' => 'Nome Antigo',
    ]);

    $this->actingAs($user)
        ->put(route('clients.update', $client), [
            'name' => 'Nome Atualizado',
            'phone_e164' => '81977776666',
        ])
        ->assertRedirect(route('clients.show', $client))
        ->assertSessionHas('success');

    $client->refresh();
    expect($client->name)->toBe('Nome Atualizado')
        ->and($client->search_name)->toBe('nome atualizado')
        ->and($client->phone_e164)->toBe('81977776666');

    $this->actingAs($user)
        ->delete(route('clients.destroy', $client))
        ->assertRedirect(route('clients.index'))
        ->assertSessionHas('success');

    $this->assertSoftDeleted('clients', ['id' => $client->id]);

    $this->actingAs($user)
        ->get(route('clients.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('clients.data', 0));
});

test('quick client store rejects missing name with 422', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('clients.quick-store'), ['name' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);
});
