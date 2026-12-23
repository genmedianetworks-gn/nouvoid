<?php

namespace App\Support\Ops;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PharData;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Cadangan database (pg_dump format custom) dan berkas privat, keduanya dienkripsi (libsodium
 * secretstream). manifest.json menyimpan angka pembanding untuk uji pulih, tanpa data pribadi.
 */
class Backup
{
    private const PREFIX = 'nouvoid-';

    private const CHUNK = 1024 * 1024;

    public function create(): string
    {
        [$root, $key] = [$this->root(), $this->key()];
        $folder = $root.'/'.self::PREFIX.now()->utc()->format('Ymd-His');
        $work = $this->workspace();
        try {
            File::ensureDirectoryExists($folder);
            // Satu snapshot untuk angka pembanding dan isi dump, walau aplikasi sedang dipakai.
            $manifest = DB::transaction(function () use ($work) {
                if (DB::transactionLevel() === 1) {
                    DB::statement('set transaction isolation level repeatable read');
                }
                $snapshot = DB::selectOne('select pg_export_snapshot() as id')->id;
                $this->run('pg_dump', ['--format=custom', '--no-owner', '--no-privileges', "--snapshot={$snapshot}", "--file={$work}/database.dump", $this->connection('database')]);

                return $this->figures(DB::connection()->getName());
            });
            $manifest['files'] = $this->archiveFiles("{$work}/files.tar");
            foreach (['database.dump', 'files.tar'] as $name) {
                $this->encrypt("{$work}/{$name}", "{$folder}/{$name}.enc", $key);
                $manifest['archives'][$name] = hash_file('sha256', "{$folder}/{$name}.enc");
            }
            $manifest['created_at'] = now()->toIso8601String();
            File::put("{$folder}/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT));
        } catch (\Throwable $e) {
            File::deleteDirectory($folder);
            throw $e;
        } finally {
            File::deleteDirectory($work);
        }

        return $folder;
    }

    /** @return array{ok: bool, folder: string, rows: list<array{string, string, string}>} */
    public function restoreCheck(?string $folder, string $database, bool $keep): array
    {
        if (preg_match('/^[a-z0-9_]+$/', $database) !== 1 || $database === $this->connection('database')) {
            throw new RuntimeException('Database uji pulih harus nama lain dari database aplikasi.');
        }
        $folder ??= $this->folders()[0] ?? throw new RuntimeException('Belum ada cadangan.');
        $manifest = json_decode(File::get("{$folder}/manifest.json"), true, flags: JSON_THROW_ON_ERROR);
        $key = $this->key();
        $work = $this->workspace();
        $rows = [];
        $check = function (string $name, bool $ok, string $note) use (&$rows): void {
            $rows[] = [$name, $ok ? 'cocok' : 'BEDA', $note];
        };
        try {
            foreach ($manifest['archives'] as $name => $hash) {
                $check("sidik {$name}", hash_file('sha256', "{$folder}/{$name}.enc") === $hash, 'berkas terenkripsi');
                $this->decrypt("{$folder}/{$name}.enc", "{$work}/{$name}", $key);
            }
            DB::statement("drop database if exists {$database} with (force)");
            DB::statement("create database {$database}");
            $this->run('pg_restore', ['--no-owner', '--no-privileges', '--exit-on-error', "--dbname={$database}", "{$work}/database.dump"]);

            config(['database.connections.restore_check' => ['database' => $database] + config('database.connections.'.config('database.default'))]);
            $restored = $this->figures('restore_check');
            foreach (['tables' => 'jumlah baris per tabel', 'ledger' => 'saldo tiap akun kas', 'triggers' => 'trigger penjaga'] as $part => $label) {
                $check($label, $restored[$part] == $manifest[$part], count($manifest[$part]).' diperiksa');
            }

            File::ensureDirectoryExists("{$work}/files");
            $bad = 0;
            if ($manifest['files'] !== []) {
                (new PharData("{$work}/files.tar"))->extractTo("{$work}/files", null, true);
                foreach ($manifest['files'] as $path => $hash) {
                    $bad += is_file("{$work}/files/{$path}") && hash_file('sha256', "{$work}/files/{$path}") === $hash ? 0 : 1;
                }
            }
            $check('berkas privat', $bad === 0, count($manifest['files']).' berkas, '.$bad.' bermasalah');
        } finally {
            DB::purge('restore_check');
            if (! $keep) {
                DB::statement("drop database if exists {$database} with (force)");
            }
            File::deleteDirectory($work);
        }

        return ['ok' => ! in_array('BEDA', array_column($rows, 1), true), 'folder' => $folder, 'rows' => $rows];
    }

    /** Sisakan 7 harian, 4 mingguan, 6 bulanan (yang terbaru di tiap periode). */
    public function prune(): int
    {
        $keep = [];
        foreach (['daily' => 'Y-m-d', 'weekly' => 'o-W', 'monthly' => 'Y-m'] as $name => $format) {
            $seen = [];
            foreach ($this->folders() as $folder) {
                $period = Carbon::createFromFormat('Ymd-His', substr(basename($folder), strlen(self::PREFIX)), 'UTC')->format($format);
                if (! isset($seen[$period]) && count($seen) < config("ops.backup.keep.{$name}")) {
                    $seen[$period] = true;
                    $keep[$folder] = true;
                }
            }
        }
        $old = array_values(array_filter($this->folders(), fn (string $folder) => ! isset($keep[$folder])));
        foreach ($old as $folder) {
            File::deleteDirectory($folder);
        }

        return count($old);
    }

    /** @return list<string> terbaru dulu; hanya folder buatan perintah ini. */
    public function folders(): array
    {
        $folders = array_values(array_filter(
            array_map(fn (string $path) => str_replace('\\', '/', $path), File::directories($this->root())),
            fn (string $path) => preg_match('/^'.self::PREFIX.'\d{8}-\d{6}$/', basename($path)) === 1 && is_file("{$path}/manifest.json"),
        ));
        rsort($folders);

        return $folders;
    }

    private function figures(string $connection): array
    {
        $db = DB::connection($connection);
        $tables = [];
        foreach ($db->select("select tablename from pg_tables where schemaname = 'public' order by tablename") as $row) {
            $tables[$row->tablename] = $db->table($row->tablename)->count();
        }
        $ledger = [];
        foreach ($db->select("select financial_account_id as id, sum(case when direction = 'masuk' then amount else -amount end) as total
            from ledger_entries group by financial_account_id order by financial_account_id") as $row) {
            $ledger[$row->id] = (string) $row->total;
        }
        $triggers = array_map(fn (object $row) => $row->name, $db->select("select c.relname || '.' || t.tgname as name from pg_trigger t
            join pg_class c on c.oid = t.tgrelid join pg_namespace n on n.oid = c.relnamespace
            where not t.tgisinternal and n.nspname = 'public' order by 1"));

        return ['tables' => $tables, 'ledger' => $ledger, 'triggers' => $triggers];
    }

    /** @return array<string, string> jalur dalam arsip => sha256 */
    private function archiveFiles(string $target): array
    {
        $disks = array_unique([config('filesystems.proofs_disk'), config('filesystems.documents_disk'), config('filesystems.media_disk')]);
        $tar = new PharData($target);
        $files = [];
        foreach ($disks as $disk) {
            foreach (Storage::disk($disk)->allFiles() as $path) {
                if (str_starts_with($path, 'health/') || basename($path) === '.gitignore') {
                    continue;
                }
                $contents = (string) Storage::disk($disk)->get($path);
                $tar->addFromString("{$disk}/{$path}", $contents);
                $files["{$disk}/{$path}"] = hash('sha256', $contents);
            }
        }
        // PharData tidak menulis arsip kosong.
        if ($files === []) {
            $tar->addFromString('kosong', '');
        }
        unset($tar);

        return $files;
    }

    private function encrypt(string $from, string $to, string $key): void
    {
        $in = fopen($from, 'rb');
        $out = fopen($to, 'wb');
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        fwrite($out, $header);
        do {
            $chunk = (string) stream_get_contents($in, self::CHUNK);
            $last = feof($in);
            fwrite($out, sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '',
                $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE));
        } while (! $last);
        fclose($in);
        fclose($out);
    }

    private function decrypt(string $from, string $to, string $key): void
    {
        $in = fopen($from, 'rb');
        $out = fopen($to, 'wb');
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(
            (string) fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $key);
        $tag = null;
        while ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
            $chunk = (string) stream_get_contents($in, self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
            $pulled = $chunk === '' ? false : sodium_crypto_secretstream_xchacha20poly1305_pull($state, $chunk);
            if ($pulled === false) {
                throw new RuntimeException('Cadangan rusak atau BACKUP_KEY salah.');
            }
            [$plain, $tag] = $pulled;
            fwrite($out, $plain);
        }
        fclose($in);
        fclose($out);
    }

    private function run(string $tool, array $arguments): void
    {
        $bin = config('ops.backup.pg_bin') ?: (PHP_OS_FAMILY === 'Windows'
            ? (collect(glob('C:/Program Files/PostgreSQL/*/bin') ?: [])->sortByDesc(fn (string $p) => (int) basename(dirname($p)))->first() ?? '')
            : '');
        $process = new Process([($bin !== '' ? rtrim($bin, '/\\').'/' : '').$tool,
            '--host='.$this->connection('host'), '--port='.$this->connection('port'), '--username='.$this->connection('username'), '--no-password', ...$arguments],
            env: ['PGPASSWORD' => (string) $this->connection('password')], timeout: 3600);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException("{$tool} gagal: ".trim($process->getErrorOutput()));
        }
    }

    private function connection(string $setting): string
    {
        return (string) config('database.connections.'.config('database.default').'.'.$setting);
    }

    private function root(): string
    {
        $root = config('ops.backup.directory');
        if (blank($root) || ! is_dir($root)) {
            throw new RuntimeException('BACKUP_DIRECTORY belum diisi atau disknya tidak terpasang.');
        }

        return rtrim(str_replace('\\', '/', $root), '/');
    }

    private function key(): string
    {
        $key = (string) config('ops.backup.key');
        if (preg_match('/^[0-9a-fA-F]{64}$/', $key) !== 1) {
            throw new RuntimeException('BACKUP_KEY harus 64 karakter heksadesimal.');
        }

        return (string) hex2bin($key);
    }

    private function workspace(): string
    {
        $work = str_replace('\\', '/', sys_get_temp_dir()).'/nouvoid-cadangan-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($work, 0700);

        return $work;
    }
}
