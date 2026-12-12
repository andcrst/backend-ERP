<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RekapService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PengeluaranOperasionalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('SQLite PDO driver is required for the isolated feature test.');
        }

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('role')->default('FINANCE');
            $table->boolean('is_active')->default(true);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });
        Schema::create('pengeluaran_operasional', function (Blueprint $table): void {
            $table->id();
            $table->date('tanggal');
            $table->string('kategori', 50);
            $table->string('deskripsi', 200);
            $table->text('keterangan')->nullable();
            $table->decimal('nominal', 15, 2);
            $table->string('metode_pembayaran', 30)->default('TUNAI');
            $table->unsignedBigInteger('dicatat_oleh')->nullable();
            $table->timestamps();
        });
        Schema::create('transaksi', function (Blueprint $table): void {
            $table->id('id_transaksi');
            $table->dateTime('tanggal_transaksi');
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('detail_transaksi', function (Blueprint $table): void {
            $table->id('id_detail');
            $table->unsignedBigInteger('id_transaksi');
            $table->integer('jumlah');
            $table->decimal('sub_total', 15, 2);
            $table->decimal('harga_modal_snapshot', 15, 2)->nullable();
        });
    }

    public function test_finance_and_owner_can_crud_pengeluaran_and_kasir_is_forbidden(): void
    {
        Role::create(['name' => 'finance', 'guard_name' => 'web']);
        Role::create(['name' => 'owner', 'guard_name' => 'web']);
        Role::create(['name' => 'kasir', 'guard_name' => 'web']);

        $financeUser = User::create([
            'name' => 'Nadia Finance',
            'email' => 'finance@example.test',
            'role' => 'FINANCE',
            'is_active' => true,
        ]);
        $financeUser->assignRole('finance');

        $kasirUser = User::create([
            'name' => 'Siti Kasir',
            'email' => 'kasir@example.test',
            'role' => 'KASIR',
            'is_active' => true,
        ]);
        $kasirUser->assignRole('kasir');

        Sanctum::actingAs($kasirUser);
        $this->getJson('/api/v1/finance/pengeluaran')->assertForbidden();
        $this->postJson('/api/v1/finance/pengeluaran', [
            'kategori' => 'OPERASIONAL_TOKO',
            'deskripsi' => 'Ditolak',
            'nominal' => 10000,
        ])->assertForbidden();

        Sanctum::actingAs($financeUser);
        $createRes = $this->postJson('/api/v1/finance/pengeluaran', [
            'tanggal' => '2026-12-12',
            'kategori' => 'BBM_ARMADA',
            'deskripsi' => 'Solar Armada Truk',
            'keterangan' => 'Isi penuh pagi',
            'nominal' => 500000,
        ]);
        $createRes->assertCreated()
            ->assertJsonPath('data.dicatat_oleh', $financeUser->id)
            ->assertJsonPath('data.deskripsi', 'Solar Armada Truk')
            ->assertJsonPath('data.nominal', 500000);

        $createdId = $createRes->json('data.id');

        $listRes = $this->getJson('/api/v1/finance/pengeluaran?dari=2026-12-01&sampai=2026-12-31');
        $listRes->assertOk()
            ->assertJsonPath('data.total_nominal', 500000)
            ->assertJsonCount(1, 'data.items');

        // Verify RekapService::labaKotor deducts pengeluaran_operasional in net_profit
        $txId = DB::table('transaksi')->insertGetId([
            'tanggal_transaksi' => '2026-12-12 10:00:00',
        ]);
        DB::table('detail_transaksi')->insert([
            'id_transaksi' => $txId,
            'jumlah' => 10,
            'sub_total' => 2000000,
            'harga_modal_snapshot' => 120000,
        ]);
        $rekap = app(RekapService::class)->labaKotor('2026-12-01', '2026-12-31');
        $this->assertSame(800000, $rekap['laba_kotor']);
        $this->assertSame(500000.0, $rekap['pengeluaran_operasional']);
        $this->assertSame(300000.0, $rekap['net_profit']);

        $this->deleteJson("/api/v1/finance/pengeluaran/{$createdId}")
            ->assertOk();

        $this->getJson('/api/v1/finance/pengeluaran')
            ->assertOk()
            ->assertJsonPath('data.total_nominal', 0)
            ->assertJsonCount(0, 'data.items');
    }
}
