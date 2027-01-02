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

namespace Composer\Test\Util;

use Composer\Util\Url;
use Composer\Test\TestCase;
use Composer\Config;

final class UrlTest extends TestCase
{
    /**
     * @dataProvider distRefsProvider
     *
     * @param array<string, mixed> $conf
     * @param non-empty-string $url
     */
    public function testUpdateDistReference(string $url, string $expectedUrl, array $conf = [], string $ref = 'newref'): void
    {
        $config = new Config();
        $config->merge(['config' => $conf]);

        self::assertSame($expectedUrl, Url::updateDistReference($config, $url, $ref));
    }

    public static function distRefsProvider(): array
    {
        return [
            // github
            ['https://github.com/foo/bar/zipball/abcd',            'https://api.github.com/repos/foo/bar/zipball/newref'],
            ['https://www.github.com/foo/bar/zipball/abcd',        'https://api.github.com/repos/foo/bar/zipball/newref'],
            ['https://github.com/foo/bar/archive/abcd.zip',        'https://api.github.com/repos/foo/bar/zipball/newref'],
            ['https://github.com/foo/bar/archive/abcd.tar.gz',     'https://api.github.com/repos/foo/bar/tarball/newref'],
            ['https://api.github.com/repos/foo/bar/tarball',       'https://api.github.com/repos/foo/bar/tarball/newref'],
            ['https://api.github.com/repos/foo/bar/tarball/abcd',  'https://api.github.com/repos/foo/bar/tarball/newref'],

            // github enterprise
            ['https://mygithub.com/api/v3/repos/foo/bar/tarball/abcd',  'https://mygithub.com/api/v3/repos/foo/bar/tarball/newref', ['github-domains' => ['mygithub.com']]],

            // bitbucket
            ['https://bitbucket.org/foo/bar/get/abcd.zip',         'https://bitbucket.org/foo/bar/get/newref.zip'],
            ['https://www.bitbucket.org/foo/bar/get/abcd.tar.bz2', 'https://bitbucket.org/foo/bar/get/newref.tar.bz2'],

            // gitlab
            ['https://gitlab.com/api/v4/projects/foo%2Fbar/repository/archive.zip?sha=abcd',       'https://gitlab.com/api/v4/projects/foo%2Fbar/repository/archive.zip?sha=newref'],
            ['https://www.gitlab.com/api/v4/projects/foo%2Fbar/repository/archive.zip?sha=abcd',   'https://gitlab.com/api/v4/projects/foo%2Fbar/repository/archive.zip?sha=newref'],
            ['https://gitlab.com/api/v3/projects/foo%2Fbar/repository/archive.tar.gz?sha=abcd',    'https://gitlab.com/api/v4/projects/foo%2Fbar/repository/archive.tar.gz?sha=newref'],

            // gitlab enterprise
            ['https://mygitlab.com/api/v4/projects/foo%2Fbar/repository/archive.tar.gz?sha=abcd',  'https://mygitlab.com/api/v4/projects/foo%2Fbar/repository/archive.tar.gz?sha=newref', ['gitlab-domains' => ['mygitlab.com']]],
            ['https://mygitlab.com/api/v3/projects/foo%2Fbar/repository/archive.tar.bz2?sha=abcd', 'https://mygitlab.com/api/v3/projects/foo%2Fbar/repository/archive.tar.bz2?sha=newref', ['gitlab-domains' => ['mygitlab.com']]],
            ['https://mygitlab.com/api/v3/projects/foo%2Fbar/repository/archive.tar.bz2?sha=abcd', 'https://mygitlab.com/api/v3/projects/foo%2Fbar/repository/archive.tar.bz2?sha=65', ['gitlab-domains' => ['mygitlab.com']], '65'],
        ];
    }

    /**
     * @dataProvider getOriginProvider
     *
     * @param non-empty-string $url
     * @param list<string> $extraGitlabDomains domains merged on top of the default gitlab.com
     */
    public function testGetOrigin(string $expected, string $url, array $extraGitlabDomains): void
    {
        $config = $this->getConfig(['gitlab-domains' => $extraGitlabDomains]);

        self::assertSame($expected, Url::getOrigin($config, $url));
    }

