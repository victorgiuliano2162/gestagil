<?php

use App\Enums\PaymentMethod;
use App\Models\Receipt;
use App\Models\Transaction;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('guest cannot access private receipt endpoints', function () {
    $receipt = Receipt::factory()->create();

    $this->get(route('receipts.index'))->assertRedirect(route('login'));
    $this->get(route('receipts.create'))->assertRedirect(route('login'));
    $this->post(route('receipts.store'), [])->assertRedirect(route('login'));
    $this->get(route('receipts.show', $receipt))->assertRedirect(route('login'));
    $this->get(route('receipts.pdf', $receipt))->assertRedirect(route('login'));
    $this->post(route('receipts.cancel', $receipt), [])->assertRedirect(route('login'));
    $this->post(route('receipts.email', $receipt), [])->assertRedirect(route('login'));
});

test('receipts index filters by status and search query', function () {
    $user = User::factory()->withBusinessProfile()->create();

    $tx1 = Transaction::factory()->income()->create([
        'user_id' => $user->id,
        'category_id' => null,
    ]);
    $tx2 = Transaction::factory()->income()->create([
        'user_id' => $user->id,
        'category_id' => null,
    ]);

    Receipt::factory()->create([
        'user_id' => $user->id,
        'transaction_id' => $tx1->id,
        'number' => 1,
        'status' => 'issued',
        'payer_name' => 'Fernanda Lima',
        'description' => 'Revisão elétrica',
    ]);

    Receipt::factory()->canceled()->create([
        'user_id' => $user->id,
        'transaction_id' => $tx2->id,
        'number' => 2,
        'payer_name' => 'Marcos Paulo',
        'description' => 'Troca de vela',
    ]);

    $this->actingAs($user)
        ->get(route('receipts.index', ['status' => 'canceled']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Receipts/Index')
            ->has('receipts.data', 1)
            ->where('receipts.data.0.payer_name', 'Marcos Paulo')
        );

    $this->actingAs($user)
        ->get(route('receipts.index', ['q' => 'Fernanda']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('receipts.data', 1)
            ->where('receipts.data.0.payer_name', 'Fernanda Lima')
        );
});

test('receipt create blocks expense transactions and redirects when active receipt already exists', function () {
    $user = User::factory()->withBusinessProfile()->create();

    $expense = Transaction::factory()->expense()->create([
        'user_id' => $user->id,
        'category_id' => null,
    ]);

    $this->actingAs($user)
        ->get(route('receipts.create', ['transaction_id' => $expense->id]))
        ->assertRedirect(route('transactions.index'))
        ->assertSessionHas('error');

    $income = Transaction::factory()->income()->create([
        'user_id' => $user->id,
        'category_id' => null,
    ]);

    $existing = Receipt::factory()->create([
        'user_id' => $user->id,
        'transaction_id' => $income->id,
        'status' => 'issued',
    ]);

    $this->actingAs($user)
        ->get(route('receipts.create', ['transaction_id' => $income->id]))
        ->assertRedirect(route('receipts.show', $existing->id))
        ->assertSessionHas('info');
});

test('receipt store validates required fields, document regex and soft-deleted transactions', function () {
    $user = User::factory()->withBusinessProfile()->create();

    $this->actingAs($user)->post(route('receipts.store'), [])
        ->assertSessionHasErrors([
            'transaction_id' => 'O lançamento de receita é obrigatório.',
            'payer_name' => 'O nome do cliente/pagador é obrigatório.',
            'description' => 'A descrição do serviço/venda é obrigatória.',
            'payment_method' => 'A forma de pagamento é obrigatória.',
        ]);

    $deletedTx = Transaction::factory()->income()->create([
        'user_id' => $user->id,
        'category_id' => null,
    ]);
    $deletedTx->delete();

    $this->actingAs($user)->post(route('receipts.store'), [
        'transaction_id' => $deletedTx->id,
        'payer_name' => 'Cliente Teste',
        'payer_document' => '123',
        'description' => 'Serviço',
        'payment_method' => 'pix',
    ])->assertSessionHasErrors([
        'transaction_id',
        'payer_document' => 'Informe um CPF (000.000.000-00) ou CNPJ (00.000.000/0000-00) válido.',
    ]);
});

test('new receipt can be issued with next sequential number after previous receipt is canceled', function () {
    $this->travelTo('2026-06-15 12:00:00');

    $user = User::factory()->withBusinessProfile()->create();
    $tx = Transaction::create([
        'user_id' => $user->id,
        'type' => 'income',
        'amount_cents' => 18000,
        'occurred_on' => '2026-06-15',
        'description' => 'Serviço reemitido',
        'payment_method' => PaymentMethod::Pix,
    ]);

    Receipt::factory()->canceled()->create([
        'user_id' => $user->id,
        'transaction_id' => $tx->id,
        'year' => 2026,
        'number' => 1,
    ]);

    $this->actingAs($user)->post(route('receipts.store'), [
        'transaction_id' => $tx->id,
        'payer_name' => 'Cliente Reemissão',
        'description' => 'Serviço reemitido corrigido',
        'payment_method' => 'pix',
    ])->assertRedirect();

    $newReceipt = Receipt::where('transaction_id', $tx->id)
        ->where('status', 'issued')
        ->first();

    expect($newReceipt)->not->toBeNull()
        ->and($newReceipt->year)->toBe(2026)
        ->and($newReceipt->number)->toBe(2)
        ->and($newReceipt->formatted_number)->toBe('0002/2026');
});

test('receipt cancel validates reason and prevents double cancellation', function () {
    $user = User::factory()->withBusinessProfile()->create();
    $tx = Transaction::factory()->income()->create([
        'user_id' => $user->id,
        'category_id' => null,
    ]);

    $receipt = Receipt::factory()->create([
        'user_id' => $user->id,
        'transaction_id' => $tx->id,
        'status' => 'issued',
    ]);

    $this->actingAs($user)
        ->post(route('receipts.cancel', $receipt), ['cancel_reason' => ''])
        ->assertSessionHasErrors([
            'cancel_reason' => 'Informe o motivo do cancelamento do recibo.',
        ]);

    $receipt->update([
        'status' => 'canceled',
        'canceled_at' => now(),
        'cancel_reason' => 'Motivo anterior',
    ]);

    $this->actingAs($user)
        ->post(route('receipts.cancel', $receipt), ['cancel_reason' => 'Segundo cancelamento'])
        ->assertSessionHas('error');

    expect($receipt->fresh()->cancel_reason)->toBe('Motivo anterior');
});

test('receipt email validates recipient address', function () {
    $user = User::factory()->withBusinessProfile()->create();
    $tx = Transaction::factory()->income()->create([
        'user_id' => $user->id,
        'category_id' => null,
    ]);
    $receipt = Receipt::factory()->create([
        'user_id' => $user->id,
        'transaction_id' => $tx->id,
    ]);

    $this->actingAs($user)
        ->post(route('receipts.email', $receipt), ['email' => ''])
        ->assertSessionHasErrors([
            'email' => 'Informe o endereço de e-mail do destinatário.',
        ]);

    $this->actingAs($user)
        ->post(route('receipts.email', $receipt), ['email' => 'email-invalido'])
        ->assertSessionHasErrors([
            'email' => 'Informe um endereço de e-mail válido.',
        ]);
});

test('receipt pdf endpoints support attachment disposition and public routes handle missing or canceled receipts', function () {
    $user = User::factory()->withBusinessProfile()->create();
    $tx = Transaction::factory()->income()->create([
        'user_id' => $user->id,
        'category_id' => null,
    ]);
    $receipt = Receipt::factory()->canceled()->create([
        'user_id' => $user->id,
        'transaction_id' => $tx->id,
        'year' => 2026,
        'number' => 7,
    ]);

    $privateAttachment = $this->actingAs($user)
        ->get(route('receipts.pdf', ['receipt' => $receipt->id, 'disposition' => 'attachment']));

    $privateAttachment->assertOk();
    expect($privateAttachment->headers->get('content-disposition'))
        ->toContain('attachment')
        ->toContain('recibo-0007-2026.pdf');

    $publicAttachment = $this->get(route('receipts.public.pdf', [
        'code' => $receipt->code,
        'disposition' => 'attachment',
    ]));

    $publicAttachment->assertOk();
    expect($publicAttachment->headers->get('content-disposition'))
        ->toContain('attachment')
        ->toContain('recibo-0007-2026.pdf');

    $this->get(route('receipts.public.show', $receipt->code))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Public/ReceiptVerification')
            ->where('receipt.status', 'canceled')
            ->where('receipt.cancel_reason', $receipt->cancel_reason)
        );

    $this->get(route('receipts.public.show', 'codigo-inexistente'))->assertNotFound();
    $this->get(route('receipts.public.pdf', 'codigo-inexistente'))->assertNotFound();
});
