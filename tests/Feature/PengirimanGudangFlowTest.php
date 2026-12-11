<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PengirimanGudangFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('SQLite PDO driver is required for the isolated feature test.');
        }

        Carbon::setTestNow('2026-12-11 09:00:00');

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
            $table->boolean('is_verified')->default(false);
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('foto_pod')->nullable();
            $table->string('ttd_penerima')->nullable();
            $table->timestamp('waktu_berangkat')->nullable();
            $table->timestamp('waktu_selesai')->nullable();
            $table->text('catatan')->nullable();
            $table->timestamps();
        });

        Schema::create('payrolls', function (Blueprint $table): void {
            $table->id();
            $table->string('nomor_slip');
            $table->unsignedBigInteger('user_id');
            $table->integer('periode_bulan');
            $table->integer('periode_tahun');
            $table->decimal('gaji_pokok', 15, 2)->default(0);
            $table->decimal('total_insentif', 15, 2)->default(0);
            $table->decimal('total_potongan', 15, 2)->default(0);
            $table->decimal('gaji_bersih', 15, 2)->default(0);
            $table->string('status')->default('DRAFT');
            $table->timestamp('tanggal_dibayar')->nullable();
            $table->unsignedBigInteger('diproses_oleh')->nullable();
            $table->text('catatan')->nullable();
            $table->timestamps();
        });

        Schema::create('pengaturan', function (Blueprint $table): void {
            $table->id('id_pengaturan');
            $table->string('kunci')->unique();
            $table->text('nilai')->nullable();
            $table->string('grup')->default('umum');
            $table->string('keterangan')->nullable();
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

        // Tabel otorisasi Spatie agar middleware `role` diuji apa adanya.
        $migration = require database_path('migrations/2026_10_20_103921_create_permission_tables.php');
        $migration->up();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::findOrCreate('warehouse', 'web');
        Role::findOrCreate('finance', 'web');
        Role::findOrCreate('owner', 'web');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_gudang_can_claim_depart_deliver_and_receive_incentive(): void
    {
        config()->set('erp.payroll.insentif_per_pengiriman', 5000);
        Storage::fake('public');

        $gudang = $this->makeUser('Gudang Satu', 'gudang1@example.test', 'GUDANG', 'warehouse');
        $gudangLain = $this->makeUser('Gudang Dua', 'gudang2@example.test', 'GUDANG', 'warehouse');
        $finance = $this->makeUser('Finance Satu', 'finance@example.test', 'FINANCE', 'finance');

        $transaksiId = $this->makeTransaksi($gudang->id, 'INV-001');
        $pengirimanId = $this->makePengiriman($transaksiId, 7500);

        // 1) Klaim mandiri tanpa driver_id -> driver_id terisi user GUDANG login.
        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/gudang/pengiriman/{$pengirimanId}/assign")
            ->assertOk()
            ->assertJsonPath('data.driver_id', $gudang->id)
            ->assertJsonPath('data.assigned_by', $gudang->id);

        $this->assertDatabaseHas('pengiriman', [
            'id_pengiriman' => $pengirimanId,
            'driver_id' => $gudang->id,
            'assigned_by' => $gudang->id,
            'status' => 'MENUNGGU_KURIR',
        ]);
        $this->assertDatabaseHas('audit_log', [
            'aksi' => 'PENGIRIMAN_ASSIGN',
            'entitas_tipe' => 'pengiriman',
            'entitas_id' => $pengirimanId,
        ]);

        // Daftar pengiriman mengembalikan data penerima & barang lengkap.
        $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/pengiriman')
            ->assertOk()
            ->assertJsonPath('data.0.id_pengiriman', $pengirimanId)
            ->assertJsonPath('data.0.driver.id', $gudang->id)
            ->assertJsonPath('data.0.transaksi.pelanggan.nama_pelanggan', 'Pelanggan Uji')
            ->assertJsonPath('data.0.transaksi.detail.0.nama_produk_snapshot', 'Produk Uji')
            ->assertJsonPath('data.0.transaksi.detail_transaksi.0.nama_produk_snapshot', 'Produk Uji');

        // 2) Pengguna GUDANG lain tidak boleh mengambil pengiriman yang sudah diklaim.
        $this->actingAs($gudangLain, 'sanctum')
            ->postJson("/api/v1/gudang/pengiriman/{$pengirimanId}/assign")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Pengiriman ini sudah diambil oleh petugas lain.');

        // 2b) GUDANG tidak boleh mengirim/mengubah insentif_driver dari request payload.
        $otherTransaksi = $this->makeTransaksi($gudang->id, 'INV-003');
        $otherDelivery = $this->makePengiriman($otherTransaksi, 0);

        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/gudang/pengiriman/{$otherDelivery}/assign", ['insentif_driver' => 999999])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['insentif_driver']);

        // 2c) Target dengan role selain GUDANG ditolak.
        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/gudang/pengiriman/{$otherDelivery}/assign", ['driver_id' => $finance->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.driver_id.0', 'Role harus GUDANG.');

        // 3) Berangkat.
        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/driver/pengiriman/{$pengirimanId}/berangkat")
            ->assertOk()
            ->assertJsonPath('data.status', 'DALAM_PERJALANAN');

        $this->assertDatabaseHas('pengiriman', [
            'id_pengiriman' => $pengirimanId,
            'status' => 'DALAM_PERJALANAN',
        ]);
        $this->assertNotNull(DB::table('pengiriman')->where('id_pengiriman', $pengirimanId)->value('waktu_berangkat'));

        // 4) POD dengan foto & tanda tangan.
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+q3ZkAAAAASUVORK5CYII=');

        $this->actingAs($gudang, 'sanctum')
            ->post("/api/v1/driver/pengiriman/{$pengirimanId}/pod", [
                'foto_pod' => UploadedFile::fake()->image('bukti.jpg', 20, 20),
                'ttd_penerima' => 'data:image/png;base64,'.base64_encode($png),
                'catatan' => 'Diterima lengkap',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.status', 'DELIVERED');

        $delivery = DB::table('pengiriman')->where('id_pengiriman', $pengirimanId)->first();
        $this->assertSame('DELIVERED', $delivery->status);
        $this->assertFalse((bool) $delivery->is_verified);
        $this->assertNotNull($delivery->foto_pod);
        $this->assertNotNull($delivery->ttd_penerima);
        $this->assertNotNull($delivery->waktu_selesai);
        $this->assertDatabaseHas('audit_log', [
            'aksi' => 'PENGIRIMAN_POD',
            'entitas_tipe' => 'pengiriman',
            'entitas_id' => $pengirimanId,
        ]);

        // 5) Sebelum diverifikasi Finance, pengiriman DELIVERED belum dihitung ke insentif.
        $this->actingAs($finance, 'sanctum')
            ->getJson("/api/v1/finance/payroll/preview-insentif?user_id={$gudang->id}&bulan=12&tahun=2026")
            ->assertOk()
            ->assertJsonPath('data.jumlah_pengantaran', 0)
            ->assertJsonPath('data.total_insentif', 0);

        // Hanya role Finance yang boleh memverifikasi; status non-DELIVERED ditolak.
        $this->actingAs($gudang, 'sanctum')
            ->patchJson("/api/v1/pengiriman/{$pengirimanId}/verify")
            ->assertForbidden();

        $this->actingAs($finance, 'sanctum')
            ->patchJson("/api/v1/pengiriman/{$otherDelivery}/verify")
            ->assertStatus(422);

        $this->actingAs($finance, 'sanctum')
            ->patchJson("/api/v1/pengiriman/{$pengirimanId}/verify")
            ->assertOk()
            ->assertJsonPath('data.status', 'DELIVERED')
            ->assertJsonPath('data.is_verified', true)
            ->assertJsonPath('data.verified_by', $finance->id);

        $this->actingAs($finance, 'sanctum')
            ->patchJson("/api/v1/pengiriman/{$pengirimanId}/verify")
            ->assertStatus(422);

        $this->assertDatabaseHas('audit_log', [
            'aksi' => 'PENGIRIMAN_VERIFY',
            'entitas_tipe' => 'pengiriman',
            'entitas_id' => $pengirimanId,
        ]);

        // 6) Insentif GUDANG terhitung dari PengaturanService (5000) setelah verifikasi Finance.
        $this->actingAs($finance, 'sanctum')
            ->getJson("/api/v1/finance/payroll/preview-insentif?user_id={$gudang->id}&bulan=12&tahun=2026")
            ->assertOk()
            ->assertJsonPath('data.jumlah_pengantaran', 1)
            ->assertJsonPath('data.total_insentif', 5000);

        $this->actingAs($finance, 'sanctum')
            ->postJson('/api/v1/finance/payroll/generate', [
                'user_id' => $gudang->id,
                'periode_bulan' => 12,
                'periode_tahun' => 2026,
                'gaji_pokok' => 1000000,
            ])
            ->assertCreated()
            ->assertJsonPath('data.total_insentif', 5000)
            ->assertJsonPath('data.gaji_bersih', 1005000);

        // 6) Role non-GUDANG tetap tanpa insentif walau punya pengiriman selesai.
        $nonGudangTransaksi = $this->makeTransaksi($gudang->id, 'INV-002');
        $nonGudangDelivery = $this->makePengiriman($nonGudangTransaksi, 4000, $finance->id, 'DELIVERED');

        $this->assertDatabaseHas('pengiriman', ['id_pengiriman' => $nonGudangDelivery, 'driver_id' => $finance->id]);

        $this->actingAs($finance, 'sanctum')
            ->getJson("/api/v1/finance/payroll/preview-insentif?user_id={$finance->id}&bulan=12&tahun=2026")
            ->assertOk()
            ->assertJsonPath('data.total_insentif', 0);
    }

    private function makeUser(string $name, string $email, string $role, string $spatieRole): User
    {
        /** @var User $user */
        $user = User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => 'password',
            'role' => $role,
            'is_active' => true,
        ]);
        $user->assignRole($spatieRole);

        return $user;
    }

    private function makeTransaksi(int $userId, string $nomor): int
    {
        $pelangganId = DB::table('pelanggan')->insertGetId([
            'nama_pelanggan' => 'Pelanggan Uji',
            'telepon' => '08123456789',
            'alamat' => 'Jl. Uji No. 1',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $transaksiId = DB::table('transaksi')->insertGetId([
            'nomor_struk' => $nomor,
            'id_pengguna' => $userId,
            'id_pelanggan' => $pelangganId,
            'tanggal_transaksi' => now(),
            'total_pembayaran' => 100000,
            'jenis_pembayaran' => 'TUNAI',
            'status_pembayaran' => 'LUNAS',
            'jumlah_bayar' => 100000,
            'kembalian' => 0,
            'biaya_angkut' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('detail_transaksi')->insert([
            'id_transaksi' => $transaksiId,
            'id_produk' => 1,
            'jumlah' => 1,
            'status_barang' => 'DIAMBIL',
            'harga_satuan' => 100000,
            'nama_produk_snapshot' => 'Produk Uji',
            'harga_modal_snapshot' => 60000,
            'sub_total' => 100000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $transaksiId;
    }

    private function makePengiriman(int $transaksiId, float $insentif, ?int $driverId = null, string $status = 'MENUNGGU_KURIR'): int
    {
        return DB::table('pengiriman')->insertGetId([
            'nomor_pengiriman' => 'DLV-TEST-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'id_transaksi' => $transaksiId,
            'driver_id' => $driverId,
            'assigned_by' => null,
            'nama_penerima' => 'Pelanggan Uji',
            'telepon_penerima' => '08123456789',
            'alamat_tujuan' => 'Jl. Uji No. 1',
            'biaya_angkut' => 0,
            'insentif_driver' => $insentif,
            'status' => $status,
            'waktu_selesai' => $status === 'DELIVERED' ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
