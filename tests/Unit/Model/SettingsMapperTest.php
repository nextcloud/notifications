<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Tests\Unit\Model;

use OCA\Notifications\Model\Settings;
use OCA\Notifications\Model\SettingsMapper;
use OCP\AppFramework\Services\IAppConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group(name: 'DB')]
class SettingsMapperTest extends TestCase {
	private IDBConnection $db;
	private SettingsMapper $mapper;

	protected function setUp(): void {
		parent::setUp();

		$this->db = Server::get(IDBConnection::class);
		$this->mapper = new SettingsMapper($this->db, $this->createMock(IAppConfig::class));
		$this->db->beginTransaction();
		$this->db->getQueryBuilder()->delete('notifications_settings')->executeStatement();
	}

	protected function tearDown(): void {
		$this->db->rollBack();
		parent::tearDown();
	}

	private function createSettings(string $userId, int $nextSendTime, int $batchTime = 3600): Settings {
		$settings = new Settings();
		$settings->setUserId($userId);
		$settings->setBatchTime($batchTime);
		$settings->setLastSendId(0);
		$settings->setNextSendTime($nextSendTime);
		return $this->mapper->insert($settings);
	}

	/**
	 * @return string[]
	 */
	private function getDueUsers(int $limit, int $sendTime): array {
		return array_map(
			static fn (Settings $settings): string => $settings->getUserId(),
			$this->mapper->getUsersByNextSendTime($limit, $sendTime),
		);
	}

	public function testGetUsersByNextSendTime(): void {
		$this->createSettings('off', 0, 0);
		$this->createSettings('future', 2001);
		$this->createSettings('now', 2000);
		$this->createSettings('overdue', 1000);
		$this->createSettings('unchecked', 1);

		$this->assertSame(['unchecked', 'overdue', 'now'], $this->getDueUsers(10, 2000));
		$this->assertSame(['unchecked', 'overdue'], $this->getDueUsers(2, 2000));
		$this->assertSame(['unchecked', 'overdue', 'now', 'future'], $this->getDueUsers(10, 2001));
	}

	public function testResetNextSendTimeOfDefaultUsers(): void {
		$this->createSettings('default', 5000, Settings::EMAIL_SEND_DEFAULT);
		$this->createSettings('defaultOff', 0, Settings::EMAIL_SEND_DEFAULT);
		$this->createSettings('hourly', 5000);

		$this->assertSame([], $this->getDueUsers(10, 2000));
		$this->mapper->resetNextSendTimeOfDefaultUsers();
		$this->assertSame(['default'], $this->getDueUsers(10, 2000));

		$query = $this->db->getQueryBuilder();
		$query->select('next_send_time')
			->from('notifications_settings')
			->where($query->expr()->eq('user_id', $query->createNamedParameter('defaultOff', IQueryBuilder::PARAM_STR)));
		$this->assertSame(0, (int)$query->executeQuery()->fetchOne());
	}
}
