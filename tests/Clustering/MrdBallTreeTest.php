<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
namespace OCA\Recognize\Tests\Clustering;

use OCA\Recognize\Clustering\HDBSCAN;
use OCA\Recognize\Clustering\MrdBallTree;
use OCA\Recognize\Vendor\Rubix\ML\Datasets\Labeled;
use PHPUnit\Framework\TestCase;

final class MrdBallTreeTest extends TestCase {
	/**
	 * @param list<float> $firstCoordinates
	 * @return Labeled
	 */
	private static function dataset(array $firstCoordinates): Labeled {
		$samples = [];
		$labels = [];
		foreach ($firstCoordinates as $i => $x) {
			$vector = array_fill(0, 128, 0.0);
			$vector[0] = $x;
			$samples[] = $vector;
			$labels[] = $i;
		}
		return new Labeled($samples, $labels, false);
	}

	public function testIdenticalVectorsDoNotThrow(): void {
		// All samples identical: the split puts everything into one subset
		// and leaves the other empty. Terminating the empty subset used to
		// throw "max(): Argument #1 must contain at least one element".
		$dataset = self::dataset(array_fill(0, 30, 1.5));
		$hdbscan = new HDBSCAN($dataset, 5, 5);

		$clusters = $hdbscan->predict(0.35, 0.5);

		$this->assertCount(1, $clusters);
		$this->assertCount(30, $clusters[0]->getClusterVertices());
	}

	public function testTwoSeparatedGroupsFormTwoClusters(): void {
		$coordinates = [];
		for ($i = 0; $i < 25; $i++) {
			$coordinates[] = ($i % 5) * 0.01;
		}
		for ($i = 0; $i < 25; $i++) {
			$coordinates[] = 10.0 + ($i % 5) * 0.01;
		}

		$hdbscan = new HDBSCAN(self::dataset($coordinates), 5, 5);
		$clusters = $hdbscan->predict(0.35, 0.5);

		$this->assertCount(2, $clusters);
		$sizes = array_map(static fn ($cluster): int => count($cluster->getClusterVertices()), $clusters);
		sort($sizes);
		$this->assertSame([25, 25], $sizes);
	}

	public function testCoreDistanceWithFewerNeighborsThanSampleSize(): void {
		// Sample size is 5, but only two other samples exist. The core
		// distance is the largest recorded neighbor distance (16 = (4-0)^2
		// with the squared kernel), finite and without warnings.
		$tree = new MrdBallTree(30, 5);
		$tree->grow(self::dataset([0.0, 1.0, 4.0]));
		$tree->precalculateCoreDistances();

		$this->assertSame(16.0, $tree->getCoreDistance(0));
	}

	public function testSingleSampleHasInfiniteCoreDistance(): void {
		// A lone sample has no neighbors; its core distance is INF instead
		// of an undefined-index / TypeError path.
		$tree = new MrdBallTree(30, 5);
		$tree->grow(self::dataset([2.0]));
		$tree->precalculateCoreDistances();

		$this->assertSame(INF, $tree->getCoreDistance(0));
	}

	public function testEmptyDatasetDoesNotThrow(): void {
		$tree = new MrdBallTree(30, 5);
		$tree->grow(new Labeled([], [], false));
		$tree->precalculateCoreDistances();

		$this->assertSame([], $tree->getCoreNeighborDistances());
	}

	public function testNodeDistanceWithNullNodeDoesNotPrune(): void {
		$tree = new MrdBallTree(30, 5);
		$tree->grow(self::dataset([0.0, 1.0, 4.0]));

		$this->assertSame(0.0, $tree->nodeDistance(null, null));
		$this->assertSame(0.0, $tree->nodeDistance($tree->getRoot(), null));
	}

	public function testIncrementalCoreDistancesUseLargestAvailableNeighbor(): void {
		// Incremental precalculation (with old core neighbors) must use the
		// same "largest available neighbor distance" rule as the fresh path
		// when a new sample has fewer neighbors than the sample size.
		$oldCoreNeighbors = [];
		for ($label = 0; $label < 5; $label++) {
			$oldCoreNeighbors[$label] = [10 => 0.1, 11 => 0.2, 12 => 0.3, 13 => 0.4, 14 => 0.5];
		}
		$tree = new MrdBallTree(30, 5);
		// Label 5 (x=3.0) has only one neighbor (label 3, x=3.0) within the
		// largest old core distance of 0.5.
		$tree->grow(self::dataset([0.0, 1.0, 2.0, 3.0, 4.0, 3.0]));
		$tree->precalculateCoreDistances($oldCoreNeighbors);

		$this->assertSame(0.0, $tree->getCoreDistance(5));
	}

	public function testNodeDistanceToSelf(): void {
		$tree = new MrdBallTree(30, 5);
		$tree->grow(self::dataset([0.0, 1.0, 4.0]));
		$root = $tree->getRoot();

		// Same node: negative radius term (factor 4 for the squared kernel),
		// which the search treats as "too close to prune".
		$this->assertSame(-4.0 * $root->radius(), $tree->nodeDistance($root, $root));
	}
}
