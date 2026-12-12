# magesync

Pulls the logs, an anonymized database dump and the media of a server into your project, the same way for every
project. Every
pull is a snapshot that records which commit was deployed, with its message.

```bash
magesync init                 # creates .magesync.yml, with the hosts of deploy.php when there is one
magesync logs                 # asks the host and which logs to pull
magesync db production         # an anonymized database dump, made with gdpr-dump on the server
magesync media production      # pub/media into the project, without caches and personal data
magesync snapshots            # what is pulled, when, and which commit ran
magesync presets              # the built-in and own presets
```

## Install

Needs PHP 8.1+ with zlib, `ssh` and `rsync` (the openrsync of macOS works), and `find` and `perl` on the server.
Install globally, not as a Composer dependency of a project.

```bash
composer install
curl -sSL -o tools/box https://github.com/box-project/box/releases/download/4.6.6/box.phar && chmod +x tools/box
composer build                # with PHP 8.2 to 8.4 (Box 4.6 fails on 8.5); the phar runs on PHP 8.1+
cp build/magesync.phar ~/bin/magesync
```

## Usage

What is not passed as an argument or option is asked in a terminal. Without a terminal, or with `-n`, magesync uses
the defaults (`logs` takes everything) or stops with what is missing. `--dry-run` shows the ssh and rsync commands of a
pull without running them. `magesync pull` still works, but is deprecated: `pull <host>` is `logs <host>` and
`pull <host> db` is `db <host>`. It will be removed in 1.0.

```bash
magesync logs production --all -n
magesync logs production -o magento -o files --since 2d
magesync init -n --host production --ssh app@shop.hypernode.io --app-path '~/shop/current' -p magento -p nginx
magesync prune --keep 3 --yes   # all hosts, logs and dumps; without --keep: keep and db.keep
magesync trust --yes            # approve a new or changed config without a terminal (see Security)
```

| Question | Option |
|---|---|
| Host (skipped with one host; `snapshots` and `prune` offer all hosts) | `host` argument |
| What to pull (Enter for all) | `--only`/`-o`, or `--all` |
| Only files changed since: `30m`, `12h`, `2d`, `1w`, `2026-10-20 14:00` | `--since`/`-s` |

## .magesync.yml

Meant to be committed: it holds no secrets.

```yaml
hosts:
  production:
    ssh: app@shop.hypernode.io        # user@host or an alias from ~/.ssh/config
    app_path: ~/shop_production/current
    # port: 22
logs:
  presets: [magento, nginx]
  files:                              # extra files, or directories ending with /
    - var/log/debug/                  # relative to app_path
    - /var/log/php-fpm/error.log      # absolute server path
media:                                # optional, without it: pub/media/ into pub/media of the Magento root
  exclude: ['/wysiwyg/video/']        # on top of the built-in excludes
  # path: pub/media/                  # on the server: absolute, ~/ or relative to app_path
  # target: src/pub/media             # in the project
db:                                   # optional, these are the defaults
  config: gdpr-dump.yaml              # in the project
  gdpr_dump: ~/bin/gdpr-dump          # on the server: absolute, ~/ or relative to app_path
  keep: 3                             # dumps per host
dest: magesync                        # added to .gitignore
keep: 10                              # log snapshots per host
```

`init` parses Deployer's `deploy.php` without running it, with `deploy_path` + `/current` as `app_path`; hosts with a
computed hostname or path are skipped. For a Hypernode host it suggests `nginx` and `hypernode-incidents` too.

## Presets

| Preset | Pulls |
|---|---|
| `magento` | `var/log/` |
| `magento-reports` | `var/report/` |
| `nginx` | `/var/log/nginx/access.log*` and `error.log*`, rotated files included |
| `hypernode-incidents` | `~/incidents/`: process list, MySQL queries and PHP-FPM state per moment PHP-FPM stopped responding |

Own presets go in `config.yml` in `~/.config/magesync/` (or `$XDG_CONFIG_HOME/magesync/`, or `$MAGESYNC_HOME`), which
also holds the approvals:

```yaml
presets:
  php-fpm:
    - path: /var/log/php-fpm/
      include: ['*.log*']
```

## Log snapshots

```
magesync/logs/production/2026-10-22T12-15-03/
  magento-logs/system.log
  nginx-logs/access.log.2.gz
  files/var/log/debug/checkout.log
  manifest.json
```

`manifest.json` records the host, every file, the status of every source, `--since`, and the deployed release: its
commit from Deployer's `REVISION` file (or git) and the commit message from git on the server.

- **Incremental.** A new snapshot starts as hard links to the previous one and rsync updates them: unchanged files
  cost no space, a grown log transfers only its new part, a log gone from the server is left out, and older
  snapshots never change.
- **Rotation-aware.** A rotated log (`access.log.2.gz` → `.3.gz`) with the same size and time is linked under its new
  name instead of pulled again.
