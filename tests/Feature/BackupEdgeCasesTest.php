<?php

use App\Actions\Backup\RestoreUserDataAction;
use App\Models\Client;
use App\Models\Receipt;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

test('guest cannot access backup endpoints', function () {
    $this->get(route('backup.index'))->assertRedirect(route('login'));
    $this->get(route('backup.export'))->assertRedirect(route('login'));
    $this->post(route('backup.restore'), [])->assertRedirect(route('login'));
});

test('backup restore endpoint rejects missing file, invalid mode and invalid json payload', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('backup.restore'), [])
        ->assertSessionHasErrors([
            'backup_file' => 'O arquivo de backup é obrigatório.',
            'mode' => 'O modo de restauração é obrigatório.',
        ]);

    $invalidModeFile = UploadedFile::fake()->createWithContent('backup.json', '{}');
    $this->actingAs($user)->post(route('backup.restore'), [
        'backup_file' => $invalidModeFile,
        'mode' => 'invalid',
    ])->assertSessionHasErrors([
        'mode' => 'O modo deve ser mesclar (merge) ou sobrescrever (replace).',
    ]);

    $invalidJsonFile = UploadedFile::fake()->createWithContent('bad.json', 'not-valid-json');
    $this->actingAs($user)->post(route('backup.restore'), [
        'backup_file' => $invalidJsonFile,
        'mode' => 'merge',
    ])->assertSessionHasErrors([
        'backup_file' => 'O arquivo fornecido não é um backup válido do GestAgil.',
    ]);
});

test('restore user data action rejects malformed payloads and unconfirmed replace mode', function () {
    $user = User::factory()->create();
    $action = app(RestoreUserDataAction::class);

    expect(fn () => $action->execute($user, ['data' => []], 'merge'))
        ->toThrow(InvalidArgumentException::class, 'Arquivo de backup inválido ou incompatível.');

    expect(fn () => $action->execute($user, ['gestagil_backup_version' => 1, 'data' => []], 'replace', false))
        ->toThrow(InvalidArgumentException::class, 'A confirmação explícita (double check) é obrigatória para sobrescrever dados.');
});

test('restore user data action creates missing categories, resolves receipt number collisions and writes safety snapshot', function () {
    $this->travelTo('2026-06-15 12:00:00');

    $user = User::factory()->create();
    $existingTx = Transaction::factory()->income()->create([
        'user_id' => $user->id,
        'category_id' => null,
    ]);
    Receipt::factory()->create([
        'user_id' => $user->id,
        'transaction_id' => $existingTx->id,
        'year' => 2026,
        'number' => 1,
    ]);

    $newClientUuid = (string) Str::uuid();
    $newTxUuid = (string) Str::uuid();
    $action = app(RestoreUserDataAction::class);

    $summary = $action->execute($user, [
        'gestagil_backup_version' => 1,
        'data' => [
            'categories' => [
                [
                    'type' => 'income',
                    'name' => 'Categoria Importada',
                    'name_key' => 'categoria-importada',
                    'color' => '#2563EB',
                ],
            ],
            'clients' => [
                ['uuid' => $newClientUuid, 'name' => 'Cliente Backup'],
            ],
            'appointments' => [],
            'transactions' => [
                [
                    'uuid' => $newTxUuid,
                    'type' => 'income',
                    'amount_cents' => 30000,
                    'occurred_on' => '2026-06-15',
                    'description' => 'Receita Backup',
                    'category_type' => 'income',
                    'category_name_key' => 'categoria-importada',
                    'payment_method' => 'pix',
                    'client_uuid' => $newClientUuid,
                ],
            ],
            'receipts' => [
                [
                    'code' => (string) Str::uuid(),
                    'transaction_uuid' => $newTxUuid,
                    'client_uuid' => $newClientUuid,
                    'year' => 2026,
                    'number' => 1,
                    'status' => 'issued',
                    'issued_at' => '2026-06-15T12:00:00Z',
                    'amount_cents' => 30000,
                    'payment_method' => 'pix',
                    'description' => 'Recibo Backup',
                    'payer_name' => 'Cliente Backup',
                    'issuer_snapshot' => ['display_name' => 'Loja'],
                ],
            ],
        ],
    ], 'merge');

    expect($summary['clients_imported'])->toBe(1)
        ->and($summary['transactions_imported'])->toBe(1)
        ->and($summary['receipts_imported'])->toBe(1)
        ->and(TransactionCategory::withoutGlobalScopes()->where('user_id', $user->id)->where('name_key', 'categoria-importada')->exists())->toBeTrue();

    $importedReceipt = Receipt::withoutGlobalScopes()
        ->where('user_id', $user->id)
        ->where('payer_name', 'Cliente Backup')
        ->firstOrFail();
    expect($importedReceipt->number)->toBe(2);

    $snapshotDir = storage_path('app/backups');
    $beforeFiles = File::glob("{$snapshotDir}/pre_restore_user_{$user->id}_*.json");

    try {
        $action->execute($user, [
            'gestagil_backup_version' => 1,
            'data' => [
                'clients' => [
                    ['uuid' => (string) Str::uuid(), 'name' => 'Cliente Replace'],
                ],
            ],
        ], 'replace', true);

        $afterFiles = File::glob("{$snapshotDir}/pre_restore_user_{$user->id}_*.json");
        expect(count($afterFiles))->toBeGreaterThan(count($beforeFiles))
            ->and(Client::withoutGlobalScopes()->where('user_id', $user->id)->pluck('name')->all())
            ->toBe(['Cliente Replace']);
    } finally {
        foreach (File::glob("{$snapshotDir}/pre_restore_user_{$user->id}_*.json") as $file) {
            @unlink($file);
        }
    }
});

