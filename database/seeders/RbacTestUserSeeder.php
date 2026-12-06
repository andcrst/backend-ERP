<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

/**
 * Akun pengujian RBAC untuk 5 peran operasional Dobrak Mandiri ERP.
 *
 * Karena skema `users.role` menggunakan 4 nilai ENUM (OWNER, FINANCE, GUDANG, KASIR),
 * akun Kurir / Driver (Logistik) dipetakan ke `UserRole::Gudang` (`warehouse`)
 * yang membawahi modul pengantaran. Seeder bersifat idempoten.
 */
class RbacTestUserSeeder extends Seeder
{
    private const DEFAULT_PASSWORD = 'password123';

    /**
     * Daftar akun awal pengujian RBAC.
     *
     * @return list<array{name: string, email: string, password: string, role: UserRole}>
     */
    public static function accounts(): array
    {
        return [
            [
                'name' => 'Kasir Utama',
                'email' => 'kasir@dobrakmandiri.id',
                'password' => self::DEFAULT_PASSWORD,
                'role' => UserRole::Kasir,
            ],
            [
                'name' => 'Budi Gudang',
                'email' => 'gudang@dobrakmandiri.id',
                'password' => self::DEFAULT_PASSWORD,
                'role' => UserRole::Gudang,
            ],
            [
                'name' => 'Andi Driver',
                'email' => 'driver@dobrakmandiri.id',
                'password' => self::DEFAULT_PASSWORD,
                'role' => UserRole::Gudang,
            ],
            [
                'name' => 'Siti Keuangan',
                'email' => 'finance@dobrakmandiri.id',
                'password' => self::DEFAULT_PASSWORD,
                'role' => UserRole::Finance,
            ],
            [
                'name' => 'Kevin Owner',
                'email' => 'owner@dobrakmandiri.id',
                'password' => self::DEFAULT_PASSWORD,
                'role' => UserRole::Owner,
            ],
        ];
    }

    public function run(): void
    {
        $this->ensureRolesExist();

        DB::transaction(function (): void {
            foreach (self::accounts() as $account) {
                /** @var User $user */
                $user = User::withTrashed()->firstOrNew(['email' => $account['email']]);

                if ($user->trashed()) {
                    $user->restore();
                }

                $user->fill([
                    'name' => $account['name'],
                    'email' => $account['email'],
                    'password' => Hash::make($account['password']),
                    'role' => $account['role']->value,
                    'is_active' => true,
                ]);

                $user->save();
                $user->syncRoleFromColumn();
            }
        });
    }

    private function ensureRolesExist(): void
    {
        $expectedRoles = UserRole::spatieNames();

        $existingCount = Role::query()
            ->where('guard_name', 'web')
            ->whereIn('name', $expectedRoles)
            ->count();

        if ($existingCount < count($expectedRoles)) {
            $this->call(RolePermissionSeeder::class);
        }
    }
}
