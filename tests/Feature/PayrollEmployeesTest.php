<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PayrollEmployeesTest extends TestCase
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
            $table->string('email');
            $table->string('phone')->nullable();
            $table->string('role');
            $table->boolean('is_active')->default(true);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('payrolls', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->integer('periode_bulan');
            $table->integer('periode_tahun');
            $table->decimal('gaji_pokok', 15, 2)->default(0);
            $table->decimal('total_insentif', 15, 2)->default(0);
            $table->decimal('total_potongan', 15, 2)->default(0);
            $table->decimal('gaji_bersih', 15, 2)->default(0);
            $table->string('nomor_slip');
            $table->string('status')->default('DRAFT');
            $table->timestamp('tanggal_dibayar')->nullable();
            $table->unsignedBigInteger('diproses_oleh')->nullable();
            $table->text('catatan')->nullable();
            $table->timestamps();
        });
        Schema::create('pengiriman', function (Blueprint $table): void {
            $table->id('id_pengiriman');
            $table->unsignedBigInteger('driver_id')->nullable();
            $table->unsignedBigInteger('assigned_by')->nullable();
            $table->string('nomor_pengiriman');
            $table->string('status');
            $table->timestamp('waktu_selesai')->nullable();
            $table->decimal('insentif_driver', 15, 2)->default(0);
        });
        Schema::create('pengaturan', function (Blueprint $table): void {
            $table->id('id_pengaturan');
            $table->string('kunci')->unique();
            $table->text('nilai')->nullable();
            $table->string('grup')->default('umum');
            $table->string('keterangan')->nullable();
            $table->timestamps();
        });
    }

    public function test_employee_directory_filters_role_and_aggregates_gudang_incentives_by_period(): void
    {
        config()->set('erp.payroll.insentif_per_pengiriman', 500);
        $kasir = DB::table('users')->insertGetId([
            'name' => 'Kasir Satu', 'email' => 'kasir@example.test', 'role' => 'KASIR', 'is_active' => true,
        ]);
        $driver = DB::table('users')->insertGetId([
            'name' => 'Driver Satu', 'email' => 'driver@example.test', 'role' => 'DRIVER', 'is_active' => true,
        ]);
        DB::table('users')->insert([
            'name' => 'Driver Nonaktif', 'email' => 'inactive@example.test', 'role' => 'DRIVER', 'is_active' => false,
        ]);

        DB::table('pengiriman')->insert([
            ['driver_id' => $driver, 'nomor_pengiriman' => 'DLV-202612-0001', 'status' => 'DELIVERED', 'waktu_selesai' => '2026-12-02 10:00:00', 'insentif_driver' => 1000],
            ['driver_id' => $driver, 'nomor_pengiriman' => 'DLV-202612-0002', 'status' => 'DELIVERED', 'waktu_selesai' => '2026-12-03 10:00:00', 'insentif_driver' => 0],
            ['driver_id' => $driver, 'nomor_pengiriman' => 'DLV-202611-0003', 'status' => 'DELIVERED', 'waktu_selesai' => '2026-11-30 10:00:00', 'insentif_driver' => 2000],
        ]);

        $this->withoutMiddleware();
        $kasirResponse = $this->getJson('/api/v1/finance/payroll/karyawan?role=KASIR&bulan=12&tahun=2026');
        $kasirResponse->assertOk()->assertJsonPath('data.available_roles.0', 'DRIVER');
        $kasirResponse->assertJsonPath('data.karyawan.0.id', $kasir);
        $kasirResponse->assertJsonPath('data.karyawan.0.jumlah_aktivitas', 0)->assertJsonPath('data.karyawan.0.total_insentif', 0);
        $kasirResponse->assertJsonCount(1, 'data.users');

        $semuaResponse = $this->getJson('/api/v1/finance/payroll/karyawan?role=Semua&bulan=12&tahun=2026');
        $semuaResponse->assertOk();
        $semuaResponse->assertJsonCount(2, 'data.data');
        $semuaResponse->assertJsonCount(2, 'data.users');

        $driverResponse = $this->getJson('/api/v1/finance/payroll/karyawan?role=DRIVER&bulan=12&tahun=2026');
        $driverResponse->assertOk()->assertJsonCount(1, 'data.karyawan')->assertJsonPath('data.karyawan.0.id', $driver);
        $driverResponse->assertJsonPath('data.karyawan.0.jumlah_aktivitas', 0)->assertJsonPath('data.karyawan.0.total_insentif', 0);

        $warehouse = DB::table('users')->insertGetId([
            'name' => 'Gudang Satu', 'email' => 'gudang@example.test', 'role' => 'GUDANG', 'is_active' => true,
        ]);
        DB::table('pengiriman')->insert([
            ['driver_id' => null, 'assigned_by' => $warehouse, 'nomor_pengiriman' => 'WH-001', 'status' => 'DELIVERED', 'waktu_selesai' => '2026-12-04 10:00:00', 'insentif_driver' => 1000],
            ['driver_id' => null, 'assigned_by' => $warehouse, 'nomor_pengiriman' => 'WH-002', 'status' => 'DELIVERED', 'waktu_selesai' => '2026-12-05 10:00:00', 'insentif_driver' => 0],
        ]);
        $warehouseResponse = $this->getJson('/api/v1/finance/payroll/karyawan?role=gudang&bulan=12&tahun=2026');
        $warehouseResponse->assertOk()->assertJsonCount(1, 'data.karyawan')->assertJsonPath('data.karyawan.0.id', $warehouse);
        $warehouseResponse->assertJsonPath('data.karyawan.0.jumlah_aktivitas', 2)->assertJsonPath('data.karyawan.0.total_insentif', 1500);
    }
}
