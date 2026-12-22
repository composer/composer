<!--
    tagline: How to reduce the performance impact of the autoloader
-->

# Autoloader optimization

By default, the Composer autoloader runs relatively fast. However, due to the way
PSR-4 and PSR-0 autoloading rules are set up, it needs to check the filesystem
before resolving a classname conclusively. This slows things down quite a bit,
but it is convenient in development environments because when you add a new class
it can immediately be discovered/used without having to rebuild the autoloader
configuration.

The problem however is in production you generally want things to happen as fast
as possible, as you can rebuild the configuration every time you deploy and
new classes do not appear at random between deploys.

For this reason, Composer offers a few strategies to optimize the autoloader.

> **Note:** You **should not** enable any of these optimizations in **development** as
> they all will cause various problems when adding/removing classes. The performance
> gains are not worth the trouble in a development setting.

## Optimization Level 1: Class map generation

### How to run it?

There are a few options to enable this:

- Set `"optimize-autoloader": true` inside the config key of composer.json
- Call `install` or `update` with `-o` / `--optimize-autoloader`
- Call `dump-autoload` with `-o` / `--optimize`

### What does it do?

Class map generation essentially converts PSR-4/PSR-0 rules into classmap rules.
This makes everything quite a bit faster as for known classes the class map
returns instantly the path, and Composer can guarantee the class is in there so
there is no filesystem check needed.

On PHP 5.6+, the class map is also cached in opcache which improves the initialization
time greatly. If you make sure opcache is enabled, then the class map should load
almost instantly and then class loading is fast.

### Trade-offs

There are no real trade-offs with this method. It should always be enabled in
production.

The only issue is it does not keep track of autoload misses (i.e. when
it cannot find a given class), so those fall back to PSR-4 rules and can still
result in slow filesystem checks. To solve this issue two Level 2 optimization
options exist, and you can decide to enable either if you have a lot of
class_exists checks that are done for classes that do not exist in your project.

## Optimization Level 2/A: Authoritative class maps

### How to run it?

There are a few options to enable this:

- Set `"classmap-authoritative": true` inside the config key of composer.json
- Call `install` or `update` with `-a` / `--classmap-authoritative`
- Call `dump-autoload` with `-a` / `--classmap-authoritative`

### What does it do?

Enabling this automatically enables Level 1 class map optimizations.

This option says that if something is not found in the classmap,
then it does not exist and the autoloader should not attempt to look on the
filesystem according to PSR-4 rules.

### Trade-offs

This option makes the autoloader always return very quickly. On the flipside it
also means that in case a class is generated at runtime for some reason, it will
not be allowed to be autoloaded. If your project or any of your dependencies does that
then you might experience "class not found" issues in production. Enable this with care.

> Note: This cannot be combined with Level 2/B optimizations. You have to choose one as
> they address the same issue in different ways.

## Optimization Level 2/B: APCu cache

### How to run it?

There are a few options to enable this:

- Set `"apcu-autoloader": true` inside the config key of composer.json
- Call `install` or `update` with `--apcu-autoloader`
- Call `dump-autoload` with `--apcu`

### What does it do?

This option adds an APCu cache as a fallback for the class map. It will not
automatically generate the class map though, so you should still enable Level 1
optimizations manually if you so desire.

Whether a class is found or not, that fact is always cached in APCu, so it can be
returned quickly on the next request.

### Trade-offs

This option requires APCu which may or may not be available to you. It also
uses APCu memory for autoloading purposes, but it is safe to use and cannot
result in classes not being found like the authoritative class map
optimization above.

> Note: This cannot be combined with Level 2/A optimizations. You have to choose one as
> they address the same issue in different ways.

## Opcache optimization: Absolute paths

### How to run it?

There are a few options to enable this:

- Set `"autoloader-absolute-paths": true` inside the config key of composer.json
- Set the `COMPOSER_AUTOLOADER_ABSOLUTE_PATHS=1` environment variable when
  running `install`, `update` or `dump-autoload`
- Call `dump-autoload` with `--absolute-paths`

The environment variable and the flag let you enable it for production only,
without affecting other environments.

The autoloader has to be dumped in the directory the project runs from. If
you run `install` on the production server as part of your deployment, the first
two options are enough. If the project is built elsewhere, run
`dump-autoload --absolute-paths` on the production server as a deployment step,
once the files are in their final location, together with the other autoloader
optimization flags you use, e.g. `composer dump-autoload -a --absolute-paths`.

### What does it do?

By default the paths in the generated autoloader are relative to the vendor
directory, e.g. `__DIR__ . '/../acme/package/src/Foo.php'`, so that a project
keeps working when it is moved to another directory. Opcache stores every script
under its resolved path, and when a script is included using another path,
like the one above which contains `/..`, it stores that path as a second key
pointing to the same script.

Every file included by the autoloader therefore uses two of the keys available,
the amount of which is defined by the `opcache.max_accelerated_files` ini
setting. Once all keys are used, opcache cannot cache any more scripts and they
get compiled again on every request. With a few thousand classes in use, this
can happen with the default value of that setting.

With this option enabled, the autoloader contains the absolute paths of the
files as they are when it is dumped, and opcache needs only one key per file.
This does not make the autoloader itself any faster.

### Trade-offs

The directory the project is in when the autoloader is dumped is hardcoded in
the autoloader. If you move the project, or if you run Composer in another
directory than the one the project is deployed to, for example on a build
server or in a build container using a different path, the autoloader will not
find any file until you run `dump-autoload` again in the final location.

Deployments switching a symlink between release directories work fine, as
symlinks are resolved when the autoloader is dumped. Every release then
contains the paths of its own directory, so the autoloader has to be dumped
in each release directory, and a release directory cannot be renamed afterwards.

If you do not want this constraint, increasing `opcache.max_accelerated_files`
is the alternative. You can compare `num_cached_keys` and `max_cached_keys` in
the output of `opcache_get_status()` to see how close you are to the limit.
