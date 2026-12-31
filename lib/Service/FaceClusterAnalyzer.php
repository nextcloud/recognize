<?php

/*
 * Copyright (c) 2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Service;

use \OCA\Recognize\Vendor\Rubix\ML\Datasets\Labeled;
use \OCA\Recognize\Vendor\Rubix\ML\Kernels\Distance\Euclidean;
use OCA\Recognize\Classifiers\TaskProcessing\ImageFaceRecognitionClassifier;
use OCA\Recognize\Clustering\HDBSCAN;
use OCA\Recognize\Db\FaceCluster;
use OCA\Recognize\Db\FaceClusterMapper;
use OCA\Recognize\Db\FaceDetection;
use OCA\Recognize\Db\FaceDetectionMapper;
use OCP\AppFramework\Db\DoesNotExistException;

final class FaceClusterAnalyzer {
	public const MIN_DATASET_SIZE = 120;
	public const MIN_DETECTION_SIZE = 0.03;
	public const MIN_CLUSTER_SEPARATION = 0.35;
	public const MAX_CLUSTER_EDGE_LENGTH = 0.5;
	public const DIMENSIONS = 128;
	public const MAX_OVERLAP_NEW_CLUSTER = 0.1;
	public const MIN_OVERLAP_EXISTING_CLUSTER = 0.5;
	public const REFERENCE_SAMPLE_BUDGET_SHARE = 0.5;
	public const MIN_REFERENCE_SAMPLE_SIZE = 2;

	private FaceDetectionMapper $faceDetections;
	private FaceClusterMapper $faceClusters;
	private Logger $logger;
	private int $minDatasetSize;
	private float $minDetectionSize;
	private float $minClusterSeparation;
	private float $maxClusterEdgeLength;
	private float $maxOverlapNewCluster;
	private float $minOverlapExistingCluster;
	private SettingsService $settingsService;

	public function __construct(FaceDetectionMapper $faceDetections, FaceClusterMapper $faceClusters, Logger $logger, SettingsService $settingsService) {
		$this->faceDetections = $faceDetections;
		$this->faceClusters = $faceClusters;
		$this->logger = $logger;
		$this->settingsService = $settingsService;

		if ($this->settingsService->getSetting('taskprocessing.enabled') === 'true') {
			$this->minDatasetSize = ImageFaceRecognitionClassifier::MIN_DATASET_SIZE;
			$this->minDetectionSize = ImageFaceRecognitionClassifier::MIN_DETECTION_SIZE;
			$this->minClusterSeparation = ImageFaceRecognitionClassifier::MIN_CLUSTER_SEPARATION;
			$this->maxClusterEdgeLength = ImageFaceRecognitionClassifier::MAX_CLUSTER_EDGE_LENGTH;
			$this->maxOverlapNewCluster = ImageFaceRecognitionClassifier::MAX_OVERLAP_NEW_CLUSTER;
			$this->minOverlapExistingCluster = ImageFaceRecognitionClassifier::MIN_OVERLAP_EXISTING_CLUSTER;
		} else {
			$this->minDatasetSize = self::MIN_DATASET_SIZE;
			$this->minDetectionSize = self::MIN_DETECTION_SIZE;
			$this->minClusterSeparation = self::MIN_CLUSTER_SEPARATION;
			$this->maxClusterEdgeLength = self::MAX_CLUSTER_EDGE_LENGTH;
			$this->maxOverlapNewCluster = self::MAX_OVERLAP_NEW_CLUSTER;
			$this->minOverlapExistingCluster = self::MIN_OVERLAP_EXISTING_CLUSTER;
		}
	}

	public function setMinDatasetSize(int $minSize) : void {
		$this->minDatasetSize = $minSize;
	}

	/**
	 * @return bool Whether there may be more unclustered detections left for this user that did not fit into this batch
	 * @throws \OCP\DB\Exception
	 * @throws \JsonException
	 */
	public function calculateClusters(string $userId, int $batchSize = 0): bool {
		$this->logger->debug('ClusterDebug: Retrieving face detections for user ' . $userId);

		if ($batchSize === 0) {
			ini_set('memory_limit', '-1');
		}


		$sampledDetections = [];
		$existingClusters = $this->faceClusters->findByUserId($userId);
		/** @var array<int,int> $maxVotesByCluster */
		$maxVotesByCluster = [];
		$referenceSampleSize = $this->getReferenceSampleSize(count($existingClusters), $batchSize);
		foreach ($existingClusters as $existingCluster) {
			$sampled = $this->faceDetections->findClusterSample($existingCluster->getId(), $referenceSampleSize);
			$sampledDetections = array_merge($sampledDetections, $sampled);
			$maxVotesByCluster[$existingCluster->getId()] = count($sampled);
		}

		// Every existing cluster must be represented, otherwise its faces would be clustered
		// into a duplicate cluster. If that alone exceeds the batch budget, we cannot honour it.
		if ($batchSize > 0 && count($sampledDetections) > $batchSize) {
			$this->logger->warning('ClusterDebug: The batch size of ' . $batchSize . ' detections is too small for the ' . count($existingClusters) . ' existing clusters of user ' . $userId . '; loading ' . count($sampledDetections) . ' reference detections instead. Consider raising the PHP memory limit.');
		}

		$batchFull = false;
		if ($batchSize > 0) {
			$rejectedDetections = $this->faceDetections->sampleRejectedDetectionsByUserId($userId, $this->getRejectSampleSize($batchSize), $this->minDetectionSize, $this->minDetectionSize);
			// Guarantee forward progress even when samples and rejects have eaten the whole
			// budget, but keep the floor relative so a small batch size stays a small batch.
			$freshDetectionFloor = min(500, (int)round($batchSize * (1.0 - self::REFERENCE_SAMPLE_BUDGET_SHARE)));
			$requestedFreshDetectionCount = max($batchSize - count($rejectedDetections) - count($sampledDetections), $freshDetectionFloor);
			$freshDetections = $this->faceDetections->findUnclusteredByUserId($userId, $requestedFreshDetectionCount, $this->minDetectionSize, $this->minDetectionSize);
			$batchFull = count($freshDetections) >= $requestedFreshDetectionCount;
		} else {
			$freshDetections = $this->faceDetections->findUnclusteredByUserId($userId, 0, $this->minDetectionSize, $this->minDetectionSize);
			$rejectedDetections = $this->faceDetections->sampleRejectedDetectionsByUserId($userId, $this->getRejectSampleSize(count($freshDetections)), $this->minDetectionSize, $this->minDetectionSize);
		}


		$unclusteredDetections = array_merge($freshDetections, $rejectedDetections);
		$detections = array_merge($unclusteredDetections, $sampledDetections);

		if (count($detections) < $this->minDatasetSize || count($freshDetections) === 0) {
			$this->logger->debug('ClusterDebug: Not enough face detections found');
			return false;
		}

		$this->logger->debug('ClusterDebug: Found ' . count($freshDetections) . " fresh detections. Adding " . count($rejectedDetections). " old detections and " . count($sampledDetections). " sampled detections from already existing clusters. Calculating clusters on " . count($detections) . " detections.");


		$dataset = new Labeled(array_map(static function (FaceDetection $detection): array {
			return $detection->getVector();
		}, $detections), array_combine(array_keys($detections), array_keys($detections)), false);

		$dataset->features();

		$n = count($detections);
		$hdbscan = new HDBSCAN($dataset, $this->getMinClusterSize($n), $this->getMinSampleSize($n));

		$numberOfClusteredDetections = 0;
		$clusters = $hdbscan->predict($this->minClusterSeparation, $this->maxClusterEdgeLength);
		$skippedDetectionKeys = [];

		foreach ($clusters as $flatCluster) {
			/** @var int[] $detectionKeys */
			$detectionKeys = array_keys($flatCluster->getClusterVertices());
			$detectionKeySet = array_flip($detectionKeys);

			$clusterDetections = array_filter($detections, function ($key) use ($detectionKeySet) {
				return isset($detectionKeySet[(int)$key]);
			}, ARRAY_FILTER_USE_KEY);
			$clusterCentroid = self::calculateCentroidOfDetections($clusterDetections);
			$votes = [];

			// Let already clustered detections vote which
			// clusterId these newly clustered detections get
			foreach ($detectionKeys as $detectionKey) {
				if ($detectionKey < count($unclusteredDetections)) {
					continue;
				}

				$vote = $detections[$detectionKey]->getClusterId();

				if ($vote === null) {
					$vote = -1;
				}

				$votes[] = $vote;
			}

			$resolution = self::calculateClusterOverlap($votes, $maxVotesByCluster);
			if ($resolution === null) {
				// The winning vote refers to a cluster that is not in the snapshot
				// (e.g. -1 for unassigned, or deleted after the snapshot): skip this
				// cluster instead of dividing by an unknown count or resurrecting it.
				$this->logger->warning('ClusterDebug: Skipping cluster whose votes refer to a cluster that no longer exists');
				foreach ($detectionKeys as $detectionKey) {
					if ($detectionKey < count($unclusteredDetections)) {
						// Leave these detections unclustered (NULL) so a later run retries them.
						$skippedDetectionKeys[$detectionKey] = true;
					}
				}
				continue;
			}
			$oldClusterId = $resolution['clusterId'];
			$overlap = $resolution['overlap'];

			// If more than X% of already clustered detections are for this, we keep it
			if ($overlap > $this->minOverlapExistingCluster) {
				try {
					$cluster = $this->faceClusters->find($oldClusterId);
					if ($cluster->getUserId() !== $userId) {
						// find() looks up by id only; never attach this user's
						// detections to another user's cluster.
						$this->logger->warning('ClusterDebug: Cluster ' . $oldClusterId . ' belongs to another user, skipping it');
						foreach ($detectionKeys as $detectionKey) {
							if ($detectionKey < count($unclusteredDetections)) {
								$skippedDetectionKeys[$detectionKey] = true;
							}
						}
						continue;
					}
				} catch (DoesNotExistException $e) {
					// The cluster was deleted while clustering was running (#1424):
					// skip only this cluster instead of aborting the whole batch,
					// and do not resurrect the deleted person as a new cluster.
					$this->logger->warning('ClusterDebug: Cluster ' . $oldClusterId . ' no longer exists, skipping it', ['exception' => $e]);
					foreach ($detectionKeys as $detectionKey) {
						if ($detectionKey < count($unclusteredDetections)) {
							$skippedDetectionKeys[$detectionKey] = true;
						}
					}
					continue;
				}
			} elseif ($overlap < $this->maxOverlapNewCluster) {
				// otherwise we create a new cluster

				$cluster = new FaceCluster();
				$cluster->setTitle('');
				$cluster->setUserId($userId);
				$this->faceClusters->insert($cluster);
			} else {
				// this is a shit cluster. Don't add to it.
				continue;
			}

			foreach ($detectionKeys as $detectionKey) {
				if ($detectionKey >= count($unclusteredDetections)) {
					// This is a sampled, already clustered detection, ignore.
					continue;
				}

				// If threshold is larger than 0 and $clusterCentroid is not the null vector
				if ($unclusteredDetections[$detectionKey]->getThreshold() > 0.0 && count(array_filter($clusterCentroid, fn ($el) => $el !== 0.0)) > 0) {
					// If a threshold is set for this detection and its vector is farther away from the centroid
					// than the threshold, skip assigning this detection to the cluster
					$distanceValue = self::distance($clusterCentroid, $unclusteredDetections[$detectionKey]->getVector());
					if ($distanceValue >= $unclusteredDetections[$detectionKey]->getThreshold()) {
						continue;
					}
				}

				$this->faceDetections->assocWithCluster($unclusteredDetections[$detectionKey], $cluster);
				$numberOfClusteredDetections += 1;
			}
		}

		$this->logger->debug('ClusterDebug: Clustering complete. Total num of clustered detections: ' . $numberOfClusteredDetections);

		foreach ($unclusteredDetections as $detectionKey => $detection) {
			if ($detection->getClusterId() === null && !isset($skippedDetectionKeys[(int)$detectionKey])) {
				// This detection was run through clustering but wasn't assigned to any cluster.
				// Detections of skipped clusters stay NULL so the next run retries them.
				$detection->setClusterId(-1);
				$this->faceDetections->update($detection);
			}
		}

		$this->settingsService->setSetting('clusterFaces.status', 'true');
		$this->settingsService->setSetting('clusterFaces.lastRun', (string)time());
		return $batchFull;
	}

	/**
	 * @param FaceDetection[] $detections
	 * @return list<float>
	 */
	public static function calculateCentroidOfDetections(array $detections): array {
		if (count($detections) === 0) {
			/** @var list<float> $empty */
			$empty = [];
			for ($i = 0; $i < self::DIMENSIONS; $i++) {
				$empty[] = 0.0;
			}
			return $empty;
		}

		// Size the accumulator from the first detection so both 128-dim (legacy) and
		// 512-dim (buffalo_l/taskprocessing) embeddings work without a runtime switch.
		$dimensions = count(reset($detections)->getVector());
		/** @var list<float> $sum */
		$sum = array_fill(0, $dimensions, 0.0);

		foreach ($detections as $detection) {
			$sum = array_map(static function (float $el, float $el2): float {
				return $el + $el2;
			}, $detection->getVector(), $sum);
		}

		$centroid = array_map(static function (float $el) use ($detections): float {
			return $el / (float) count($detections);
		}, $sum);

		return $centroid;
	}

	/**
	 * Resolve the votes of already clustered detections for one newly formed cluster.
	 *
	 * @param list<int> $votes Cluster ids of the sampled detections (-1 for unassigned ones)
	 * @param array<int, int> $maxVotesByCluster Number of sampled detections per existing cluster
	 * @return array{overlap: float, clusterId: int}|null Null when the winning vote refers to a
	 *         cluster that is not in $maxVotesByCluster (unknown, deleted, or -1); the caller
	 *         must skip the cluster then instead of attaching it anywhere.
	 */
	public static function calculateClusterOverlap(array $votes, array $maxVotesByCluster): ?array {
		if ($votes === []) {
			return ['overlap' => 0.0, 'clusterId' => -1];
		}

		$counts = array_count_values($votes);
		$maxCount = max($counts);
		$clusterId = (int) array_search($maxCount, $counts, true);
		$maxVotes = $maxVotesByCluster[$clusterId] ?? 0;

		if ($maxVotes <= 0) {
			return null;
		}

		return ['overlap' => (float) ($maxCount / $maxVotes), 'clusterId' => $clusterId];
	}

	/**
	 * @param array<FaceDetection> $detections
	 * @return array<int,FaceDetection[]>
	 */
	private function findFilesWithDuplicateFaces(array $detections): array {
		$files = [];
		foreach ($detections as $detection) {
			if (!isset($files[$detection->getFileId()])) {
				$files[$detection->getFileId()] = [];
			}
			$files[$detection->getFileId()][] = $detection;
		}

		/** @var array<int,FaceDetection[]> $filesWithDuplicateFaces */
		$filesWithDuplicateFaces = array_filter($files, static function ($detections) {
			return count($detections) > 1;
		});

		return $filesWithDuplicateFaces;
	}

	private static ?Euclidean $distance;

	/**
	 * @param list<int|float> $v1
	 * @param list<int|float> $v2
	 * @return float
	 */
	private static function distance(array $v1, array $v2): float {
		if (!isset(self::$distance)) {
			self::$distance = new Euclidean();
		}
		return self::$distance->compute($v1, $v2);
	}

	/**
	 * Hypothesis is that photos per identity scale with ~ n^(1/5) in the total number of photos
	 * @param int $batchSize
	 * @return int
	 */
	private function getMinClusterSize(int $batchSize) : int {
		return (int)round(max(2.0, min(5.0, $batchSize ** (1.0 / 4.7))));
	}

	/**
	 * We use 4.6 here to have this slightly smaller than MinClusterSize but still scale similarly
	 * @param int $batchSize
	 * @return int
	 */
	private function getMinSampleSize(int $batchSize) : int {
		return (int)round(max(2, min(4, $batchSize ** (1.0 / 5.6))));
	}

	/**
	 * Grows to ~5000 detections for ~200-800 clusters (detections per cluster drop exponentially)
	 * and then grows linearly with 5 detections per cluster.
	 *
	 * Capped so that all reference samples together stay within their share of the batch
	 * budget: without that cap the ~5000+ sampled detections dwarf a batch size derived
	 * from a low memory limit, and the budget would bound nothing.
	 * @param int $numberClusters
	 * @param int $batchSize 0 for an unbounded run
	 * @return int
	 */
	private function getReferenceSampleSize(int $numberClusters, int $batchSize = 0) : int {
		$sampleSize = (int)round(75.0 * 2.0 ** (-0.007 * $numberClusters) + 5.0);

		if ($batchSize <= 0 || $numberClusters === 0) {
			return $sampleSize;
		}

		$sizePerClusterBudget = (int)floor($batchSize * self::REFERENCE_SAMPLE_BUDGET_SHARE / $numberClusters);
		return max(self::MIN_REFERENCE_SAMPLE_SIZE, min($sampleSize, $sizePerClusterBudget));
	}

	private function getRejectSampleSize(int $batchSize): int {
		return (int) min(($batchSize / 4.0), 12.0 * $batchSize ** (0.55)); // I love maths. Slap me.
	}
}
