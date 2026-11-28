<x-workspace title="Impor Excel">
    <header class="page-header">
        <div>
            <h1>Impor Excel</h1>
            <p class="form-intro">Impor beberapa jenis data sekaligus dari satu workbook.</p>
        </div>
        <a class="button button-secondary" href="{{ route('imports.template') }}">Unduh template Excel</a>
    </header>

    @if ($review)
        @php
            $counts = array_filter($review['counts'], fn ($count) => $count['baru'] || $count['sudah']);
            $rows = array_sum(array_column($counts, 'baru'));
        @endphp
        <section class="operation-section" aria-labelledby="hasil-impor">
            <h2 id="hasil-impor">{{ $review['saved'] ? 'Impor tersimpan' : 'Hasil pratinjau' }}</h2>
            <p class="import-filename"><strong>{{ $review['filename'] }}</strong> · {{ $review['dataset'] }}</p>
            @if ($review['errors'])
                <div class="notice notice-error" role="alert">
                    <p>Impor ditahan. Perbaiki baris berikut, lalu unggah kembali.</p>
                    <ul>@foreach ($review['errors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
                </div>
            @elseif ($review['saved'])
                <p role="status">{{ $rows }} baris baru berhasil diproses.</p>
            @elseif ($rows)
                <p>Pratinjau siap. Data belum disimpan.</p>
            @elseif ($counts)
                <p>Semua baris sudah dipetakan pada kelompok data ini.</p>
            @else
                <p>Workbook masih kosong. Isi minimal satu baris di bawah header.</p>
            @endif

            @if ($counts)
                <x-ledger label="Ringkasan impor per lembar"
                    :headers="['Lembar', 'Baris baru', 'Sudah dipetakan']"
                    :rows="collect($counts)->map(fn ($count, $sheet) => [$sheet, $count['baru'], $count['sudah']])->values()" />
            @endif

            @isset($review['token'])
                <form class="form-actions" method="post" action="{{ route('imports.apply') }}">
                    @csrf
                    <input type="hidden" name="token" value="{{ $review['token'] }}">
                    <button class="button button-primary" type="submit">Simpan {{ $rows }} baris</button>
                </form>
            @endisset
        </section>
    @endif

    <section class="operation-section" aria-labelledby="unggah-impor">
        <h2 id="unggah-impor">Unggah workbook</h2>
        <p>Isi lembar yang diperlukan. Jurnal untuk pembelian dan pembayaran dibuat otomatis dari lembar sumber.</p>
        <form class="editor" method="post" action="{{ route('imports.preview') }}" enctype="multipart/form-data">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="dataset">Nama kelompok data</label>
                    <input id="dataset" name="dataset" value="{{ old('dataset', $review['dataset'] ?? 'histori') }}"
                        maxlength="60" required aria-describedby="dataset-hint" @error('dataset') aria-invalid="true" @enderror>
                    <small id="dataset-hint" class="field-hint">Pakai nama yang sama saat mengimpor ulang data dari sumber yang sama.</small>
                </div>
                <div class="field">
                    <label for="workbook">Berkas Excel</label>
                    <input id="workbook" name="workbook" type="file" accept=".xlsx" required
                        aria-describedby="workbook-hint" @error('workbook') aria-invalid="true" @enderror>
                    <small id="workbook-hint" class="field-hint">.xlsx hingga 10 MB dan 5.000 baris</small>
                </div>
            </div>
            <div class="form-actions">
                <button class="button {{ isset($review['token']) ? 'button-secondary' : 'button-primary' }}" type="submit">Periksa berkas</button>
            </div>
        </form>
    </section>
</x-workspace>
