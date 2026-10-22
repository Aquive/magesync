<?php declare(strict_types=1);

namespace Magesync\Sync;

/**
 * What runs on the host at the time of a pull: the release directory the application root points to (a Deployer
 * "current" symlink), its git commit (Deployer's REVISION file, or git) and the subject of that commit.
 */
final class Revision
{
    public function __construct(
        public readonly ?string $releasePath,
        public readonly ?string $commit,
        public readonly ?string $subject = null
    ) {
    }

}
