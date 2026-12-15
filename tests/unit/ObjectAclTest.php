<?php

/*
 * This file is part of fof/cloud-assets.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\CloudAssets\Tests\unit;

use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Flarum\Foundation\Config;
use Flarum\Foundation\Paths;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\CloudAssets\Config\AwsConfig;
use FoF\CloudAssets\Config\Credentials;
use FoF\CloudAssets\Config\GenericConfig;
use FoF\CloudAssets\Config\MinioConfig;
use FoF\CloudAssets\Config\R2Config;
use FoF\CloudAssets\Config\SpacesConfig;
use FoF\CloudAssets\Config\StorageConfig;
use FoF\CloudAssets\Driver\CloudDriver;
use FoF\CloudAssets\Filesystem\CloudDisk;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Asserted on the HTTP request, because Flysystem and the SDK both supply an
 * ACL of their own when they are given none.
 */
class ObjectAclTest extends TestCase
{
    /**
     * Above the SDK's 16 MB threshold for a multipart upload.
     */
    private const MULTIPART_SIZE = 17 * 1024 * 1024;

    /** @var list<array{string, string|null}> operation, and its ACL or null for none */
    private array $sent = [];

    /** @var list<array<string, mixed>>|null what `GetObjectAcl` answers, or null to refuse it */
    private ?array $grants = null;

    /**
     * @return array<string, array{StorageConfig}>
     */
    public static function providersWithoutAcls(): array
    {
        $credentials = Credentials::keyPair('k', 's');

        return [
            'aws'     => [new AwsConfig(bucket: 'b', region: 'eu-west-1', credentials: $credentials, privateBucket: 'p')],
            'r2'      => [new R2Config(accountId: 'a', bucket: 'b', credentials: $credentials, privateBucket: 'p')],
            'minio'   => [new MinioConfig(endpoint: 'https://minio:9000', bucket: 'b', credentials: $credentials, privateBucket: 'p')],
            'generic' => [new GenericConfig(endpoint: 'https://s3.test', bucket: 'b', credentials: $credentials, privateBucket: 'p')],
        ];
    }

    #[Test]
    #[DataProvider('providersWithoutAcls')]
    public function no_write_carries_an_acl_where_they_are_unsupported(StorageConfig $config): void
    {
        $assets = $this->disk($config, 'flarum-assets', '/forum/public/assets', ['visibility' => 'public']);
        $avatars = $this->disk($config, 'flarum-avatars', '/forum/public/assets/avatars');
        $private = $this->disk($config, 'gdpr-export', '/forum/storage/gdpr-exports');

        $this->assertTrue($assets->put('fonts/fa-solid-900.woff2', 'x'));
        $this->assertTrue($avatars->put('a.png', 'x', 'public'));
        $this->assertTrue($avatars->put('b.png', 'x', ['ACL' => 'public-read']));
        $this->assertTrue($private->writeStream('export.zip', $this->stream(1)));
        $this->assertTrue($private->writeStream('large.zip', $this->stream(self::MULTIPART_SIZE)));

        $this->assertSame([
            ['PutObject', null],
            ['PutObject', null],
            ['PutObject', null],
            ['PutObject', null],
            ['CreateMultipartUpload', null],
        ], $this->sent);
    }

    #[Test]
    #[DataProvider('providersWithoutAcls')]
    public function a_copy_neither_reads_nor_sends_an_acl_where_they_are_unsupported(StorageConfig $config): void
    {
        $avatars = $this->disk($config, 'flarum-avatars', '/forum/public/assets/avatars');

        $this->assertTrue($avatars->copy('a.png', 'b.png'));
        $this->assertTrue($avatars->move('a.png', 'c.png'));

        $this->assertSame([['CopyObject', null], ['CopyObject', null]], $this->sent);
    }

    #[Test]
    public function a_service_with_acls_is_sent_the_disks_visibility(): void
    {
        $credentials = Credentials::keyPair('k', 's');

        foreach ([
            new SpacesConfig(region: 'ams3', bucket: 'b', credentials: $credentials, privateBucket: 'p'),
            new AwsConfig(bucket: 'b', region: 'eu-west-1', credentials: $credentials, privateBucket: 'p', legacyAcls: true),
        ] as $config) {
            $this->sent = [];

            $this->disk($config, 'flarum-assets', '/forum/public/assets', ['visibility' => 'public'])->put('fonts/a.woff2', 'x');
            $this->disk($config, 'gdpr-export', '/forum/storage/gdpr-exports')->writeStream('export.zip', $this->stream(1));

            $this->assertSame([['PutObject', 'public-read'], ['PutObject', 'private']], $this->sent);
        }
    }

    #[Test]
    public function a_copy_keeps_the_sources_acl_where_they_are_supported(): void
    {
        $this->grants = [[
            'Grantee'    => ['URI' => 'http://acs.amazonaws.com/groups/global/AllUsers'],
            'Permission' => 'READ',
        ]];

        $config = new SpacesConfig(region: 'ams3', bucket: 'b', credentials: Credentials::keyPair('k', 's'));

        // The disk declares no visibility, so `public-read` can only have come
        // from the source.
        $this->assertTrue($this->disk($config, 'flarum-avatars', '/forum/public/assets/avatars')->copy('a.png', 'b.png'));

        $this->assertSame([['CopyObject', 'public-read']], $this->sent);
    }

    /**
     * @param array<string, mixed> $localConfig
     */
    private function disk(StorageConfig $config, string $name, string $root, array $localConfig = []): CloudDisk
    {
        $driver = new CloudDriver(
            new Paths(['base' => '/forum', 'public' => '/forum/public', 'storage' => '/forum/storage']),
            $config,
            new Container()
        );

        $disk = $driver->build(
            $name,
            $this->createStub(SettingsRepositoryInterface::class),
            new Config(['url' => 'https://forum.test']),
            ['root' => $root] + $localConfig
        );

        $this->assertInstanceOf(CloudDisk::class, $disk);

        $disk->getClient()->getHandlerList()->setHandler($this->respond(...));

        return $disk;
    }

    private function respond(CommandInterface $command, RequestInterface $request): PromiseInterface
    {
        $operation = $command->getName();

        if (in_array($operation, ['PutObject', 'CreateMultipartUpload', 'CopyObject'], true)) {
            $this->sent[] = [$operation, $request->hasHeader('x-amz-acl') ? $request->getHeaderLine('x-amz-acl') : null];
        }

        // R2 and MinIO do not implement it, and on AWS it takes a permission
        // the documented IAM policy does not grant.
        if ($operation === 'GetObjectAcl') {
            return $this->grants === null
                ? Create::rejectionFor(new S3Exception('NotImplemented', $command))
                : Create::promiseFor(new Result(['Grants' => $this->grants]));
        }

        return Create::promiseFor(new Result([
            'UploadId'      => 'upload',
            'ETag'          => 'etag',
            'ContentLength' => 1,
        ]));
    }

    /**
     * @return resource
     */
    private function stream(int $size)
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, str_repeat('x', $size));
        rewind($stream);

        return $stream;
    }
}
