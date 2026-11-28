<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class DatabaseBackupsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_staff_cannot_manage_database_backups(): void
    {
        $this->login(UserRole::Production);
        $backup = '/cadangan-database/20261128_120000_123456789abc';

        $this->get('/cadangan-database')->assertForbidden();
        $this->post('/cadangan-database')->assertForbidden();
        $this->get($backup.'/unduh')->assertForbidden();
        $this->get($backup.'/pulihkan')->assertForbidden();
        $this->post($backup.'/pulihkan')->assertForbidden();
    }

    public function test_restore_accepts_only_managed_backups_with_a_valid_signature(): void
    {
        $this->login(UserRole::Admin);
        $disk = Storage::fake('local');
        $directory = 'cadangan-mysql/'.DB::connection()->getDatabaseName();
        $id = '20261128_120000_123456789abc';
        $path = '/cadangan-database/'.$id;
        $disk->put($directory.'/manual.sql', '-- A file outside the managed backup list');
        $this->get('/cadangan-database')->assertOk()->assertSee('Belum ada backup');
        $this->post('/cadangan-database/manual/pulihkan')->assertNotFound();
        $this->get($path.'/unduh')->assertNotFound();

        $disk->put($directory.'/'.$id.'.sql', '-- altered dump');
        $disk->put($directory.'/'.$id.'.sha256', str_repeat('0', 64));
        $this->get($path.'/pulihkan')->assertOk()->assertSee('sim_nadeen_restore_'.$id);
        $this->from($path.'/pulihkan')->post($path.'/pulihkan', ['database' => DB::connection()->getDatabaseName()])
            ->assertRedirect($path.'/pulihkan')->assertSessionHasErrors('backup');
        $this->assertFalse(DB::table('information_schema.SCHEMATA')->where('SCHEMA_NAME', 'sim_nadeen_restore_'.$id)->exists());
    }

    private function login(UserRole $role): void
    {
        $user = User::create([
            'nama' => 'Pengguna cadangan uji',
            'username' => 'backup-'.Str::lower(Str::random(8)),
            'password_hash' => Str::random(30),
            'peran' => $role,
        ]);
        $this->actingAs($user)->withSession(['account_version' => $user->versi_sesi]);
    }
}
