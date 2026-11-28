<x-workspace title="Cadangan Database">
    <header class="page-header">
        <div>
            <h1>Cadangan Database</h1>
            @if ($source)
                <p class="form-intro">Database aktif <strong>{{ $source }}</strong></p>
            @else
                <p class="form-intro">Hubungkan aplikasi ke MySQL lokal melalui TCP untuk membuat backup.</p>
            @endif
        </div>
        @if ($source)
            <form method="post" action="{{ route('backups.store') }}">
                @csrf
                <button class="button button-primary" type="submit" data-pending-label="Membuat backup…">Buat backup</button>
            </form>
        @endif
    </header>

    @if (session('restored_database'))
        <dl class="operation-summary">
            <div><dt>Database hasil pemulihan</dt><dd>{{ session('restored_database') }}</dd></div>
        </dl>
    @endif

    @if ($source)
        <section class="operation-section" aria-labelledby="daftar-cadangan">
            <h2 id="daftar-cadangan">Daftar backup</h2>
            <p>Pulihkan backup ke database baru untuk memeriksa akun, pesanan, jurnal, dan stok yang tersimpan.</p>
            <x-ledger label="Daftar backup database" :headers="['Waktu dibuat', 'Ukuran', 'File', 'Pemulihan']"
                :rows="collect($backups)->map(fn ($backup) => [
                    $backup['created'],
                    ['label' => number_format($backup['size'] / 1024, 1, ',', '.') . ' KB', 'number' => true],
                    ['label' => 'Unduh SQL', 'url' => route('backups.download', $backup['id'])],
                    ['label' => 'Pulihkan', 'url' => route('backups.confirm', $backup['id'])],
                ])">
                Belum ada backup. Klik Buat backup untuk menyimpan salinan pertama.
            </x-ledger>
        </section>
    @endif
</x-workspace>
