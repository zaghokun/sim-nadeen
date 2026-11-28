<?php

namespace App\Http\Controllers;

use App\Services\ImportWorkbook;
use App\Services\LegacyImport;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportController extends Controller
{
    private const DIRECTORY = 'impor-pratinjau';

    private const SESSION_KEY = 'import_preview';

    public function index(Request $request): View
    {
        $preview = $request->session()->get(self::SESSION_KEY);
        if ($preview && $preview['expires'] <= now()->timestamp) {
            $this->discard($request);
            $preview = null;
        }

        return view('imports.index', [
            'review' => $preview ?? $request->session()->get('import_result'),
        ]);
    }

    public function template(ImportWorkbook $workbook): StreamedResponse
    {
        return response()->streamDownload(fn () => $workbook->writeTemplate('php://output'), 'template-impor-nadeen.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function preview(Request $request, LegacyImport $import): RedirectResponse|Response
    {
        $this->discard($request);
        $data = $request->validate([
            'dataset' => LegacyImport::DATASET_RULES,
            'workbook' => ['required', 'file', 'extensions:xlsx', 'max:9765.625'],
        ], [
            'workbook.required' => 'Pilih berkas Excel .xlsx.',
            'workbook.extensions' => 'Gunakan berkas Excel .xlsx.',
            'workbook.max' => 'Ukuran berkas maksimal 10 MB.',
        ]);

        $disk = Storage::disk('local');
        $cutoff = now()->subMinutes(35)->timestamp;
        foreach ($disk->files(self::DIRECTORY) as $file) {
            $modified = @filemtime($disk->path($file));
            if ($modified !== false && $modified < $cutoff) {
                $disk->delete($file);
            }
        }

        $token = (string) Str::uuid();
        $file = $data['workbook']->storeAs(self::DIRECTORY, $token.'.xlsx', 'local');
        if ($file === false) {
            throw ValidationException::withMessages(['workbook' => 'Unggahan gagal disimpan. Coba lagi.']);
        }

        $review = [
            'dataset' => strtolower($data['dataset']),
            'filename' => $data['workbook']->getClientOriginalName(),
        ];
        try {
            $review += $this->run($import, $file, $review['dataset'], $request->user()->id, false);
            if ($review['errors']) {
                return response()->view('imports.index', ['review' => $review], 422);
            }
            if (array_sum(array_column($review['counts'], 'baru')) === 0) {
                return to_route('imports.index')->with('import_result', $review);
            }

            $request->session()->put(self::SESSION_KEY, $review + [
                'actor' => $request->user()->id,
                'expires' => now()->addMinutes(30)->timestamp,
                'token' => $token,
                'file' => $file,
            ]);

            return to_route('imports.index');
        } finally {
            if ($request->session()->get(self::SESSION_KEY.'.token') !== $token) {
                $disk->delete($file);
            }
        }
    }

    public function apply(Request $request, LegacyImport $import): RedirectResponse|Response
    {
        $data = $request->validate(['token' => ['required', 'uuid']]);
        $preview = $request->session()->get(self::SESSION_KEY);
        if (! $preview || $preview['token'] !== $data['token'] || $preview['actor'] !== $request->user()->id) {
            return to_route('imports.index')->withErrors(['preview' => 'Gunakan pratinjau terbaru dari sesi ini sebelum menyimpan.']);
        }
        if ($preview['expires'] <= now()->timestamp || ! Storage::disk('local')->exists($preview['file'])) {
            $this->discard($request);

            return to_route('imports.index')->withErrors(['preview' => 'Pratinjau sudah berakhir. Unggah ulang berkas.']);
        }

        try {
            $result = $this->run($import, $preview['file'], $preview['dataset'], $request->user()->id, true);
            $review = $result + ['dataset' => $preview['dataset'], 'filename' => $preview['filename']];

            if ($review['errors']) {
                return response()->view('imports.index', ['review' => $review], 422);
            }

            return to_route('imports.index')->with('import_result', $review);
        } finally {
            $this->discard($request);
        }
    }

    private function discard(Request $request): void
    {
        if ($preview = $request->session()->pull(self::SESSION_KEY)) {
            Storage::disk('local')->delete($preview['file']);
        }
    }

    private function run(LegacyImport $import, string $file, string $dataset, int $actor, bool $apply): array
    {
        try {
            return $import->run(Storage::disk('local')->path($file), $dataset, $actor, $apply);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['workbook' => $exception->getMessage()]);
        } catch (SpreadsheetException) {
            throw ValidationException::withMessages(['workbook' => 'Berkas Excel tidak dapat dibaca. Simpan ulang sebagai .xlsx dari template.']);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['dataset' => 'Impor dengan nama kelompok ini sedang diproses. Tunggu sebentar dan coba lagi.']);
        }
    }
}
