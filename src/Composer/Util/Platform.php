<?php declare(strict_types=1);

/*
 * This file is part of Composer.
 *
 * (c) Nils Adermann <naderman@naderman.de>
 *     Jordi Boggiano <j.boggiano@seld.be>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Composer\Util;

use Composer\Pcre\Preg;

/**
 * Platform helper for uniform platform-specific tests.
 *
 * @author Niels Keurentjes <niels.keurentjes@omines.com>
 */
class Platform
{
    /**
     * Matches OS metadata file names, Windows ones case-insensitively
     *
     * @internal
     */
    public const METADATA_NAME_REGEX = '{^(?:\._.*|\.DS_Store|__MACOSX|\.AppleDouble|\.fseventsd|\.Spotlight-V100|\.Trashes|(?i:thumbs\.db|desktop\.ini))$}';

    /**
     * Env vars which indicate that Composer is being run by an AI coding agent, mapped to the agent name
     *
     * Order matters as the first match wins. AI_AGENT is handled separately, see getAiAgent()
     *
     * Initially copied from https://github.com/laravel/agent-detector. Thanks!
     *
     * @internal
     */
    public const CODING_AGENT_ENV_VARS = [
        // Amp, CodeBuddy and Cowork set/mirror Claude Code vars, so they must precede them
        'AMP_CURRENT_THREAD_ID' => 'amp',
        'CODEBUDDY' => 'codebuddy',
        'CLAUDE_CODE_IS_COWORK' => 'cowork',
        'CLAUDECODE' => 'claude-code',
        'CLAUDE_CODE' => 'claude-code',
        'CURSOR_AGENT' => 'cursor',
        'CURSOR_SANDBOX' => 'cursor-cli',
        // Gemini CLI forks, must precede GEMINI_CLI
        'QWEN_CODE' => 'qwen-code',
        'VECLI_DIR' => 'vecli',
        'GEMINI_CLI' => 'gemini-cli',
        'CODEX_SANDBOX' => 'codex',
        'CODEX_CI' => 'codex',
        'CODEX_THREAD_ID' => 'codex',
        'AUGMENT_AGENT' => 'augment',
        'KILO' => 'kilo-code', // must precede OPENCODE* as Kilo inherits them
        'OPENCODE_CLIENT' => 'opencode',
        'OPENCODE' => 'opencode',
        'CLINE_ACTIVE' => 'cline',
        'CLINE_TASK_ID' => 'cline',
        'ROO_CODE_TASK_ID' => 'roo-code',
        'CRUSH' => 'crush',
        'IFLOW_CLI' => 'iflow-cli',
        'TRAE_AI_SHELL_ID' => 'trae',
        'GOOSE_TERMINAL' => 'goose',
        'OZ_RUN_ID' => 'warp',
        'FIREBENDER_TERMINAL' => 'firebender',
        'GROK_SESSION_ID' => 'grok-build',
        'JUNIE_SHIM_PATH' => 'junie',
        'REPL_ID' => 'replit',
        'COPILOT_MODEL' => 'github-copilot',
        'COPILOT_ALLOW_ALL' => 'github-copilot',
        'COPILOT_GITHUB_TOKEN' => 'github-copilot',
        'COPILOT_CLI' => 'github-copilot',
        'ANTIGRAVITY_AGENT' => 'antigravity',
        'PI_CODING_AGENT' => 'pi',
        'MATTERHORN_SESSION_ID' => 'junie',
        'KIRO_AGENT_PATH' => 'kiro',
    ];

