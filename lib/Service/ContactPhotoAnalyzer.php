<?php

/*
 * Copyright (c) 2026 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Service;

use OCA\Recognize\Classifiers\Images\ClusteringFaceClassifier;
use OCA\Recognize\Classifiers\TaskProcessing\ImageFaceRecognitionClassifier;
use OCA\Recognize\Exception\Exception;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;

/**
 * Computes the face embedding of contact photos with the same model that
 * produced the face detections of the user's files, so the two can be compared.
 *
 * The built-in classifier analyzes the photos right away, see {@see analyze()}.
 * In TaskProcessing mode the embeddings come from a provider that only accepts
 * files of the user, so the photos are handed over asynchronously by
 * {@see ContactPhotoTaskService}; this class then only prepares the photos and
 * picks the face out of the result.
 */
final class ContactPhotoAnalyzer {
	/** Contact photos larger than this are scaled down before they are analyzed. */
	public const MAX_IMAGE_DIMENSION = 1024;
	/**
	 * Contact photos with more pixels than this are not decoded at all, as
	 * decoding them could exhaust the memory of the process.
	 */
	public const MAX_SOURCE_PIXELS = 16_000_000;
	/**
	 * When a contact photo shows several faces, the largest one is only used when
	 * its area is at least this many times the area of the second largest one.
	 */
	public const MIN_FACE_DOMINANCE = 2.0;

	public function __construct(
		private SettingsService $settingsService,
		private ClusteringFaceClassifier $faceClassifier,
		private ITempManager $tempManager,
		private LoggerInterface $logger,
	) {
	}

	public function isAvailable(): bool {
		if ($this->settingsService->getSetting('faces.enabled') !== 'true') {
			return false;
		}
		return $this->isAsync() || trim($this->settingsService->getSetting('node_binary')) !== '';
	}

	/**
	 * Whether photos are analyzed by the TaskProcessing backend, whose results
	 * arrive later, instead of by {@see analyze()}.
	 */
	public function isAsync(): bool {
		return $this->settingsService->getSetting('taskprocessing.enabled') === 'true';
	}

	/**
	 * Why {@see isAvailable()} is false, for logs and the admin settings.
	 */
	public function getUnavailableReason(): string {
		if ($this->settingsService->getSetting('faces.enabled') !== 'true') {
			return 'Face recognition is disabled';
		}
		return 'No Node.js binary is configured';
	}

	/**
	 * The number of dimensions of the embeddings this analyzer produces.
	 */
	public function getDimensions(): int {
		return $this->isAsync() ? ImageFaceRecognitionClassifier::DIMENSIONS : FaceClusterAnalyzer::DIMENSIONS;
	}

	/**
	 * The largest distance between a contact photo embedding and the centre of a
	 * cluster at which the two are considered to show the same person.
	 */
	public function getMatchThreshold(): float {
		return $this->isAsync() ? ImageFaceRecognitionClassifier::MAX_CLUSTER_EDGE_LENGTH : FaceClusterAnalyzer::MAX_CLUSTER_EDGE_LENGTH;
	}

	/**
	 * Analyze several photos in one classifier run.
	 *
	 * @param array<string, string> $imagesByKey The raw image bytes, keyed by an identifier of the caller's choice
	 * @return array<string, array{vector: list<float>|null, faceCount: int}> One result per key; the vector is
	 *                                                                        null when the photo holds no usable face
	 * @throws Exception When the classifier cannot be run
	 */
	public function analyze(array $imagesByKey): array {
		if (count($imagesByKey) === 0) {
			return [];
		}
		if (!$this->isAvailable()) {
			throw new Exception($this->getUnavailableReason());
		}
		if ($this->isAsync()) {
			throw new Exception('Contact photos are analyzed asynchronously by the TaskProcessing backend');
		}

		$paths = [];
		$results = [];
		try {
			foreach ($imagesByKey as $key => $imageData) {
				$path = $this->writeTemporaryJpeg($imageData);
				if ($path === null) {
					$results[$key] = ['vector' => null, 'faceCount' => 0];
					continue;
				}
				$paths[$key] = $path;
			}

			if (count($paths) > 0) {
				$timeout = $this->settingsService->getSetting('tensorflow.purejs') === 'true'
					? ClusteringFaceClassifier::IMAGE_PUREJS_TIMEOUT
					: ClusteringFaceClassifier::IMAGE_TIMEOUT;
				try {
					$faces = $this->faceClassifier->classifyLocalFiles(ClusteringFaceClassifier::MODEL_NAME, array_values($paths), $timeout);
				} catch (\ErrorException|\RuntimeException $e) {
					throw new Exception('Could not analyze contact photos: ' . $e->getMessage(), 0, $e);
				}
				foreach (array_keys($paths) as $i => $key) {
					$results[$key] = $this->pickFace(is_array($faces[$i]) ? $faces[$i] : [], ClusteringFaceClassifier::MIN_FACE_RECOGNITION_SCORE);
				}
			}
		} finally {
			foreach ($paths as $path) {
				@unlink($path);
			}
		}

		return $results;
	}

