<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Tests\Unit\Controller;

use OCA\Notifications\AuditLog\Operation;
use OCA\Notifications\Controller\SettingsController;
use OCA\Notifications\Model\SettingsMapper;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use Test\TestCase;

class SettingsControllerTest extends TestCase {
	public function testAdminLogsAuditEvent(): void {
		$events = [];
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(static function (CriticalActionPerformedEvent $event) use (&$events): void {
				$events[] = $event;
			});

		$controller = new SettingsController(
			'notifications',
			$this->createMock(IRequest::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(IUserConfig::class),
			$this->createMock(SettingsMapper::class),
			'admin',
			$eventDispatcher,
		);
		$controller->admin(3, 'yes', 'no', 'yes', 'invalid');

		$this->assertSame('Default notification settings were updated: email batch %s, notification sound %s, Talk sound %s, web push %s, browser web push %s', $events[0]->getLogMessage());
		$this->assertSame([
			'batchSetting' => 3,
			'soundNotification' => 'yes',
			'soundTalk' => 'no',
			'webpushEnabled' => 'yes',
			'webpushBrowsersEnabled' => 'no',
		], $events[0]->getParameters());
		$this->assertSame(Operation::AdminSettingsUpdated->value, $events[0]->getOperation());
	}
}
