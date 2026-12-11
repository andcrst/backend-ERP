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

/**
 * Regresi kalkulasi POS: total_pembayaran = subtotal barang + biaya_angkut.
 */
class TransaksiTotalPembayaranTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('SQLite PDO driver is required for the isolated feature test.');
        }

        Carbon::setTestNow('2026-12-11 10:00:00');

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

        Schema::create('stok', function (Blueprint $table): void {
            $table->id('id_produk');
            $table->string('kode_sku')->unique();
            $table->string('nama_produk');
            $table->unsignedBigInteger('id_kategori')->nullable();
            $table->string('satuan')->nullable();
            $table->integer('harga')->default(0);
            $table->integer('harga_modal')->nullable();
            $table->integer('kuantitas')->default(0);
            $table->integer('kuantitas_dipesan')->default(0);
            $table->integer('stok_minimum')->default(0);
            $table->timestamps();
        });

        Schema::create('pelanggan', function (Blueprint $table): void {
            $table->id('id_pelanggan');
            $table->string('nama_pelanggan');
            $table->string('telepon')->nullable();
            $table->text('alamat')->nullable();
            $table->text('catatan')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('transaksi', function (Blueprint $table): void {
            $table->id('id_transaksi');
            $table->string('nomor_struk')->unique();
            $table->unsignedBigInteger('id_pengguna');
            $table->unsignedBigInteger('id_pelanggan')->nullable();
            $table->timestamp('tanggal_transaksi');
            $table->decimal('total_pembayaran', 15, 2)->default(0);
            $table->string('jenis_pembayaran')->default('TUNAI');
            $table->string('status_pembayaran')->default('LUNAS');
            $table->decimal('jumlah_bayar', 15, 2)->nullable();
            $table->string('referensi_pembayaran')->nullable();
            $table->decimal('kembalian', 15, 2)->default(0);
            $table->integer('biaya_angkut')->default(0);
            $table->text('catatan')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('detail_transaksi', function (Blueprint $table): void {
            $table->id('id_detail');
            $table->unsignedBigInteger('id_transaksi');
            $table->unsignedBigInteger('id_produk');
            $table->integer('jumlah');
            $table->string('status_barang')->default('DIAMBIL');
            $table->integer('harga_satuan')->nullable();
            $table->string('nama_produk_snapshot')->nullable();
            $table->integer('harga_modal_snapshot')->nullable();
            $table->decimal('sub_total', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('pengiriman', function (Blueprint $table): void {
            $table->id('id_pengiriman');
            $table->string('nomor_pengiriman')->unique();
            $table->unsignedBigInteger('id_transaksi');
            $table->unsignedBigInteger('driver_id')->nullable();
            $table->unsignedBigInteger('assigned_by')->nullable();
            $table->string('nama_penerima');
            $table->string('telepon_penerima')->nullable();
            $table->text('alamat_tujuan');
            $table->decimal('biaya_angkut', 15, 2)->default(0);
            $table->decimal('insentif_driver', 15, 2)->default(0);
            $table->string('status')->default('MENUNGGU_KURIR');
            $table->string('foto_pod')->nullable();
            $table->string('ttd_penerima')->nullable();
            $table->timestamp('waktu_berangkat')->nullable();
            $table->timestamp('waktu_selesai')->nullable();
            $table->text('catatan')->nullable();
            $table->timestamps();
        });

        Schema::create('mutasi_stok', function (Blueprint $table): void {
            $table->id('id_mutasi');
            $table->unsignedBigInteger('id_produk');
            $table->timestamp('tanggal_mutasi');
            $table->string('jenis_mutasi');
            $table->integer('jumlah_perubahan');
            $table->integer('kuantitas_sebelum');
            $table->integer('kuantitas_sesudah');
            $table->string('referensi_tipe')->nullable();
            $table->unsignedBigInteger('referensi_id')->nullable();
            $table->unsignedBigInteger('id_pengguna')->nullable();
            $table->string('catatan')->nullable();
            $table->timestamp('created_at')->nullable();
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

        Schema::create('pengaturan', function (Blueprint $table): void {
            $table->id('id_pengaturan');
            $table->string('kunci')->unique();
            $table->text('nilai')->nullable();
            $table->string('grup')->default('umum');
            $table->string('keterangan')->nullable();
            $table->timestamps();
        });

        // Tabel otorisasi Spatie agar middleware `permission` diuji apa adanya.
        $migration = require database_path('migrations/2026_10_20_103921_create_permission_tables.php');
        $migration->up();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate('transaksi.create', 'web');
        Permission::findOrCreate('transaksi.view', 'web');

        Role::findOrCreate('cashier', 'web')
            ->syncPermissions(['transaksi.create', 'transaksi.view']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_total_pembayaran_menjumlahkan_subtotal_barang_dan_biaya_angkut(): void
    {
        $kasir = User::query()->create([
            'name' => 'Kasir Uji',
            'email' => 'kasir-uji@example.test',
            'password' => 'password',
            'role' => 'KASIR',
            'is_active' => true,
        ]);
        $kasir->assignRole('cashier');

        $pelangganId = DB::table('pelanggan')->insertGetId([
            'nama_pelanggan' => 'Pelanggan Uji',
            'telepon' => '08123456789',
            'alamat' => 'Jl. Uji No. 1',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $produkA = DB::table('stok')->insertGetId([
            'kode_sku' => 'SKU-A',
            'nama_produk' => 'Produk A',
            'harga' => 25000,
            'harga_modal' => 15000,
            'kuantitas' => 10,
            'stok_minimum' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $produkB = DB::table('stok')->insertGetId([
            'kode_sku' => 'SKU-B',
            'nama_produk' => 'Produk B',
            'harga' => 50000,
            'harga_modal' => 30000,
            'kuantitas' => 10,
            'stok_minimum' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($kasir, 'sanctum')->postJson('/api/v1/kasir/transaksi', [
            'detail' => [
                ['id_produk' => $produkA, 'jumlah' => 2, 'status_barang' => 'DIAMBIL'],
                ['id_produk' => $produkB, 'jumlah' => 1, 'status_barang' => 'MENUNGGU_DIANTAR'],
            ],
            'jenis_pembayaran' => 'TUNAI',
            'jumlah_bayar' => 150000,
            'id_pelanggan' => $pelangganId,
            'requires_delivery' => true,
            'biaya_angkut' => 25000,
            'nama_penerima' => 'Pelanggan Uji',
            'alamat_tujuan' => 'Jl. Uji No. 1',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.subtotal_barang', 100000)
            ->assertJsonPath('data.biaya_angkut', 25000)
            ->assertJsonPath('data.total_pembayaran', 125000)
            ->assertJsonPath('data.jumlah_bayar', 150000)
            ->assertJsonPath('data.kembalian', 25000)
            ->assertJsonPath('data.status_pembayaran', 'LUNAS');

        $transaksiId = (int) $response->json('data.id_transaksi');

        $this->assertDatabaseHas('transaksi', [
            'id_transaksi' => $transaksiId,
            'total_pembayaran' => 125000,
            'biaya_angkut' => 25000,
            'jumlah_bayar' => 150000,
            'kembalian' => 25000,
        ]);

        $this->assertDatabaseHas('pengiriman', [
            'id_transaksi' => $transaksiId,
            'biaya_angkut' => 25000,
        ]);

        $this->actingAs($kasir, 'sanctum')
            ->getJson("/api/v1/kasir/transaksi/{$transaksiId}")
            ->assertOk()
            ->assertJsonPath('data.subtotal_barang', 100000)
            ->assertJsonPath('data.biaya_angkut', 25000)
            ->assertJsonPath('data.total_pembayaran', 125000);
    }
}
