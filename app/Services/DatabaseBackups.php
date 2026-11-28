<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

class DatabaseBackups
{
    public const ID_PATTERN = '[0-9]{8}_[0-9]{6}_[0-9a-f]{12}';

    public function source(): ?string
    {
        $config = DB::connection()->getConfig();
        if ($config['driver'] !== 'mysql' || ! in_array($config['host'] ?? null, ['127.0.0.1', 'localhost', '::1'], true)
            || ! empty($config['unix_socket']) || ! preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $config['database'] ?? '')) {
            return null;
        }

        return $config['database'];
    }

    public function all(): array
    {
        if ($this->source() === null) {
            return [];
        }
        $directory = $this->directory();
        $files = Storage::disk('local')->files($directory);
        rsort($files);
        $backups = [];
        foreach ($files as $file) {
            $id = basename($file, '.sql');
            if (str_ends_with($file, '.sql') && preg_match('/\A'.self::ID_PATTERN.'\z/', $id)
                && Storage::disk('local')->exists($directory.'/'.$id.'.sha256')) {
                $backups[] = $this->info($id);
            }
        }

        return $backups;
    }

    public function info(string $id): array
    {
        abort_unless(preg_match('/\A'.self::ID_PATTERN.'\z/', $id), 404);
        $disk = Storage::disk('local');
        $file = $this->directory().'/'.$id.'.sql';
        abort_unless($disk->exists($file) && $disk->exists($this->signaturePath($id)), 404);

        return [
            'id' => $id,
            'filename' => 'sim-nadeen-'.$id.'.sql',
            'path' => $disk->path($file),
            'created' => substr($id, 0, 4).'-'.substr($id, 4, 2).'-'.substr($id, 6, 2)
                .' '.substr($id, 9, 2).':'.substr($id, 11, 2).':'.substr($id, 13, 2).' WIB',
            'size' => $disk->size($file),
            'target' => 'sim_nadeen_restore_'.$id,
        ];
    }

    public function create(): array
    {
        $connection = $this->localConnection();
        $source = $connection['database'];

        return $this->exclusive($source, function () use ($source, $connection): array {
            $id = now('Asia/Jakarta')->format('Ymd_His').'_'.bin2hex(random_bytes(6));
            $disk = Storage::disk('local');
            $directory = $this->directory();
            $disk->makeDirectory($directory);
            $file = $directory.'/'.$id.'.sql';
            $temp = $disk->path($file.'.part');
            $signature = $this->signaturePath($id);

            try {
                $this->run('mysqldump', $connection, [
                    '--single-transaction', '--quick', '--no-tablespaces', '--set-gtid-purged=OFF',
                    '--skip-lock-tables', '--skip-add-locks', '--skip-add-drop-table', '--hex-blob',
                    '--result-file='.$temp, $source,
                ], 'Pembuatan backup');

                if (! is_file($temp) || filesize($temp) === 0
                    || ! $disk->put($signature, $this->sign($id, $temp))
                    || ! $disk->move($file.'.part', $file)) {
                    $this->fail('Backup gagal disimpan. Periksa ruang kosong dan izin folder storage.');
                }
            } finally {
                $disk->delete($file.'.part');
                if (! $disk->exists($file)) {
                    $disk->delete($signature);
                }
            }

            return $this->info($id);
        });
    }

    public function restore(string $id): array
    {
        $connection = $this->localConnection();

        return $this->exclusive($connection['database'], function () use ($id, $connection): array {
            $backup = $this->info($id);
            $signature = Storage::disk('local')->get($this->signaturePath($id));
            if (! is_string($signature) || ! hash_equals($signature, $this->sign($id, $backup['path']))) {
                $this->fail('Isi backup berubah atau file rusak. Pilih cadangan lain.');
            }
            $target = $backup['target'];
            $database = DB::connection();
            if ($database->table('information_schema.SCHEMATA')->where('SCHEMA_NAME', $target)->exists()) {
                $this->fail('Database tujuan '.$target.' sudah ada. Pilih cadangan lain.');
            }
            $input = fopen($backup['path'], 'rb');
            if ($input === false) {
                $this->fail('File backup tidak dapat dibaca.');
            }

            $created = false;
            try {
                $database->statement("CREATE DATABASE `{$target}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
                $created = true;

                $this->run('mysql', $connection, [
                    '--batch', '--binary-mode', '--skip-reconnect', '--local-infile=0', '--database='.$target,
                ], 'Pemulihan backup', $input);
            } catch (Throwable $exception) {
                if ($created) {
                    try {
                        $database->statement("DROP DATABASE `{$target}`");
                    } catch (Throwable $cleanup) {
                        report($cleanup);
                        $this->fail('Pemulihan terhenti. Periksa database tujuan '.$target.' karena salinannya mungkin belum lengkap.');
                    }
                    throw $exception;
                }
                report($exception);
                $this->fail('Database tujuan gagal dibuat. Periksa izin CREATE DATABASE pada akun MySQL aplikasi.');
            } finally {
                fclose($input);
            }

            return $backup;
        });
    }

    private function directory(): string
    {
        return 'cadangan-mysql/'.$this->localConnection()['database'];
    }

    private function signaturePath(string $id): string
    {
        return $this->directory().'/'.$id.'.sha256';
    }

    private function sign(string $id, string $file): string
    {
        return hash_hmac('sha256', $this->directory().'/'.$id.':'.hash_file('sha256', $file), (string) config('app.key'));
    }

    private function localConnection(): array
    {
        if ($this->source() === null) {
            $this->fail('Cadangan web memerlukan database MySQL lokal melalui TCP.');
        }

        return DB::connection()->getConfig();
    }

    private function exclusive(string $database, callable $action): array
    {
        $result = Cache::lock('cadangan-mysql:'.$database, 240)->get($action);
        if ($result === false) {
            $this->fail('Backup atau pemulihan lain sedang berjalan. Tunggu sampai selesai.');
        }

        return $result;
    }

    private function run(string $program, array $connection, array $args, string $action, mixed $input = null): void
    {
        $binary = $program.(PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        $directory = config('backups.mysql_bin');
        $executable = $directory
            ? rtrim($directory, '/\\').DIRECTORY_SEPARATOR.$binary
            : (new ExecutableFinder)->find($binary);
        if (! $executable || ! is_file($executable) || ! function_exists('proc_open')) {
            $this->fail($binary.' tidak tersedia untuk PHP. Periksa PATH atau pengaturan NADEEN_MYSQL_BIN.');
        }

        $password = (string) ($connection['password'] ?? '');
        $options = null;
        try {
            $flags = ['--no-defaults', '--no-login-paths', '--skip-password'];
            if ($password !== '') {
                $options = tempnam(sys_get_temp_dir(), 'nadeen-mysql-');
                if (! $options || File::put($options, "[client]\npassword=\"".addcslashes($password, "\\\"\b\t\n\r")."\"\n") === false) {
                    $this->fail('Konfigurasi sementara MySQL gagal dibuat.');
                }
                $flags = ['--defaults-file='.$options, '--no-login-paths'];
            }
            $environment = ['MYSQL_PWD' => false];
            if (PHP_OS_FAMILY === 'Windows') {
                $environment['SystemRoot'] = getenv('SystemRoot') ?: getenv('WINDIR');
            }
            $process = new Process([
                $executable, ...$flags, '--protocol=TCP', '--host='.$connection['host'],
                '--port='.(int) ($connection['port'] ?? 3306), '--user='.$connection['username'],
                '--default-character-set=utf8mb4', ...$args,
            ], base_path(), $environment, input: $input, timeout: 90);
            if ($process->run() !== 0) {
                logger()->warning('Alat cadangan MySQL gagal.', ['program' => $program, 'exit' => $process->getExitCode()]);
                $this->fail($action.' gagal. Periksa koneksi, izin MySQL, dan ruang penyimpanan.');
            }
        } catch (ExceptionInterface) {
            $this->fail($action.' terhenti. Periksa akses alat MySQL dan waktu proses.');
        } finally {
            if ($options) {
                File::delete($options);
            }
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['backup' => $message]);
    }
}
