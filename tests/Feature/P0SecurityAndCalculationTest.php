<?php

namespace Tests\Feature;

use App\Enums\JenisPembayaran;
use App\Enums\StatusBarang;
use App\Enums\StatusPembayaran;
use App\Exceptions\ApiException;
use App\Http\Resources\StokResource;
use App\Models\Stok;
use App\Models\User;
use App\Services\PenjualanService;
use App\Services\RekapService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class P0SecurityAndCalculationTest extends TestCase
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

        $migration = require database_path('migrations/2026_10_20_103921_create_permission_tables.php');
        $migration->up();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_rekap_separates_lunas_cash_from_tempo_and_belum_lunas(): void
    {
        $userId = DB::table('users')->insertGetId([
            'name' => 'Kasir', 'email' => 'kasir@example.test', 'role' => 'KASIR', 'is_active' => true,
        ]);

        // 1) Tunai LUNAS: total 100.000, kembalian 10.000 -> tunai_bersih 90.000
        DB::table('transaksi')->insert([
            'nomor_struk' => 'INV-01', 'id_pengguna' => $userId, 'tanggal_transaksi' => '2026-12-11 08:00:00',
            'total_pembayaran' => 100000, 'jenis_pembayaran' => JenisPembayaran::Tunai->value,
            'status_pembayaran' => StatusPembayaran::Lunas->value, 'jumlah_bayar' => 110000, 'kembalian' => 10000,
        ]);

        // 2) Tunai BELUM_LUNAS (DP/piutang) -> TIDAK boleh masuk tunai/tunai_bersih
        DB::table('transaksi')->insert([
            'nomor_struk' => 'INV-02', 'id_pengguna' => $userId, 'tanggal_transaksi' => '2026-12-11 09:00:00',
            'total_pembayaran' => 250000, 'jenis_pembayaran' => JenisPembayaran::Tunai->value,
            'status_pembayaran' => StatusPembayaran::BelumLunas->value, 'jumlah_bayar' => null, 'kembalian' => 0,
        ]);

        // 3) TEMPO -> masuk piutang_tempo, TIDAK masuk omzet/tunai/non_tunai
        DB::table('transaksi')->insert([
            'nomor_struk' => 'INV-03', 'id_pengguna' => $userId, 'tanggal_transaksi' => '2026-12-11 10:00:00',
            'total_pembayaran' => 300000, 'jenis_pembayaran' => JenisPembayaran::Tempo->value,
            'status_pembayaran' => StatusPembayaran::BelumLunas->value, 'jumlah_bayar' => null, 'kembalian' => 0,
        ]);

        $rekap = app(RekapService::class);
        $pendapatan = $rekap->pendapatan('2026-12-11', '2026-12-11');

        $this->assertSame(100000, $pendapatan['tunai']);
        $this->assertSame(90000, $pendapatan['tunai_bersih']);
        $this->assertSame(0, $pendapatan['non_tunai']);
        $this->assertSame(100000, $pendapatan['omzet']);
        $this->assertSame(550000, $pendapatan['piutang_tempo']);

        $harian = $rekap->harian('2026-12-11', '2026-12-11');
        $this->assertSame(100000, $harian[0]['tunai']);
        $this->assertSame(550000, $harian[0]['piutang_tempo']);
    }

    public function test_warehouse_lacks_finance_dashboard_and_stok_resource_hides_harga_modal(): void
    {
        (new RolePermissionSeeder)->run();

        $warehouse = Role::findByName('warehouse', 'web');
        $finance = Role::findByName('finance', 'web');

        $this->assertFalse($warehouse->hasPermissionTo('finance.dashboard'));
        $this->assertTrue($finance->hasPermissionTo('finance.dashboard'));

        $stok = Stok::create([
            'kode_sku' => 'SKU-01',
            'nama_produk' => 'Semen',
            'harga' => 75000,
            'harga_modal' => 60000,
            'kuantitas' => 10,
            'stok_minimum' => 2,
        ]);

        $gudangUser = User::create([
            'name' => 'Gudang', 'email' => 'gudang@example.test', 'role' => 'GUDANG', 'is_active' => true,
        ]);
        $financeUser = User::create([
            'name' => 'Finance', 'email' => 'finance@example.test', 'role' => 'FINANCE', 'is_active' => true,
        ]);

        $gudangReq = Request::create('/api/v1/stok', 'GET');
        $gudangReq->setUserResolver(fn () => $gudangUser);
        $gudangPayload = (new StokResource($stok))->toResponse($gudangReq)->getData(true);
        $this->assertArrayNotHasKey('harga_modal', $gudangPayload['data']);

        $financeReq = Request::create('/api/v1/stok', 'GET');
        $financeReq->setUserResolver(fn () => $financeUser);
        $financePayload = (new StokResource($stok))->toResponse($financeReq)->getData(true);
        $this->assertSame(60000, $financePayload['data']['harga_modal']);
    }

    public function test_delivery_checkout_reserves_stock_and_releases_on_pod_or_void(): void
    {
        $kasirId = DB::table('users')->insertGetId([
            'name' => 'Kasir', 'email' => 'kasir@example.test', 'role' => 'KASIR', 'is_active' => true,
        ]);
        $pelangganId = DB::table('pelanggan')->insertGetId([
            'nama_pelanggan' => 'Budi', 'telepon' => '08123', 'alamat' => 'Jl. Merdeka', 'is_active' => true,
        ]);
        $stok = Stok::create([
            'kode_sku' => 'SKU-RES',
            'nama_produk' => 'Keramik',
            'harga' => 50000,
            'harga_modal' => 35000,
            'kuantitas' => 10,
            'kuantitas_dipesan' => 0,
            'stok_minimum' => 2,
        ]);

        $penjualan = app(PenjualanService::class);

        // 1) Checkout MENUNGGU_DIANTAR 7 unit -> kuantitas tetap 10, kuantitas_dipesan = 7, tersedia = 3.
        $trx1 = $penjualan->buat([
            'id_pelanggan' => $pelangganId,
            'jenis_pembayaran' => 'TUNAI',
            'jumlah_bayar' => 350000,
            'detail' => [[
                'id_produk' => $stok->id_produk,
                'jumlah' => 7,
                'status_barang' => StatusBarang::MenungguDiantar->value,
            ]],
        ], $kasirId);

        $stok->refresh();
        $this->assertSame(10, $stok->kuantitas);
        $this->assertSame(7, $stok->kuantitas_dipesan);
        $this->assertSame(3, $stok->stokTersedia());

        // 2) Transaksi lain mencoba beli 4 unit -> ditolak karena tersedia tinggal 3.
        $this->expectException(ApiException::class);
        try {
            $penjualan->buat([
                'jenis_pembayaran' => 'TUNAI',
                'jumlah_bayar' => 200000,
                'detail' => [[
                    'id_produk' => $stok->id_produk,
                    'jumlah' => 4,
                    'status_barang' => StatusBarang::Diambil->value,
                ]],
            ], $kasirId);
        } finally {
            // 3) POD selesai -> kuantitas_dipesan dilepas, kuantitas dipotong permanen (10 - 7 = 3).
            $detail = $trx1->detail()->firstOrFail();
            $penjualan->ubahStatusBarang($trx1, $detail, StatusBarang::SudahDiantar, $kasirId);

            $stok->refresh();
            $this->assertSame(3, $stok->kuantitas);
            $this->assertSame(0, $stok->kuantitas_dipesan);

            // 4) Checkout antar 2 unit lalu dibatalkan -> reservasi dilepas tanpa potong fisik.
            $trx2 = $penjualan->buat([
                'id_pelanggan' => $pelangganId,
                'jenis_pembayaran' => 'TEMPO',
                'detail' => [[
                    'id_produk' => $stok->id_produk,
                    'jumlah' => 2,
                    'status_barang' => StatusBarang::MenungguDiantar->value,
                ]],
            ], $kasirId);

            $this->assertSame(2, $stok->refresh()->kuantitas_dipesan);
            $penjualan->batalkan($trx2, 'Batal uji', $kasirId);
            $this->assertSame(0, $stok->refresh()->kuantitas_dipesan);
            $this->assertSame(3, $stok->kuantitas);
        }
    }
}