    public static function getOriginProvider(): array
    {
        return [
            // a host that is only a shorter prefix of a configured domain must not resolve to it
            ['gitlab.example.co', 'https://gitlab.example.co/foo/bar/repository/archive.zip', ['gitlab.example.com']],
            ['gitlab.example.co', 'https://gitlab.example.co/foo/bar/repository/archive.zip', ['gitlab.example.co.uk/gitlab']],
            ['gitlab.example.com', 'https://gitlab.example.com/foo/bar/repository/archive.zip', ['gitlab.example.com']],
            ['gitlab.example.com/gitlab', 'https://gitlab.example.com/foo/bar/repository/archive.zip', ['gitlab.example.com/gitlab']],
            // a configured domain may spell out a port the URL omits
            ['gitlab.example.com:443', 'https://gitlab.example.com/foo/bar/repository/archive.zip', ['gitlab.example.com:443']],
            ['gitlab.example.com:443/gitlab', 'https://gitlab.example.com/foo/bar/repository/archive.zip', ['gitlab.example.com:443/gitlab']],
        ];
    }

    /**
     * @dataProvider sanitizeProvider
     */
    public function testSanitize(string $expected, string $url): void
    {
        self::assertSame($expected, Url::sanitize($url));
    }

    /**
     * @dataProvider sanitizeProvider
     */
    public function testSanitizeIsIdempotent(string $expected, string $url): void
    {
        self::assertSame($expected, Url::sanitize(Url::sanitize($url)));
    }

    /**
     * @dataProvider isAllowedRedirectProvider
     */
    public function testIsAllowedRedirect(bool $expected, string $url): void
    {
        self::assertSame($expected, Url::isAllowedRedirect($url));
    }

    public static function isAllowedRedirectProvider(): array
    {
        return [
            [true, 'http://example.org/foo'],
            [true, 'https://example.org/foo'],
            [true, 'HTTPS://example.org/foo'],
            [false, 'file://localhost/etc/passwd'],
            [false, 'file:///etc/passwd'],
            [false, 'phar://archive.phar/file'],
            [false, 'data://text/plain;base64,Zm9v'],
            [false, 'ftp://example.org/foo'],
            [false, '/foo/bar'],
            [false, 'example.org/foo'],
        ];
    }

    /**
     * @dataProvider resolveRedirectProvider
     */
    public function testResolveRedirect(string $expected, string $url, string $location): void
    {
        self::assertSame($expected, Url::resolveRedirect($url, $location));
    }

    public static function resolveRedirectProvider(): array
    {
        $rfcBase = 'http://a/b/c/d;p?q';

        return [
            // RFC 3986 section 5.4.1, normal examples
            ['g:h', $rfcBase, 'g:h'],
            ['http://a/b/c/g', $rfcBase, 'g'],
            ['http://a/b/c/g', $rfcBase, './g'],
            ['http://a/b/c/g/', $rfcBase, 'g/'],
            ['http://a/g', $rfcBase, '/g'],
            ['http://g', $rfcBase, '//g'],
            ['http://a/b/c/d;p?y', $rfcBase, '?y'],
            ['http://a/b/c/g?y', $rfcBase, 'g?y'],
            ['http://a/b/c/d;p?q#s', $rfcBase, '#s'],
            ['http://a/b/c/g#s', $rfcBase, 'g#s'],
            ['http://a/b/c/g?y#s', $rfcBase, 'g?y#s'],
            ['http://a/b/c/;x', $rfcBase, ';x'],
            ['http://a/b/c/g;x', $rfcBase, 'g;x'],
            ['http://a/b/c/g;x?y#s', $rfcBase, 'g;x?y#s'],
            ['http://a/b/c/', $rfcBase, '.'],
            ['http://a/b/c/', $rfcBase, './'],
            ['http://a/b/', $rfcBase, '..'],
            ['http://a/b/', $rfcBase, '../'],
            ['http://a/b/g', $rfcBase, '../g'],
            ['http://a/', $rfcBase, '../..'],
            ['http://a/', $rfcBase, '../../'],
            ['http://a/g', $rfcBase, '../../g'],
            // RFC 3986 section 5.4.2, abnormal examples
            ['http://a/g', $rfcBase, '../../../g'],
            ['http://a/g', $rfcBase, '../../../../g'],
            ['http://a/g', $rfcBase, '/./g'],
            ['http://a/g', $rfcBase, '/../g'],
            ['http://a/b/c/g.', $rfcBase, 'g.'],
            ['http://a/b/c/.g', $rfcBase, '.g'],
            ['http://a/b/c/g..', $rfcBase, 'g..'],
            ['http://a/b/c/..g', $rfcBase, '..g'],
            ['http://a/b/g', $rfcBase, './../g'],
            ['http://a/b/c/g/', $rfcBase, './g/.'],
            ['http://a/b/c/g/h', $rfcBase, 'g/./h'],
            ['http://a/b/c/h', $rfcBase, 'g/../h'],
            ['http://a/b/c/g;x=1/y', $rfcBase, 'g;x=1/./y'],
            ['http://a/b/c/y', $rfcBase, 'g;x=1/../y'],
            ['http://a/b/c/g?y/./x', $rfcBase, 'g?y/./x'],
            ['http://a/b/c/g?y/../x', $rfcBase, 'g?y/../x'],
            ['http://a/b/c/g#s/./x', $rfcBase, 'g#s/./x'],
            ['http://a/b/c/g#s/../x', $rfcBase, 'g#s/../x'],
            // a location starting with a digit is not read as a regex backreference
            ['https://example.org/dist/1.0.0.zip', 'https://example.org/dist/latest', '1.0.0.zip'],
            ['https://example.org/dist/$1.zip', 'https://example.org/dist/latest', '$1.zip'],
            // the query of the requested URL is not part of its directory
            ['https://example.org/dist/pkg/1.0.zip', 'https://example.org/dist/pkg/latest.zip?sig=ab/cd', '1.0.zip'],
            ['https://example.org/files/x.zip', 'https://example.org/download?url=https://example.org/files/x.zip', '/files/x.zip'],
            ['https://example.org/foo', 'https://example.org', 'foo'],
            ['https://user:pass@example.org:8443/other.json', 'https://user:pass@example.org:8443/packages.json', 'other.json'],
            ['https://[::1]:8080/other.json', 'https://[::1]:8080/packages.json', '/other.json'],
            ['https://example.net/other.json', 'https://example.org/packages.json', '//example.net/other.json'],
        ];
    }

