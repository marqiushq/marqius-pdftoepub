<?php
/*
 * marqius/pdftoepub: Marqius PDF to EPUB for PHP.
 */

namespace Marqius\PdfToEpub;

/**
 * The pdftoepub program, and a way to run it:
 *
 *     $result = \Marqius\PdfToEpub\Program::convert('book.pdf');          // makes book.epub beside the PDF
 *     $result = \Marqius\PdfToEpub\Program::convert('book.pdf', 'out/book.epub');
 *     $path = \Marqius\PdfToEpub\Program::path();
 *
 * This package carries the SHA-256 published with its release of Marqius PDF to EPUB (src/release.php).
 * The program for this machine is downloaded from that release on GitHub the first time it is needed,
 * checked against it, and kept in this package's folder (build/<platform>/), or, when that folder
 * cannot be written, in the user's cache folder (marqius-pdftoepub/<version>/<platform>/ in
 * $XDG_CACHE_HOME or ~/.cache, ~/Library/Caches, %LOCALAPPDATA%). A program that does not match is
 * never used. MARQIUS_PDFTOEPUB_DOWNLOAD, if set, is a folder of the release's files to download from
 * instead (https://, http:// or file://); MARQIUS_PDFTOEPUB_CACHE, a folder to use instead of the
 * user's cache folder.
 */
final class Program
{
    const REPOSITORY = 'https://github.com/marqiushq/marqius-pdftoepub';

    /** The release of Marqius PDF to EPUB this package runs, such as "0.1.0-beta.1". */
    public static function version(): string
    {
        return self::release()['version'];
    }

    /** The pdftoepub program for this machine, downloaded and checked the first time it is asked for. */
    public static function path(): string
    {
        $release = self::release();
        $version = $release['version'];
        $platform = self::platform();
        if (!isset($release['programs'][$platform])) {
            throw new \RuntimeException("Marqius PDF to EPUB $version has no program for $platform");
        }
        $program = $release['programs'][$platform];
        $exe = self::windows() ? 'pdftoepub.exe' : 'pdftoepub';

        // this package's folder, kept from one release to the next: its file `release` names the one in it
        $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . $platform;
        $stamp = $dir . DIRECTORY_SEPARATOR . 'release';
        $want = $version . ' ' . $program['sha256'];
        $bin = $dir . DIRECTORY_SEPARATOR . $exe;
        if (self::current($bin, $stamp, $want)) {
            return $bin;
        }
        if (self::writable($dir)) {
            return self::fetch($program, $dir, $exe, $stamp, $want);
        }

        // else the user's cache folder, where a folder of its own holds each release
        $cache = self::cacheDir();
        if ($cache === null) {
            throw new \RuntimeException(self::cannotWrite($dir));
        }
        $dir = $cache . DIRECTORY_SEPARATOR . $version . DIRECTORY_SEPARATOR . $platform;
        $bin = $dir . DIRECTORY_SEPARATOR . $exe;
        if (is_file($bin) && filesize($bin) === $program['size']) {
            return $bin; // (only a checked program is ever given this name)
        }
        if (!self::writable($dir)) {
            throw new \RuntimeException(self::cannotWrite($dir));
        }
        return self::fetch($program, $dir, $exe, null, null);
    }

