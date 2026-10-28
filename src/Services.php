<?php declare(strict_types=1);

namespace Magesync;

use Magesync\Config\ConfigLoader;
use Magesync\Config\GlobalConfig;
use Magesync\Db\DatabaseDump;
use Magesync\Preset\PresetRegistry;
use Magesync\Remote\Ssh;
use Magesync\Sync\ChangedFiles;
use Magesync\Sync\RevisionReader;
use Magesync\Sync\RsyncCommand;
use Magesync\Trust\TrustStore;

/**
 * Creates the objects the commands share.
 */
final class Services
{
    public readonly GlobalConfig $globalConfig;
    public readonly ConfigLoader $configLoader;
    public readonly TrustStore $trustStore;
    public readonly PresetRegistry $presets;
    public readonly Ssh $ssh;
    public readonly RsyncCommand $rsync;
    public readonly RevisionReader $revisionReader;
    public readonly ChangedFiles $changedFiles;
    public readonly DatabaseDump $databaseDump;

    public function __construct(?GlobalConfig $globalConfig = null)
    {
        $this->globalConfig = $globalConfig ?? GlobalConfig::fromEnvironment();
        $this->configLoader = new ConfigLoader();
        $this->trustStore = new TrustStore($this->globalConfig);
        $this->presets = new PresetRegistry($this->globalConfig);
        $this->ssh = Ssh::fromEnvironment($this->globalConfig->dir());
        $this->rsync = RsyncCommand::fromEnvironment($this->ssh);
        $this->revisionReader = new RevisionReader($this->ssh);
        $this->changedFiles = new ChangedFiles($this->ssh);
        $this->databaseDump = new DatabaseDump($this->ssh);
    }
}
