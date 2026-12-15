<?php

/*
 * Copyright (c) 2026 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later.
 */
declare(strict_types=1);
namespace OCA\Recognize\Migration;

use Closure;
use Doctrine\DBAL\Schema\SchemaException;
use Doctrine\DBAL\Types\Types;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Adds the preview detection reference to face clusters: the detection
 * whose face is shown as the person's preview image, so the selection
 * does not have to be recomputed for every people overview. The
 * reference is validated on use and recomputed when it no longer
 * points to a detection of the cluster.
 */
final class Version014000001Date20261215120000 extends SimpleMigrationStep {

	/**
	 * @param IOutput $output
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 * @param array $options
	 *
	 * @return ?ISchemaWrapper
	 * @throws SchemaException
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options) {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('recognize_face_clusters')) {
			return null;
		}

		$table = $schema->getTable('recognize_face_clusters');
		if ($table->hasColumn('preview_detection_id')) {
			return null;
		}

		$table->addColumn('preview_detection_id', Types::BIGINT, [
			'notnull' => false,
			'default' => null,
		]);
		$output->info('Added preview_detection_id column to recognize_face_clusters');
		return $schema;
	}
}
