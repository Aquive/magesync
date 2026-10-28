<?php declare(strict_types=1);

namespace Magesync\Remote;

use Magesync\Config\Host;
use Symfony\Component\Process\Process;

/**
 * Builds the ssh and rsync commands for a host. One ssh connection is shared by all commands of a run
 * (ControlMaster), so a pull asks for a passphrase or 2FA at most once.
 *
 * Every value that reaches a command comes from a validated config (see Rules), and remote commands are built with
 * escapeshellarg(), so a config can never add its own shell commands.
 */
final class Ssh
{
    public function __construct(
        private readonly string $sshBinary,
        private readonly ?string $socketDir
    ) {
    }

    public static function fromEnvironment(?string $socketDir): self
    {
        return new self(getenv('MAGESYNC_SSH') ?: 'ssh', $socketDir);
    }

    /**
     * @return string[]
     */
    public function options(Host $host): array
    {
        $options = ['-o', 'ConnectTimeout=15'];

        if ($host->port !== null) {
            array_push($options, '-p', (string) $host->port);
        }

        // The socket path must stay short (macOS allows 104 characters) and without spaces (rsync -e splits on them)
        if ($this->socketDir !== null && strlen($this->socketDir) < 60 && !preg_match('/\s/', $this->socketDir)) {
            array_push(
                $options,
                '-o', 'ControlMaster=auto',
                '-o', 'ControlPath=' . $this->socketDir . '/ssh-%C',
                '-o', 'ControlPersist=60'
            );
        }

        return $options;
    }

    /**
     * The remote shell for rsync -e.
     */
    public function rsyncShell(Host $host): string
    {
        return implode(' ', [$this->sshBinary, ...$this->options($host)]);
    }

    /**
     * Runs a script on the host. Callers build it from fixed commands and escapeshellarg() values only.
     */
    public function run(Host $host, string $script, int $timeout = 60): Process
    {
        $process = $this->process($host, $script);
        $process->setTimeout($timeout);
        $process->run();

        return $process;
    }

    /**
     * A process for a script on the host, not started yet. Callers build it from fixed commands and escapeshellarg()
     * values only.
     */
    public function process(Host $host, string $script): Process
    {
        return new Process([$this->sshBinary, ...$this->options($host), $host->ssh, $script]);
    }

    /**
     * A path on the server to show: absolute, or with "~/" for a path in the home directory of the ssh user.
     */
    public static function displayPath(Host $host, string $path): string
    {
        $remote = self::remotePath($host, $path);

        return str_starts_with($remote, '/') ? $remote : '~/' . $remote;
    }

    /**
     * A path on the server for rsync and remote commands. "~/x" becomes "x": both are relative to the home directory
     * of the ssh user, and a quoted "~" would not be expanded.
     */
    public static function remotePath(Host $host, string $path): string
    {
        if (str_starts_with($path, '/')) {
            return $path;
        }
        if (str_starts_with($path, '~/')) {
            return substr($path, 2);
        }

        $root = str_starts_with($host->appPath, '~/') ? substr($host->appPath, 2) : $host->appPath;

        return rtrim($root, '/') . '/' . $path;
    }
}
