<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version2004Date20190107135757 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('notifications')) {
			$table = $schema->createTable('notifications');
			$table->addColumn('notification_id', ColumnType::Integer, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 4,
			]);
			$table->addColumn('app', ColumnType::String, [
				'notnull' => true,
				'length' => 32,
			]);
			$table->addColumn('user', ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('timestamp', ColumnType::Integer, [
				'notnull' => true,
				'length' => 4,
				'default' => 0,
			]);
			$table->addColumn('object_type', ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('object_id', ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('subject', ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('subject_parameters', ColumnType::Text, [
				'notnull' => false,
			]);
			$table->addColumn('message', ColumnType::String, [
				'notnull' => false,
				'length' => 64,
			]);
			$table->addColumn('message_parameters', ColumnType::Text, [
				'notnull' => false,
			]);
			$table->addColumn('link', ColumnType::String, [
				'notnull' => false,
				'length' => 4000,
			]);
			$table->addColumn('icon', ColumnType::String, [
				'notnull' => false,
				'length' => 4000,
			]);
			$table->addColumn('actions', ColumnType::Text, [
				'notnull' => false,
			]);
			$table->setPrimaryKey(['notification_id']);
			$table->addIndex(['app'], 'oc_notifications_app');
			$table->addIndex(['user'], 'oc_notifications_user');
			$table->addIndex(['timestamp'], 'oc_notifications_timestamp');
			$table->addIndex(['object_type', 'object_id'], 'oc_notifications_object');
			$table->addIndex(['object_type', 'timestamp'], 'oc_notifications_object_ts');
		}

		// $schema->createTable('notifications_pushtokens') was
		// replaced with notifications_pushhash in Version2010Date20210218082811
		// and deleted in Version2010Date20210218082855
		return $schema;
	}
}
