<?php declare(strict_types=1);

namespace Magesync\Sync;

use Magesync\Config\Host;
use Magesync\Remote\Ssh;

final class RevisionReader
{
    public function __construct(private readonly Ssh $ssh)
    {
    }

    /**
     * Reads the release, commit and commit subject in one ssh call. The subject comes from git on the server: the
     * release itself is a git checkout with Deployer's clone strategy, and Deployer keeps the repository in
     * <deploy_path>/.dep/repo (a mirror, kept with every deploy strategy).
     */
    public function read(Host $host): Revision
    {
        $root = escapeshellarg(rtrim(Ssh::remotePath($host, ''), '/') ?: '/');

        $script = implode('; ', [
            "r=$root",
            'rel=$(readlink -f "$r" 2>/dev/null)',
            'c=$(cat "$r/REVISION" 2>/dev/null || git -C "$r" rev-parse HEAD 2>/dev/null)',
            'm=$(git -C "$r" log -1 --format=%s "$c" 2>/dev/null'
                . ' || git --git-dir="$(dirname "$(dirname "$rel")")/.dep/repo" log -1 --format=%s "$c" 2>/dev/null)',
            "printf 'release=%s\\ncommit=%s\\nsubject=%s\\n' \"\$rel\" \"\$c\" \"\$m\"",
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
        $commit = $commit !== null && preg_match('/^[0-9a-f]{7,64}$/', $commit) ? $commit : null;
        return new Revision($values['release'] ?? null, $commit, $commit !== null ? $values['subject'] ?? null : null);
    }

}