    public static function sanitizeProvider(): array
    {
        return [
            // empty input safe (callers may pass `$x ?? ''` for nullable URLs)
            ['', ''],
            // with scheme
            ['https://foo:***@example.org/', 'https://foo:bar@example.org/'],
            ['https://foo@example.org/', 'https://foo@example.org/'],
            ['https://example.org/', 'https://example.org/'],
            ['http://10a***:***@example.org', 'http://10a8f08e8d7b7b9:foo@example.org'],
            ['https://foo:***@example.org:123/', 'https://foo:bar@example.org:123/'],
            ['https://example.org/foo/bar?access_token=***', 'https://example.org/foo/bar?access_token=abcdef'],
            ['https://example.org/foo/bar?foo=bar&access_token=***', 'https://example.org/foo/bar?foo=bar&access_token=abcdef'],
            ['https://ghp***:***@github.com/acme/repo', 'https://ghp_1234567890abcdefghijklmnopqrstuvwxyzAB:x-oauth-basic@github.com/acme/repo'],
            ['https://git***:***@github.com/acme/repo', 'https://github_pat_1234567890abcdefghijkl_1234567890abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVW:x-oauth-basic@github.com/acme/repo'],
            ['http://abc***:***@example.org:123/', 'http://abcdefghijkl:bar@example.org:123/'],
            ['https://abc***:***@example.org:123/', 'https://abcdefghijklmnop:bar@example.org:123/'],
            // token/long username in the user slot without a password (e.g. https://TOKEN@host)
            ['https://ghp***@github.com/acme/repo', 'https://ghp_1234567890abcdefghijklmnopqrstuvwxyzAB@github.com/acme/repo'],
            ['https://git***@github.com/acme/repo', 'https://github_pat_1234567890abcdefghijkl_1234567890abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVW@github.com/acme/repo'],
            ['http://10a***@example.org', 'http://10a8f08e8d7b7b9@example.org'],
            ['https://abc***@example.org:123/', 'https://abcdefghijklmnop@example.org:123/'],
            // well-known non-secret credential markers are shown verbatim even though they are 12char+
            ['https://x-token-auth:***@bitbucket.org/acme/repo', 'https://x-token-auth:secret@bitbucket.org/acme/repo'],
            ['https://gitlab-ci-token:***@gitlab.example.org/', 'https://gitlab-ci-token:realtoken@gitlab.example.org/'],
            // without scheme
            ['foo:***@example.org/', 'foo:bar@example.org/'],
            ['foo@example.org/', 'foo@example.org/'],
            ['example.org/', 'example.org/'],
            ['10a***:***@example.org', '10a8f08e8d7b7b9:foo@example.org'],
            ['foo:***@example.org:123/', 'foo:bar@example.org:123/'],
            ['example.org/foo/bar?access_token=***', 'example.org/foo/bar?access_token=abcdef'],
            ['example.org/foo/bar?foo=bar&access_token=***', 'example.org/foo/bar?foo=bar&access_token=abcdef'],
            ['abc***:***@example.org:123/', 'abcdefghijkl:bar@example.org:123/'],
            ['abc***:***@example.org:123/', 'abcdefghijklmnop:bar@example.org:123/'],
            ['ghp***@github.com/acme/repo', 'ghp_1234567890abcdefghijklmnopqrstuvwxyzAB@github.com/acme/repo'],
            ['10a***@example.org', '10a8f08e8d7b7b9@example.org'],
            ['abc***@example.org:123/', 'abcdefghijklmnop@example.org:123/'],
            // anywhere in the string, as URLs usually reach sanitize() embedded in a longer message
            ['Failed to execute git clone --mirror -- https://foo:***@example.org/private/repo.git /cache/repo', 'Failed to execute git clone --mirror -- https://foo:bar@example.org/private/repo.git /cache/repo'],
            ['tried https://foo:***@example.org/a and https://baz:***@example.com/b', 'tried https://foo:bar@example.org/a and https://baz:qux@example.com/b'],
            ["fatal: unable to access 'https://gitlab-ci-token:***@example.org/g/r.git/'", "fatal: unable to access 'https://gitlab-ci-token:realtoken@example.org/g/r.git/'"],
            // passwords/usernames containing @ are masked up to the last @ of the authority
            ['https://foo:***@example.org/repo.git', 'https://foo:bar@baz@example.org/repo.git'],
            ['https://use***:***@example.org/repo.git', 'https://user@corp.example:realtoken@example.org/repo.git'],
            // empty user slot, e.g. https://:TOKEN@host
            ['https://:***@example.org/', 'https://:realtoken@example.org/'],
            // empty password slot, e.g. https://TOKEN:@host
            ['https://ghp***@github.com/acme/repo', 'https://ghp_1234567890abcdefghijklmnopqrstuvwxyzAB:@github.com/acme/repo'],
            // schemes containing + . -
            ['git+ssh://foo:***@example.org/repo.git', 'git+ssh://foo:bar@example.org/repo.git'],
            ['svn+ssh://foo:***@example.org/repo', 'svn+ssh://foo:bar@example.org/repo'],
            // @ without credentials in front of it is left alone
            ["fatal: unable to access 'https://example.org/private/repo.git/': Could not resolve host", "fatal: unable to access 'https://example.org/private/repo.git/': Could not resolve host"],
            ['https://example.org/foo/bar@2x.png', 'https://example.org/foo/bar@2x.png'],
        ];
    }

