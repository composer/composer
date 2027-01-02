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

use Composer\Config;
use Composer\Pcre\Preg;

/**
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
class Url
{
    /**
     * Well-known credential markers used in the user or password slot of URLs by various services
     * (e.g. Bitbucket's x-token-auth or GitLab's gitlab-ci-token). These are not secret and are
     * therefore safe to display verbatim rather than obfuscating them.
     *
     * @var list<string>
     */
    public const NON_SECRET_CREDENTIALS = ['private-token', 'x-token-auth', 'oauth2', 'gitlab-ci-token', 'x-oauth-basic'];

    /**
     * @param non-empty-string $url
     * @return non-empty-string the updated URL
     */
    public static function updateDistReference(Config $config, string $url, string $ref): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        if ($host === 'api.github.com' || $host === 'github.com' || $host === 'www.github.com') {
            if (Preg::isMatch('{^https?://(?:www\.)?github\.com/([^/]+)/([^/]+)/(zip|tar)ball/(.+)$}i', $url, $match)) {
                // update legacy github archives to API calls with the proper reference
                $url = 'https://api.github.com/repos/' . $match[1] . '/'. $match[2] . '/' . $match[3] . 'ball/' . $ref;
            } elseif (Preg::isMatch('{^https?://(?:www\.)?github\.com/([^/]+)/([^/]+)/archive/.+\.(zip|tar)(?:\.gz)?$}i', $url, $match)) {
                // update current github web archives to API calls with the proper reference
                $url = 'https://api.github.com/repos/' . $match[1] . '/'. $match[2] . '/' . $match[3] . 'ball/' . $ref;
            } elseif (Preg::isMatch('{^https?://api\.github\.com/repos/([^/]+)/([^/]+)/(zip|tar)ball(?:/.+)?$}i', $url, $match)) {
                // update api archives to the proper reference
                $url = 'https://api.github.com/repos/' . $match[1] . '/'. $match[2] . '/' . $match[3] . 'ball/' . $ref;
            }
        } elseif ($host === 'bitbucket.org' || $host === 'www.bitbucket.org') {
            if (Preg::isMatch('{^https?://(?:www\.)?bitbucket\.org/([^/]+)/([^/]+)/get/(.+)\.(zip|tar\.gz|tar\.bz2)$}i', $url, $match)) {
                // update Bitbucket archives to the proper reference
                $url = 'https://bitbucket.org/' . $match[1] . '/'. $match[2] . '/get/' . $ref . '.' . $match[4];
            }
        } elseif ($host === 'gitlab.com' || $host === 'www.gitlab.com') {
            if (Preg::isMatch('{^https?://(?:www\.)?gitlab\.com/api/v[34]/projects/([^/]+)/repository/archive\.(zip|tar\.gz|tar\.bz2|tar)\?sha=.+$}i', $url, $match)) {
                // update Gitlab archives to the proper reference
                $url = 'https://gitlab.com/api/v4/projects/' . $match[1] . '/repository/archive.' . $match[2] . '?sha=' . $ref;
            }
        } elseif (in_array($host, $config->get('github-domains'), true)) {
            $url = Preg::replace('{(/repos/[^/]+/[^/]+/(zip|tar)ball)(?:/.+)?$}i', '$1/'.$ref, $url);
        } elseif (in_array($host, $config->get('gitlab-domains'), true)) {
            $url = Preg::replace('{(/api/v[34]/projects/[^/]+/repository/archive\.(?:zip|tar\.gz|tar\.bz2|tar)\?sha=).+$}i', '${1}'.$ref, $url);
        }

        assert($url !== '');

        return $url;
    }

    /**
     * @param non-empty-string $url
     * @return non-empty-string
     */
    public static function getOrigin(Config $config, string $url): string
    {
        if (0 === strpos($url, 'file://')) {
            return $url;
        }

        $origin = (string) parse_url($url, PHP_URL_HOST);
        if ($port = parse_url($url, PHP_URL_PORT)) {
            $origin .= ':'.$port;
        }

        if (str_ends_with($origin, '.github.com') && $origin !== 'codeload.github.com') {
            return 'github.com';
        }

        if ($origin === 'repo.packagist.org') {
            return 'packagist.org';
        }

        if ($origin === '') {
            $origin = $url;
        }

        // Gitlab can be installed in a non-root context (i.e. gitlab.com/foo). When downloading archives the originUrl
        // is the host without the path, so we look for the registered gitlab-domains matching the host here
        if (
            false === strpos($origin, '/')
            && !in_array($origin, $config->get('gitlab-domains'), true)
        ) {
            foreach ($config->get('gitlab-domains') as $gitlabDomain) {
                // configured domains may spell out a port the URL omits, see GitLab::authorizeOAuth
                $bcDomain = Preg::replace('{^([^/]+):\d+}', '$1', $gitlabDomain);
                if ($gitlabDomain !== '' && ($bcDomain === $origin || str_starts_with($bcDomain, $origin.'/'))) {
                    return $gitlabDomain;
                }
            }
        }

        return $origin;
    }

    /**
     * Whether a redirect to the given URL may be followed. Composer only follows
     * redirects to http(s) targets, never to other stream wrappers (file://, etc.).
     *
     * @internal
     */
    public static function isAllowedRedirect(string $url): bool
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);

        return is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true);
    }

    /**
     * Resolves the Location of a redirect against the URL that was requested,
     * following RFC 3986 section 5.2 (relative paths, query-only references and
     * dot segments included).
     *
     * @internal
     */
    public static function resolveRedirect(string $url, string $location): string
    {
        if (is_string(parse_url($location, PHP_URL_SCHEME))) {
            // Absolute URL; e.g. https://example.com/composer
            return $location;
        }

        // the regex from RFC 3986 appendix B always matches
        Preg::match('{^([^:/?#]+:)?(//[^/?#]*)?([^?#]*)(\?[^#]*)?(#.*)?$}s', $url, $base);
        Preg::match('{^(//[^/?#]*)?([^?#]*)(\?[^#]*)?(#.*)?$}s', $location, $reference);

        $scheme = $base[1] ?? '';
        if ('' !== ($reference[1] ?? '')) {
            // Scheme relative; e.g. //example.com/foo
            return $scheme.$location;
        }

        $authority = $base[2] ?? '';
        $path = $reference[2] ?? '';
        $query = $reference[3] ?? '';
        if ('' === $path) {
            // Query or fragment only; e.g. ?page=2
            $path = $base[3] ?? '';
            if ('' === $query) {
                $query = $base[4] ?? '';
            }
        } elseif ('/' !== $path[0]) {
            // Relative path; e.g. foo or ../foo, relative to the directory of the requested path
            $basePath = $base[3] ?? '';
            if ('' === $basePath && '' !== $authority) {
                $path = '/'.$path;
            } elseif (false !== ($lastSlash = strrpos($basePath, '/'))) {
                $path = substr($basePath, 0, $lastSlash + 1).$path;
            }
        }

        return $scheme.$authority.self::removeDotSegments($path).$query.($reference[4] ?? '');
    }

    /**
     * Removes "." and ".." segments from a URL path, see RFC 3986 section 5.2.4
     */
    private static function removeDotSegments(string $path): string
    {
        $segments = explode('/', $path);
        $last = count($segments) - 1;
        $output = [];
        foreach ($segments as $index => $segment) {
            if ('.' !== $segment && '..' !== $segment) {
                $output[] = $segment;
                continue;
            }

            // the empty segment before the leading "/" of an absolute path stays
            if ('..' === $segment && count($output) > 1) {
                array_pop($output);
            }
            // a path ending in "." or ".." still ends in a "/"
            if ($index === $last) {
                $output[] = '';
            }
        }

        return implode('/', $output);
    }

    public static function sanitize(string $url): string
    {
        // GitHub repository rename result in redirect locations containing the access_token as GET parameter
        // e.g. https://api.github.com/repositories/9999999999?access_token=github_token
        $url = Preg::replace('{([&?]access_token=)[^&]+}', '$1***', $url);

        if (!str_contains($url, '@')) {
            return $url;
        }

        // matches every scheme://user:pass@ in the string as URLs are usually embedded in a longer
        // message, plus a scheme-less one at the very start for URLs passed in on their own
        $url = Preg::replaceCallback('{(?:(?P<prefix>[a-z0-9][a-z0-9+.-]*://)|\A)(?P<user>[^:/\s?#]*)(?::(?P<password>[^\s/?#]*))?@}i', static function ($m): string {
            $user = self::sanitizeUsername($m['user']);
            if (($m['password'] ?? '') !== '') {
                return $m['prefix'].$user.':***@';
            }

            return $m['prefix'].$user.'@';
        }, $url);

        return $url;
    }

    /**
     * Removes the credentials from a URL entirely, for URLs which get persisted somewhere (e.g. in a git remote)
     *
     * Unlike sanitize() this also drops the username, as a bare token in the user slot is a credential too.
     */
    public static function stripCredentials(string $url): string
    {
        return Preg::replaceCallback('{(?P<prefix>[a-z0-9][a-z0-9+.-]*://)(?P<user>[^:/\s?#]*)(?::(?P<password>[^\s/?#]*))?@}i', static function ($m): string {
            if (($m['password'] ?? '') === '' && !Preg::isMatch('{^https?://$}i', $m['prefix'])) {
                return $m['prefix'].$m['user'].'@';
            }

            return $m['prefix'];
        }, $url);
    }

    /**
     * Returns a display-safe version of the user/token part of a URL's userinfo.
     *
     * Modern GitHub tokens (e.g. ghp_xxx, github_pat_xxx) and any other long (12char+) value keep
     * only their first 3 chars (enough to tell which token is in use); short values (typical
     * account names) and well-known non-secret markers are returned unchanged.
     */
    public static function sanitizeUsername(string $user): string
    {
        // well-known non-secret credential markers (e.g. Bitbucket's x-token-auth) are safe to show verbatim
        if (in_array($user, self::NON_SECRET_CREDENTIALS, true)) {
            return $user;
        }
        // GitHub tokens and any other long (12char+) value keep only their first 3 chars
        if (Preg::isMatch(GitHub::GITHUB_TOKEN_REGEX, $user) || strlen($user) >= 12) {
            return substr($user, 0, 3).'***';
        }

        return $user;
    }
}
