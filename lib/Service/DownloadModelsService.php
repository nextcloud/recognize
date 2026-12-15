<?php

/*
 * Copyright (c) 2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Service;

use FilesystemIterator;
use OCA\Recognize\Helper\TAR;
use OCP\Http\Client\IClientService;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class DownloadModelsService {
	private IClientService $clientService;
	private bool $isCLI;

	public function __construct(IClientService $clientService, bool $isCLI) {
		$this->clientService = $clientService;
		$this->isCLI = $isCLI;
	}

	/**
	 * Download and extract the models.
	 *
	 * The models are extracted into a temporary directory that is only moved to
	 * models/ once the extraction succeeded, so models/ never contains an incomplete
	 * download: its existence is what marks the models as downloaded.
	 *
	 * @param callable(string): void|null $log
	 * @return void
	 * @throws \Exception
	 */
	public function download(?callable $log = null) : void {
		$log ??= static function (string $message): void {
		};
		$targetPath = __DIR__ . '/../../models';
		$tmpPath = __DIR__ . '/../../models.download';
		$archivePath = __DIR__ . '/../../models.tar.gz';

		// Remove leftovers of an earlier, interrupted download
		$this->removeDirectory($tmpPath);

		try {
			$archiveUrl = $this->getArchiveUrl($this->getNeededArchiveRef());
			$log('Downloading models archive from ' . $archiveUrl);
			$log('Saving archive to ' . $archivePath);
			$timeout = $this->isCLI ? 0 : 480;
			$this->clientService->newClient()->get($archiveUrl, ['sink' => $archivePath, 'timeout' => $timeout, 'progress' => self::createDownloadProgressLogger($log)]);
			$log('Extracting models to ' . $tmpPath);
			$tarManager = new TAR($archivePath);
			$tarFiles = $tarManager->getFiles();
			$mainFolder = $tarFiles[0];
			$modelFolder = $mainFolder . 'models';
			$modelFiles = array_values(array_filter($tarFiles, function ($path) use ($modelFolder) {
				return strpos($path, $modelFolder . '/') === 0 || strpos($path, $modelFolder) === 0;
			}));
			$log('Extracting ' . count($modelFiles) . ' files from the models archive');
			if (!$tarManager->extractList($modelFiles, $tmpPath, $modelFolder . '/')) {
				throw new \Exception('Failed to extract the models archive');
			}

			if (file_exists($targetPath)) {
				$log('Removing existing models directory at ' . $targetPath);
				$this->removeDirectory($targetPath);
			}
			$log('Moving models to ' . $targetPath);
			if (!rename($tmpPath, $targetPath)) {
				throw new \Exception('Failed to move the extracted models to ' . $targetPath);
			}
		} finally {
			$this->removeDirectory($tmpPath);
			if (file_exists($archivePath)) {
				unlink($archivePath);
			}
		}
	}

	/**
	 * Build the Guzzle `progress` callback for the archive download (#617).
	 * The callback is invoked very frequently by the HTTP client, so it is
	 * throttled: with a known total size it logs once per percent, with an
	 * unknown total (0, e.g. without a Content-Length) once per 10 MB.
	 *
	 * @param callable(string): void $log
	 * @return \Closure
	 */
	public static function createDownloadProgressLogger(callable $log): \Closure {
		$lastPercent = -1;
		$lastLoggedBytes = 0;
		// Guzzle invokes this with (total, downloaded, uploadTotal, uploadSoFar)
		// as floats from cURL; accept that shape and normalize to ints.
		return static function (int|float $downloadTotal, int|float $downloaded, mixed ...$rest) use ($log, &$lastPercent, &$lastLoggedBytes): void {
			unset($rest);
			$downloadTotal = (int) $downloadTotal;
			$downloaded = (int) $downloaded;
			if ($downloadTotal > 0) {
				$percent = min(100, intdiv($downloaded * 100, $downloadTotal));
				if ($percent !== $lastPercent) {
					$lastPercent = $percent;
					$log('Downloading models archive... ' . $percent . '%');
				}
			} elseif ($downloaded - $lastLoggedBytes >= 10 * 1024 * 1024) {
				$lastLoggedBytes = $downloaded;
				$log('Downloading models archive... ' . number_format($downloaded / 1048576, 1) . ' MB downloaded');
			}
		};
	}

	private function removeDirectory(string $path): void {
		if (!file_exists($path)) {
			return;
		}
		$it = new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS);
		$files = new RecursiveIteratorIterator($it,
			RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($files as $file) {
			if ($file->isDir()) {
				rmdir($file->getRealPath());
			} else {
				unlink($file->getRealPath());
			}
		}
		rmdir($path);
	}

	public function getArchiveUrl(string $ref): string {
		return "https://github.com/nextcloud/recognize/archive/$ref.tar.gz";
	}

	/**
	 * @throws \JsonException
	 */
	public function getRecognizeVersion() : string {
		$packageJson = \json_decode(file_get_contents(__DIR__. '/../../package.json'), true, 512, \JSON_THROW_ON_ERROR);
		return $packageJson['version'];
	}

	public function getNeededArchiveRef() : string {
		return getenv('GITHUB_REF') ?: 'refs/tags/v' . $this->getRecognizeVersion();
	}
}
