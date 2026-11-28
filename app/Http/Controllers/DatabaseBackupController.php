<?php

namespace App\Http\Controllers;

use App\Services\DatabaseBackups;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DatabaseBackupController extends Controller
{
    public function index(DatabaseBackups $backups): View
    {
        return view('backups.index', [
            'source' => $backups->source(),
            'backups' => $backups->all(),
        ]);
    }

    public function store(DatabaseBackups $backups): RedirectResponse
    {
        $backups->create();

        return to_route('backups.index')->with('status', 'Backup berhasil dibuat.');
    }

    public function download(DatabaseBackups $backups, string $backup): BinaryFileResponse
    {
        $file = $backups->info($backup);
        $response = response()->download($file['path'], $file['filename'], ['Content-Type' => 'application/octet-stream']);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function confirm(DatabaseBackups $backups, string $backup): View
    {
        return view('backups.confirm', ['backup' => $backups->info($backup)]);
    }

    public function restore(DatabaseBackups $backups, string $backup): RedirectResponse
    {
        $result = $backups->restore($backup);

        return to_route('backups.index')->with([
            'status' => 'Pemulihan berhasil.',
            'restored_database' => $result['target'],
        ]);
    }
}
