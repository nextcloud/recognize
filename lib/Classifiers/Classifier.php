<?php

/*
 * Copyright (c) 2021-2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Classifiers;

use OCA\Recognize\Classifiers\Images\ClusteringFaceClassifier;
use OCA\Recognize\Classifiers\Images\ImagenetClassifier;
use OCA\Recognize\Classifiers\Images\LandmarksClassifier;
use OCA\Recognize\Constants;
use OCA\Recognize\Db\QueueFile;
use OCA\Recognize\Service\QueueService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\DB\Exception;
use OCP\Encryption\Exceptions\GenericEncryptionException;
use OCP\Files\File;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IPreview;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

abstract class Classifier {
	public const int TEMP_FILE_DIMENSION = 1024;
	public const int MAX_EXECUTION_TIME = 0;

	protected LoggerInterface $logger;
	protected IAppConfig $config;
	protected IRootFolder $rootFolder;
	protected QueueService $queue;
	private ITempManager $tempManager;
	private IPreview $previewProvider;
	private int $maxExecutionTime = self::MAX_EXECUTION_TIME;

	public function __construct(LoggerInterface $logger, IAppConfig $config, IRootFolder $rootFolder, QueueService $queue, ITempManager $tempManager, IPreview  $previewProvider) {
		$this->logger = $logger;
		$this->config = $config;
		$this->rootFolder = $rootFolder;
		$this->queue = $queue;
		$this->tempManager = $tempManager;
		$this->previewProvider = $previewProvider;
	}

	public function setMaxExecutionTime(int $time): void {
		$this->maxExecutionTime = $time;
	}

	/**
	 * @param list<QueueFile> $queueFiles
	 * @throws \ErrorException|\RuntimeException
	 */
	abstract public function classify(array $queueFiles): void;

	/**
	 * @param string $model
	 * @param list<QueueFile> $queueFiles
	 * @param int $timeout
	 * @return \Generator
	 * @psalm-return \Generator<QueueFile, mixed, mixed, null>
	 * @throws \ErrorException|\RuntimeException
	 */
	public function classifyFiles(string $model, array $queueFiles, int $timeout): \Generator {
		$paths = [];
		$processedFiles = [];
		$fileNames = [];
		$startTime = time();
		foreach ($queueFiles as $queueFile) {
			if ($this->maxExecutionTime > 0 && time() - $startTime > $this->maxExecutionTime) {
				return;
			}
			$file = $this->rootFolder->getFirstNodeById($queueFile->getFileId());
			if ($file === null) {
				try {
					$this->logger->debug('removing '.$queueFile->getFileId().' from '.$model.' queue because it couldn\'t be found');
					$this->queue->removeFromQueue($model, $queueFile);
				} catch (Exception $e) {
					$this->logger->warning($e->getMessage(), ['exception' => $e]);
				}
				continue;
			}
			try {
				if ($file->getSize() == 0) {
					$this->logger->debug('File is empty: ' . $file->getPath());
					try {
						$this->logger->debug('removing ' . $queueFile->getFileId() . ' from ' . $model . ' queue');
						$this->queue->removeFromQueue($model, $queueFile);
					} catch (Exception $e) {
						$this->logger->warning($e->getMessage(), ['exception' => $e]);
					}
					continue;
				}
				try {
					$path = $this->getConvertedFilePath($file);
				} catch (\OCA\Recognize\Exception\Exception $e) {
					// The preview provider failed for a temporary reason (e.g.
					// Imaginary unreachable or OOM): keep the file in the queue
					// so it can be retried on the next run.
					$this->logger->warning('Could not convert ' . $file->getId() . ' for classification, will retry: ' . $e->getMessage());
					continue;
				}
				if ($path === null) {
					// Neither the preview manager nor GD could provide the file in a
					// classifier-compatible format (e.g. TIFF or HEIC without a
					// preview provider for it). Skip it instead of handing the Node
					// classifiers a file they cannot decode.
					$this->logger->debug('Skipping file ' . $file->getId() . ' because no compatible image could be generated for it');
					try {
						$this->logger->debug('removing ' . $queueFile->getFileId() . ' from ' . $model . ' queue');
						$this->queue->removeFromQueue($model, $queueFile);
					} catch (Exception $e) {
						$this->logger->warning($e->getMessage(), ['exception' => $e]);
					}
					continue;
				}
				if (in_array($model, [ImagenetClassifier::MODEL_NAME, LandmarksClassifier::MODEL_NAME, ClusteringFaceClassifier::MODEL_NAME], true)) {
					// Check file data size
					$filesize = filesize($path);
					if ($filesize !== false) {
						$filesizeMb = $filesize / (1024 * 1024);
						if ($filesizeMb > 8) {
							$this->logger->debug('File is too large for classifier: ' . $file->getPath());
							try {
								$this->logger->debug('removing ' . $queueFile->getFileId() . ' from ' . $model . ' queue');
								$this->queue->removeFromQueue($model, $queueFile);
							} catch (Exception $e) {
								$this->logger->warning($e->getMessage(), ['exception' => $e]);
							}
							continue;
						}
					}
					// Check file dimensions
					$dimensions = @getimagesize($path);
					if (isset($dimensions) && $dimensions !== false && ($dimensions[0] > 1024 || $dimensions[1] > 1024)) {
						$this->logger->debug('File dimensions are too large for classifier: ' . $file->getPath());
						try {
							$this->logger->debug('removing ' . $queueFile->getFileId() . ' from ' . $model . ' queue');
							$this->queue->removeFromQueue($model, $queueFile);
						} catch (Exception $e) {
							$this->logger->warning($e->getMessage(), ['exception' => $e]);
						}
						continue;
					}
				}
				$paths[] = $path;
				$processedFiles[] = $queueFile;
				$fileNames[] = $file->getPath();
			} catch (NotFoundException|InvalidPathException $e) {
				$this->logger->warning('Could not find file', ['exception' => $e]);
				try {
					$this->queue->removeFromQueue($model, $queueFile);
				} catch (Exception $e) {
					$this->logger->warning($e->getMessage(), ['exception' => $e]);
				}
				continue;
			} catch (GenericEncryptionException $e) {
				$this->logger->warning('Could not load encrypted file', ['exception' => $e]);
				try {
					$this->queue->removeFromQueue($model, $queueFile);
				} catch (Exception $e) {
					$this->logger->warning($e->getMessage(), ['exception' => $e]);
				}
				continue;
			}
		}

		if (count($paths) === 0) {
			$this->logger->debug('No files left to classify');
			return;
		}

		$this->logger->debug('Classifying '.var_export($paths, true));

		$proc = $this->createClassifierProcess($model, $paths, $timeout);
		try {
			$proc->start();
			$this->pinToConfiguredCores($proc);

			$i = 0;
			$errOut = '';
			$buffer = '';
			foreach ($proc as $type => $data) {
				if ($type !== $proc::OUT) {
					$errOut .= $data;
					$this->logger->debug('Classifier process output: '.$data);
					continue;
				}
				if ($this->maxExecutionTime > 0 && time() - $startTime > $this->maxExecutionTime) {
					$proc->stop(10, 9);
					$this->cleanUpTmpFiles();
					return;
				}
				$buffer .= $data;
				$lines = explode("\n", $buffer);
				$buffer = '';
				foreach ($lines as $result) {
					if (trim($result) === '') {
						continue;
					}
					try {
						json_decode($result, true, 512, JSON_OBJECT_AS_ARRAY | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_IGNORE);
						$invalid = false;
					} catch (\JsonException $e) {
						$invalid = true;
					}
					if ($invalid) {
						$buffer .= "\n".$result;
						continue;
					}
					$this->logger->debug('Result for ' . $fileNames[$i] .'(' . basename($paths[$i]) . ') = ' . $result);
					try {
						// decode json
						$results = json_decode($result, true, 512, JSON_OBJECT_AS_ARRAY | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_IGNORE);
						yield $processedFiles[$i] => $results;
						$this->queue->removeFromQueue($model, $processedFiles[$i]);
					} catch (\JsonException $e) {
						$this->logger->warning('JSON exception');
						$this->logger->warning($e->getMessage(), ['exception' => $e]);
						$this->logger->warning($result);
					} catch (Exception $e) {
						$this->logger->warning($e->getMessage(), ['exception' => $e]);
					}
					$i++;
				}
			}
			$proc->stop();
			$this->cleanUpTmpFiles();
			if ($i !== count($paths)) {
				$this->logger->warning('Classifier process output: '.$errOut);
				throw new \ErrorException('Classifier process error');
			}
		} catch (ProcessTimedOutException $e) {
			$this->cleanUpTmpFiles();
			$this->logger->warning($proc->getErrorOutput());
			throw new \RuntimeException('Classifier process timeout');
		} catch (RuntimeException $e) {
			$this->cleanUpTmpFiles();
			$this->logger->warning($proc->getErrorOutput());
			throw new \ErrorException('Classifier process could not be started');
		}
	}

	/**
	 * Run the classifier of a model on local image files that are not part of the
	 * queue, such as images that are not stored in Nextcloud at all.
	 *
	 * @param string $model
	 * @param list<string> $paths Absolute paths of the images
	 * @param int $timeout Seconds granted per image
	 * @return list<mixed> The decoded result for each path, in the order of the paths
	 * @throws \ErrorException|\RuntimeException
	 */
	public function classifyLocalFiles(string $model, array $paths, int $timeout): array {
		if (count($paths) === 0) {
			return [];
		}
		$this->logger->debug('Classifying local files '.var_export($paths, true));
		$proc = $this->createClassifierProcess($model, $paths, $timeout);
		try {
			$proc->start();
			$this->pinToConfiguredCores($proc);
			$proc->wait();
		} catch (ProcessTimedOutException $e) {
			$this->logger->warning($proc->getErrorOutput());
			throw new \RuntimeException('Classifier process timeout');
		} catch (RuntimeException $e) {
			$this->logger->warning($proc->getErrorOutput());
			throw new \ErrorException('Classifier process could not be started');
		}
		$this->logger->debug('Classifier process output: ' . $proc->getErrorOutput());

		$results = [];
		foreach (explode("\n", $proc->getOutput()) as $line) {
			if (trim($line) === '') {
				continue;
			}
			try {
				/** @var mixed $decoded */
				$decoded = json_decode($line, true, 512, JSON_OBJECT_AS_ARRAY | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_IGNORE);
				/** @psalm-suppress MixedAssignment */
				$results[] = $decoded;
			} catch (\JsonException $e) {
				$this->logger->warning('Classifier process emitted invalid JSON: ' . $line, ['exception' => $e]);
			}
		}
		if (count($results) !== count($paths)) {
			$this->logger->warning('Classifier process output: '.$proc->getErrorOutput());
			throw new \ErrorException('Classifier process error');
		}
		return $results;
	}

	/**
	 * @param list<string> $paths
	 */
	private function createClassifierProcess(string $model, array $paths, int $timeout): Process {
		$command = [
			$this->config->getAppValueString('node_binary', lazy: true),
			dirname(__DIR__, 2) . '/src/classifier_'.$model.'.js',
			'-'
		];

		if (trim($this->config->getAppValueString('nice_binary', '', lazy: true)) !== '') {
			$command = [
				$this->config->getAppValueString('nice_binary', lazy: true),
				"-" . $this->config->getAppValueString('nice_value', '0', lazy: true),
				...$command,
			];
		}

		$this->logger->debug('Running '.var_export($command, true));

		$proc = new Process($command, __DIR__);
		$env = [];
		if ($this->config->getAppValueString('tensorflow.gpu', 'false') === 'true') {
			$env['RECOGNIZE_GPU'] = 'true';
		}
		if ($this->config->getAppValueString('tensorflow.purejs', 'false', lazy: true) === 'true') {
			$env['RECOGNIZE_PUREJS'] = 'true';
		}
		// Set cores
		$cores = $this->config->getAppValueString('tensorflow.cores', '0');
		if ($cores !== '0') {
			$env['RECOGNIZE_CORES'] = $cores;
		}
		// Let Node (and the ffmpeg processes it spawns) use Nextcloud's
		// configured temp directory instead of the system default (#1144).
		// Symfony Process merges this over the inherited environment.
		$env['TMPDIR'] = $this->tempManager->getTempBaseDir();
		$proc->setEnv($env);
		$proc->setTimeout(count($paths) * $timeout);
		$proc->setInput(implode("\n", $paths));
		return $proc;
	}

	private function pinToConfiguredCores(Process $proc): void {
		$cores = (int)$this->config->getAppValueString('tensorflow.cores', '0');
		if ($cores !== 0) {
			@exec('taskset -cp ' . implode(',', range(0, $cores, 1)) . ' ' . ((string)$proc->getPid()));
		}
	}

	/**
	 * Get path of file to process.
	 * If the file is an image, a preview in a classifier-compatible format is
	 * generated with the Nextcloud preview manager or, for formats GD can
	 * decode, with GD. Images are also downscaled to a max dimension of 1024px.
	 *
	 * @param \OCP\Files\Node $file
	 * @return string|null Path to the file to process, or null when no compatible
	 *                     image could be generated (e.g. TIFF or HEIC without a
	 *                     preview provider for the format); the caller then skips
	 *                     the file instead of handing the Node classifiers a file
	 *                     they cannot decode
	 * @throws \OCP\Files\NotFoundException
	 * @throws GenericEncryptionException
	 */
	private function getConvertedFilePath(Node $file): ?string {
		if (!$file instanceof File) {
			throw new NotFoundException();
		}
		$path = $file->getStorage()->getLocalFile($file->getInternalPath());

		if (!is_string($path)) {
			throw new NotFoundException();
		}

		// check if this is an image to convert / downscale
		$mime = $file->getMimeType();
		if (!in_array($mime, Constants::IMAGE_FORMATS, true)) {
			return $path;
		}

		$providerFailed = false;
		if ($this->previewProvider->isAvailable($file)) {
			try {
				$this->logger->debug('generating preview of ' . $file->getId() . ' with dimension ' . self::TEMP_FILE_DIMENSION . ' using nextcloud preview manager');
				return $this->generatePreviewWithProvider($file);
			} catch (\Throwable $e) {
				$providerFailed = true;
				$this->logger->warning('Failed to generate preview of ' . $file->getId() . ' with dimension ' . self::TEMP_FILE_DIMENSION . ' with nextcloud preview manager: ' . $e->getMessage());
			}
		}

		// Only fall back to GD for formats GD can actually decode. Passing
		// formats like TIFF or HEIC to GD only produces warnings, and passing
		// the original file on to the classifiers makes them fail per file.
		// The extension probes are guarded so a PHP build without ext-exif or
		// ext-gd degrades to skipping the file instead of aborting the batch.
		$imageType = self::detectImageType($path);
		if ($imageType !== false && self::gdCanDecodeImageType($imageType)) {
			try {
				$this->logger->debug('generating preview of ' . $file->getId() . ' with dimension ' . self::TEMP_FILE_DIMENSION . ' using gdlib');
				// Formats Node cannot decode (WebP) must always be transcoded,
				// even when they are already within the dimension limit.
				return $this->generatePreviewWithGD($path, !self::nodeCanDecodeImageType($imageType));
			} catch (\Throwable $e) {
				$this->logger->warning('Failed to generate preview of ' . $file->getId() . ' with dimension ' . self::TEMP_FILE_DIMENSION . ' with gdlib: ' . $e->getMessage());
			}
		}

		if ($imageType !== false && self::nodeCanDecodeImageType($imageType)) {
			// GD cannot convert this format, but the Node classifiers can
			// decode it themselves (e.g. BMP on GD builds without BMP
			// support), so hand them the original file. Oversized originals
			// are dropped by the dimension guard in classifyFiles().
			$this->logger->debug('handing original file of ' . $file->getId() . ' to the classifiers because GD cannot convert its format');
			return $path;
		}

		if ($providerFailed) {
			// The preview provider failed temporarily and there is no GD
			// fallback for this format: throw so the caller keeps the file in
			// the queue for a retry instead of dropping it permanently.
			throw new \OCA\Recognize\Exception\Exception('Could not generate a preview for ' . $file->getId() . '; will retry');
		}

		return null;
	}

	/**
	 * Detect the image type without requiring ext-exif. Falls back to
	 * getimagesize(), which is part of ext-standard and works with or without
	 * GD/EXIF.
	 */
	private static function detectImageType(string $path): int|false {
		if (function_exists('exif_imagetype')) {
			$type = @exif_imagetype($path);
			if ($type !== false) {
				return $type;
			}
		}
		if (function_exists('getimagesize')) {
			$info = @getimagesize($path);
			if (is_array($info) && isset($info[2]) && is_int($info[2])) {
				return $info[2];
			}
		}
		return false;
	}

	/**
	 * Whether the GD fallback can decode the given image type (as reported by
	 * exif_imagetype()). Formats like TIFF, HEIC/HEIF or AVIF cannot be decoded
	 * by GD; for those, only a preview generated by the preview manager works.
	 */
	private static function gdCanDecodeImageType(int $imageType): bool {
		if (!function_exists('imagecreatefromstring')) {
			return false;
		}

		// The IMAGETYPE_* constants are provided by ext/standard and are
		// available in every normal PHP build; only the functions using
		// them (exif_imagetype, gd_info, imagecreatefromstring) need the
		// function_exists guards above and in gdSupports().
		if (in_array($imageType, [\IMAGETYPE_JPEG, \IMAGETYPE_PNG, \IMAGETYPE_GIF], true)) {
			return true;
		}

		if ($imageType === \IMAGETYPE_BMP) {
			return self::gdSupports('BMP Support');
		}

		if ($imageType === \IMAGETYPE_WEBP) {
			return self::gdSupports('WebP Support');
		}

		return false;
	}

	/**
	 * Whether the Node classifiers can decode the given image type natively
	 * (tfjs-node decodeImage() and Jimp handle JPEG, PNG, GIF and BMP), even
	 * when GD cannot convert them. WebP, TIFF and HEIC/AVIF are not supported
	 * by either Node library and must be converted to JPEG first.
	 */
	private static function nodeCanDecodeImageType(int $imageType): bool {
		return in_array($imageType, [\IMAGETYPE_JPEG, \IMAGETYPE_PNG, \IMAGETYPE_GIF, \IMAGETYPE_BMP], true);
	}

	/**
	 * @psalm-suppress MixedAssignment gd_info() values are mixed in the stubs
	 * @psalm-suppress MixedReturnStatement gd_info() values are mixed in the stubs
	 */
	private static function gdSupports(string $flag): bool {
		if (!function_exists('gd_info')) {
			return false;
		}
		// gd_info() builds its array on every call; this runs per image
		// file, so memoize the two flags we use for the request.
		static $bmpSupported = null;
		static $webpSupported = null;
		if ($flag === 'BMP Support') {
			$bmpSupported ??= (gd_info()['BMP Support'] ?? false) === true;
			return $bmpSupported;
		}
		if ($flag === 'WebP Support') {
			$webpSupported ??= (gd_info()['WebP Support'] ?? false) === true;
			return $webpSupported;
		}
		return (gd_info()[$flag] ?? false) === true;
	}

	public function cleanUpTmpFiles():void {
		$this->tempManager->clean();
	}

	/**
	 * @param File $file
	 * @return string
	 * @throws \OCA\Recognize\Exception\Exception|NotFoundException
	 */
	public function generatePreviewWithProvider(File $file): string {
		$image = $this->previewProvider->getPreview($file, self::TEMP_FILE_DIMENSION, self::TEMP_FILE_DIMENSION);

		try {
			$preview = $image->read();
		} catch (NotPermittedException $e) {
			throw new \OCA\Recognize\Exception\Exception('Could not read preview file', 0, $e);
		}

		if ($preview === false) {
			throw new \OCA\Recognize\Exception\Exception('Could not open preview file');
		}

		// Create a temporary file *with the correct extension*
		$tmpname = $this->tempManager->getTemporaryFile('.jpg');

		if ($tmpname === false) {
			throw new \OCA\Recognize\Exception\Exception('Could not create tmpfile');
		}

		$tmpfile = fopen($tmpname, 'wb');

		if ($tmpfile === false) {
			throw new \OCA\Recognize\Exception\Exception('Could not open tmpfile');
		}

		$copyResult = stream_copy_to_stream($preview, $tmpfile);
		fclose($preview);
		fclose($tmpfile);

		if ($copyResult === false) {
			throw new \OCA\Recognize\Exception\Exception('Could not copy preview file to temp folder');
		}

		$imagetype = self::detectImageType($tmpname);

		if (in_array($imagetype, [IMAGETYPE_WEBP, IMAGETYPE_AVIF, false])) { // To troubleshoot if it is a webp or avif.
			$imageString = file_get_contents($tmpname);
			if ($imageString === false) {
				throw new \OCA\Recognize\Exception\Exception('Could not load preview file from temp folder');
			}
			$previewImage = imagecreatefromstring($imageString);
			if ($previewImage === false) {
				throw new \OCA\Recognize\Exception\Exception('Could not load preview file from temp folder');
			}
			$previewImage = $this->flattenOntoWhite($previewImage);
			$use_gd_quality = (int)\OCP\Server::get(IConfig::class)->getSystemValue('recognize.preview.quality', '100');
			if (imagejpeg($previewImage, $tmpname, $use_gd_quality) === false) {
				imagedestroy($previewImage);
				throw new \OCA\Recognize\Exception\Exception('Could not copy preview file to temp folder');
			}
			imagedestroy($previewImage);
		}

		return $tmpname;
	}

	/**
	 * @param string $path
	 * @param bool $forceConvert Always write a JPEG temp file, even when the
	 *                          original is already within the dimension limit
	 *                          (needed for formats Node cannot decode, e.g. WebP)
	 * @return string
	 * @throws \OCA\Recognize\Exception\Exception
	 */
	public function generatePreviewWithGD(string $path, bool $forceConvert = false): string {
		$imageContents = file_get_contents($path);
		if (!$imageContents) {
			throw new \OCA\Recognize\Exception\Exception('Could not load image for preview with gdlib');
		}
		// Suppressed: a corrupt or truncated image only makes imagecreatefromstring()
		// emit a warning; the failure is reported via the exception below instead.
		$image = @imagecreatefromstring($imageContents);
		if (!$image) {
			throw new \OCA\Recognize\Exception\Exception('Could not load image for preview with gdlib');
		}
		$width = imagesx($image);
		$height = imagesy($image);

		if ($width === false || $height === false) {
			throw new \OCA\Recognize\Exception\Exception('Could not get image dimensions for preview with gdlib');
		}

		$maxWidth = (float) self::TEMP_FILE_DIMENSION;
		$maxHeight = (float) self::TEMP_FILE_DIMENSION;

		if ($forceConvert || $width > $maxWidth || $height > $maxHeight) {
			// Never upscale: small images that only need transcoding keep
			// their dimensions and are just re-encoded as JPEG.
			$scale = min(1.0, $maxWidth / $width, $maxHeight / $height);
			$newWidth = max(1, (int)round($width * $scale));
			$newHeight = max(1, (int)round($height * $scale));
			$scaled = imagescale($image, $newWidth, $newHeight);
			if ($scaled === false) {
				imagedestroy($image);
				throw new \OCA\Recognize\Exception\Exception('Could not scale image for preview with gdlib');
			}
			imagedestroy($image);
			// Flatten transparency onto white so transparent WebP/PNG areas
			// do not turn black when encoded as JPEG.
			$previewImage = $this->flattenOntoWhite($scaled);
		} else {
			return $path;
		}

		// Create a temporary file *with the correct extension*
		$tmpname = $this->tempManager->getTemporaryFile('.jpg');

		if ($tmpname === false) {
			throw new \OCA\Recognize\Exception\Exception('Could not create tmpfile');
		}

		$use_gd_quality = (int)\OCP\Server::get(IConfig::class)->getSystemValue('recognize.preview.quality', '100');
		if (imagejpeg($previewImage, $tmpname, $use_gd_quality) === false) {
			imagedestroy($previewImage);
			throw new \OCA\Recognize\Exception\Exception('Could not copy preview file to temp folder');
		}
		imagedestroy($previewImage);

		return $tmpname;
	}

	/**
	 * Copy an image onto a white truecolor canvas so alpha channel areas are
	 * white instead of black after imagejpeg(). The source image is destroyed.
	 *
	 * @param \GdImage $image
	 * @return \GdImage
	 */
	private function flattenOntoWhite($image) {
		$width = imagesx($image);
		$height = imagesy($image);
		$canvas = imagecreatetruecolor($width, $height);
		if ($canvas === false) {
			return $image;
		}
		$white = imagecolorallocate($canvas, 255, 255, 255);
		if ($white !== false) {
			imagefill($canvas, 0, 0, $white);
		}
		imagealphablending($canvas, true);
		imagecopyresampled($canvas, $image, 0, 0, 0, 0, $width, $height, $width, $height);
		imagedestroy($image);
		return $canvas;
	}
}
