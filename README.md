# magesync

Pulls the logs of a server into the project you are working on, the same way for every project. Every pull is a
snapshot that records which commit was running on the server.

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
magesync init -n --host production --ssh app@shop.hypernode.io --app-path '~/shop/current' -p magento -p nginx
magesync prune production --keep 3 --yes
```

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
  magento/system.log
  nginx/access.log.2.gz
  files/var/log/debug/checkout.log
  manifest.json
```

`manifest.json` records the host, every file, the status of every source, and what ran on the server: the release
directory `app_path` points to and its commit, from Deployer's `REVISION` file or from git. Deployer only keeps the
`REVISION` of its last `keep_releases` releases; the manifest keeps it with the logs of that moment.

A file that did not change since the previous snapshot is a hard link to it, and a log that grew is transferred as a
delta (`rsync --link-dest`), so a snapshot costs only what changed. A pull that is interrupted leaves a `.partial`
directory, which the next pull or `prune` removes. After a pull, snapshots beyond `keep` are removed.

## Presets

| Preset | Pulls |
|---|---|
| `magento` | `var/log/` |
| `magento-reports` | `var/report/`, can be many files |
| `nginx` | `/var/log/nginx/access.log*` and `error.log*`, rotated files included |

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

1. Logs (this version).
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
