<?php

use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\Receipt;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('guest cannot access transaction or category endpoints', function () {
    $transaction = Transaction::factory()->create(['category_id' => null]);
    $category = TransactionCategory::factory()->create();

    $this->get(route('transactions.index'))->assertRedirect(route('login'));
    $this->get(route('transactions.create'))->assertRedirect(route('login'));
    $this->post(route('transactions.store'), [])->assertRedirect(route('login'));
    $this->get(route('transactions.edit', $transaction))->assertRedirect(route('login'));
    $this->put(route('transactions.update', $transaction), [])->assertRedirect(route('login'));
    $this->delete(route('transactions.destroy', $transaction))->assertRedirect(route('login'));

    $this->get(route('categories.index'))->assertRedirect(route('login'));
    $this->post(route('categories.store'), [])->assertRedirect(route('login'));
    $this->put(route('categories.update', $category), [])->assertRedirect(route('login'));
    $this->delete(route('categories.destroy', $category))->assertRedirect(route('login'));
});

test('transaction create prefills appointment client, description and expected amount', function () {
    $user = User::factory()->withDefaultCategories()->create();
    $client = Client::factory()->create(['user_id' => $user->id]);
    $appointment = Appointment::factory()->completed()->create([
        'user_id' => $user->id,
        'client_id' => $client->id,
        'service_description' => 'Revisão de motor',
        'expected_amount_cents' => 32050,
    ]);

    $this->actingAs($user)
        ->get(route('transactions.create', ['appointment_id' => $appointment->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Transactions/Create')
            ->where('defaultData.appointment_id', $appointment->id)
            ->where('defaultData.client_id', $client->id)
            ->where('defaultData.description', 'Recebimento: Revisão de motor')
            ->where('defaultData.amount', '320.50')
        );
});

test('transaction store parses Brazilian thousand separators and validates required fields and soft-deleted relations', function () {
    $this->travelTo('2026-06-15 12:00:00');

    $user = User::factory()->withDefaultCategories()->create();

    $this->actingAs($user)->post(route('transactions.store'), [])
        ->assertSessionHasErrors([
            'type' => 'Informe o tipo do lançamento (receita ou despesa).',
            'amount' => 'O valor do lançamento é obrigatório.',
            'occurred_on' => 'A data do lançamento é obrigatória.',
            'description' => 'Informe uma descrição para o lançamento.',
            'payment_method',
        ]);

    $deletedClient = Client::factory()->create(['user_id' => $user->id]);
    $deletedAppointment = Appointment::factory()->create([
        'user_id' => $user->id,
        'client_id' => $deletedClient->id,
    ]);
    $deletedAppointment->delete();
    $deletedClient->delete();

    $this->actingAs($user)->post(route('transactions.store'), [
        'type' => 'income',
        'amount' => '0',
        'occurred_on' => '2026-06-15',
        'description' => 'Valor zerado',
        'payment_method' => 'pix',
        'client_id' => $deletedClient->id,
        'appointment_id' => $deletedAppointment->id,
    ])->assertSessionHasErrors([
        'amount' => 'O valor deve ser maior que zero.',
        'client_id',
        'appointment_id',
    ]);

    $this->actingAs($user)->post(route('transactions.store'), [
        'type' => 'income',
        'amount' => '1.250,75',
        'occurred_on' => '2026-06-15',
        'description' => 'Serviço com milhar',
        'payment_method' => 'pix',
    ])->assertRedirect(route('transactions.index'));

    $this->assertDatabaseHas('transactions', [
        'user_id' => $user->id,
        'amount_cents' => 125075,
        'description' => 'Serviço com milhar',
    ]);
});

test('transactions index filters by month and type while reporting monthly summary', function () {
    $this->travelTo('2026-06-15 12:00:00');

    $user = User::factory()->create();

    Transaction::create([
        'user_id' => $user->id,
        'type' => 'income',
        'amount_cents' => 50000,
        'occurred_on' => '2026-05-10',
        'description' => 'Receita de maio',
        'payment_method' => PaymentMethod::Pix,
    ]);

    Transaction::create([
        'user_id' => $user->id,
        'type' => 'expense',
        'amount_cents' => 15000,
        'occurred_on' => '2026-05-18',
        'description' => 'Despesa de maio',
        'payment_method' => PaymentMethod::Cash,
    ]);

    Transaction::create([
        'user_id' => $user->id,
        'type' => 'income',
        'amount_cents' => 90000,
        'occurred_on' => '2026-06-05',
        'description' => 'Receita de junho',
        'payment_method' => PaymentMethod::Pix,
    ]);

    $this->actingAs($user)
        ->get(route('transactions.index', ['month' => '2026-05', 'type' => 'expense']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('transactions.data', 1)
            ->where('transactions.data.0.description', 'Despesa de maio')
            ->where('summary.income_cents', 50000)
            ->where('summary.expense_cents', 15000)
            ->where('summary.net_cents', 35000)
        );
});

test('transaction with active receipt allows updating category and notes but locks financial fields', function () {
    $this->travelTo('2026-06-15 12:00:00');

    $user = User::factory()->withDefaultCategories()->create();
    $categories = $user->categories()->where('type', 'income')->get();
    $cat1 = $categories[0];
    $cat2 = $categories[1];

    $transaction = Transaction::create([
        'user_id' => $user->id,
        'category_id' => $cat1->id,
        'type' => 'income',
        'amount_cents' => 20000,
        'occurred_on' => '2026-06-15',
        'description' => 'Serviço fechado',
        'payment_method' => PaymentMethod::Pix,
        'notes' => 'Nota antiga',
    ]);

    Receipt::factory()->create([
        'user_id' => $user->id,
        'transaction_id' => $transaction->id,
        'amount_cents' => 20000,
        'payment_method' => 'pix',
        'description' => 'Serviço fechado',
    ]);

    // Updating non-locked fields succeeds
    $this->actingAs($user)->put(route('transactions.update', $transaction), [
        'type' => 'income',
        'amount' => '200.00',
        'occurred_on' => '2026-06-15',
        'description' => 'Serviço fechado',
        'payment_method' => 'pix',
        'category_id' => $cat2->id,
        'notes' => 'Nota atualizada com recibo ativo',
    ])->assertRedirect(route('transactions.index'));

    $transaction->refresh();
    expect($transaction->category_id)->toBe($cat2->id)
        ->and($transaction->notes)->toBe('Nota atualizada com recibo ativo');

    // Changing description is rejected while receipt is active
    $this->actingAs($user)->put(route('transactions.update', $transaction), [
        'type' => 'income',
        'amount' => '200.00',
        'occurred_on' => '2026-06-15',
        'description' => 'Descrição alterada',
        'payment_method' => 'pix',
        'category_id' => $cat2->id,
    ])->assertSessionHas('error');

    expect($transaction->refresh()->description)->toBe('Serviço fechado');
});

test('transaction categories enforce slug uniqueness per type and allow same name across different types', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('categories.store'), [])
        ->assertSessionHasErrors([
            'name' => 'Informe o nome da categoria.',
            'type' => 'Informe o tipo da categoria.',
        ]);

    $this->actingAs($user)->post(route('categories.store'), [
        'type' => 'income',
        'name' => 'Serviços Técnicos',
        'color' => '#10B981',
    ])->assertRedirect();

    // Accent/case collision for same type is rejected
    $this->actingAs($user)->post(route('categories.store'), [
        'type' => 'income',
        'name' => 'servicos tecnicos',
    ])->assertSessionHasErrors([
        'name' => 'Já existe uma categoria com esse nome para este tipo.',
    ]);

    // Same name for opposite type is allowed
    $this->actingAs($user)->post(route('categories.store'), [
        'type' => 'expense',
        'name' => 'Serviços Técnicos',
    ])->assertRedirect();

    $incomeCategory = TransactionCategory::where('user_id', $user->id)->where('type', 'income')->firstOrFail();
    $secondIncome = TransactionCategory::create([
        'user_id' => $user->id,
        'type' => 'income',
        'name' => 'Outra Receita',
    ]);

    $this->actingAs($user)->put(route('categories.update', $secondIncome), [
        'name' => 'servicos tecnicos',
    ])->assertSessionHasErrors([
        'name' => 'Já existe uma categoria com esse nome para este tipo.',
    ]);

    expect($incomeCategory->name_key)->toBe('servicos-tecnicos');
});
