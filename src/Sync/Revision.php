<?php declare(strict_types=1);

namespace Magesync\Sync;

/**
 * What runs on the host at the time of a pull: the release directory the application root points to (a Deployer
 * "current" symlink) and its git commit, from Deployer's REVISION file or from git.
 */
final class Revision
{
    public function __construct(
        public readonly ?string $releasePath,
        public readonly ?string $commit
    ) {
    }
}
