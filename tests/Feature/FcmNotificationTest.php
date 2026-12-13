<?php

namespace Tests\Feature;

use App\Enums\JenisPembayaran;
use App\Enums\KeputusanPengadaan;
use App\Enums\StatusBarang;
use App\Enums\StatusOpname;
use App\Enums\StatusPengadaan;
use App\Enums\UserRole;
use App\Models\Kategori;
use App\Models\Opname;
use App\Models\Payroll;
use App\Models\Pelanggan;
use App\Models\Pengadaan;
use App\Models\Stok;
use App\Models\Supplier;
use App\Models\User;
use App\Models\UserDeviceToken;
use App\Services\FcmNotificationService;
use App\Services\OpnameService;
use App\Services\PayrollService;
use App\Services\PengadaanService;
use App\Services\PenjualanService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class FcmNotificationTest extends TestCase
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

        Schema::create('user_device_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('fcm_token')->unique();
            $table->string('device_type', 50)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('pengaturan', function (Blueprint $table): void {
            $table->string('kunci')->primary();
            $table->text('nilai')->nullable();
            $table->string('keterangan')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_log', function (Blueprint $table): void {
            $table->id('id_audit');
            $table->unsignedBigInteger('id_pengguna')->nullable();
            $table->string('aksi');
            $table->string('entitas_tipe')->nullable();
            $table->unsignedBigInteger('entitas_id')->nullable();
            $table->json('data_sebelum')->nullable();
            $table->json('data_sesudah')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('kategori', function (Blueprint $table): void {
            $table->id('id_kategori');
            $table->string('nama_kategori');
            $table->text('deskripsi')->nullable();
            $table->timestamps();
        });

        Schema::create('stok', function (Blueprint $table): void {
            $table->id('id_produk');
            $table->unsignedBigInteger('id_kategori')->nullable();
            $table->string('kode_sku')->unique();
            $table->string('nama_produk');
            $table->string('satuan')->default('PCS');
            $table->decimal('harga_modal', 15, 2)->default(0);
            $table->decimal('harga', 15, 2)->default(0);
            $table->integer('kuantitas')->default(0);
            $table->integer('kuantitas_dipesan')->default(0);
            $table->integer('stok_minimum')->default(0);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mutasi_stok', function (Blueprint $table): void {
            $table->id('id_mutasi');
            $table->unsignedBigInteger('id_produk');
            $table->timestamp('tanggal_mutasi')->nullable();
            $table->string('jenis_mutasi');
            $table->integer('jumlah_perubahan');
            $table->integer('kuantitas_sebelum')->default(0);
            $table->integer('kuantitas_sesudah')->default(0);
            $table->string('referensi_tipe')->nullable();
            $table->unsignedBigInteger('referensi_id')->nullable();
            $table->unsignedBigInteger('id_pengguna')->nullable();
            $table->text('catatan')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('pelanggan', function (Blueprint $table): void {
            $table->id('id_pelanggan');
            $table->string('nama_pelanggan');
            $table->string('telepon')->nullable();
            $table->text('alamat')->nullable();
            $table->text('catatan')->nullable();
            $table->softDeletes();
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
            $table->unsignedBigInteger('id_transaksi');
            $table->string('nomor_pengiriman')->nullable();
            $table->unsignedBigInteger('driver_id')->nullable();
            $table->unsignedBigInteger('assigned_by')->nullable();
            $table->string('nama_penerima');
            $table->string('telepon_penerima')->nullable();
            $table->text('alamat_tujuan');
            $table->decimal('biaya_angkut', 15, 2)->default(0);
            $table->decimal('insentif_driver', 15, 2)->default(0);
            $table->string('status');
            $table->string('foto_pod')->nullable();
            $table->string('ttd_penerima')->nullable();
            $table->text('catatan')->nullable();
            $table->boolean('is_verified')->default(false);
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('waktu_berangkat')->nullable();
            $table->timestamp('waktu_selesai')->nullable();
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
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('pengadaan', function (Blueprint $table): void {
            $table->id('id_pengadaan');
            $table->string('nomor_pengadaan')->unique();
            $table->date('tanggal_pengadaan');
            $table->date('tanggal_kebutuhan')->nullable();
            $table->unsignedBigInteger('id_supplier')->nullable();
            $table->unsignedBigInteger('id_pengaju');
            $table->unsignedBigInteger('id_penyetuju')->nullable();
            $table->unsignedBigInteger('disetujui_finance_oleh')->nullable();
            $table->unsignedBigInteger('disetujui_owner_oleh')->nullable();
            $table->string('status');
            $table->text('alasan')->nullable();
            $table->text('catatan_keputusan')->nullable();
            $table->text('catatan_penolakan')->nullable();
            $table->text('catatan_finance')->nullable();
            $table->string('status_tindak_lanjut')->nullable();
            $table->timestamp('diputuskan_at')->nullable();
            $table->timestamp('tanggal_verifikasi_finance')->nullable();
            $table->timestamp('tanggal_approval_owner')->nullable();
            $table->timestamp('diterima_at')->nullable();
            $table->timestamp('ditutup_at')->nullable();
            $table->timestamps();
        });

        Schema::create('pengadaan_item', function (Blueprint $table): void {
            $table->id('id_item');
            $table->unsignedBigInteger('id_pengadaan');
            $table->unsignedBigInteger('id_produk');
            $table->integer('jumlah_diminta');
            $table->decimal('perkiraan_harga', 15, 2)->nullable();
            $table->integer('jumlah_diterima')->default(0);
            $table->text('catatan')->nullable();
            $table->text('catatan_penerimaan')->nullable();
            $table->timestamps();
        });

        Schema::create('opname', function (Blueprint $table): void {
            $table->id('id_opname');
            $table->string('nomor_opname')->unique();
            $table->date('tanggal_opname');
            $table->string('status');
            $table->unsignedBigInteger('id_pengguna');
            $table->unsignedBigInteger('id_penyetuju')->nullable();
            $table->text('catatan')->nullable();
            $table->timestamp('dihitung_at')->nullable();
            $table->timestamp('disetujui_at')->nullable();
            $table->timestamps();
        });

        Schema::create('opname_item', function (Blueprint $table): void {
            $table->id('id_item');
            $table->unsignedBigInteger('id_opname');
            $table->unsignedBigInteger('id_produk');
            $table->integer('kuantitas_sistem');
            $table->integer('kuantitas_fisik')->nullable();
            $table->integer('selisih')->default(0);
            $table->timestamps();
        });

        Schema::create('payrolls', function (Blueprint $table): void {
            $table->id();
            $table->string('nomor_slip')->unique();
            $table->unsignedBigInteger('user_id');
            $table->unsignedTinyInteger('periode_bulan');
            $table->unsignedSmallInteger('periode_tahun');
            $table->decimal('gaji_pokok', 15, 2)->default(0);
            $table->decimal('total_insentif', 15, 2)->default(0);
            $table->decimal('potongan', 15, 2)->default(0);
            $table->decimal('gaji_bersih', 15, 2)->default(0);
            $table->string('status');
            $table->timestamp('tanggal_dibayar')->nullable();
            $table->unsignedBigInteger('diproses_oleh')->nullable();
            $table->text('catatan')->nullable();
            $table->timestamps();
        });

        Schema::create('pengeluaran', function (Blueprint $table): void {
            $table->id('id_pengeluaran');
            $table->string('nomor_pengeluaran')->unique();
            $table->date('tanggal_pengeluaran');
            $table->string('alasan');
            $table->unsignedBigInteger('id_pengguna');
            $table->string('status');
            $table->decimal('total_nilai', 15, 2)->default(0);
            $table->text('catatan')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
        });
    }

    public function test_fcm_token_endpoints_store_update_and_delete(): void
    {
        $user1 = User::create([
            'name' => 'Kasir Satu',
            'email' => 'kasir1@test.local',
            'password' => 'secret123',
            'role' => UserRole::Kasir->value,
            'is_active' => true,
        ]);
        $user2 = User::create([
            'name' => 'Gudang Satu',
            'email' => 'gudang1@test.local',
            'password' => 'secret123',
            'role' => UserRole::Gudang->value,
            'is_active' => true,
        ]);

        $this->actingAs($user1, 'sanctum')
            ->postJson('/api/v1/auth/fcm-token', [
                'fcm_token' => 'device-token-abc',
                'device_type' => 'android',
            ])
            ->assertOk()
            ->assertJsonPath('data.user_id', $user1->id);

        $this->assertDatabaseHas('user_device_tokens', [
            'user_id' => $user1->id,
            'fcm_token' => 'device-token-abc',
            'device_type' => 'android',
        ]);

        // Same device token re-registered by another user transfers ownership cleanly.
        $this->actingAs($user2, 'sanctum')
            ->postJson('/api/v1/auth/fcm-token', [
                'fcm_token' => 'device-token-abc',
                'device_type' => 'android',
            ])
            ->assertOk()
            ->assertJsonPath('data.user_id', $user2->id);

        $this->assertSame(1, UserDeviceToken::query()->where('fcm_token', 'device-token-abc')->count());

        $this->actingAs($user2, 'sanctum')
            ->deleteJson('/api/v1/auth/fcm-token', [
                'fcm_token' => 'device-token-abc',
            ])
            ->assertOk();

        $this->assertDatabaseMissing('user_device_tokens', [
            'fcm_token' => 'device-token-abc',
        ]);
    }

    public function test_fcm_service_is_fail_safe_when_credentials_are_missing(): void
    {
        $gudang = User::create([
            'name' => 'Gudang',
            'email' => 'gudang@test.local',
            'password' => 'secret123',
            'role' => UserRole::Gudang->value,
            'is_active' => true,
        ]);
        UserDeviceToken::create([
            'user_id' => $gudang->id,
            'fcm_token' => 'missing-cred-token',
            'device_type' => 'android',
        ]);

        config()->set('services.firebase.credentials', 'storage/app/firebase/non-existent.json');
        Log::spy();

        app(FcmNotificationService::class)->sendToRole(
            UserRole::Gudang,
            'Test Title',
            'Test Body',
            ['target_route' => '/scm/deliveries'],
        );

        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_business_workflows_trigger_fcm_notifications_to_expected_roles_and_users(): void
    {
        $kasir = User::create([
            'name' => 'Kasir',
            'email' => 'kasir@test.local',
            'password' => 'secret123',
            'role' => UserRole::Kasir->value,
            'is_active' => true,
        ]);
        $gudang = User::create([
            'name' => 'Gudang',
            'email' => 'gudang@test.local',
            'password' => 'secret123',
            'role' => UserRole::Gudang->value,
            'is_active' => true,
        ]);
        $finance = User::create([
            'name' => 'Finance',
            'email' => 'finance@test.local',
            'password' => 'secret123',
            'role' => UserRole::Finance->value,
            'is_active' => true,
        ]);
        $owner = User::create([
            'name' => 'Owner',
            'email' => 'owner@test.local',
            'password' => 'secret123',
            'role' => UserRole::Owner->value,
            'is_active' => true,
        ]);

        $kategori = Kategori::create(['nama_kategori' => 'Material']);
        $produk = Stok::create([
            'id_kategori' => $kategori->id_kategori,
            'kode_sku' => 'BRG-001',
            'nama_produk' => 'Semen 50kg',
            'satuan' => 'SAK',
            'harga_modal' => 50000,
            'harga' => 65000,
            'kuantitas' => 20,
            'kuantitas_dipesan' => 0,
            'stok_minimum' => 5,
        ]);
        $supplier = Supplier::create(['nama_supplier' => 'PT Semen Nusantara', 'is_active' => true]);
        $pelanggan = Pelanggan::create([
            'nama_pelanggan' => 'Budi',
            'telepon' => '08123456789',
            'alamat' => 'Jl. Merdeka No. 1',
        ]);

        $fcm = Mockery::mock(FcmNotificationService::class);
        $this->app->instance(FcmNotificationService::class, $fcm);

        // 1. Kasir -> Gudang (Delivery order)
        $fcm->shouldReceive('sendToRole')
            ->once()
            ->with(UserRole::Gudang, 'Pesanan Antar Baru', Mockery::type('string'), Mockery::subset([
                'type' => 'delivery_order',
                'target_route' => '/scm/deliveries',
            ]));

        app(PenjualanService::class)->buat([
            'id_pelanggan' => $pelanggan->id_pelanggan,
            'detail' => [[
                'id_produk' => $produk->id_produk,
                'jumlah' => 2,
                'status_barang' => StatusBarang::MenungguDiantar->value,
            ]],
            'jenis_pembayaran' => JenisPembayaran::Tunai->value,
            'jumlah_bayar' => 150000,
            'requires_delivery' => true,
            'nama_penerima' => 'Budi',
            'alamat_tujuan' => 'Jl. Merdeka No. 1',
        ], $kasir->id);

        // 2. Gudang -> Finance (Pengajuan PO Baru)
        $fcm->shouldReceive('sendToRole')
            ->once()
            ->with(UserRole::Finance, 'Pengajuan PO Baru', Mockery::type('string'), Mockery::subset([
                'type' => 'procurement_finance',
                'target_route' => '/finance',
            ]));

        $po = app(PengadaanService::class)->ajukan([
            'id_supplier' => $supplier->id_supplier,
            'item' => [['id_produk' => $produk->id_produk, 'jumlah_diminta' => 10, 'perkiraan_harga' => 50000]],
        ], $gudang->id);

        // 3. Finance -> Owner (Approval Akhir PO)
        $fcm->shouldReceive('sendToRole')
            ->once()
            ->with(UserRole::Owner, 'Approval Akhir PO', Mockery::type('string'), Mockery::subset([
                'type' => 'procurement_owner_approval',
                'target_route' => '/owner',
            ]));

        $po = app(PengadaanService::class)->putuskan($po, KeputusanPengadaan::Setujui, 'OK Finance', $finance->id);
        $po = app(PengadaanService::class)->putuskanOwner($po, KeputusanPengadaan::Setujui, 'OK Owner', $owner->id);

        // 4. Gudang -> Finance (Partial Receipt)
        $fcm->shouldReceive('sendToRole')
            ->once()
            ->with(UserRole::Finance, 'Penerimaan PO Sebagian', Mockery::type('string'), Mockery::subset([
                'type' => 'procurement_partial',
                'target_route' => '/finance',
            ]));

        $po = app(PengadaanService::class)->terimaParsial($po, [
            ['id_produk' => $produk->id_produk, 'jumlah_diterima' => 6, 'catatan' => '4 sak menyusul'],
        ], $gudang->id);

        // 5. Finance -> Gudang (Follow-up)
        $fcm->shouldReceive('sendToRole')
            ->once()
            ->with(UserRole::Gudang, 'Tindak Lanjut PO Dikonfirmasi', Mockery::type('string'), Mockery::subset([
                'type' => 'procurement_receive',
                'target_route' => '/scm/procurement',
            ]));

        $po = app(PengadaanService::class)->tindakLanjutFinance($po, 'Supplier kirim sisa besok', $finance->id);

        // 6. Gudang -> Finance (Full Receipt)
        $fcm->shouldReceive('sendToRole')
            ->once()
            ->with(UserRole::Finance, 'Penerimaan Barang PO Lengkap', Mockery::type('string'), Mockery::subset([
                'type' => 'procurement_received',
                'target_route' => '/finance',
            ]));

        app(PengadaanService::class)->terimaParsial($po, [
            ['id_produk' => $produk->id_produk, 'jumlah_diterima' => 4],
        ], $gudang->id);

        // 7. Stock Opname: Gudang -> Finance & Owner, then Owner -> Gudang
        $opnameService = app(OpnameService::class);
        $opname = $opnameService->buat(['id_produk' => [$produk->id_produk]], $gudang->id);
        $item = $opname->item->first();

        $fcm->shouldReceive('sendToRole')
            ->once()
            ->with([UserRole::Finance, UserRole::Owner], 'Stock Opname Selesai Dihitung', Mockery::type('string'), Mockery::subset([
                'type' => 'opname_review',
                'target_route' => '/scm/stock-opname',
            ]));

        $opnameService->hitungItem($opname, $item, (int) $produk->kuantitas);

        $fcm->shouldReceive('sendToRole')
            ->once()
            ->with(UserRole::Gudang, 'Stock Opname Disetujui', Mockery::type('string'), Mockery::subset([
                'type' => 'opname_result',
                'target_route' => '/scm/stock-opname',
            ]));

        $opnameService->setujui($opname->refresh(), $owner->id);

        // 8. Finance -> Employee User (Payroll Dibayar)
        $payroll = Payroll::create([
            'nomor_slip' => 'PAY/2026/12/0001',
            'user_id' => $gudang->id,
            'periode_bulan' => 12,
            'periode_tahun' => 2026,
            'gaji_pokok' => 3000000,
            'total_insentif' => 150000,
            'potongan' => 0,
            'gaji_bersih' => 3150000,
            'status' => 'DRAFT',
        ]);

        $fcm->shouldReceive('sendToUser')
            ->once()
            ->with($gudang->id, 'Slip Gaji Dibayar', Mockery::type('string'), Mockery::subset([
                'type' => 'payroll_paid',
                'reference_id' => (string) $payroll->id,
                'target_route' => '/finance/payroll-history',
            ]));

        app(PayrollService::class)->processPayment($payroll, $finance->id);
    }
}
