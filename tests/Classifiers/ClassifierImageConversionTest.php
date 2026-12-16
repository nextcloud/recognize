<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
namespace OCA\Recognize\Tests\Classifiers;

use OCA\Recognize\Classifiers\Classifier;
use OCA\Recognize\Db\QueueMapper;
use OCA\Recognize\Service\QueueService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\Storage\IStorage;
use OCP\IDBConnection;
use OCP\IPreview;
use OCP\ITempManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ClassifierImageConversionTest extends TestCase {
	/** @var list<string> */
	private array $tempFiles = [];

	protected function tearDown(): void {
		foreach ($this->tempFiles as $tempFile) {
			if (is_file($tempFile)) {
				unlink($tempFile);
			}
		}
		parent::tearDown();
	}

	private function createTempFile(string $contents): string {
		$path = tempnam(sys_get_temp_dir(), 'recognize-test-');
		self::assertNotFalse($path);
		file_put_contents($path, $contents);
		$this->tempFiles[] = $path;
		return $path;
	}

	private static function jpegBytes(): string {
		return base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAAQABADAREAAhEBAxEB/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/xAAUAQEAAAAAAAAAAAAAAAAAAAAA/8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAwDAQACEQMRAD8AvwH/2Q==');
	}

	private static function pngBytes(): string {
		$image = imagecreatetruecolor(1, 1);
		self::assertNotFalse($image);
		ob_start();
		imagepng($image);
		$bytes = ob_get_clean();
		imagedestroy($image);
		self::assertNotFalse($bytes);
		return $bytes;
	}

	private static function tiffBytes(): string {
		// Minimal TIFF little-endian header; enough for exif_imagetype() to
		// report IMAGETYPE_TIFF_II. GD cannot decode TIFF at all.
		return "II*\x00\x08\x00\x00\x00\x00\x00\x00\x00";
	}

	/**
	 * @return File&MockObject
	 */
	private function createFile(string $localPath, string $mimeType): File {
		$storage = $this->createMock(IStorage::class);
		$storage->method('getLocalFile')->willReturn($localPath);

		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('testfile');
		$file->method('getMimeType')->willReturn($mimeType);
		$file->method('getId')->willReturn(42);
		return $file;
	}

	private function createClassifier(IPreview $preview, ?ITempManager $tempManager = null): Classifier {
		$appConfig = $this->createMock(IAppConfig::class);
		$queue = new QueueService(
			new QueueMapper($this->createMock(IDBConnection::class)),
			$this->createMock(IJobList::class),
			$appConfig,
			$this->createMock(IEventDispatcher::class),
		);

		return new class($this->createMock(LoggerInterface::class), $appConfig, $this->createMock(IRootFolder::class), $queue, $tempManager ?? $this->createMock(ITempManager::class), $preview, ) extends Classifier {
			public function classify(array $queueFiles): void {
			}
		};
	}

	private function convert(Classifier $classifier, File $file): ?string {
		$method = new \ReflectionMethod(Classifier::class, 'getConvertedFilePath');
		$method->setAccessible(true);
		/** @var string|null $result */
		$result = $method->invoke($classifier, $file);
		return $result;
	}

	public function testTiffWithoutPreviewProviderIsSkipped(): void {
		// #1643: without a preview provider for TIFF, the file must be skipped
		// instead of being passed to GD (which cannot decode it) or to the
		// Node classifiers (which cannot decode it either).
		$preview = $this->createMock(IPreview::class);
		$preview->method('isAvailable')->willReturn(false);

		$classifier = $this->createClassifier($preview);
		$file = $this->createFile($this->createTempFile(self::tiffBytes()), 'image/tiff');

		$this->assertNull($this->convert($classifier, $file));
	}

	public function testTiffWithPreviewProviderUsesGeneratedPreview(): void {
		// #1643: when the instance can generate previews for TIFF, the
		// generated (JPEG) preview is classified instead of the TIFF itself.
		$jpeg = self::jpegBytes();
		$previewStream = fopen('php://temp', 'r+b');
		self::assertNotFalse($previewStream);
		fwrite($previewStream, $jpeg);
		rewind($previewStream);

		// IPreview::getPreview() returns ISimpleFile on newer Nextcloud
		// versions and \OCP\Image on older ones; mock whatever it declares.
		$returnType = (new \ReflectionMethod(IPreview::class, 'getPreview'))->getReturnType();
		$previewClass = $returnType instanceof \ReflectionNamedType ? $returnType->getName() : ISimpleFile::class;
		$image = $this->createMock($previewClass);
		$image->method('read')->willReturn($previewStream);

		$preview = $this->createMock(IPreview::class);
		$preview->method('isAvailable')->willReturn(true);
		$preview->method('getPreview')->willReturn($image);

		$previewPath = $this->createTempFile('');
		$tempManager = $this->createMock(ITempManager::class);
		$tempManager->method('getTemporaryFile')->willReturn($previewPath);

		$classifier = $this->createClassifier($preview, $tempManager);
		$file = $this->createFile($this->createTempFile(self::tiffBytes()), 'image/tiff');

		$this->assertSame($previewPath, $this->convert($classifier, $file));
		$this->assertSame($jpeg, file_get_contents($previewPath));
	}

	public function testJpegWithoutPreviewProviderUsesGdFallback(): void {
		$preview = $this->createMock(IPreview::class);
		$preview->method('isAvailable')->willReturn(false);

		$classifier = $this->createClassifier($preview);
		$path = $this->createTempFile(self::jpegBytes());
		$file = $this->createFile($path, 'image/jpeg');

		// Small enough to not need scaling: the original file is used.
		$this->assertSame($path, $this->convert($classifier, $file));
	}

	public function testPngWithoutPreviewProviderUsesGdFallback(): void {
		$preview = $this->createMock(IPreview::class);
		$preview->method('isAvailable')->willReturn(false);

		$classifier = $this->createClassifier($preview);
		$path = $this->createTempFile(self::pngBytes());
		$file = $this->createFile($path, 'image/png');

		$this->assertSame($path, $this->convert($classifier, $file));
	}

	public function testCorruptImageIsSkipped(): void {
		// Previously the original path was handed to the Node classifiers,
		// which then failed per file. Now the file is skipped.
		$preview = $this->createMock(IPreview::class);
		$preview->method('isAvailable')->willReturn(false);

		$classifier = $this->createClassifier($preview);
		$file = $this->createFile($this->createTempFile('this is not an image'), 'image/jpeg');

		$this->assertNull($this->convert($classifier, $file));
	}

	public function testNonImageFileIsReturnedUnchanged(): void {
		$preview = $this->createMock(IPreview::class);
		$preview->expects(self::never())->method('isAvailable');

		$classifier = $this->createClassifier($preview);
		$path = $this->createTempFile('fake mp3 contents');
		$file = $this->createFile($path, 'audio/mpeg');

		$this->assertSame($path, $this->convert($classifier, $file));
	}

	public function testGdCanDecodeImageType(): void {
		$method = new \ReflectionMethod(Classifier::class, 'gdCanDecodeImageType');
		$method->setAccessible(true);

		$this->assertTrue($method->invoke(null, IMAGETYPE_JPEG));
		$this->assertTrue($method->invoke(null, IMAGETYPE_PNG));
		$this->assertTrue($method->invoke(null, IMAGETYPE_GIF));

		// GD cannot decode these; only a preview from the preview manager works.
		$this->assertFalse($method->invoke(null, IMAGETYPE_TIFF_II));
		$this->assertFalse($method->invoke(null, IMAGETYPE_TIFF_MM));
		$this->assertFalse($method->invoke(null, 19)); // AVIF

		$gdInfo = gd_info();
		$this->assertSame(($gdInfo['BMP Support'] ?? false) === true, $method->invoke(null, IMAGETYPE_BMP));
		$this->assertSame(($gdInfo['WebP Support'] ?? false) === true, $method->invoke(null, IMAGETYPE_WEBP));
	}

	public function testNodeCanDecodeImageType(): void {
		$method = new \ReflectionMethod(Classifier::class, 'nodeCanDecodeImageType');
		$method->setAccessible(true);

		// Formats the Node classifiers decode natively, even without GD.
		$this->assertTrue($method->invoke(null, IMAGETYPE_JPEG));
		$this->assertTrue($method->invoke(null, IMAGETYPE_PNG));
		$this->assertTrue($method->invoke(null, IMAGETYPE_GIF));
		$this->assertTrue($method->invoke(null, IMAGETYPE_BMP));

		// WebP is not decodable by tfjs-node or Jimp: it must be converted.
		$this->assertFalse($method->invoke(null, IMAGETYPE_WEBP));
		$this->assertFalse($method->invoke(null, IMAGETYPE_TIFF_II));
		$this->assertFalse($method->invoke(null, IMAGETYPE_TIFF_MM));
		$this->assertFalse($method->invoke(null, 19)); // AVIF
	}

	public function testBmpWithoutPreviewProviderIsClassified(): void {
		// BMP reaches a classifier one way or another: via GD when supported,
		// otherwise as the original file (Node decodes BMP natively).
		if (!function_exists('imagebmp')) {
			self::markTestSkipped('GD without BMP support: covered by testNodeCanDecodeImageType');
		}
		$image = imagecreatetruecolor(1, 1);
		self::assertNotFalse($image);
		ob_start();
		imagebmp($image);
		$bytes = ob_get_clean();
		imagedestroy($image);
		self::assertNotFalse($bytes);

		$preview = $this->createMock(IPreview::class);
		$preview->method('isAvailable')->willReturn(false);

		$classifier = $this->createClassifier($preview);
		$path = $this->createTempFile($bytes);
		$file = $this->createFile($path, 'image/bmp');

		$this->assertSame($path, $this->convert($classifier, $file));
	}

	public function testWebpWithoutPreviewProviderIsAlwaysConvertedOrSkipped(): void {
		$image = imagecreatetruecolor(1, 1);
		self::assertNotFalse($image);
		ob_start();
		if (!function_exists('imagewebp')) {
			imagedestroy($image);
			ob_end_clean();
			// GD cannot decode WebP and Node cannot decode it either: skip.
			$preview = $this->createMock(IPreview::class);
			$preview->method('isAvailable')->willReturn(false);
			$classifier = $this->createClassifier($preview);
			$file = $this->createFile($this->createTempFile("RIFF\x24\x00\x00\x00WEBPVP8 "), 'image/webp');
			$this->assertNull($this->convert($classifier, $file));
			return;
		}
		imagewebp($image);
		$bytes = ob_get_clean();
		imagedestroy($image);
		self::assertNotFalse($bytes);

		$preview = $this->createMock(IPreview::class);
		$preview->method('isAvailable')->willReturn(false);

		$previewPath = $this->createTempFile('');
		$tempManager = $this->createMock(ITempManager::class);
		$tempManager->method('getTemporaryFile')->willReturn($previewPath);
		$classifier = $this->createClassifier($preview, $tempManager);
		$path = $this->createTempFile($bytes);
		$file = $this->createFile($path, 'image/webp');

		// Small WebP still needs a JPEG temp file because Node cannot decode
		// WebP itself; handing it the original would fail per file.
		$result = $this->convert($classifier, $file);
		$this->assertSame($previewPath, $result);
		$this->assertStringStartsWith("\xFF\xD8\xFF", (string)file_get_contents($previewPath));
	}
}