    /**
     * Known AI_AGENT values and aliases mapped to agent names
     *
     * Inspired by https://docs.rs/is-ai-agent
     */
    private const KNOWN_AI_AGENT_NAMES = [
        'amp' => 'amp',
        'amazonq' => 'amazon-q',
        'amazon-q' => 'amazon-q',
        'amazon-q-cli' => 'amazon-q',
        'antigravity' => 'antigravity',
        'augment' => 'augment',
        'augment-cli' => 'augment',
        'claude' => 'claude-code',
        'claude-code' => 'claude-code',
        'claudecode' => 'claude-code',
        'cline' => 'cline',
        'codebuddy' => 'codebuddy',
        'codex' => 'codex',
        'cowork' => 'cowork',
        'crush' => 'crush',
        'cursor' => 'cursor',
        'cursor-cli' => 'cursor-cli',
        'deepseek-harness' => 'deepseek-harness',
        'dsh' => 'deepseek-harness',
        'devin' => 'devin',
        'firebender' => 'firebender',
        'gemini' => 'gemini-cli',
        'gemini-cli' => 'gemini-cli',
        'github-copilot' => 'github-copilot',
        'github-copilot-cli' => 'github-copilot',
        'github_copilot_vscode_agent' => 'github-copilot',
        'github_copilot_app_agent' => 'github-copilot',
        'goose' => 'goose',
        'grok' => 'grok-cli',
        'grok-cli' => 'grok-cli',
        'grok-build' => 'grok-build',
        'hermes' => 'hermes',
        'hermes-agent' => 'hermes',
        'iflow' => 'iflow-cli',
        'iflow-cli' => 'iflow-cli',
        'junie' => 'junie',
        'kilo' => 'kilo-code',
        'kilo-code' => 'kilo-code',
        'kilocode' => 'kilo-code',
        'kiro' => 'kiro',
        'kiro-cli' => 'kiro',
        'openclaw' => 'openclaw',
        'opencode' => 'opencode',
        'openhands' => 'openhands',
        'pi' => 'pi',
        'qwen' => 'qwen-code',
        'qwen-code' => 'qwen-code',
        'qwencode' => 'qwen-code',
        'replit' => 'replit',
        'roo' => 'roo-code',
        'roo-code' => 'roo-code',
        'roocode' => 'roo-code',
        'trae' => 'trae',
        'v0' => 'v0',
        'vecli' => 'vecli',
        'vtcode' => 'vtcode',
        'warp' => 'warp',
        'oz' => 'warp',
    ];

    /** @var ?bool */
    private static $isVirtualBoxGuest = null;
    /** @var ?bool */
    private static $isWindowsSubsystemForLinux = null;
    /** @var ?bool */
    private static $isDocker = null;
    /** @var non-empty-string|false|null */
    private static $aiAgent = null;

    /**
     * getcwd() equivalent which always returns a string
     *
     * @throws \RuntimeException
     */
    public static function getCwd(bool $allowEmpty = false): string
    {
        $cwd = getcwd();

        // fallback to realpath('') just in case this works but odds are it would break as well if we are in a case where getcwd fails
        if (false === $cwd) {
            $cwd = realpath('');
        }

        // crappy state, assume '' and hopefully relative paths allow things to continue
        if (false === $cwd) {
            if ($allowEmpty) {
                return '';
            }

            throw new \RuntimeException('Could not determine the current working directory');
        }

        return $cwd;
    }

    /**
     * Infallible realpath version that falls back on the given $path if realpath is not working
     */
    public static function realpath(string $path): string
    {
        $realPath = realpath($path);
        if ($realPath === false) {
            return $path;
        }

        return $realPath;
    }

    /**
     * getenv() equivalent but reads from the runtime global variables first
     *
     * @param non-empty-string $name
     *
     * @return string|false
     */
    public static function getEnv(string $name)
    {
        if (array_key_exists($name, $_SERVER)) {
            return (string) $_SERVER[$name];
        }
        if (array_key_exists($name, $_ENV)) {
            return (string) $_ENV[$name];
        }

        return getenv($name);
    }

    /**
     * Read a boolean-style env var. Accepts only the literal strings '0' or '1'.
     *
     * Returns true for '1', false for '0', and $default when the variable is unset.
     * Throws \RuntimeException for any other value (including the empty string).
     *
     * @param non-empty-string $name
     * @return ($default is bool ? bool : ?bool)
     */
    public static function getBoolEnv(string $name, ?bool $default = null): ?bool
    {
        $value = self::getEnv($name);
        if (false === $value || '' === $value) {
            return $default;
        }

        if (!in_array($value, ['0', '1', 'false', 'true', 'off', 'on'], true)) {
            throw new \RuntimeException(
                "Invalid value for {$name}: {$value}. Expected 0, 1, false, true, off, or on."
            );
        }

        return in_array($value, ['1', 'true', 'on', ], true);
    }

    /**
     * Refuses to parse a tar/phar archive on PHP < 8.0, where the \Phar/\PharData
     * constructor handles archive metadata in a way that is unsafe with untrusted
     * input. PHP 8.0+ is not affected, so this is a no-op there.
     *
     * @internal
     * @throws \RuntimeException when run on PHP < 8.0 without the explicit opt-out env var
     */
    public static function assertPharMetadataSafe(): void
    {
        if (\PHP_VERSION_ID >= 80000) {
            return;
        }
        // TODO remove it from tests/bootstrap.php when removing this code
        if (self::getBoolEnv('COMPOSER_ALLOW_UNSAFE_PHAR_METADATA', false)) {
            return;
        }
        throw new \RuntimeException(
            'Refusing to parse a tar/phar archive on PHP < 8.0 because it is not safe to process untrusted archives on that PHP version. '
            .'Upgrade to PHP 8.0+ to remove this risk, or set COMPOSER_ALLOW_UNSAFE_PHAR_METADATA=1 to override (not recommended).'
        );
    }

