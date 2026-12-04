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

namespace Composer\Test\DependencyResolver;

use Composer\DependencyResolver\LockTransaction;
use Composer\IO\NullIO;
use Composer\Package\Package;
use Composer\Repository\ComposerRepository;
use Composer\Test\Mock\FactoryMock;
use Composer\Test\TestCase;

class LockTransactionTest extends TestCase
{
    /**
     * @dataProvider provideLocalPathPackages
     *
     * @param string $repositoryUrl
     * @param array<string, mixed> $data
     * @param bool $expectError
     */
    public function testValidateLocalPaths($repositoryUrl, array $data, $expectError)
    {
        $repository = new ComposerRepository(
            array('url' => $repositoryUrl),
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock()
        );

        $package = new Package('foo/bar', '1.0.0.0', '1.0.0');
        if (isset($data['dist'])) {
            $package->setDistType($data['dist'][0]);
            $package->setDistUrl($data['dist'][1]);
        }
        if (isset($data['source'])) {
            $package->setSourceType('git');
            $package->setSourceUrl($data['source']);
            $package->setSourceReference('abc');
        }
        if (isset($data['dist-mirror'])) {
            $package->setDistMirrors(array(array('url' => $data['dist-mirror'], 'preferred' => true)));
        }
        $package->setRepository($repository);

        $e = null;
        try {
            LockTransaction::validateLocalPaths($package);
        } catch (\Composer\Exception\SecurityException $e) {
        }

        $this->assertSame($expectError, $e !== null);
    }

    public function provideLocalPathPackages()
    {
        return array(
            'path dist from http repo' => array('https://example.org/packages.json', array('dist' => array('path', '/srv/foo')), true),
            'uppercase path dist from http repo' => array('https://example.org/packages.json', array('dist' => array('PATH', '/srv/foo')), true),
            'file dist from http repo' => array('http://example.org/packages.json', array('dist' => array('zip', 'FILE:///srv/foo.zip')), true),
            'bare path dist from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', '/srv/foo.zip')), true),
            'file source from http repo' => array('https://example.org/packages.json', array('source' => 'file:///srv/foo.git'), true),
            'relative source from http repo' => array('https://example.org/packages.json', array('source' => '../foo'), true),
            'local mirror from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'https://example.org/foo.zip'), 'dist-mirror' => 'file:///srv/%package%.zip'), true),
            'remote urls from http repo' => array('https://example.org/packages.json', array('source' => 'git@example.org:foo/bar.git'), false),
            'path dist from local repo' => array('file:///srv/repo/packages.json', array('dist' => array('path', '/srv/foo')), false),
            'file dist from local repo' => array('file:///srv/repo/packages.json', array('dist' => array('zip', 'file:///srv/foo.zip')), false),
        );
    }
}
