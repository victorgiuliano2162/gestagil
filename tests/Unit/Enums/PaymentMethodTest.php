<?php

use App\Enums\PaymentMethod;

test('payment method enum exposes expected portuguese labels', function (PaymentMethod $method, string $label) {
    expect($method->label())->toBe($label);
})->with([
    'pix' => [PaymentMethod::Pix, 'Pix'],
    'cash' => [PaymentMethod::Cash, 'Dinheiro'],
    'card' => [PaymentMethod::Card, 'Cartão'],
    'other' => [PaymentMethod::Other, 'Outro'],
]);