    /**
     * putenv() equivalent but updates the runtime global variables too
     */
    public static function putEnv(string $name, string $value): void
    {
        putenv($name . '=' . $value);
        $_SERVER[$name] = $_ENV[$name] = $value;

        if ($name === 'AI_AGENT' || isset(self::CODING_AGENT_ENV_VARS[$name])) {
            self::$aiAgent = null;
        }
    }

    /**
     * putenv('X') equivalent but updates the runtime global variables too
     */
    public static function clearEnv(string $name): void
    {
        putenv($name);
        unset($_SERVER[$name], $_ENV[$name]);

        if ($name === 'AI_AGENT' || isset(self::CODING_AGENT_ENV_VARS[$name])) {
            self::$aiAgent = null;
        }
    }

    /**
     * Parses tildes and environment variables in paths.
     */
    public static function expandPath(string $path): string
    {
        if (Preg::isMatch('#^~[\\\\/]#', $path)) {
            return self::getUserDirectory() . substr($path, 1);
        }

        if ($path === '' || ($path[0] !== '$' && $path[0] !== '%')) {
            return $path;
        }

        return Preg::replaceCallback('#^(\$|(?P<percent>%))(?P<var>\w++)(?(percent)%)(?P<path>.*)#', static function ($matches): string {
            // Treat HOME as an alias for USERPROFILE on Windows for legacy reasons
            if (Platform::isWindows() && $matches['var'] === 'HOME') {
                if ((bool) Platform::getEnv('HOME')) {
                    return Platform::getEnv('HOME') . $matches['path'];
                }

                return Platform::getEnv('USERPROFILE') . $matches['path'];
            }

            return Platform::getEnv($matches['var']) . $matches['path'];
        }, $path);
    }

    /**
     * @throws \RuntimeException If the user home could not reliably be determined
     * @return string            The formal user home as detected from environment parameters
     */
    public static function getUserDirectory(): string
    {
        if (false !== ($home = self::getEnv('HOME'))) {
            return $home;
        }

        if (self::isWindows() && false !== ($home = self::getEnv('USERPROFILE'))) {
            return $home;
        }

        if (\function_exists('posix_getuid') && \function_exists('posix_getpwuid')) {
            $info = posix_getpwuid(posix_getuid());

            if (is_array($info)) {
                return $info['dir'];
            }
        }

        throw new \RuntimeException('Could not determine user directory');
    }

    /**
     * @return bool Whether the host machine is running on the Windows Subsystem for Linux (WSL)
     */
    public static function isWindowsSubsystemForLinux(): bool
    {
        if (null === self::$isWindowsSubsystemForLinux) {
            self::$isWindowsSubsystemForLinux = false;

            // while WSL will be hosted within windows, WSL itself cannot be windows based itself.
            if (self::isWindows()) {
                return self::$isWindowsSubsystemForLinux = false;
            }

            if (
                !(bool) ini_get('open_basedir')
                && is_readable('/proc/version')
                && false !== stripos((string) Silencer::call('file_get_contents', '/proc/version'), 'microsoft')
                && !self::isDocker() // Docker and Podman running inside WSL should not be seen as WSL
            ) {
                return self::$isWindowsSubsystemForLinux = true;
            }
        }

        return self::$isWindowsSubsystemForLinux;
    }

    /**
     * @internal
     * @return bool Whether the path is on a Windows drive mounted into WSL (e.g. /mnt/c), where filesystem IO is very slow
     */
    public static function isWindowsMountInWsl(string $path): bool
    {
        // relative paths would end up resolving against the CWD below
        if (!str_starts_with($path, '/') || !self::isWindowsSubsystemForLinux() || !is_readable('/proc/mounts')) {
            return false;
        }

        // resolve symlinks, walking up to the closest existing parent if the dir does not exist yet
        $realPath = false;
        while (false === ($realPath = realpath($path))) {
            $parent = dirname($path);
            if ($parent === $path) {
                break;
            }
            $path = $parent;
        }
        if (false === $realPath) {
            return false;
        }

        return self::isDrvfsMount($realPath, (string) Silencer::call('file_get_contents', '/proc/mounts'));
    }

