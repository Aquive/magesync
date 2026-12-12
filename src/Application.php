<?php declare(strict_types=1);

namespace Magesync;

use Magesync\Command\DbCommand;
use Magesync\Command\InitCommand;
use Magesync\Command\LogsCommand;
use Magesync\Command\MediaCommand;
use Magesync\Command\PresetsCommand;
use Magesync\Command\PruneCommand;
use Magesync\Command\PullCommand;
use Magesync\Command\SnapshotsCommand;
use Magesync\Command\TrustCommand;
use Symfony\Component\Console\Application as ConsoleApplication;

final class Application extends ConsoleApplication
{
    public const VERSION = '0.3.0';

    /** Replaced with the git version when the phar is built (box.json: git-version) */
    public const BUILD_VERSION = '@package_version@';

    public function __construct(?Services $services = null)
    {
        parent::__construct('magesync', str_starts_with(self::BUILD_VERSION, '@') ? self::VERSION : self::BUILD_VERSION);

        $services ??= new Services();

        $this->addCommands([
            new InitCommand($services),
            new LogsCommand($services),
            new DbCommand($services),
            new MediaCommand($services),
            new PullCommand(),
            new SnapshotsCommand($services),
            new PruneCommand($services),
            new TrustCommand($services),
            new PresetsCommand($services),
        ]);
    }
}
