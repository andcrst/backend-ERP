<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PengadaanPartialReceiptTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('SQLite PDO driver is required for the isolated feature test.');
        }

        Carbon::setTestNow('2026-12-13 09:00:00');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->string('role');
            $table->boolean('is_active')->default(true);
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->rememberToken();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier', function (Blueprint $table): void {
            $table->id('id_supplier');
            $table->string('nama_supplier');
            $table->string('kontak_person')->nullable();
            $table->string('telepon')->nullable();
            $table->string('email')->nullable();
            $table->text('alamat')->nullable();
            $table->text('catatan')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stok', function (Blueprint $table): void {
            $table->id('id_produk');
            $table->string('kode_sku')->unique();
            $table->string('nama_produk');
            $table->string('satuan')->default('sak');
            $table->integer('kuantitas')->default(0);
            $table->integer('harga_modal')->nullable();
            $table->integer('harga')->default(0);
            $table->integer('stok_minimum')->default(5);
            $table->boolean('tersedia')->default(true);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mutasi_stok', function (Blueprint $table): void {
            $table->id('id_mutasi');
            $table->unsignedBigInteger('id_produk');
            $table->timestamp('tanggal_mutasi')->nullable();
            $table->unsignedBigInteger('id_pengguna')->nullable();
            $table->string('jenis_mutasi', 30);
            $table->integer('jumlah_perubahan');
            $table->integer('kuantitas_sebelum');
            $table->integer('kuantitas_sesudah');
            $table->string('referensi_tipe', 40)->nullable();
            $table->unsignedBigInteger('referensi_id')->nullable();
            $table->text('catatan')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('pengadaan', function (Blueprint $table): void {
            $table->id('id_pengadaan');
            $table->string('nomor_pengadaan', 30)->unique();
            $table->date('tanggal_pengadaan');
            $table->date('tanggal_kebutuhan')->nullable();
            $table->unsignedBigInteger('id_supplier')->nullable();
            $table->unsignedBigInteger('id_pengaju');
            $table->unsignedBigInteger('id_penyetuju')->nullable();
            $table->unsignedBigInteger('disetujui_finance_oleh')->nullable();
            $table->timestamp('tanggal_verifikasi_finance')->nullable();
            $table->unsignedBigInteger('disetujui_owner_oleh')->nullable();
            $table->timestamp('tanggal_approval_owner')->nullable();
            $table->string('status', 30)->default('DIAJUKAN');
            $table->text('alasan')->nullable();
            $table->text('catatan_keputusan')->nullable();
            $table->text('catatan_penolakan')->nullable();
            $table->text('catatan_finance')->nullable();
            $table->string('status_tindak_lanjut', 40)->nullable();
            $table->timestamp('diputuskan_at')->nullable();
            $table->timestamp('diterima_at')->nullable();
            $table->timestamp('ditutup_at')->nullable();
            $table->timestamps();
        });

        Schema::create('pengadaan_item', function (Blueprint $table): void {
            $table->id('id_item');
            $table->unsignedBigInteger('id_pengadaan');
            $table->unsignedBigInteger('id_produk');
            $table->integer('jumlah_diminta');
            $table->integer('perkiraan_harga')->nullable();
            $table->integer('jumlah_diterima')->default(0);
            $table->string('catatan', 255)->nullable();
            $table->text('catatan_penerimaan')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_log', function (Blueprint $table): void {
            $table->id('id_audit');
            $table->unsignedBigInteger('id_pengguna')->nullable();
            $table->string('aksi', 50);
            $table->string('entitas_tipe', 50);
            $table->unsignedBigInteger('entitas_id')->nullable();
            $table->text('data_sebelum')->nullable();
            $table->text('data_sesudah')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->nullable();
        });

        $migration = require database_path('migrations/2026_10_20_103921_create_permission_tables.php');
        $migration->up();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permReceive = Permission::findOrCreate('stok.masuk.create', 'web');
        $warehouseRole = Role::findOrCreate('warehouse', 'web');
        $warehouseRole->givePermissionTo($permReceive);
        Role::findOrCreate('finance', 'web');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_partial_receipt_and_finance_follow_up_full_cycle(): void
    {
        $gudang = $this->makeUser('Gudang', 'gudang@example.test', 'GUDANG', 'warehouse');
        $finance = $this->makeUser('Finance', 'finance@example.test', 'FINANCE', 'finance');

        $supplierId = DB::table('supplier')->insertGetId([
            'nama_supplier' => 'PT Semen Nusantara',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $produkId = DB::table('stok')->insertGetId([
            'kode_sku' => 'SMN-01',
            'nama_produk' => 'Semen 50kg',
            'satuan' => 'Sak',
            'kuantitas' => 10,
            'harga' => 65000,
            'stok_minimum' => 5,
            'tersedia' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $poId = DB::table('pengadaan')->insertGetId([
            'nomor_pengadaan' => 'PO-20261213-001',
            'tanggal_pengadaan' => '2026-12-13',
            'id_supplier' => $supplierId,
            'id_pengaju' => $gudang->id,
            'status' => 'DISETUJUI',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $itemId = DB::table('pengadaan_item')->insertGetId([
            'id_pengadaan' => $poId,
            'id_produk' => $produkId,
            'jumlah_diminta' => 10,
            'perkiraan_harga' => 55000,
            'jumlah_diterima' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Gudang terima 6 dari 10 -> DITERIMA_SEBAGIAN, stok +6 (jadi 16).
        $res1 = $this->actingAs($gudang)
            ->postJson("/api/v1/gudang/pengadaan/{$poId}/terima", [
                'items' => [
                    [
                        'id_item' => $itemId,
                        'jumlah_diterima' => 6,
                        'catatan' => '4 sak menyusul pengiriman kedua',
                    ],
                ],
            ]);

        $res1->assertOk()
            ->assertJsonPath('data.status', 'DITERIMA_SEBAGIAN')
            ->assertJsonPath('data.status_tindak_lanjut', 'MENUNGGU_FINANCE')
            ->assertJsonPath('data.item.0.jumlah_diterima', 6)
            ->assertJsonPath('data.item.0.sisa_belum_diterima', 4);

        $this->assertSame(16, (int) DB::table('stok')->where('id_produk', $produkId)->value('kuantitas'));

        // 2. Finance konfirmasi tindak lanjut supplier -> DIKONFIRMASI_SUPPLIER.
        $res2 = $this->actingAs($finance)
            ->postJson("/api/v1/finance/pengadaan/{$poId}/tindak-lanjut", [
                'catatan_finance' => 'Supplier konfirmasi kirim sisa 4 sak besok pagi',
            ]);

        $res2->assertOk()
            ->assertJsonPath('data.status_tindak_lanjut', 'DIKONFIRMASI_SUPPLIER')
            ->assertJsonPath('data.catatan_finance', 'Supplier konfirmasi kirim sisa 4 sak besok pagi');

        // 3. Gudang terima sisa 4 -> DITERIMA, stok total +10 (jadi 20).
        $res3 = $this->actingAs($gudang)
            ->postJson("/api/v1/gudang/pengadaan/{$poId}/terima", [
                'items' => [
                    [
                        'id_item' => $itemId,
                        'jumlah_diterima' => 4,
                    ],
                ],
            ]);

        $res3->assertOk()
            ->assertJsonPath('data.status', 'DITERIMA')
            ->assertJsonPath('data.item.0.jumlah_diterima', 10)
            ->assertJsonPath('data.item.0.sisa_belum_diterima', 0);

        $this->assertSame(20, (int) DB::table('stok')->where('id_produk', $produkId)->value('kuantitas'));
    }

    private function makeUser(string $name, string $email, string $roleEnum, string $spatieRole): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => $name,
            'email' => $email,
            'role' => $roleEnum,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::query()->findOrFail($id);
        $user->assignRole($spatieRole);

        return $user;
    }
}
