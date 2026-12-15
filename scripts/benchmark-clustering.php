<?php

/**
 * Reproducible micro-benchmark for the face clustering pipeline
 * (MrdBallTree core distances + HDBSCAN predict) on synthetic data.
 *
 * Usage:
 *   php scripts/benchmark-clustering.php [size ...]
 *
 * Sizes are numbers of synthetic face detections (default: 1000 5000 20000).
 * The data consists of well-separated 128-dimensional clusters, like
 * repeated photos of the same persons. For each size the script reports
 * wall time, peak memory and the number of clusters found.
 *
 * Warning: the dual-tree algorithms keep quadratic interpoint caches, so
 * memory grows roughly quadratically. Start small; 100k+ detections can
 * exhaust several GB of RAM. This measures the clustering core only, not
 * the full Nextcloud stack (no database, no DAV).
 */

declare(strict_types=1);

use OCA\Recognize\Clustering\HDBSCAN;
use OCA\Recognize\Vendor\Rubix\ML\Datasets\Labeled;

$autoload = __DIR__ . '/../vendor/autoload.php';
if (!is_file($autoload)) {
	fwrite(STDERR, "vendor/autoload.php not found - run 'composer install' first.\n");
	exit(1);
}
require $autoload;

$sizes = array_map('intval', array_slice($argv, 1));
if ($sizes === []) {
	$sizes = [1000, 5000, 20000];
}

$dimensions = 128;
$pointsPerPerson = 25;
mt_srand(42);

foreach ($sizes as $size) {
	if ($size < 2 * $pointsPerPerson) {
		fwrite(STDERR, "Skipping size $size (need at least " . (2 * $pointsPerPerson) . ").\n");
		continue;
	}
	$personCount = intdiv($size, $pointsPerPerson);
	$samples = [];
	$labels = [];
	for ($person = 0; $person < $personCount; $person++) {
		// Embedding-like person centers: small coordinates, well separated
		// in the first dimension.
		$center = array_fill(0, $dimensions, 0.0);
		$center[0] = $person * 10.0;
		$center[1] = ($person % 7) * 0.1;
		for ($p = 0; $p < $pointsPerPerson; $p++) {
			$vector = $center;
			for ($d = 0; $d < 4; $d++) {
				$vector[$d] += (mt_rand() / mt_getrandmax() - 0.5) * 0.02;
			}
			$samples[] = $vector;
			// Labels must be unique per detection (like the detection ids
			// FaceClusterAnalyzer uses), not per person.
			$labels[] = $person * $pointsPerPerson + $p;
		}
	}

	// Mirror FaceClusterAnalyzer's sizing heuristics for this dataset size.
	$minClusterSize = (int)round(max(2.0, min(5.0, $size ** (1.0 / 4.7))));
	$minSampleSize = (int)round(max(2, min(4, $size ** (1.0 / 5.6))));

	$start = microtime(true);
	$hdbscan = new HDBSCAN(new Labeled($samples, $labels, false), $minClusterSize, $minSampleSize);
	$clusters = $hdbscan->predict(0.35, 0.5);
	$elapsed = microtime(true) - $start;

	printf(
		"detections=%d persons=%d time=%.3fs peakMemory=%.1fMB clusters=%d\n",
		count($samples),
		$personCount,
		$elapsed,
		memory_get_peak_usage(true) / 1048576,
		count($clusters),
	);
}
