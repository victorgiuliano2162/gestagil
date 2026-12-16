<?php

use App\Enums\PaymentMethod;
use App\Mail\ReceiptMail;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\Receipt;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Mail\Mailables\Attachment;

test('receipt mailable builds subject, html body with appointment summary, and pdf attachment', function () {
    $this->travelTo('2026-06-15 14:30:00');

    $user = User::factory()->create();
    $client = Client::factory()->create(['user_id' => $user->id, 'name' => 'Lucas Mendes']);
    $appointment = Appointment::factory()->completed()->create([
        'user_id' => $user->id,
        'client_id' => $client->id,
        'service_description' => 'Instalação de inversor solar',
        'service_at' => now(),
        'technical_notes' => 'Testado em carga máxima por 30 minutos.',
    ]);

    $transaction = Transaction::create([
        'user_id' => $user->id,
        'client_id' => $client->id,
        'appointment_id' => $appointment->id,
        'type' => 'income',
        'amount_cents' => 75000,
        'occurred_on' => '2026-06-15',
        'description' => 'Instalação de inversor',
        'payment_method' => PaymentMethod::Pix,
    ]);

    $receipt = Receipt::factory()->create([
        'user_id' => $user->id,
        'transaction_id' => $transaction->id,
        'client_id' => $client->id,
        'year' => 2026,
        'number' => 12,
        'issued_at' => now(),
        'amount_cents' => 75000,
        'payment_method' => 'pix',
        'description' => 'Instalação de inversor solar',
        'payer_name' => 'Lucas Mendes',
        'issuer_snapshot' => [
            'store_name' => 'Oficina Alfa',
            'display_name' => 'Alfa Serviços',
        ],
    ]);

    $mailable = new ReceiptMail($receipt, '%PDF-1.4 fake binary');
    $envelope = $mailable->envelope();
    $html = $mailable->render();
    $attachments = $mailable->attachments();

    expect($envelope->subject)->toBe('Comprovante de Pagamento - Recibo Nº 0012/2026 (Oficina Alfa)')
        ->and($html)->toContain('Lucas Mendes')
        ->toContain('R$ 750,00')
        ->toContain('setecentos e cinquenta reais')
        ->toContain('Resumo do Atendimento')
        ->toContain('Instalação de inversor solar')
        ->toContain('Testado em carga máxima por 30 minutos.')
        ->toContain("/r/{$receipt->code}")
        ->and($attachments)->toHaveCount(1)
        ->and($attachments[0])->toBeInstanceOf(Attachment::class);
});
