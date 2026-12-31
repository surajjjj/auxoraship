<?php

namespace App\Modules\Connectors\Services;

use App\Modules\Connectors\Result;
use App\Modules\Connectors\ServiceAdapter;
use App\Support\SafeUrl;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP as Client;

/** Reads CSV and Excel files that another system puts on a file server. */
final class Sftp extends ServiceAdapter
{
    private const MAX = 20_000_000;

    private ?Client $c = null;

    public static function code(): string
    {
        return 'sftp';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'host', 'label' => 'Server', 'type' => 'text', 'required' => true, 'help' => 'For example files.example.com, or files.example.com:2222'],
            ['key' => 'username', 'label' => 'User name', 'type' => 'text', 'required' => true],
            ['key' => 'password', 'label' => 'Password', 'type' => 'password', 'required' => false, 'help' => 'Password or private key: one is enough.'],
            ['key' => 'private_key', 'label' => 'Private key', 'type' => 'textarea', 'required' => false],
            ['key' => 'folder', 'label' => 'Folder', 'type' => 'text', 'required' => true, 'help' => 'Finished files move to a folder "done" inside it, and files with errors to "failed".'],
            ['key' => 'type', 'label' => 'The files hold', 'type' => 'select', 'required' => true, 'options' => ['orders' => 'Orders', 'products' => 'Products', 'inventory' => 'Stock']],
        ];
    }

    private function open(): Client
    {
        if ($this->c) {
            return $this->c;
        }
        [$host, $port] = array_pad(explode(':', $this->credential('host'), 2), 2, '22');
        if (! preg_match('/^[a-z0-9.-]+$/i', $host) || ! ctype_digit($port)) {
            throw new \RuntimeException('Write the server as files.example.com or files.example.com:2222.');
        }
        $c = new Client(SafeUrl::host($host), (int) $port, 15);
        $key = $c->getServerPublicHostKey();
        if (! $key) {
            throw new \RuntimeException('The server did not answer.');
        }
        // The first key is remembered. If another machine answers later, nothing is sent to it.
        $print = 'SHA256:'.rtrim(base64_encode(hash('sha256', base64_decode(explode(' ', $key)[1]), true)), '=');
        $known = $this->account->settings['host_key'] ?? null;
        if ($known && $known !== $print) {
            throw new \RuntimeException('The server shows a different key than before. If the server was really changed, connect it again.');
        }
        $secret = $this->credential('private_key') !== '' ? PublicKeyLoader::load($this->credential('private_key'), $this->credential('password') ?: false) : $this->credential('password');
        if (! $c->login($this->credential('username'), $secret)) {
            throw new \RuntimeException('The server did not accept the user name or password.');
        }
        if (! $known) {
            $this->account->update(['settings' => ['host_key' => $print] + ($this->account->settings ?? [])]);
        }

        return $this->c = $c;
    }

    private function folder(): string
    {
        return rtrim($this->credential('folder'), '/') ?: '/';
    }

    private function try(\Closure $work): Result
    {
        try {
            return $work($this->open());
        } catch (\Throwable $e) {
            return Result::refused('sftp_failed', $e->getMessage());
        }
    }

    public function check(): Result
    {
        return $this->try(fn ($c) => $c->is_dir($this->folder()) ? Result::ok(['name' => $this->credential('host')]) : Result::refused('no_folder', 'The folder '.$this->folder().' does not exist on the server.'));
    }

    /** data: {files: [names]}. A file that changed in the last minute may still be uploading, so it waits. */
    public function files(): Result
    {
        return $this->try(function ($c) {
            $list = $c->rawlist($this->folder());
            if ($list === false) {
                return Result::refused('no_folder', 'The folder '.$this->folder().' cannot be read.');
            }
            $ok = array_filter($list, fn ($f, $n) => ($f['type'] ?? 0) === 1 && preg_match('/\.(csv|xlsx)$/i', (string) $n) && ($f['mtime'] ?? 0) < time() - 60, ARRAY_FILTER_USE_BOTH);
            uasort($ok, fn ($a, $b) => $a['mtime'] <=> $b['mtime']);

            return Result::ok(['files' => array_map('strval', array_keys($ok))]);
        });
    }

    /** data: {content} */
    public function read(string $name): Result
    {
        return $this->try(function ($c) use ($name) {
            $path = $this->folder().'/'.basename($name);
            if ((int) $c->filesize($path) > self::MAX) {
                return Result::refused('too_large', 'The file is larger than 20 MB.');
            }
            $x = $c->get($path);

            return is_string($x) ? Result::ok(['content' => $x]) : Result::refused('not_read', 'The file could not be read.');
        });
    }

    public function move(string $name, string $to): Result
    {
        return $this->try(function ($c) use ($name, $to) {
            $dir = $this->folder().'/'.$to;
            $c->is_dir($dir) || $c->mkdir($dir);
            $name = basename($name);

            return $c->rename($this->folder().'/'.$name, $dir.'/'.now()->format('Ymd-His').'-'.$name) ? Result::ok() : Result::refused('not_moved', 'The file could not be moved. The user needs the right to write in this folder.');
        });
    }

    public function type(): string
    {
        return $this->credential('type');
    }
}
