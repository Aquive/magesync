<?php declare(strict_types=1);

namespace Magesync\Db;

use Magesync\Config\Host;
use Magesync\Remote\Ssh;
use Symfony\Component\Process\Process;

/**
 * Makes an anonymized dump with gdpr-dump on the server and writes it to a local file. The data is anonymized before
 * it leaves the server, and nothing is written to the server: the config goes through stdin, the dump comes back
 * through stdout, compressed.
 *
 * A small PHP script on the server (WRAPPER) reads the database connection from app/etc/env.php, adds it to the config
 * and runs gdpr-dump. So the password never ends up in the project, in a file on the server, or in the arguments of a
 * process, which other users of the server can see.
 */
final class DatabaseDump
{
    public const NO_CONNECTION = 3;
    public const NO_GDPR_DUMP = 4;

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
$database = ['name' => (string) $db['dbname'], 'user' => (string) ($db['username'] ?? ''), 'password' => (string) ($db['password'] ?? '')];
$host = (string) ($db['host'] ?? '') ?: 'localhost';
if (preg_match('#^(.*?):?(/.+)$#', $host, $m)) {
    $database += ['host' => $m[1] ?: 'localhost', 'unix_socket' => $m[2]];
} elseif (preg_match('/^(.+):(\d+)$/', $host, $m)) {
    $database += ['host' => $m[1], 'port' => $m[2]];
} else {
    $database += ['host' => $host];
}
if (!isset($database['port']) && !isset($database['unix_socket']) && (string) ($db['port'] ?? '') !== '') {
    $database['port'] = (string) $db['port'];
}
$config = stream_get_contents(STDIN) . "\ndatabase: " . json_encode($database, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
$process = proc_open([PHP_BINARY, $gdprDump, '--no-interaction', '/dev/stdin'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
if (!is_resource($process)) {
    fwrite(STDERR, "could not start $gdprDump\n");
    exit(1);
}
fwrite($pipes[0], $config);
fclose($pipes[0]);
$gzip = deflate_init(ZLIB_ENCODING_GZIP);
while (($chunk = fread($pipes[1], 1048576)) !== false && $chunk !== '') {
    echo deflate_add($gzip, $chunk, ZLIB_NO_FLUSH);
}
echo deflate_add($gzip, '', ZLIB_FINISH);
fclose($pipes[1]);
exit(proc_close($process));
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
