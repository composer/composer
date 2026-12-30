<?php

/*
 * This file is part of Composer.
 *
 * (c) Nils Adermann <naderman@naderman.de>
 *     Jordi Boggiano <j.boggiano@seld.be>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Composer\Package;

use Composer\Exception\SecurityException;
use Composer\Pcre\Preg;
use Composer\Repository\ComposerRepository;
use Composer\Util\Perforce;
use Composer\Util\Url;

/**
 * @internal
 */
class LocalPathValidator
{
    /**
     * Local paths are only meant for packages from local repositories, so packages from remote ones have to be
     * checked before they are locked or downloaded. This is not possible later, as the lock file loses their origin.
     *
     * @throws SecurityException
     * @return void
     */
    public static function validate(PackageInterface $package)
    {
        if ($package instanceof AliasPackage) {
            $package = $package->getAliasOf();
        }

        $repo = $package->getRepository();
        if (!$repo instanceof ComposerRepository) {
            return;
        }
        $repoConfig = $repo->getRepoConfig();
        if (!Preg::isMatch('{^https?://}i', $repoConfig['url'])) {
            return;
        }

        if (strtolower(trim((string) $package->getDistType())) === 'path') {
            throw new SecurityException($package->getPrettyName().' from '.$repo->getRepoName().' has a path dist, which is only allowed in local repositories.');
        }

        // these are checked before placeholders are expanded, as the values used when installing from the lock file can differ
        $urls = array(
            'source.url' => array($package->getSourceUrl()),
            'dist.url' => array($package->getDistUrl()),
            'source mirror' => array(),
            'dist mirror' => array(),
        );
        foreach (array('source' => $package->getSourceMirrors(), 'dist' => $package->getDistMirrors()) as $type => $mirrors) {
            foreach ((array) $mirrors as $mirror) {
                $urls[$type.' mirror'][] = $mirror['url'];
            }
        }
        foreach ($urls as $field => $fieldUrls) {
            $isDist = 0 === strpos($field, 'dist');
            foreach ($fieldUrls as $url) {
                if ($url !== null && $url !== '' && !($isDist ? self::isRemoteDistUrl($url) : self::isRemoteSourceUrl($url, (string) $package->getSourceType()))) {
                    throw new SecurityException($package->getPrettyName().' from '.$repo->getRepoName().' has a '.$field.' which is not a supported remote URL, local paths are only allowed in local repositories: '.Url::sanitize($url));
                }
            }
        }
    }

    /**
     * This has to be an allowlist, as PHP treats URLs with an unknown scheme as local paths. That includes ftps if openssl is missing.
     *
     * @param string $url
     * @return bool
     */
    private static function isRemoteDistUrl($url)
    {
        return Preg::isMatch('{^(?:https?|ftp)://}i', $url);
    }

    /**
     * VCS clients may treat anything they do not know as a local path, including known schemes in uppercase
     *
     * @param string $url
     * @param string $type
     * @return bool
     */
    private static function isRemoteSourceUrl($url, $type)
    {
        switch (strtolower($type)) {
            case 'perforce':
                return Perforce::isValidPort($url);
            case 'git':
                return Preg::isMatch('{^(?:
                    (?:https?|ssh|git|git\+ssh|ssh\+git|codecommit)://
                    | codecommit::[a-z0-9-]+://
                    | (?!file:)[^\s/\\\\:%][^/\\\\:%]+:(?!:|//) # host:path, with 2+ chars to exclude windows drive letters
                    | (?:[^\s/\\\\:%]+@)?\[[0-9a-fA-F:.]+\]: # [ipv6]:path
                )}x', $url);
            case 'hg':
                return Preg::isMatch('{^(?:https?|static-http|ssh)://}', $url);
            case 'svn':
                return Preg::isMatch('{^(?:https?|svn(?:\+[a-z0-9-]+)?)://}', $url);
            default:
                return Preg::isMatch('{^(?:https?|ssh)://}', $url);
        }
    }
}
