<?php

namespace App\Models;

use App\Models\Scopes\UserScope;
use App\Support\AmountInWords;
use App\Traits\BelongsToUser;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Receipt extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = [
        'user_id',
        'transaction_id',
        'client_id',
        'code',
        'year',
        'number',
        'status',
        'issued_at',
        'amount_cents',
        'payment_method',
        'description',
        'payer_name',
        'payer_document',
        'issuer_snapshot',
        'canceled_at',
        'cancel_reason',
    ];

    protected $appends = [
        'formatted_number',
        'formatted_amount',
        'amount_in_words',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'number' => 'integer',
            'amount_cents' => 'integer',
            'issued_at' => 'datetime',
            'canceled_at' => 'datetime',
            'issuer_snapshot' => 'array',
        ];
    }

    protected function formattedNumber(): Attribute
    {
        return Attribute::make(
            get: fn () => sprintf('%04d/%04d', $this->number, $this->year)
        );
    }

    protected function formattedAmount(): Attribute
    {
        return Attribute::make(
            get: fn () => 'R$ '.number_format($this->amount_cents / 100, 2, ',', '.')
        );
    }

    protected function amountInWords(): Attribute
    {
        return Attribute::make(
            get: fn () => AmountInWords::format($this->amount_cents)
        );
    }

    public function isCanceled(): bool
    {
        return $this->status === 'canceled';
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class)->withTrashed();
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function resolveAppointment(): ?Appointment
    {
        $transaction = $this->relationLoaded('transaction')
            ? $this->transaction
            : $this->transaction()
                ->withoutGlobalScope(UserScope::class)
                ->withTrashed()
                ->first();

        if (! $transaction || ! $transaction->appointment_id) {
            return null;
        }

        return $transaction->relationLoaded('appointment')
            ? $transaction->appointment
            : $transaction->appointment()
                ->withoutGlobalScope(UserScope::class)
                ->withTrashed()
                ->first();
    }

    /**
     * @return array{service_description: string, service_at: string|null, technical_notes: string|null}|null
     */
    public function appointmentSummary(): ?array
    {
        $appointment = $this->resolveAppointment();

        if (! $appointment) {
            return null;
        }

        return [
            'service_description' => $appointment->service_description,
            'service_at' => $appointment->service_at?->toIso8601String(),
            'technical_notes' => $appointment->technical_notes,
        ];
    }
}
