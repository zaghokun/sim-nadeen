<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\ImportWorkbook;
use App\Services\LegacyImport;
use App\Support\BusinessDate;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class LegacyImportTest extends TestCase
{
    use DatabaseTransactions;

    public function test_excel_preview_apply_sources_and_retry(): void
    {
        (new DatabaseSeeder)->run();
        $actor = $this->actor();
        $today = BusinessDate::today();
        $file = $this->workbook([
            'pelanggan' => [['c1', '', 'Pelanggan Impor Uji', '', '', '']],
            'supplier' => [['s1', '', 'Supplier Impor Uji', '', '', 'Kayu']],
            'produk' => [['p1', 'IMPOR-TEST-P1', 'Kursi Impor Uji', 'Kursi', '', '300000', '1']],
            'bahan' => [['b1', 'IMPOR-TEST-B1', 'Kayu Impor Uji', 'Kayu', 'm', '1.5']],
            'hpp' => [['h1', 'p1', $today, '100000', '50000', '25000', '20']],
            'lot' => [['l1', 'barang', 'p1', $today, '2', '220000', 'layak', 'Saldo awal barang']],
            'pesanan' => [['o1', 'c1', $today, 'konfirmasi', '0', '']],
            'rincian' => [['d1', 'o1', 'p1', '1', 'stok', '300000']],
            'pembelian' => [['pb1', 's1', 'b1', '', $today, 'IMPOR-KUITANSI-UJI', '5', '50000', 'Tunai']],
            'pembayaran' => [['pm1', 'o1', $today, '300000', 'Transfer']],
            'kas' => [
                ['k1', 'PENJUALAN', $today, 'masuk', '300000', 'Kas pembayaran lama', '0', 'pembayaran', 'pm1'],
                ['k2', 'BAHAN_BAKU', $today, 'keluar', '50000', 'Kas pembelian lama', '0', 'pembelian', 'pb1'],
                ['k3', 'OPERASIONAL', $today, 'keluar', '3000', 'Pengeluaran manual uji', '0', '', ''],
            ],
        ]);

        try {
            $import = app(LegacyImport::class);
            $plainPreview = $import->run($file, 't08-uji', $actor->id, false);
            $this->assertSame([], $plainPreview['errors']);
            $this->assertFalse($plainPreview['saved']);
            $this->assertDatabaseMissing('bahan_baku', ['kode' => 'IMPOR-TEST-B1']);
            $this->assertSame(0, DB::table('batch_impor')->where('dataset', 't08-uji')->count());

            $result = $import->run($file, 't08-uji', $actor->id, true);
            $this->assertSame([], $result['errors']);
            $this->assertTrue($result['saved']);
            $this->assertSame(3, DB::table('transaksi_kas')->where('pembuat_id', $actor->id)->count());
            $this->assertDatabaseHas('pesanan', ['pembuat_id' => $actor->id, 'status_bayar' => 'lunas']);
            $this->assertDatabaseHas('detail_pesanan', ['kode_produk' => 'IMPOR-TEST-P1', 'hpp_aktual' => '110000.00']);
            $this->assertDatabaseHas('baris_impor', ['dataset' => 't08-uji', 'lembar' => 'kas', 'kunci_sumber' => 'k1']);

            $retry = $import->run($file, 't08-uji', $actor->id, true);
            $this->assertSame([], $retry['errors']);
            $this->assertSame(['baru' => 0, 'sudah' => 3], $retry['counts']['kas']);
            $this->assertSame(3, DB::table('transaksi_kas')->where('pembuat_id', $actor->id)->count());
        } finally {
            unlink($file);
        }
    }

    public function test_ambiguous_historical_row_holds_the_entire_batch(): void
    {
        (new DatabaseSeeder)->run();
        $actor = $this->actor();
        $file = $this->workbook([
            'pelanggan' => [['c1', '', 'Pelanggan Implikasi Ditahan', '', '', '']],
            'kas' => [['k1', 'OPERASIONAL', '', 'keluar', '15000', 'Tanggal belum diketahui', '0', '', '']],
        ]);

        try {
            $result = app(LegacyImport::class)->run($file, 't08-tahan', $actor->id, true);
            $this->assertFalse($result['saved']);
            $this->assertStringContainsString('kas baris 2', $result['errors'][0]);
            $this->assertDatabaseMissing('pelanggan', ['nama' => 'Pelanggan Implikasi Ditahan']);
            $this->assertDatabaseHas('batch_impor', ['dataset' => 't08-tahan', 'status' => 'ditahan']);
        } finally {
            unlink($file);
        }
    }

    public function test_admin_downloads_previews_and_saves_the_same_workbook_from_the_web(): void
    {
        Storage::fake('local');
        $actor = $this->actor();
        $this->actingAs($actor)->withSession(['account_version' => $actor->versi_sesi]);

        $template = $this->get('/impor-excel/template')->assertOk()->assertDownload('template-impor-nadeen.xlsx');
        $this->assertStringStartsWith('PK', $template->streamedContent());
        $path = $this->workbook(['pelanggan' => [['c1', '', 'Pelanggan Web Impor', '', '', '']]]);

        try {
            $source = fn () => [
                'dataset' => 'web-impor',
                'workbook' => UploadedFile::fake()->createWithContent('pelanggan.xlsx', file_get_contents($path)),
            ];
            $this->post('/impor-excel/pratinjau', $source())->assertRedirect('/impor-excel')->assertSessionHas('import_preview');
            $preview = session('import_preview');
            Storage::disk('local')->assertExists($preview['file']);
            $this->get('/impor-excel')->assertOk()->assertSee('Data belum disimpan.')->assertSee('Simpan 1 baris');
            $this->assertDatabaseMissing('pelanggan', ['nama' => 'Pelanggan Web Impor']);

            $this->post('/impor-excel/simpan', ['token' => (string) Str::uuid()])
                ->assertRedirect('/impor-excel')->assertSessionHasErrors('preview');
            $this->assertDatabaseMissing('pelanggan', ['nama' => 'Pelanggan Web Impor']);

            $this->post('/impor-excel/simpan', ['token' => $preview['token'], 'dataset' => 'web-lain'])
                ->assertRedirect('/impor-excel')->assertSessionMissing('import_preview');
            $this->get('/impor-excel')->assertOk()->assertSee('Impor tersimpan');
            $this->assertDatabaseHas('pelanggan', ['nama' => 'Pelanggan Web Impor']);
            $this->assertDatabaseHas('baris_impor', ['dataset' => 'web-impor', 'kunci_sumber' => 'c1']);
            Storage::disk('local')->assertMissing($preview['file']);

            $this->post('/impor-excel/pratinjau', $source())->assertRedirect('/impor-excel')->assertSessionMissing('import_preview');
            $this->get('/impor-excel')->assertOk()->assertSee('Semua baris sudah dipetakan');
            $this->assertSame(1, DB::table('pelanggan')->where('nama', 'Pelanggan Web Impor')->count());
        } finally {
            unlink($path);
        }
    }

    public function test_web_import_rejects_staff_invalid_workbooks_and_expired_previews(): void
    {
        Storage::fake('local');
        $staff = $this->actor(UserRole::Production);
        $this->actingAs($staff)->withSession(['account_version' => $staff->versi_sesi]);
        $this->get('/impor-excel')->assertForbidden();
        $this->get('/impor-excel/template')->assertForbidden();
        $this->post('/impor-excel/pratinjau')->assertForbidden();
        $this->post('/impor-excel/simpan')->assertForbidden();

        $actor = $this->actor();
        $this->actingAs($actor)->withSession(['account_version' => $actor->versi_sesi]);
        $this->from('/impor-excel')->post('/impor-excel/pratinjau', [
            'dataset' => 'web-impor',
            'workbook' => UploadedFile::fake()->createWithContent('rusak.xlsx', 'Bukan Excel'),
        ])->assertRedirect('/impor-excel')->assertSessionHasErrors('workbook');
        $this->assertSame([], Storage::disk('local')->files('impor-pratinjau'));

        $invalid = $this->workbook([
            'pelanggan' => [['c1', '', 'Pelanggan Ditahan', '', '', '']],
            'kas' => [['k1', 'OPERASIONAL', '', 'keluar', 15000, 'Tanggal kosong']],
        ]);
        $valid = $this->workbook(['pelanggan' => [['c1', '', 'Pelanggan Kedaluwarsa', '', '', '']]]);
        try {
            $this->post('/impor-excel/pratinjau', [
                'dataset' => 'web-tahan',
                'workbook' => UploadedFile::fake()->createWithContent('tahan.xlsx', file_get_contents($invalid)),
            ])->assertUnprocessable()->assertSee('kas baris 2')->assertDontSee('Simpan 1 baris')->assertSessionMissing('import_preview');
            $this->assertDatabaseMissing('pelanggan', ['nama' => 'Pelanggan Ditahan']);

            $this->post('/impor-excel/pratinjau', [
                'dataset' => 'web-lama',
                'workbook' => UploadedFile::fake()->createWithContent('lama.xlsx', file_get_contents($valid)),
            ])->assertRedirect('/impor-excel');
            $preview = session('import_preview');
            $this->travel(31)->minutes();
            $this->post('/impor-excel/simpan', ['token' => $preview['token']])
                ->assertRedirect('/impor-excel')->assertSessionHasErrors('preview')->assertSessionMissing('import_preview');
            $this->assertDatabaseMissing('pelanggan', ['nama' => 'Pelanggan Kedaluwarsa']);
            Storage::disk('local')->assertMissing($preview['file']);
        } finally {
            $this->travelBack();
            unlink($invalid);
            unlink($valid);
        }
    }

    private function actor(UserRole $role = UserRole::Admin): User
    {
        return User::create([
            'nama' => 'Admin impor uji', 'username' => 'impor-'.Str::lower(Str::random(8)),
            'password_hash' => Str::random(30), 'peran' => $role,
        ]);
    }

    private function workbook(array $rows): string
    {
        $path = storage_path('framework/testing/'.Str::uuid().'.xlsx');
        $this->assertSame(0, Artisan::call('nadeen:template-impor', ['berkas' => $path]));
        $book = IOFactory::load($path);
        $this->assertSame(array_keys(ImportWorkbook::COLUMNS), $book->getSheetNames());
        foreach ($rows as $name => $data) {
            $book->getSheetByName($name)->fromArray($data, null, 'A2', true);
        }
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }
}