    /**
     * @internal
     * @param string $realPath An absolute path with symlinks resolved
     * @param string $procMounts The contents of /proc/mounts
     */
    public static function isDrvfsMount(string $realPath, string $procMounts): bool
    {
        $bestMatch = '';
        $isDrvfs = false;
        foreach (explode("\n", $procMounts) as $line) {
            $parts = explode(' ', $line);
            if (count($parts) < 4) {
                continue;
            }
            // /proc/mounts octal-escapes spaces and other special chars
            $mountPoint = stripcslashes($parts[1]);
            // >= as a later entry for the same mount point is mounted over the earlier one
            if (
                strlen($mountPoint) >= strlen($bestMatch)
                && ($realPath === $mountPoint || str_starts_with($realPath, rtrim($mountPoint, '/').'/'))
            ) {
                $bestMatch = $mountPoint;
                // WSL1 uses drvfs, WSL2 drvfs over 9p; otherwise (e.g. virtiofs) a drive letter device gives it away
                $isDrvfs = $parts[2] === 'drvfs'
                    || ($parts[2] === '9p' && str_contains($parts[3], 'aname=drvfs'))
                    || Preg::isMatch('{^[a-z]:\\\\}i', stripcslashes($parts[0]));
            }
        }

        return $isDrvfs;
    }

    /**
     * @return bool Whether the host machine is running a Windows OS
     */
    public static function isWindows(): bool
    {
        return \defined('PHP_WINDOWS_VERSION_BUILD');
    }

    /**
     * @return ?non-empty-string The name of the AI coding agent running Composer, 'unknown' if it cannot be identified, or null if run by a human
     */
    public static function getAiAgent(): ?string
    {
        // the cache is reset by putEnv/clearEnv when AI_AGENT or one of the CODING_AGENT_ENV_VARS is modified
        if (null !== self::$aiAgent) {
            return self::$aiAgent === false ? null : self::$aiAgent;
        }

        // a known AI_AGENT name wins over other markers, an unknown one (sanitized) is only used as fallback
        $fallback = false;
        $value = strtolower(trim((string) self::getEnv('AI_AGENT')));
        if (!in_array($value, ['', '0', 'false', 'no', 'off'], true)) {
            $name = self::KNOWN_AI_AGENT_NAMES[$value] ?? null;
            if ($name === null) {
                // strip anything after a separator (e.g. "codex@1.2" or "claude-code v2") and a trailing version
                $stripVersion = static function (string $value): string {
                    return Preg::replace('{-?v?\d+(\.\d+)*$}', '', $value);
                };
                $value = Preg::replace('{[\s@/:].*$}s', '', $value);
                // also try the part before an underscore for values like "claude-code_2-1-201_agent"
                $name = self::KNOWN_AI_AGENT_NAMES[$stripVersion(strtr($value, '_', '-'))]
                    ?? self::KNOWN_AI_AGENT_NAMES[$stripVersion(explode('_', $value)[0])]
                    ?? null;
                $value = $stripVersion(strtr($value, '_', '-'));
            }
            if ($name !== null) {
                return self::$aiAgent = $name;
            }
            $value = substr(trim(Preg::replace(['{[^a-z-]+}', '{-{2,}}'], ['', '-'], $value), '-'), 0, 20);
            $fallback = $value !== '' ? $value : 'unknown';
        }

        foreach (self::CODING_AGENT_ENV_VARS as $envVar => $name) {
            $value = self::getEnv($envVar);
            if ($value !== false && $value !== '') {
                return self::$aiAgent = $name;
            }
        }

        // devin does not expose an env var but mounts this directory, cannot check it if open_basedir is set
        if (!(bool) ini_get('open_basedir') && file_exists('/opt/.devin')) {
            return self::$aiAgent = 'devin';
        }

        self::$aiAgent = $fallback;

        return $fallback === false ? null : $fallback;
    }

    public static function isDocker(): bool
    {
        if (null !== self::$isDocker) {
            return self::$isDocker;
        }

        // cannot check so assume no
        if ((bool) ini_get('open_basedir')) {
            return self::$isDocker = false;
        }

        // .dockerenv and .containerenv are present in some cases but not reliably
        if (file_exists('/.dockerenv') || file_exists('/run/.containerenv') || file_exists('/var/run/.containerenv')) {
            return self::$isDocker = true;
        }

        // see https://www.baeldung.com/linux/is-process-running-inside-container
        $cgroups = [
            '/proc/self/mountinfo', // cgroup v2
            '/proc/1/cgroup', // cgroup v1
        ];
        foreach ($cgroups as $cgroup) {
            if (!is_readable($cgroup)) {
                continue;
            }
            // suppress errors as some environments have these files as readable but system restrictions prevent the read from succeeding
            // see https://github.com/composer/composer/issues/12095
            try {
                $data = @file_get_contents($cgroup);
            } catch (\Throwable $e) {
                break;
            }
            if (!is_string($data)) {
                continue;
            }
            // detect default mount points created by Docker/containerd
            if (str_contains($data, '/var/lib/docker/') || str_contains($data, '/io.containerd.snapshotter')) {
                return self::$isDocker = true;
            }
        }

        return self::$isDocker = false;
    }

