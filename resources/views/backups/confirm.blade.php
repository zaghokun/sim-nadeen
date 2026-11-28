<x-workspace title="Pulihkan backup">
    <header class="page-header">
        <div>
            <h1>Pulihkan backup</h1>
            <p class="form-intro">Salinan akan dimuat ke database baru. Aplikasi tetap memakai database aktif.</p>
        </div>
    </header>

    <form class="editor" method="post" action="{{ route('backups.restore', $backup['id']) }}">
        @csrf
        <dl class="operation-summary compact-summary">
            <div><dt>Waktu backup</dt><dd>{{ $backup['created'] }}</dd></div>
            <div><dt>Database tujuan</dt><dd>{{ $backup['target'] }}</dd></div>
        </dl>
        <div class="form-actions">
            <button class="button button-primary" type="submit" data-pending-label="Memulihkan…">Pulihkan ke database baru</button>
            <a class="button button-secondary" href="{{ route('backups.index') }}">Batal</a>
        </div>
    </form>
</x-workspace>