    /**
     * Turns one PDF into an EPUB (or, by the output's extension, HTML or Markdown): runs
     * `pdftoepub <input> [-o <output>] --json` and returns the line of JSON it printed, decoded.
     * Without $output, the EPUB is made beside the PDF. When the program fails, throws a
     * \RuntimeException with its own message, and its exit code as the exception's code (1: the
     * book failed, 2: usage, 3: the book needs a licence).
     */
    public static function convert(string $input, ?string $output = null): array
    {
        $command = [self::path(), self::argument($input)];
        if ($output !== null) {
            $command[] = '-o';
            $command[] = self::argument($output);
        }
        $command[] = '--json';
        $null = self::windows() ? 'NUL' : '/dev/null';
        $process = proc_open($command, [0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('pdftoepub could not be started: ' . $command[0]);
        }
        list($stdout, $stderr) = self::drain($pipes[1], $pipes[2]);
        $code = proc_close($process);
        $result = null;
        foreach (array_reverse(preg_split('/\r?\n/', $stdout)) as $line) {
            if (trim($line) !== '') {
                $decoded = json_decode(trim($line), true);
                $result = is_array($decoded) ? $decoded : null;
                break;
            }
        }
        $stderr = trim($stderr);
        if ($code !== 0) {
            $message = $stderr !== '' ? $stderr : (isset($result['error']) ? (string) $result['error'] : "pdftoepub ended with exit code $code");
            throw new \RuntimeException($message, $code);
        }
        if ($result === null) {
            throw new \RuntimeException('pdftoepub printed no line of JSON');
        }
        return $result;
    }

    /** "linux-x86_64", "linux-arm64", "macos-arm64" or "windows-x86_64": the release's name for this machine. */
    public static function platform(): string
    {
        $machine = strtolower(php_uname('m'));
        $arch = in_array($machine, ['x86_64', 'amd64', 'x64'], true) ? 'x86_64'
            : (in_array($machine, ['aarch64', 'arm64', 'armv8', 'armv8l'], true) ? 'arm64' : $machine);
        $os = PHP_OS_FAMILY;
        if ($os === 'Linux' && ($arch === 'x86_64' || $arch === 'arm64')) {
            return "linux-$arch";
        }
        if ($os === 'Darwin' && ($arch === 'arm64' || self::rosetta())) {
            return 'macos-arm64';
        }
        if ($os === 'Windows' && $arch === 'x86_64') {
            return 'windows-x86_64';
        }
        throw new \RuntimeException("Marqius PDF to EPUB has no program for $os on $machine: it runs on Linux (x86-64 and ARM64), Macs with Apple silicon and Windows (x64)");
    }

    /** Downloads the program into $dir, checks it, gives it its name and returns its path. */
    private static function fetch(array $program, string $dir, string $exe, ?string $stamp, ?string $want): string
    {
        $bin = $dir . DIRECTORY_SEPARATOR . $exe;
        $lock = @fopen($dir . DIRECTORY_SEPARATOR . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException(self::cannotWrite($dir));
        }
        flock($lock, LOCK_EX);
        try {
            // another process may have put it there while this one waited
            if ($stamp !== null ? self::current($bin, $stamp, $want) : (is_file($bin) && filesize($bin) === $program['size'])) {
                return $bin;
            }
            $base = getenv('MARQIUS_PDFTOEPUB_DOWNLOAD') ?: self::REPOSITORY . '/releases/download/v' . self::version();
            $url = rtrim($base, '/') . '/' . $program['file'];
            $part = $dir . DIRECTORY_SEPARATOR . '.' . $exe . '.' . getmypid() . '.part';
            self::download($url, $part);
            $got = hash_file('sha256', $part);
            if ($got !== $program['sha256'] || filesize($part) !== $program['size']) {
                @unlink($part);
                throw new \RuntimeException("$url does not match the SHA-256 published with Marqius PDF to EPUB " . self::version() . " ({$program['sha256']}; it has $got), so it was not used");
            }
            @chmod($part, 0755);
            // the folder names no release while its program is replaced
            if ($stamp !== null && is_file($stamp)) {
                @unlink($stamp);
            }
            if (is_file($bin)) {
                @unlink($bin);
            }
            if (!@rename($part, $bin)) {
                @unlink($part);
                throw new \RuntimeException(self::cannotWrite($dir));
            }
            if ($stamp !== null) {
                file_put_contents($stamp, $want . "\n");
            }
            return $bin;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function download(string $url, string $to)
    {
        if (strpos($url, 'file://') === 0) {
            $path = substr($url, 7);
            if (self::windows() && preg_match('{^/[A-Za-z]:}', $path)) {
                $path = substr($path, 1); // file:///C:/x is C:/x
            }
            if (!@copy($path, $to)) {
                throw new \RuntimeException("cannot read $url");
            }
            return;
        }
        $agent = 'marqius/pdftoepub (Composer package; PHP ' . PHP_VERSION . ')';
        if (function_exists('curl_init')) {
            $out = @fopen($to, 'wb');
            if ($out === false) {
                throw new \RuntimeException(self::cannotWrite(dirname($to)));
            }
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_FILE => $out,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_FAILONERROR => true,
                CURLOPT_CONNECTTIMEOUT => 30,
                CURLOPT_TIMEOUT => 900,
                CURLOPT_USERAGENT => $agent,
            ]);
            $ok = curl_exec($curl);
            $error = curl_error($curl);
            if (PHP_VERSION_ID < 80000) {
                curl_close($curl); // a no-op since PHP 8.0, and deprecated since 8.5
            }
            fclose($out);
            if ($ok !== true) {
                @unlink($to);
                throw new \RuntimeException("cannot download $url: $error");
            }
            return;
        }
        $http = ['timeout' => 900, 'user_agent' => $agent, 'follow_location' => 1];
        $proxy = getenv('https_proxy') ?: getenv('HTTPS_PROXY');
        if ($proxy) {
            $http['proxy'] = preg_replace('{^https?://}', 'tcp://', $proxy);
            $http['request_fulluri'] = true;
        }
        $in = @fopen($url, 'rb', false, stream_context_create(['http' => $http]));
        $out = $in === false ? false : @fopen($to, 'wb');
        if ($in === false || $out === false || stream_copy_to_stream($in, $out) === false) {
            $error = error_get_last();
            @unlink($to);
            throw new \RuntimeException("cannot download $url" . ($error ? ': ' . $error['message'] : ''));
        }
        fclose($in);
        fclose($out);
    }

    /** Reads a process's standard output and error to their ends, both at once. */
    private static function drain($stdout, $stderr): array
    {
        $read = [(int) $stdout => $stdout, (int) $stderr => $stderr];
        $got = [(int) $stdout => '', (int) $stderr => ''];
        while ($read) {
            $ready = array_values($read);
            $none = null;
            if (@stream_select($ready, $none, $none, null) === false) {
                break;
            }
            foreach ($ready as $pipe) {
                $chunk = fread($pipe, 65536);
                if ($chunk === false || ($chunk === '' && feof($pipe))) {
                    fclose($pipe);
                    unset($read[(int) $pipe]);
                } else {
                    $got[(int) $pipe] .= $chunk;
                }
            }
        }
        foreach ($read as $pipe) {
            $got[(int) $pipe] .= (string) stream_get_contents($pipe);
            fclose($pipe);
        }
        return [$got[(int) $stdout], $got[(int) $stderr]];
    }

    private static function current(string $bin, string $stamp, string $want): bool
    {
        return is_file($bin) && is_file($stamp) && trim((string) @file_get_contents($stamp)) === $want;
    }

    private static function writable(string $dir): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            return false;
        }
        return is_writable($dir);
    }

    /** The user's cache folder for this package: MARQIUS_PDFTOEPUB_CACHE, else marqius-pdftoepub in the system's. */
    private static function cacheDir(): ?string
    {
        $set = getenv('MARQIUS_PDFTOEPUB_CACHE');
        if ($set) {
            return rtrim($set, '/\\');
        }
        if (self::windows()) {
            $base = getenv('LOCALAPPDATA') ?: (getenv('USERPROFILE') ? getenv('USERPROFILE') . '\\AppData\\Local' : '');
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            $base = getenv('HOME') ? getenv('HOME') . '/Library/Caches' : '';
        } else {
            $xdg = getenv('XDG_CACHE_HOME');
            $base = $xdg && $xdg[0] === '/' ? $xdg : (getenv('HOME') ? getenv('HOME') . '/.cache' : '');
        }
        return $base !== '' ? $base . DIRECTORY_SEPARATOR . 'marqius-pdftoepub' : null;
    }

    /** A path as an argument: one that starts with "-" is not to be read as an option. */
    private static function argument(string $path): string
    {
        return strpos($path, '-') === 0 ? '.' . DIRECTORY_SEPARATOR . $path : $path;
    }

    private static function release(): array
    {
        static $release = null;
        if ($release === null) {
            $release = require __DIR__ . DIRECTORY_SEPARATOR . 'release.php';
        }
        return $release;
    }

    private static function windows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    /** A Mac with Apple silicon, running this PHP for Intel under Rosetta 2: the Apple silicon program runs as it is. */
    private static function rosetta(): bool
    {
        return function_exists('shell_exec') && trim((string) @shell_exec('sysctl -in sysctl.proc_translated 2>/dev/null')) === '1';
    }

    private static function cannotWrite(string $dir): string
    {
        return "the pdftoepub program cannot be kept in $dir: that folder cannot be written (set MARQIUS_PDFTOEPUB_CACHE to one that can)";
    }
}
