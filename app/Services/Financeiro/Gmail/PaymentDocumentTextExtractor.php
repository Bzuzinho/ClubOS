<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Gmail;

use Symfony\Component\Process\Process;
use Throwable;

/**
 * Untrusted documents never run with the app's filesystem or network access.
 * Extraction fails closed unless the local bubblewrap sandbox works.
 */
class PaymentDocumentTextExtractor
{
    private const MAX_BYTES = 5_000_000;
    private const MAX_TEXT = 100_000;

    public function available(): bool
    {
        foreach (['/usr/bin/bwrap', '/usr/bin/prlimit', '/usr/bin/pdftotext', '/usr/bin/pdftoppm', '/usr/bin/tesseract'] as $binary) {
            if (! is_executable($binary)) {
                return false;
            }
        }

        return $this->run(['/usr/bin/true']);
    }

    public function extract(string $mime, string $bytes): ?string
    {
        if (strlen($bytes) > self::MAX_BYTES || ! $this->validSignature($mime, $bytes)) {
            return null;
        }
        $dir = sys_get_temp_dir().'/clubos-proof-'.bin2hex(random_bytes(16));
        if (! mkdir($dir, 0700)) {
            return null;
        }

        try {
            if (file_put_contents($dir.'/input', $bytes) !== strlen($bytes)) {
                return null;
            }
            chmod($dir.'/input', 0600);
            if ($mime === 'application/pdf') {
                if (! $this->run(['/usr/bin/pdftotext', '-f', '1', '-l', '3', '-layout', '/work/input', '/work/text.txt'], $dir)) {
                    return null;
                }
                $text = $this->readText($dir);
                if ($text !== null && mb_strlen(trim($text)) >= 30) {
                    return $text;
                }
                // Rasterize only the first page at reduced resolution.
                if (! $this->run(['/usr/bin/pdftoppm', '-f', '1', '-l', '1', '-r', '120', '-scale-to', '1800', '-singlefile', '-png', '/work/input', '/work/scan'], $dir)) {
                    return null;
                }
                $input = '/work/scan.png';
            } else {
                $input = '/work/input';
            }

            return $this->run(['/usr/bin/tesseract', $input, '/work/text', '-l', 'por+eng', '--psm', '6'], $dir)
                ? $this->readText($dir) : null;
        } catch (Throwable) {
            return null;
        } finally {
            // Fixed filenames, no untrusted names, no recursive traversal.
            foreach (['input', 'text.txt', 'scan.png'] as $file) {
                if (is_file($dir.'/'.$file) || is_link($dir.'/'.$file)) {
                    unlink($dir.'/'.$file);
                }
            }
            rmdir($dir);
        }
    }

    private function validSignature(string $mime, string $bytes): bool
    {
        return match ($mime) {
            'application/pdf' => str_starts_with($bytes, '%PDF-'),
            'image/png' => str_starts_with($bytes, "\x89PNG\r\n\x1a\n"),
            'image/jpeg' => str_starts_with($bytes, "\xff\xd8\xff"),
            default => false,
        };
    }

    private function readText(string $dir): ?string
    {
        $path = $dir.'/text.txt';
        if (! is_file($path) || is_link($path) || filesize($path) > self::MAX_TEXT) {
            return null;
        }
        $text = file_get_contents($path);

        return is_string($text) && mb_check_encoding($text, 'UTF-8') ? $text : null;
    }

    private function run(array $command, ?string $dir = null): bool
    {
        $args = ['/usr/bin/bwrap', '--unshare-all', '--die-with-parent', '--new-session',
            '--clearenv', '--setenv', 'PATH', '/usr/bin:/bin', '--setenv', 'HOME', '/tmp',
            '--setenv', 'LC_ALL', 'C.UTF-8', '--setenv', 'OMP_THREAD_LIMIT', '1',
            '--ro-bind', '/usr', '/usr', '--ro-bind', '/lib', '/lib',
            '--ro-bind-try', '/lib64', '/lib64', '--ro-bind-try', '/bin', '/bin',
            '--ro-bind-try', '/etc/ld.so.cache', '/etc/ld.so.cache',
            '--ro-bind-try', '/etc/fonts', '/etc/fonts',
            '--dev', '/dev', '--proc', '/proc', '--tmpfs', '/tmp'];
        if ($dir !== null) {
            $args = array_merge($args, ['--bind', $dir, '/work', '--chdir', '/work']);
        } else {
            $args = array_merge($args, ['--chdir', '/']);
        }

        try {
            $process = new Process(array_merge($args, ['--', '/usr/bin/prlimit',
                '--as=402653184', '--cpu=12', '--fsize=4000000', '--nofile=64', '--nproc=64', '--', ...$command]));
            $process->setTimeout(18);
            $process->disableOutput();

            return $process->run() === 0;
        } catch (Throwable) {
            return false;
        }
    }
}
