<?php

/*
 * Copyright (c) 2026 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later.
 */
declare(strict_types=1);
namespace OCA\Recognize\Migration;

use Closure;
use Doctrine\DBAL\Schema\SchemaException;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Adds a composite (user_id, cluster_id) index on the face detections
 * table for the per-user DAV listings (rejected/unclustered detections
 * of a user), which previously had to scan all of a user's detections
 * through the single-column user index.
 */
final class Version014000000Date20261215120000 extends SimpleMigrationStep {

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

		if (!$schema->hasTable('recognize_face_detections')) {
			return null;
		}

		$table = $schema->getTable('recognize_face_detections');
		if (!$table->hasColumn('user_id') || !$table->hasColumn('cluster_id') || $table->hasIndex('recognize_facedet_ucluster')) {
			return null;
		}

		$table->addIndex(['user_id', 'cluster_id'], 'recognize_facedet_ucluster');
		$output->info('Added composite (user_id, cluster_id) index on recognize_face_detections');
		return $schema;
	}
}
