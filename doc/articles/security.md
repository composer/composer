<!--
    tagline: What Composer protects you from, what it trusts, and what counts as a vulnerability
-->

# Security model and trust boundaries

This document describes what Composer treats as trusted, which protections you
can rely on, and how to run Composer on content you do not trust. It is also the
reference we use to decide whether a report is a vulnerability or not, see
[Reporting a vulnerability](#reporting-a-vulnerability).

## Summary

- Running Composer with plugins or scripts enabled in a directory means you
  trust **everything in that directory**: `composer.json`, `composer.lock`, the
  `vendor` directory and any other file found there. This is equivalent to
  running the project's code.
- To run Composer on a project you do not trust, you **must** use
  `--no-plugins --no-scripts`. Without both flags, code execution is expected
  behavior and not a vulnerability.
- Installing or updating dependencies from a repository you do not control
  should not execute code while Composer runs, as long as you do not allow a
  plugin from it, or a plugin depending on packages from it, and do not run
  scripts that load the installed code.
- Once a package is installed, its code is trusted. Running your application,
  its autoloader, or anything in `vendor/bin` runs that code.

## Plugins and scripts

[Plugins](plugins.md) and [scripts](scripts.md) run arbitrary code as the user
running Composer, by design.

Plugins are loaded by almost every command, not only `install` and `update`.
They can be installed in the project or globally in the Composer home directory,
and global plugins are loaded for every project. While plugins are enabled,
Composer reads and loads files from the project's `vendor` directory, so the
content of that directory can influence what code runs. The
[allow-plugins](../06-config.md#allow-plugins) config option controls which
plugins may be loaded, but it is read from the project's `composer.json` too,
and as such it only protects a project you trust from plugins you did not expect
in its dependencies. It does not protect you from an untrusted project.

Scripts are defined by the root `composer.json` and run on many commands as well.
They frequently call into code from the installed dependencies.

This means that with plugins or scripts enabled:

- an untrusted `composer.json`, `composer.lock` or `vendor` directory can
  execute code,
- an untrusted dependency can execute code as soon as it is installed, if a
  script loads it, or if it is a plugin that you allow or a dependency of one.

Reports that rely on plugins or scripts being enabled while Composer runs on
untrusted files are therefore not considered vulnerabilities.

## Running Composer on untrusted projects

Pass `--no-plugins --no-scripts` to every command:

```shell
php composer.phar install --no-plugins --no-scripts
php composer.phar update --no-plugins --no-scripts
```

With both flags, Composer should not execute code from the project, its lock
file, its `vendor` directory, the package metadata or the packages it downloads,
and it should not write outside of the project directory, the directories its
configuration points to and Composer's own home and cache directories. If you
find a way around this, please [report it](#reporting-a-vulnerability).

A few things remain your responsibility:

- **Do not run commands that exist to execute project code.** `composer exec`
  runs project binaries regardless of these flags, and `composer run-script` and
  custom script commands have no other purpose than running scripts.
- **Pass the flags to `create-project` too.** It installs the dependencies of
  the project it downloads, and runs its plugins and scripts.
- **Review the project's `config`.** The `config` section of `composer.json` and
  an `auth.json` file in the project are applied. They can for example set
  [vendor-dir](../06-config.md#vendor-dir) and [bin-dir](../06-config.md#bin-dir)
  to locations outside of the project, or disable
  [secure-http](../06-config.md#secure-http).
- **Start from a clean checkout without a `vendor` directory when you can.**
  Composer runs version control tools such as `git` in the project and in
  packages installed from source, and these tools read configuration from the
  working copy they operate on, which Composer can only partially control. A `vendor` directory or a project checkout that comes
  from an untrusted origin together with its version control metadata is best
  deleted or cloned again by yourself. Using `--prefer-dist` avoids source
  installs where a dist archive is available.
- **Installing is not running.** As soon as you load `vendor/autoload.php`, run
  a binary from `vendor/bin` or run the application, you are running the code of
  every installed package.
- **Use a sandbox for anything sensitive.** For untrusted projects, a container
  or virtual machine without access to your credentials is the only strong
  guarantee. See also
  [How do I install untrusted packages safely?](../faqs/how-to-install-untrusted-packages-safely.md)

## What Composer protects against

- **Untrusted project files, with plugins and scripts disabled**, as described
  above.
- **Repositories and the network.** Package metadata, archives and version
  control data fetched while resolving and installing dependencies should not
  let a repository, a package author or someone tampering with the connection
  execute code while Composer runs, read local files, or write outside of the
  directories Composer manages. Protection against tampering assumes the
  default TLS settings, and a repository is always trusted for the content of
  the packages it serves.
- **Credentials.** Authentication data should only be sent to the host it is
  configured for, and should not end up in output or in files that are
  typically committed, such as `composer.lock`.

## What is trusted and out of scope

- **Plugins and scripts**, and anything that requires them to be enabled, as
  described above.
- **Installed packages.** Whatever a package can do through its metadata, such
  as autoload rules or binaries, it can also do with the PHP code it ships.
- **Your environment.** Environment variables, the Composer home directory with
  its `config.json` and `auth.json`, globally installed packages, the PHP
  configuration, the tools found in your `PATH` and their own configuration are
  under your control. Someone who can modify these, or who can modify the
  project directory while Composer is running, is in a trusted position. This
  includes other users of the same machine.
- **Repositories you add.** A repository can serve any package under any name
  unless you restrict it, see
  [repository priorities](repository-priorities.md).
- **What a package contains.** Composer checks advisories and can block
  known-insecure or malicious versions, see [audit](../03-cli.md#audit), but it
  does not review the code you install.

Issues that fall outside of these boundaries can still be worth fixing to limit
the damage of a mistake. We handle those as regular bug reports or pull
requests, not as security advisories.

## Reporting a vulnerability

Please report vulnerabilities privately, either through
[GitHub's private reporting](https://github.com/composer/composer/security/advisories/new)
or by email to [security@packagist.org](mailto:security@packagist.org). Do not
open public issues for them.

Before reporting, check that the issue crosses one of the boundaries described
in [What Composer protects against](#what-composer-protects-against), and that
it can be reproduced with `--no-plugins --no-scripts` if it involves files in
the project directory. Reports that require the attacker to already be in a
trusted position will be closed.

Fixes are released for the latest stable version and the 2.2 LTS version.