    /**
     * @dataProvider stripCredentialsProvider
     */
    public function testStripCredentials(string $expected, string $url): void
    {
        self::assertSame($expected, Url::stripCredentials($url));
    }

    public static function stripCredentialsProvider(): array
    {
        return [
            ['https://example.org/repo.git', 'https://user:pass@example.org/repo.git'],
            // a bare token in the user slot is a credential too, and has no colon to key off
            ['https://github.com/acme/repo.git', 'https://ghp_1234567890abcdefghijklmnopqrstuvwxyzAB@github.com/acme/repo.git'],
            ['https://example.org/repo.git', 'https://user:pa@ss@example.org/repo.git'],
            ['https://example.org:8080/repo.git', 'https://user:pass@example.org:8080/repo.git'],
            ['https://example.org/repo.git?ref=a@b', 'https://user:pass@example.org/repo.git?ref=a@b'],
            // token in the user slot with an empty password, as Git::runCommands() builds for token-only http-basic auth
            ['https://github.com/acme/repo.git', 'https://ghp_1234567890abcdefghijklmnopqrstuvwxyzAB:@github.com/acme/repo.git'],
            ['https://example.org/repo.git', 'https://:@example.org/repo.git'],
            // nothing to strip
            ['https://example.org/repo.git', 'https://example.org/repo.git'],
            ['https://example.org/@scope/repo.git', 'https://example.org/@scope/repo.git'],
            ['git@example.org:acme/repo.git', 'git@example.org:acme/repo.git'],
            // ssh login name is not a credential and must be preserved
            ['ssh://git@example.org/repo.git', 'ssh://git@example.org/repo.git'],
            ['ssh://gogs@git.int.example/group/pkg.git', 'ssh://gogs@git.int.example/group/pkg.git'],
            ['ssh://git.int.example/group/pkg.git', 'ssh://gogs:secret@git.int.example/group/pkg.git'],
            ['ssh://gogs@git.int.example/group/pkg.git', 'ssh://gogs:@git.int.example/group/pkg.git'],
            ['git+ssh://gogs@git.int.example/group/pkg.git', 'git+ssh://gogs@git.int.example/group/pkg.git'],
            ['git+ssh://git.int.example/group/pkg.git', 'git+ssh://gogs:secret@git.int.example/group/pkg.git'],
        ];
    }
}
