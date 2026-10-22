# magesync

Pulls the logs of a server into the project you are working on, the same way for every project. Every pull is a
snapshot that records which commit was deployed on the server, with its commit message.

```bash
cd ~/boxes/my-shop
magesync init          # creates .magesync.yml, with the hosts of deploy.php when there is one
magesync pull          # asks the host and what to pull
magesync snapshots     # what is pulled, when, and which commit ran
```

Database and media sync are planned (see Roadmap).

## Install

Needs PHP 8.1 or newer with zlib, `ssh` and `rsync` (the openrsync of macOS works).

```bash
composer install
curl -sSL -o tools/box https://github.com/box-project/box/releases/download/4.6.6/box.phar && chmod +x tools/box
composer build                       # run with PHP 8.2 to 8.4 (Box 4.6 fails on 8.5); the phar runs on PHP 8.1+
cp build/magesync.phar ~/bin/magesync
```

Install magesync globally, not as a Composer dependency of a project: its dependencies would clash with the project.

## Arguments or questions

Everything can be passed as arguments and options. What is not passed is asked in a terminal. Without a terminal, or
with `-n`, magesync uses the defaults or stops with what is missing, so it works in scripts:

```bash
magesync pull production --all -n
magesync pull production -o magento -o files
magesync pull production -o nginx --since 2d
magesync init -n --host production --ssh app@shop.hypernode.io --app-path '~/shop/current' -p magento -p nginx
magesync prune production --keep 3 --yes
```

`magesync pull` without arguments asks:

| Question | Answer | Option |
|---|---|---|
| Host | a number or name; skipped with one host | `host` argument |
| What to pull | numbers or names, comma separated; Enter for all | `--only`/`-o`, or `--all` |
| Only files changed since | `30m`, `12h`, `2d`, `1w`, `2026-10-20` or `2026-10-20 14:00`; Enter for all files | `--since`/`-s` |

`--all` pulls all presets and all files without asking. A new or changed `.magesync.yml` is shown for approval first
(see Security).

## .magesync.yml

```yaml
hosts:
  production:
    ssh: app@shop.hypernode.io        # user@host or an alias from ~/.ssh/config
    app_path: ~/shop_production/current
    # port: 22
  staging:
    ssh: app@shopacc.hypernode.io
    app_path: ~/shop_staging/current
logs:
  presets: [magento, nginx] # magesync presets
  files:                              # extra files, or directories ending with /
    - var/log/debug/                  # relative: in app_path
    - /var/log/php-fpm/error.log      # absolute: a server path
dest: magesync                        # directory in the project, added to .gitignore
keep: 10                              # snapshots per host
```

The file is meant to be committed: it holds no secrets. Keys and passwords stay in `~/.ssh`.

`init` reads the hosts from Deployer's `deploy.php`, with `deploy_path` + `/current` as `app_path`. It parses the file
without running it, and skips hosts whose hostname or path is computed.

## Snapshots

Every pull writes to `<dest>/logs/<host>/<date>T<time>/`, with a directory per preset. A preset with several paths
gets a subdirectory per path, and extra files keep their path under `files/`.

```
magesync/logs/production/2026-10-22T12-15-03/
  magento-logs/system.log
  nginx-logs/access.log.2.gz
  files/var/log/debug/checkout.log
  manifest.json
```

`manifest.json` records the host, every file, the status of every source, `--since` when used, and what was
deployed on the server: the release directory `app_path` points to, its commit from Deployer's `REVISION` file (or
git), and the commit message. The message comes from git on the server: with Deployer's clone strategy every release
is a git checkout, and Deployer keeps a mirror of the repository in `<deploy_path>/.dep/repo`. Deployer only keeps the `REVISION` of its last `keep_releases`
releases; the manifest keeps it with the logs of that moment.

`magesync snapshots` lists per snapshot the commit, its message, the `--since` period and the size.

A pull starts from the previous snapshot: magesync fills the new snapshot with hard links to the files of the previous
one, and rsync updates them. A file that did not change stays a hard link and costs no space, a log that grew
transfers only its new part, and a log that is gone from the server is left out (`--delete`). rsync writes a changed
file as a new file, so older snapshots never change. (`rsync --link-dest` would do this in one option, but the
openrsync of macOS does not use it as the basis for a delta, so every grown log would be transferred in full.)

A pull that is interrupted leaves a `.partial` directory, which the next pull or `prune` removes. After a pull,
snapshots beyond `keep` are removed. When a source is missing on the server or fails, its directory in the new
snapshot stays empty, so files of an earlier snapshot never pass for current ones.

### Only recent files

`--since 2d` pulls only the files changed in the last two days: `find -mmin` on the server lists them, rsync pulls
that list (`--files-from`). Minutes instead of a date, so the time zone of the server does not matter. A log that
changed in the period is pulled as a whole, not only its new lines. A snapshot made with `--since` holds only those
files; the manifest says so.

### While pulling

Each source shows its full path on the server (`~/` is the home directory of the ssh user), and in a terminal a
counter of the files and size pulled so far. A log that is rotated while it is pulled (rsync exit code 24, such as
the hourly nginx rotation on Hypernode) is skipped with a note; the pull still succeeds. A source that does not exist
on the server is reported as missing and does not fail the pull; any other error does.

## Presets

| Preset | Pulls | Directory in a snapshot |
|---|---|---|
| `magento` | `var/log/` | `magento-logs/` |
| `magento-reports` | `var/report/`, can be many files | `magento-reports/` |
| `nginx` | `/var/log/nginx/access.log*` and `error.log*`, rotated files included | `nginx-logs/` |

An own preset gets a directory with its own name.

Own presets go in `~/.config/magesync/config.yml` (or `$XDG_CONFIG_HOME/magesync/config.yml`):

```yaml
presets:
  php-fpm:
    - path: /var/log/php-fpm/
      include: ['*.log*']
```

## Security

A project config decides which servers magesync connects to with your ssh key, and pulled logs hold personal data.

- **The config is data, not code.** `.magesync.yml` is read as plain YAML: no PHP, no YAML objects, and unknown keys
  are errors. There are no commands in it. `deploy.php` is parsed, never run.
- **Values cannot become commands.** Hosts, paths and patterns are limited to characters that cannot start a shell
  command or a command line option (no spaces, quotes, `;`, `$`, `..`, or a leading `-`). Remote commands quote every
  value with `escapeshellarg()`, and local commands run without a shell.
- **New or changed configs need approval**, like direnv: after a clone or a change to `.magesync.yml`, magesync shows
  the hosts and asks before connecting (`magesync trust`). Approvals are hashes in `~/.config/magesync/trusted.json`.
- **Pulled data stays out of git.** The destination is added to `.gitignore`, and old snapshots are pruned.
- **Pull only.** magesync never writes to a server.

## Roadmap

1. Logs (this version), with `--since`.
2. Database: a stripped dump with n98-magerun2 over ssh, imported into the local environment (MageBox or DDEV), with
   fixed post-import steps such as local base URLs. See also the npm tool mage-db-sync.
3. Media: a copy without the cache folders, or an nginx fallback to the server instead of a copy (see `mage sync` of
   GrimLink/mage).
4. Presets for other platforms.
5. `self-update`.

## Development

```bash
composer test     # unit tests, and integration tests with the real rsync and a fake ssh (tests/fixtures/fake-ssh)
composer build    # tools/box, run with PHP 8.2+
```

Keep the code compatible with PHP 8.1, and use only rsync options that openrsync knows too.
