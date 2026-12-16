<?php

use App\Enums\AppointmentStatus;

test('appointment status enum exposes expected labels and colors', function (AppointmentStatus $status, string $label, string $color) {
    expect($status->label())->toBe($label)
        ->and($status->color())->toBe($color);
})->with([
    'in_progress' => [AppointmentStatus::InProgress, 'Em Andamento', 'amber'],
    'completed' => [AppointmentStatus::Completed, 'Concluído', 'emerald'],
    'canceled' => [AppointmentStatus::Canceled, 'Cancelado', 'rose'],
]);

test('appointment status enforces RN-04 state transition matrix', function (AppointmentStatus $from, AppointmentStatus $to, bool $allowed) {
    expect($from->canTransitionTo($to))->toBe($allowed);
})->with([
    'in_progress -> in_progress' => [AppointmentStatus::InProgress, AppointmentStatus::InProgress, true],
    'in_progress -> completed' => [AppointmentStatus::InProgress, AppointmentStatus::Completed, true],
    'in_progress -> canceled' => [AppointmentStatus::InProgress, AppointmentStatus::Canceled, true],
    'completed -> in_progress' => [AppointmentStatus::Completed, AppointmentStatus::InProgress, false],
    'completed -> completed' => [AppointmentStatus::Completed, AppointmentStatus::Completed, true],
    'completed -> canceled' => [AppointmentStatus::Completed, AppointmentStatus::Canceled, false],
    'canceled -> in_progress' => [AppointmentStatus::Canceled, AppointmentStatus::InProgress, false],
    'canceled -> completed' => [AppointmentStatus::Canceled, AppointmentStatus::Completed, false],
    'canceled -> canceled' => [AppointmentStatus::Canceled, AppointmentStatus::Canceled, true],
]);