    /**
     * @return int    return a guaranteed binary length of the string, regardless of silly mbstring configs
     */
    public static function strlen(string $str): int
    {
        static $useMbString = null;
        if (null === $useMbString) {
            $useMbString = \function_exists('mb_strlen') && (bool) ini_get('mbstring.func_overload');
        }

        if ($useMbString) {
            return mb_strlen($str, '8bit');
        }

        return \strlen($str);
    }

    /**
     * @param  ?resource $fd Open file descriptor or null to default to STDOUT
     */
    public static function isTty($fd = null): bool
    {
        if ($fd === null) {
            $fd = defined('STDOUT') ? STDOUT : fopen('php://stdout', 'w');
            if ($fd === false) {
                return false;
            }
        }

        // detect msysgit/mingw and assume this is a tty because detection
        // does not work correctly, see https://github.com/composer/composer/issues/9690
        if (in_array(strtoupper((string) self::getEnv('MSYSTEM')), ['MINGW32', 'MINGW64'], true)) {
            return true;
        }

        // modern cross-platform function, includes the fstat
        // fallback so if it is present we trust it
        if (function_exists('stream_isatty')) {
            return stream_isatty($fd);
        }

        // only trusting this if it is positive, otherwise prefer fstat fallback
        if (function_exists('posix_isatty') && posix_isatty($fd)) {
            return true;
        }

        $stat = @fstat($fd);
        if ($stat === false) {
            return false;
        }

        // Check if formatted mode is S_IFCHR
        return 0020000 === ($stat['mode'] & 0170000);
    }

    /**
     * @return bool Whether the current command is for bash completion
     */
    public static function isInputCompletionProcess(): bool
    {
        return '_complete' === ($_SERVER['argv'][1] ?? null);
    }

    /**
     * @return bool Whether Composer runs in safe mode, see the --safe option and COMPOSER_SAFE_MODE
     */
    public static function isSafeMode(): bool
    {
        return (bool) self::getEnv('COMPOSER_SAFE_MODE');
    }

    /**
     * Whether safe mode also disables plugins and scripts, which the "lax" value of COMPOSER_SAFE_MODE keeps enabled
     */
    public static function isStrictSafeMode(): bool
    {
        return self::isSafeMode() && 'lax' !== strtolower((string) self::getEnv('COMPOSER_SAFE_MODE'));
    }

    public static function workaroundFilesystemIssues(): void
    {
        if (self::isVirtualBoxGuest()) {
            usleep(200000);
        }
    }

    /**
     * Attempts detection of VirtualBox guest VMs
     *
     * This works based on the process' user being "vagrant", the COMPOSER_RUNTIME_ENV env var being set to "virtualbox", or lsmod showing the virtualbox guest additions are loaded
     */
    private static function isVirtualBoxGuest(): bool
    {
        if (null === self::$isVirtualBoxGuest) {
            self::$isVirtualBoxGuest = false;
            if (self::isWindows()) {
                return self::$isVirtualBoxGuest;
            }

            if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
                $processUser = posix_getpwuid(posix_geteuid());
                if (is_array($processUser) && $processUser['name'] === 'vagrant') {
                    return self::$isVirtualBoxGuest = true;
                }
            }

            if (self::getEnv('COMPOSER_RUNTIME_ENV') === 'virtualbox') {
                return self::$isVirtualBoxGuest = true;
            }

            if (defined('PHP_OS_FAMILY') && PHP_OS_FAMILY === 'Linux') {
                $process = new ProcessExecutor();
                try {
                    if (0 === $process->execute(['lsmod'], $output) && str_contains($output, 'vboxguest')) {
                        return self::$isVirtualBoxGuest = true;
                    }
                } catch (\Exception $e) {
                    // noop
                }
            }
        }

        return self::$isVirtualBoxGuest;
    }

    /**
     * @return 'NUL'|'/dev/null'
     */
    public static function getDevNull(): string
    {
        if (self::isWindows()) {
            return 'NUL';
        }

        return '/dev/null';
    }

    /**
     * Whether the top-level segment of an archive entry path is OS metadata (resource forks, thumbnail caches, etc.)
     */
    public static function isMetadataPath(string $name): bool
    {
        $top = explode('/', ltrim(str_replace('\\', '/', $name), '/'))[0];

        return Preg::isMatch(self::METADATA_NAME_REGEX, $top);
    }
}
