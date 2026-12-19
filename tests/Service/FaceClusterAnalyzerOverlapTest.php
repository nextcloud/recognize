<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
namespace OCA\Recognize\Tests\Service;

use OCA\Recognize\Service\FaceClusterAnalyzer;
use PHPUnit\Framework\TestCase;

final class FaceClusterAnalyzerOverlapTest extends TestCase {
	public function testEmptyVotesFormNewCluster(): void {
		$this->assertSame(
			['overlap' => 0.0, 'clusterId' => -1],
			FaceClusterAnalyzer::calculateClusterOverlap([], [5 => 10]),
		);
	}

	public function testClearWinner(): void {
		$resolution = FaceClusterAnalyzer::calculateClusterOverlap([5, 5, 5, 7], [5 => 10, 7 => 10]);

		$this->assertNotNull($resolution);
		$this->assertSame(5, $resolution['clusterId']);
		$this->assertEqualsWithDelta(0.3, $resolution['overlap'], 1e-9);
	}

	public function testUnassignedWinnerIsSkipped(): void {
		// -1 (unassigned) must not be looked up in the snapshot map: that used
		// to emit an undefined-key warning and a division by zero (#1424).
		$this->assertNull(FaceClusterAnalyzer::calculateClusterOverlap([-1, -1, 5], [5 => 2]));
	}

	public function testDeletedClusterWinnerIsSkipped(): void {
		$this->assertNull(FaceClusterAnalyzer::calculateClusterOverlap([99, 99], [5 => 2]));
	}

	public function testClusterWithoutSamplesIsSkipped(): void {
		$this->assertNull(FaceClusterAnalyzer::calculateClusterOverlap([5], [5 => 0]));
	}

	public function testUnassignedMinorityDoesNotBlockValidWinner(): void {
		$resolution = FaceClusterAnalyzer::calculateClusterOverlap([-1, 5, 5], [5 => 2]);

		$this->assertNotNull($resolution);
		$this->assertSame(5, $resolution['clusterId']);
		$this->assertEqualsWithDelta(1.0, $resolution['overlap'], 1e-9);
	}

	public function testTieWithUnassignedFirstIsSkipped(): void {
		// Ties break to the first counted vote; if that is -1 (unassigned),
		// the cluster must be skipped rather than attached anywhere.
		$this->assertNull(FaceClusterAnalyzer::calculateClusterOverlap([-1, 5], [5 => 2]));
	}

	public function testTieBreaksToFirstCountedVote(): void {
		$resolution = FaceClusterAnalyzer::calculateClusterOverlap([5, 7], [5 => 2, 7 => 2]);

		$this->assertNotNull($resolution);
		$this->assertSame(5, $resolution['clusterId']);
		$this->assertEqualsWithDelta(0.5, $resolution['overlap'], 1e-9);
	}
}