	/**
	 * Store the image as a JPEG the classifier can read, scaled down when it is too large.
	 *
	 * @return string|null The path, or null when the data is not a readable image
	 */
	private function writeTemporaryJpeg(string $imageData): ?string {
		$jpeg = $this->toJpeg($imageData);
		if ($jpeg === null) {
			return null;
		}
		$path = $this->tempManager->getTemporaryFile('.jpg');
		if ($path === false) {
			throw new Exception('Could not create a temporary file for a contact photo');
		}
		if (file_put_contents($path, $jpeg) === false) {
			@unlink($path);
			return null;
		}
		return $path;
	}

	/**
	 * Convert the image to a JPEG a classifier can read, scaled down when it is too large.
	 *
	 * @return string|null The JPEG data, or null when the data is not a readable image
	 */
	public function toJpeg(string $imageData): ?string {
		$size = @getimagesizefromstring($imageData);
		if ($size === false) {
			$this->logger->debug('Contact photo is not a readable image');
			return null;
		}
		if ($size[0] <= 0 || $size[1] <= 0 || $size[0] * $size[1] > self::MAX_SOURCE_PIXELS) {
			$this->logger->debug('Contact photo of ' . $size[0] . 'x' . $size[1] . ' pixels is too large to be analyzed');
			return null;
		}
		$image = @imagecreatefromstring($imageData);
		if ($image === false) {
			$this->logger->debug('Contact photo could not be decoded as an image');
			return null;
		}
		$width = imagesx($image);
		$height = imagesy($image);
		if ($width > self::MAX_IMAGE_DIMENSION || $height > self::MAX_IMAGE_DIMENSION) {
			$scale = self::MAX_IMAGE_DIMENSION / max($width, $height);
			$scaled = imagescale($image, (int)round($width * $scale), (int)round($height * $scale));
			if ($scaled !== false) {
				imagedestroy($image);
				$image = $scaled;
			}
		}
		ob_start();
		$written = imagejpeg($image, null, 90);
		$jpeg = ob_get_clean();
		imagedestroy($image);
		if (!$written || !is_string($jpeg) || $jpeg === '') {
			return null;
		}
		return $jpeg;
	}

	/**
	 * Pick the face that stands for the contact out of a result of the
	 * TaskProcessing backend: one JSON-encoded face per line, each either a full
	 * face object or a bare embedding vector.
	 *
	 * @return array{vector: list<float>|null, faceCount: int}
	 */
	public function pickFaceFromTaskResult(string $result): array {
		$faces = [];
		foreach (explode("\n", $result) as $line) {
			$line = trim($line);
			if ($line === '') {
				continue;
			}
			try {
				$face = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
			} catch (\JsonException $e) {
				$this->logger->debug('Invalid face JSON in the analysis of a contact photo', ['exception' => $e]);
				continue;
			}
			if (!is_array($face)) {
				continue;
			}
			if (array_is_list($face) && count($face) > 0 && is_numeric($face[0])) {
				$face = ['vector' => $face];
			}
			$faces[] = $face;
		}
		return $this->pickFace($faces, ImageFaceRecognitionClassifier::MIN_FACE_RECOGNITION_SCORE);
	}

	/**
	 * Pick the face that stands for the contact out of the faces found in the photo.
	 *
	 * Faces without a score, an angle or a size, as the TaskProcessing backend
	 * may return them, are not filtered by these. When there are several faces
	 * and one of them has no size, the photo is not used, as there is no telling
	 * which face stands for the contact.
	 *
	 * @param array<array-key, mixed> $faces The faces the classifier found
	 * @return array{vector: list<float>|null, faceCount: int}
	 */
	private function pickFace(array $faces, float $minScore): array {
		$usable = [];
		foreach ($faces as $face) {
			if (!is_array($face) || !isset($face['vector']) || !is_array($face['vector'])) {
				continue;
			}
			if (isset($face['score']) && (float)$face['score'] < $minScore) {
				continue;
			}
			$roll = abs((float)($face['angle']['roll'] ?? 0));
			$yaw = abs((float)($face['angle']['yaw'] ?? 0));
			if ($roll > ClusteringFaceClassifier::MAX_FACE_ROLL || $yaw > ClusteringFaceClassifier::MAX_FACE_YAW) {
				continue;
			}
			$usable[] = $face;
		}

		if (count($usable) === 0) {
			return ['vector' => null, 'faceCount' => 0];
		}

		usort($usable, static function (array $a, array $b): int {
			return self::area($b) <=> self::area($a);
		});

		if (count($usable) > 1 && count(array_filter($usable, static fn (array $face): bool => !isset($face['width'], $face['height']))) > 0) {
			$this->logger->debug('Contact photo shows several faces of unknown size, not using it');
			return ['vector' => null, 'faceCount' => count($usable)];
		}

		if (count($usable) > 1 && self::area($usable[0]) < self::MIN_FACE_DOMINANCE * self::area($usable[1])) {
			$this->logger->debug('Contact photo shows several faces of similar size, not using it');
			return ['vector' => null, 'faceCount' => count($usable)];
		}

		/** @var list<float> $vector */
		$vector = array_values(array_map('floatval', $usable[0]['vector']));
		return ['vector' => $vector, 'faceCount' => count($usable)];
	}

	private static function area(array $face): float {
		return (float)($face['width'] ?? 0) * (float)($face['height'] ?? 0);
	}
}