test('backup:run fails for non-sqlite connection or missing database file and prunes expired backups', function () {
    config(['database.default' => 'mysql']);
    $this->artisan('backup:run')->assertExitCode(1);

    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => sys_get_temp_dir().'/gestagil_missing_'.uniqid().'.sqlite',
    ]);
    $this->artisan('backup:run')->assertExitCode(1);

    config(['database.connections.sqlite.database' => ':memory:']);

    $tempBackupDir = sys_get_temp_dir().'/gestagil_prune_'.uniqid();
    File::makeDirectory($tempBackupDir, 0755, true);

    $expiredFile = "{$tempBackupDir}/gestagil-old-20200101-000000.sqlite.gz";
    $recentFile = "{$tempBackupDir}/gestagil-recent-20260614-000000.sqlite.gz";
    file_put_contents($expiredFile, 'old');
    file_put_contents($recentFile, 'recent');
    touch($expiredFile, now()->subDays(30)->timestamp);
    touch($recentFile, now()->subDay()->timestamp);

    config(['backup.keep_days' => 14]);

    while (DB::transactionLevel() > 0) {
        DB::commit();
    }

    try {
        $this->artisan('backup:run', [
            '--label' => 'prune',
            '--destination' => $tempBackupDir,
        ])->assertExitCode(0);

        expect(File::exists($expiredFile))->toBeFalse()
            ->and(File::exists($recentFile))->toBeTrue();
    } finally {
        File::deleteDirectory($tempBackupDir);
        DB::beginTransaction();
    }
});

test('backup:restore handles missing file, corrupted gzip, invalid sqlite payload and aborted confirmation', function () {
    $tempDir = sys_get_temp_dir().'/gestagil_restore_err_'.uniqid();
    File::makeDirectory($tempDir, 0755, true);

    try {
        $this->artisan('backup:restore', [
            'file' => "{$tempDir}/nonexistent.sqlite.gz",
            '--force' => true,
        ])->assertExitCode(1);

        $corruptGz = "{$tempDir}/corrupt.sqlite.gz";
        file_put_contents($corruptGz, 'not-gzip-data');

        $this->artisan('backup:restore', [
            'file' => $corruptGz,
            '--force' => true,
        ])->assertExitCode(1);

        $invalidSqliteGz = "{$tempDir}/invalid-sqlite.sqlite.gz";
        file_put_contents($invalidSqliteGz, gzencode('plain text not sqlite', 9));
        config(['database.connections.sqlite.database' => "{$tempDir}/target.sqlite"]);

        $this->artisan('backup:restore', [
            'file' => $invalidSqliteGz,
            '--force' => true,
        ])->assertExitCode(1);

        $this->artisan('backup:restore', [
            'file' => $invalidSqliteGz,
        ])
            ->expectsConfirmation("Are you sure you want to restore database from [{$invalidSqliteGz}]? This will replace the active database!", 'no')
            ->assertExitCode(0);
    } finally {
        File::deleteDirectory($tempDir);
    }
});
