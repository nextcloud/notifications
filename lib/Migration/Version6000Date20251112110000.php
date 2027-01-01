<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Create database table to webpush support
 */
class Version6000Date20251112110000 extends SimpleMigrationStep {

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

		if (!$schema->hasTable('notifications_webpush')) {
			$table = $schema->createTable('notifications_webpush');
			$table->addColumn('id', ColumnType::Bigint, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 4,
			]);
			// uid+token identifies a device
			$table->addColumn('uid', ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('token', ColumnType::Bigint, [
				'default' => 0,
			]);
			$table->addColumn('endpoint', ColumnType::String, [
				'notnull' => true,
				'length' => 767,
			]);
			$table->addColumn('ua_public', ColumnType::String, [
				'notnull' => true,
				'length' => 128,
			]);
			$table->addColumn('auth', ColumnType::String, [
				'notnull' => true,
				'length' => 32,
			]);
			$table->addColumn('app_types', ColumnType::String, [
				'notnull' => true,
				'length' => 256,
			]);
			$table->addColumn('activated', ColumnType::Boolean, [
				'notnull' => false,
				'default' => false
			]);
			$table->addColumn('activation_token', ColumnType::String, [
				'notnull' => true,
				'length' => 36
			]);

			$table->setPrimaryKey(['id']);
			// Allow a single push subscription per device
			$table->addUniqueIndex(['uid', 'token'], 'notifwebpush_uid_token');
			// If the push endpoint is removed, we will delete the row based on the endpoint
			$table->addIndex(['endpoint'], 'notifwebpush_endpoint');
			return $schema;
		}
		return null;
	}
}
