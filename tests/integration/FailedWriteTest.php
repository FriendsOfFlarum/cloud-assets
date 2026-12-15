<?php

/*
 * This file is part of fof/cloud-assets.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\CloudAssets\Tests\integration;

use Aws\CommandInterface;
use Aws\S3\Exception\S3Exception;
use Flarum\Foundation\Paths;
use Flarum\Testing\integration\ConsoleTestCase;
use FoF\CloudAssets\Config\AwsConfig;
use FoF\CloudAssets\Config\Credentials;
use FoF\CloudAssets\Extend\CloudAssets;
use FoF\CloudAssets\Filesystem\CloudDisk;
use GuzzleHttp\Promise\Create;
use Illuminate\Contracts\Filesystem\Factory;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\Test;

class FailedWriteTest extends ConsoleTestCase
{
    private TestHandler $log;

    private function disk(): CloudDisk
    {
        $this->extend(new CloudAssets(new AwsConfig(
            bucket: 'b',
            region: 'eu-west-1',
            credentials: Credentials::keyPair('k', 's'),
        )));

        $container = $this->app()->getContainer();
        $container->instance('log', new Logger('test', [$this->log = new TestHandler()]));

        $disk = $container->make(Factory::class)->disk('flarum-avatars');
        $this->assertInstanceOf(CloudDisk::class, $disk);

        $disk->getClient()->getHandlerList()->setHandler(
            fn (CommandInterface $command) => Create::rejectionFor(new S3Exception('AccessDenied by bucket', $command))
        );

        return $disk;
    }

    #[Test]
    public function a_refused_write_is_logged()
    {
        $this->assertFalse($this->disk()->put('a.png', 'x'));

        $this->assertTrue($this->log->hasErrorThatContains('AccessDenied by bucket'));
    }

    #[Test]
    public function the_copy_command_counts_a_refused_write_as_failed()
    {
        $this->disk();

        $file = $this->app()->getContainer()->make(Paths::class)->public.'/assets/avatars/refused.png';
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, 'x');

        try {
            $output = $this->runCommand([
                'command' => 'cloud-assets:copy',
                '--disk'  => ['flarum-avatars'],
                '--force' => true,
            ]);
        } finally {
            unlink($file);
        }

        $this->assertStringContainsString('refused.png — could not be written', $output);
        $this->assertStringContainsString('Copied 0 file(s)', $output);
    }

    #[Test]
    public function a_failed_read_is_not_logged()
    {
        $this->assertNull($this->disk()->get('missing.png'));

        $this->assertSame([], $this->log->getRecords());
    }
}
