<?php

declare(strict_types=1);

namespace Subugoe\IIIFBundle\Tests\Service;

use Imagine\Imagick\Imagine;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Subugoe\IIIFBundle\Service\FileService;
use Subugoe\IIIFBundle\Service\ImageService;
use Subugoe\IIIFBundle\Translator\TranslatorInterface;
use Subugoe\IIIFModel\Model\Document;
use Subugoe\IIIFModel\Model\Image\Image;
use Subugoe\IIIFModel\Model\PhysicalStructure;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

class ImageInformationMemoryTest extends TestCase
{
    private const ID = 'gdz:test:00000001';

    private function service(?FilesystemOperator $cache = null, ?FilesystemOperator $source = null, bool $originalCaching = false): ImageService
    {
        $document = new Document();
        $document->setId('test')->setImageFormat('tif');
        $document->addPhysicalStructure((new PhysicalStructure())->setIdentifier(self::ID)->setFilename('test/original.tif'));
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('getDocumentByImageId')->willReturn($document);
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext());
        $router->method('generate')->willReturn('https://images.example.test/iiif/image/'.self::ID);
        $imagine = $this->createMock(Imagine::class);
        $imagine->expects(self::never())->method('load');
        $service = new ImageService($imagine, $router, $translator, new FileService(
            $cache ?? new Filesystem(new InMemoryFilesystemAdapter()),
            $source ?? new Filesystem(new InMemoryFilesystemAdapter()),
        ));
        $service->setImageConfiguration([
            'http' => ['scheme' => 'https', 'host' => 'images.example.test'],
            'zoom_levels' => [1, 2, 4], 'tile_width' => 512, 'tile_height' => 512,
            'originals_caching' => $originalCaching,
        ]);

        return $service;
    }

    public static function formats(): array
    {
        return [['TIFF'], ['JPEG'], ['PNG']];
    }

    #[DataProvider('formats')]
    public function testPingPreservesMetadataForStringsAndStreams(string $format): void
    {
        $fixture = new \Imagick();
        $fixture->newImage(120, 80, new \ImagickPixel('white'));
        $fixture->setImageUnits(\Imagick::RESOLUTION_PIXELSPERINCH);
        $fixture->setImageResolution(300, 300);
        $fixture->setImageFormat($format);
        $blob = $fixture->getImageBlob();
        $fixture->clear();

        $reference = (new Imagine())->load($blob);
        $expectedPpi = $reference->getImagick()->getImageResolution();
        $reference->getImagick()->clear();
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $blob);
        rewind($stream);
        try {
            foreach ([$blob, $stream] as $input) {
                $info = $this->service()->getImageJsonInformation(self::ID, $input);
                self::assertSame(120, $info->getWidth());
                self::assertSame(80, $info->getHeight());
                self::assertSame($expectedPpi, $info->getPpi());
                self::assertSame('https://images.example.test/iiif/image/'.self::ID, $info->getId());
                self::assertSame([[30.0, 20.0], [60.0, 40.0], [120.0, 80.0]], array_map(static fn ($size) => [$size->getWidth(), $size->getHeight()], $info->getSizes()));
                self::assertCount(1, $info->getTiles());
                self::assertSame([1, 2, 4], $info->getTiles()[0]->getScaleFactors());
            }
            self::assertTrue(is_resource($stream), 'The caller retains ownership of its stream.');
        } finally {
            fclose($stream);
        }
    }

    public function testMetadataSupportsNonSeekableStreams(): void
    {
        $fixture = new \Imagick();
        $fixture->newImage(32, 24, new \ImagickPixel('white'));
        $fixture->setImageFormat('tiff');
        $blob = $fixture->getImageBlob();
        $fixture->clear();
        [$writer, $reader] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($writer, $blob);
        fclose($writer);
        try {
            self::assertFalse(stream_get_meta_data($reader)['seekable']);
            $info = $this->service()->getImageJsonInformation(self::ID, $reader);
            self::assertSame(32, $info->getWidth());
            self::assertSame(24, $info->getHeight());
        } finally {
            fclose($reader);
        }
    }

    public function testInvalidImageStillProducesNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->service()->getImageJsonInformation(self::ID, 'not an image');
    }

    private function streamSource($stream): FilesystemOperator
    {
        $source = $this->createMock(FilesystemOperator::class);
        $source->expects(self::once())->method('fileExists')->with('test/original.tif')->willReturn(true);
        $source->expects(self::never())->method('read');
        $source->expects(self::once())->method('readStream')->with('test/original.tif')->willReturn($stream);

        return $source;
    }

    public function testOriginalIsReadAsStreamAndLegacyStringAccessStillWorks(): void
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'original content');
        rewind($stream);
        $service = $this->service(source: $this->streamSource($stream));
        self::assertSame('original content', $service->getOriginalFileContents((new Image())->setIdentifier(self::ID)));
        self::assertFalse(is_resource($stream));
    }

    public function testOptionalOriginalCacheCopiesTheStreamAndClosesTheSource(): void
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'original content');
        rewind($stream);
        $cache = new Filesystem(new InMemoryFilesystemAdapter());
        $service = $this->service($cache, $this->streamSource($stream), true);
        $cached = $service->getOriginalFileStream((new Image())->setIdentifier(self::ID));
        try {
            self::assertFalse(is_resource($stream));
            self::assertSame('original content', stream_get_contents($cached));
            self::assertSame('original content', $cache->read('orig/'.self::ID.'.tif'));
        } finally {
            fclose($cached);
        }
    }

    public function testExistingOriginalCacheIsUsedWithoutReadingSource(): void
    {
        $cache = new Filesystem(new InMemoryFilesystemAdapter());
        $cache->write('orig/'.self::ID.'.tif', 'cached content');
        $source = $this->createMock(FilesystemOperator::class);
        $source->expects(self::never())->method('fileExists');
        $source->expects(self::never())->method('readStream');
        $stream = $this->service($cache, $source)->getOriginalFileStream((new Image())->setIdentifier(self::ID));
        try {
            self::assertSame('cached content', stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testMissingOriginalReturnsFalse(): void
    {
        self::assertFalse($this->service()->getOriginalFileStream((new Image())->setIdentifier(self::ID)));
    }
}
