# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- `magesync media [host]`: pulls `pub/media/` of the server into `pub/media` of the Magento root in the project, which
  it finds itself, without configuration. Incremental with rsync, and without what Magento makes again
  (`catalog/product/cache/`, `tmp/`, `captcha/`, `.thumbs*`) or files with personal data (customer uploads,
  `import/`, `export/`, `importexport/`, `analytics/`, SQL dumps). Local files are kept unless you pass `--delete`.
  An optional `media` section in `.magesync.yml` sets `path`, `target` and extra `exclude` patterns.
- `magesync snapshots` shows the last media pull of each host.
- `magesync snapshots` and `magesync prune` without a host ask which hosts in a terminal, with all hosts as default
  (Enter). Without a terminal they still take all hosts.
- `magesync init` offers "All of the below" when asking which logs to pull.

### Security
- `magesync media` refuses a media directory in the project that leads outside the project through a symlink, such
  as one in a cloned repository, so rsync (and `--delete`) never writes or removes files elsewhere.

## [0.3.0] - 2026-12-10

### Changed
- `magesync logs [host]` pulls the logs and `magesync db [host]` a database dump, each with only its own options.
  Without arguments they ask the host, and `logs` also which logs and since when.

### Deprecated
- `magesync pull`: `pull <host>` is now `logs <host>` and `pull <host> db` is `db <host>`. It still works, with a
  warning, and will be removed in 1.0.

### Fixed
- A log that rotation renamed, such as the hourly nginx logs on Hypernode (`access.log.2.gz` becomes
  `access.log.3.gz`), is no longer pulled again in full: it is linked from the previous snapshot under its new name.
  This needs `perl` on the server, as the list of files now comes with their size and time.
- `db <host>` checks gdpr-dump on the server with `--version` first. A file that is not gdpr-dump, such as the
  page of a failed download, no longer ends up as the dump, and a gdpr-dump that fails, such as with PHP below 8.1,
  shows its error with the command to install it.

## [0.2.0] - 2026-12-02

### Added
- Preset `hypernode-incidents`: pulls `~/incidents/`, where Hypernode writes the state of the server each time
  PHP-FPM stops responding. `magesync init` suggests it, next to `nginx`, for a host on Hypernode.

## [0.1.0] - 2026-10-28

### Added
- `magesync pull <host>`: pull the logs of a server into a snapshot in the project, with the hosts and presets of
  `.magesync.yml`. `magesync init` writes that file, reading the hosts of `deploy.php` when there is one.
- Built-in presets `magento` (`var/log/`), `magento-reports` (`var/report/`) and `nginx` (`/var/log/nginx/`), and own
  presets in `~/.config/magesync/config.yml`. Each preset gets its own snapshot directory, such as `magento-logs/`.
- `--since` to pull only the files changed since a moment, and `--only` to pull some of the sources.
- Each pull starts from hard links to the previous snapshot, so a grown log transfers only its new part.
- Progress and the full server path of each source during a pull, and the host in the summary. The manifest records
  the deployed commit and its message.
- `magesync pull <host> db`: an anonymized database dump made with gdpr-dump on the server, with the
  `gdpr-dump.yaml` of the project.
- `magesync snapshots` and `magesync prune`, with `db.keep` for the number of dumps per host.
- `magesync trust`: a new or changed `.magesync.yml` or `gdpr-dump.yaml` needs approval before magesync connects.

[Unreleased]: https://github.com/Aquive/magesync/compare/v0.3.0...HEAD
[0.3.0]: https://github.com/Aquive/magesync/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/Aquive/magesync/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/Aquive/magesync/releases/tag/v0.1.0
