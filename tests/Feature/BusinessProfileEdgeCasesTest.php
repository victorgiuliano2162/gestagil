<?php

use App\Models\BusinessProfile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

test('guest cannot access business profile routes', function () {
    $this->get(route('business-profile.edit'))->assertRedirect(route('login'));
    $this->post(route('business-profile.update'), ['display_name' => 'Loja'])->assertRedirect(route('login'));
    $this->get(route('business-profile.logo'))->assertRedirect(route('login'));
});

test('business profile logo endpoint returns 404 when logo is absent or missing on disk', function () {
    Storage::fake('local');
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('business-profile.logo'))->assertNotFound();

    BusinessProfile::create([
        'user_id' => $user->id,
        'display_name' => 'Loja Sem Arquivo',
        'logo_path' => 'private/logos/missing.png',
    ]);

    $this->actingAs($user)->get(route('business-profile.logo'))->assertNotFound();
});

test('uploading a new logo deletes the previous logo file from local disk', function () {
    Storage::fake('local');
    $user = User::factory()->create();

    $firstLogo = UploadedFile::fake()->image('logo1.png', 100, 100);
    $this->actingAs($user)->post(route('business-profile.update'), [
        'display_name' => 'Loja Alpha',
        'logo' => $firstLogo,
    ])->assertSessionHas('status', 'profile-updated');

    $firstPath = $user->businessProfile()->first()->logo_path;
    Storage::disk('local')->assertExists($firstPath);

    $secondLogo = UploadedFile::fake()->image('logo2.png', 100, 100);
    $this->actingAs($user)->post(route('business-profile.update'), [
        'display_name' => 'Loja Alpha',
        'logo' => $secondLogo,
    ])->assertSessionHas('status', 'profile-updated');

    $secondPath = $user->businessProfile()->first()->logo_path;
    expect($secondPath)->not->toBe($firstPath);
    Storage::disk('local')->assertMissing($firstPath);
    Storage::disk('local')->assertExists($secondPath);
});

test('business profile update validates required fields, document format, phone, state and logo type', function () {
    Storage::fake('local');
    $user = User::factory()->create();

    $invalidFile = UploadedFile::fake()->create('document.pdf', 100, 'application/pdf');

    $this->actingAs($user)->post(route('business-profile.update'), [
        'display_name' => '',
        'document_number' => '999',
        'phone' => '123',
        'state' => 'PER',
        'logo' => $invalidFile,
    ])->assertSessionHasErrors([
        'display_name' => 'O nome de exibição é obrigatório.',
        'document_number' => 'Informe um CPF (000.000.000-00) ou CNPJ (00.000.000/0000-00) válido.',
        'phone' => 'Informe um celular/telefone válido com DDD (ex: (81) 99999-8888).',
        'state' => 'O estado (UF) deve ter 2 letras (ex: PE, SP).',
        'logo' => 'O logotipo deve estar no formato PNG, JPG, JPEG ou WEBP.',
    ]);
});
