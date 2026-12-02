<?php declare(strict_types=1);

namespace Magesync\Db;

use Magesync\Config\Host;
use Magesync\Remote\Ssh;
use Symfony\Component\Process\Process;

/**
 * Makes an anonymized dump with gdpr-dump on the server and writes it to a local file. The data is anonymized before
 * it leaves the server: the config goes through stdin, the dump comes back through stdout, compressed.
 *
 * A small PHP script on the server (WRAPPER) reads the database connection from app/etc/env.php and runs gdpr-dump.
 * gdpr-dump reads its config only from a file, and PHP cannot open /dev/stdin when it is a pipe on Linux, so the
 * script writes the config to a private temporary directory and removes it afterwards. That file has %env()%
 * placeholders for the connection, and only gdpr-dump gets the values, in its environment. So the password never ends
 * up in the project, in a file on the server, or in the arguments of a process, which other users of the server can see.
 */
final class DatabaseDump
{
    public const NO_CONNECTION = 3;
    public const NO_GDPR_DUMP = 4;
    /** gdpr-dump is there, but "gdpr-dump --version" fails or is not gdpr-dump, such as a page saved by a failed download */
    public const BROKEN_GDPR_DUMP = 5;

    /** The release that installCommand downloads, the version the README describes */
    public const GDPR_DUMP_URL = 'https://github.com/Smile-SA/gdpr-dump/releases/download/5.0.7/gdpr-dump.phar';

    /**
     * Runs with "php -r" on the server; $argv[1] is the application root, $argv[2] gdpr-dump. Writes the dump to
     * stdout as gzip.
     */
    private const WRAPPER = <<<'PHP'
[, $root, $gdprDump] = $argv;
$env = is_file($root . '/app/etc/env.php') ? include $root . '/app/etc/env.php' : null;
$db = is_array($env) ? ($env['db']['connection']['default'] ?? null) : null;
if (!is_array($db) || !isset($db['dbname'])) {
    fwrite(STDERR, "no database connection in $root/app/etc/env.php\n");
    exit(3);
}
if (!is_file($gdprDump)) {
    fwrite(STDERR, "$gdprDump not found\n");
    exit(4);
}
$check = proc_open([PHP_BINARY, $gdprDump, '--version', '--no-ansi'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
$version = '';
$code = 1;
if (is_resource($check)) {
    $version = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $code = proc_close($check);
}
if ($code !== 0 || strpos($version, 'GdprDump') === false) {
    $version = trim(preg_replace('/\s+/', ' ', strip_tags($version)));
    fwrite(STDERR, sprintf("gdpr-dump --version with PHP %s: %s\n", PHP_VERSION, $version !== '' ? substr($version, 0, 300) : 'no output'));
    exit(5);
}
$values = ['name' => (string) $db['dbname'], 'user' => (string) ($db['username'] ?? ''), 'password' => (string) ($db['password'] ?? '')];
$host = (string) ($db['host'] ?? '') ?: 'localhost';
if (preg_match('#^(.*?):?(/.+)$#', $host, $m)) {
    $values += ['host' => $m[1] ?: 'localhost', 'unix_socket' => $m[2]];
} elseif (preg_match('/^(.+):(\d+)$/', $host, $m)) {
    $values += ['host' => $m[1], 'port' => $m[2]];
} else {
    $values += ['host' => $host];
}
if (!isset($values['port']) && !isset($values['unix_socket']) && (string) ($db['port'] ?? '') !== '') {
    $values['port'] = (string) $db['port'];
}
$database = [];
$connection = [];
foreach ($values as $key => $value) {
    $name = 'MAGESYNC_DB_' . strtoupper($key);
    $database[$key] = '%env(' . $name . ')%';
    $connection[$name] = $value;
}
$config = stream_get_contents(STDIN) . "\ndatabase: " . json_encode($database) . "\n";
umask(077);
$dir = sys_get_temp_dir() . '/magesync-' . bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) {
    fwrite(STDERR, "could not create $dir\n");
    exit(1);
}
$file = $dir . '/gdpr-dump.yaml';
$code = 1;
try {
    if (file_put_contents($file, $config) === false) {
        fwrite(STDERR, "could not write $file\n");
    } elseif (!is_resource($process = proc_open([PHP_BINARY, $gdprDump, '--no-interaction', $file], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes, null, array_merge(getenv(), $connection)))) {
        fwrite(STDERR, "could not start $gdprDump\n");
    } else {
        $gzip = deflate_init(ZLIB_ENCODING_GZIP);
        while (($chunk = fread($pipes[1], 1048576)) !== false && $chunk !== '') {
            echo deflate_add($gzip, $chunk, ZLIB_NO_FLUSH);
        }
        echo deflate_add($gzip, '', ZLIB_FINISH);
        fclose($pipes[1]);
        $code = proc_close($process);
    }
} finally {
    @unlink($file);
    @rmdir($dir);
}
exit($code);
PHP;

    public function __construct(private readonly Ssh $ssh)
    {
    }

    /**
     * The script for ssh. $gdprDump is a path on the server, like a source path: absolute, in the home directory (~/)
     * or relative to the application root.
     */
    public function script(Host $host, string $gdprDump): string
    {
        return implode(' ', [
            'php',
            '-r',
            escapeshellarg(self::WRAPPER),
            escapeshellarg(rtrim(Ssh::remotePath($host, ''), '/') ?: '/'),
            escapeshellarg(Ssh::remotePath($host, $gdprDump)),
        ]);
    }

    /**
     * A command to paste on the server, as the ssh user, that installs gdpr-dump at $gdprDump and shows its version.
     */
    public static function installCommand(Host $host, string $gdprDump): string
    {
        $path = Ssh::displayPath($host, $gdprDump);

        return sprintf(
            'mkdir -p %s && curl -fsSL -o %s %s && php %s --version',
            self::shellPath(dirname($path)),
            self::shellPath($path),
            self::GDPR_DUMP_URL,
            self::shellPath($path)
        );
    }

    /**
     * Quotes only what needs it, and keeps "~/" outside the quotes, so the shell still expands it.
     */
    private static function shellPath(string $path): string
    {
        $home = str_starts_with($path, '~/') ? '~/' : '';
        $rest = substr($path, strlen($home));

        return $home . (preg_match('#^[A-Za-z0-9_./-]+$#', $rest) ? $rest : escapeshellarg($rest));
    }

    /**
     * Writes the dump to $target, a .sql.gz file. Calls $progress with the bytes written so far, also when nothing
     * arrived, so a terminal can show it is still working.
     *
     * @param callable(int): void $progress
     */
    public function run(Host $host, string $gdprDump, GdprDumpConfig $config, string $target, callable $progress): DumpResult
    {
        $process = $this->ssh->process($host, $this->script($host, $gdprDump));
        $process->setInput($config->yaml);
        $process->setTimeout(null);

        $file = fopen($target, 'wb');
        if ($file === false) {
            throw new \RuntimeException(sprintf('Cannot write %s', $target));
        }

        $error = '';
        $size = 0;
        try {
            $process->start();
            // Without keeping the output in memory: a dump can be larger than the memory of PHP
            foreach ($process->getIterator(Process::ITER_NON_BLOCKING) as $type => $data) {
                if ($type === Process::OUT) {
                    fwrite($file, $data);
                    $size += strlen($data);
                } else {
                    $error .= $data;
                }
                $progress($size);
                if ($data === '') {
                    usleep(100000);
                }
            }
            $process->wait();
        } finally {
            fclose($file);
        }

        return new DumpResult($process->getExitCode() ?? 1, trim($error), $size);
    }
}
