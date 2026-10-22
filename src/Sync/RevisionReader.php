<?php declare(strict_types=1);

namespace Magesync\Sync;

use Magesync\Config\Host;
use Magesync\Remote\Ssh;

final class RevisionReader
{
    public function __construct(private readonly Ssh $ssh)
    {
    }

    public function read(Host $host): Revision
    {
        $root = escapeshellarg(rtrim(Ssh::remotePath($host, ''), '/') ?: '/');

        $script = implode('; ', [
            "printf 'release=%s\\n' \"\$(readlink -f $root 2>/dev/null)\"",
            "printf 'commit=%s\\n' \"\$(cat $root/REVISION 2>/dev/null || git -C $root rev-parse HEAD 2>/dev/null)\"",
        ]);

        $process = $this->ssh->run($host, $script);
        if (!$process->isSuccessful()) {
            throw new \RuntimeException(trim($process->getErrorOutput()) ?: 'ssh failed');
        }

        $values = [];
        foreach (explode("\n", $process->getOutput()) as $line) {
            if (str_contains($line, '=')) {
                [$key, $value] = explode('=', $line, 2);
                $values[$key] = trim($value) !== '' ? trim($value) : null;
            }
        }

        $commit = $values['commit'] ?? null;

        return new Revision(
            $values['release'] ?? null,
            $commit !== null && preg_match('/^[0-9a-f]{7,64}$/', $commit) ? $commit : null
        );
    }
}
