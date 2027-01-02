<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Tests\Unit\Controller;

use OCA\Notifications\AuditLog\Operation;
use OCA\Notifications\Controller\SettingsController;
use OCA\Notifications\Model\Settings;
use OCA\Notifications\Model\SettingsMapper;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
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

	public static function dataAdminResetsNextSendTime(): array {
		return [
			'shorter' => [Settings::EMAIL_SEND_WEEKLY, Settings::EMAIL_SEND_HOURLY, true],
			'switched on' => [Settings::EMAIL_SEND_OFF, Settings::EMAIL_SEND_DAILY, true],
			'unchanged' => [Settings::EMAIL_SEND_DAILY, Settings::EMAIL_SEND_DAILY, false],
			'switched off' => [Settings::EMAIL_SEND_DAILY, Settings::EMAIL_SEND_OFF, false],
		];
	}

	#[DataProvider('dataAdminResetsNextSendTime')]
	public function testAdminResetsNextSendTime(int $oldSetting, int $newSetting, bool $expectReset): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueInt')
			->with('setting_batchtime')
			->willReturn($oldSetting);
		$settingsMapper = $this->createMock(SettingsMapper::class);
		$settingsMapper->expects($expectReset ? $this->once() : $this->never())
			->method('resetNextSendTimeOfDefaultUsers');

		$controller = new SettingsController(
			'notifications',
			$this->createMock(IRequest::class),
			$appConfig,
			$this->createMock(IUserConfig::class),
			$settingsMapper,
			'admin',
			$this->createMock(IEventDispatcher::class),
		);
		$controller->admin($newSetting, 'yes', 'yes', 'yes', 'yes');
	}
}