- **`--since 2d`** pulls only files changed in that period (`find -mmin` on the server), each as a whole.
- **Never stale.** A log rotated during the pull is skipped with a note. A source that is missing or fails keeps an
  empty directory, so older files never pass for current ones; a failure makes the pull exit with an error and
  `snapshots` shows it as incomplete. When nothing could be pulled, no snapshot is made. An interrupted pull leaves a
  `.partial` directory that the next pull or `prune` removes. Snapshots beyond `keep` are pruned.

## Database

`magesync db production` runs [gdpr-dump](https://github.com/Smile-SA/gdpr-dump) on the server and saves
`<dest>/db/<host>/<date>T<time>/dump.sql.gz`. Without a host it asks one when there are several. The data is anonymized before it leaves the server. The project config
goes over stdin and is written to a private temporary directory for the duration of the dump. The connection is read
from `app/etc/env.php` and passed only in gdpr-dump's environment, never in a file or process argument. The dump comes
back gzipped over stdout.

Install gdpr-dump once on the server, in the ssh user's home (no root needed). When it is missing or does not work
(`gdpr-dump --version` fails, such as after a failed download or with PHP below 8.1), `db <host>` shows why and
prints this command:

```bash
mkdir -p ~/bin && curl -fsSL -o ~/bin/gdpr-dump https://github.com/Smile-SA/gdpr-dump/releases/download/5.0.7/gdpr-dump.phar && php ~/bin/gdpr-dump --version
```

### gdpr-dump.yaml

Commit it in the project root, so a module that adds personal data adds its converters in the same commit.

```yaml
extends: 'magento2'
version: '2.4.7'          # update with a Magento upgrade
tables:
    sales_order:
        where: 'created_at > date_sub(now(), interval 60 day)'
    admin_user:
        skip_conversion_if: 'strpos({{email}}, "@example.com") !== false'
    my_custom_table:
        converters:
            email: { converter: 'randomizeEmail', unique: true }
```

See the [gdpr-dump wiki](https://github.com/Smile-SA/gdpr-dump/wiki). Check what the payment methods store in
`additional_information`: the template anonymizes only part of it. An uncommitted change is fine for one dump: the
manifest records `config_sha256` and `config_committed`, and the snapshot keeps a copy.

magesync refuses a config with a `database` section, with `dump.output` or `dump.compress`, or that extends a file
instead of a built-in template. gdpr-dump stops on a column the database does not have, so a branch's config fails
until that branch is deployed.

## Media

`magesync media production` pulls `pub/media/` of `app_path` into `pub/media` of the Magento root in the project:
the project root, or `src/`, `magento/`, `htdocs/`, `www/` or `web/`, whichever has `bin/magento` or `app/etc/env.php`.
It needs no configuration. The shared media directory of Deployer is followed through the symlink in the release.

- **Incremental.** rsync transfers only new and changed files, so after the first pull the next one takes seconds.
- **Local files stay.** A file you added locally, or one deleted on the server, is kept. `--delete` makes the media a
  mirror of the server, except the excluded directories.
- **Without what Magento makes again**: `catalog/product/cache/`, `tmp/`, `captcha/` and `.thumbs*` directories.
- **Without personal data**, like the database: `customer/` and `customer_address/` (files uploaded by customers),
  `import/`, `export/`, `importexport/`, `analytics/` and `*.sql`/`*.sql.gz` files stay on the server.
- `media.exclude` leaves out more, such as large videos. Patterns starting with `/` are anchored at the media directory.
- A media directory that leads outside the project through a symlink is refused, so `--delete` cannot remove files
  elsewhere.
- When the media directory is not ignored by git yet, it is added to `.gitignore`. `magesync snapshots` shows the last
  media pull of each host; `<dest>/media/<host>.json` records it.

## Security

- **Config is data.** `.magesync.yml` is plain YAML, unknown keys are errors, and `deploy.php` is never run.
- **No injection.** Values cannot contain spaces, quotes, `;`, `$`, `..` or a leading `-`; remote commands use
  `escapeshellarg()` and local commands run without a shell.
- **Approval first**, like direnv: a new or changed `.magesync.yml` or `gdpr-dump.yaml` is shown and asked for before
  connecting (`magesync trust`; hashes in `~/.config/magesync/trusted.json`). Without a terminal, an unapproved
  config stops the command.
- **Pulled data stays out of git**, and old snapshots are pruned. Media files with personal data are never pulled.
- **Pull only.** magesync never writes to a server.

## Roadmap

1. Import the dump locally (MageBox or DDEV) with post-import steps such as base URLs.
2. Media: an nginx fallback to the server, for shops whose media is too large to copy.
3. Presets for other platforms.
4. `self-update`.

## Development

```bash
composer test     # unit and integration tests, with real rsync and a fake ssh and gdpr-dump (tests/fixtures)
composer build    # tools/box, with PHP 8.2+
```

Keep the code compatible with PHP 8.1, and use only rsync options that openrsync knows too.
