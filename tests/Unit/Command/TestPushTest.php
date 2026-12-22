<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Tests\Unit\Command;

use OCA\Notifications\App;
use OCA\Notifications\Command\TestPush;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

class TestPushTest extends TestCase {
	private ITimeFactory&MockObject $timeFactory;
	private IUserManager&MockObject $userManager;
	private IManager&MockObject $notificationManager;
	private CommandTester $tester;

	protected function setUp(): void {
		parent::setUp();

		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->notificationManager = $this->createMock(IManager::class);
		$this->tester = new CommandTester(new TestPush(
			$this->timeFactory,
			$this->userManager,
			$this->notificationManager,
			$this->createStub(App::class),
		));
	}

	public function testFairUseRejectionWritesToStderrWithoutAttemptingNotification(): void {
		$this->notificationManager->method('isFairUseOfFreePushService')->willReturn(false);
		$this->notificationManager->expects($this->never())->method('createNotification');
		$this->notificationManager->expects($this->never())->method('notify');

		$status = $this->tester->execute(['user-id' => 'alice'], ['capture_stderr_separately' => true]);

		$this->assertSame(1, $status);
		$this->assertSame('', $this->tester->getDisplay());
		$this->assertStringContainsString('Push test skipped:', $this->tester->getErrorOutput());
	}

	public function testUnknownUserWritesToStderr(): void {
		$this->notificationManager->method('isFairUseOfFreePushService')->willReturn(true);
		$this->userManager->method('get')->with('alice')->willReturn(null);

		$status = $this->tester->execute(['user-id' => 'alice'], ['capture_stderr_separately' => true]);

		$this->assertSame(1, $status);
		$this->assertSame('', $this->tester->getDisplay());
		$this->assertStringContainsString('User not found.', $this->tester->getErrorOutput());
	}

	public function testInvalidNotificationWritesToStderr(): void {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userManager->method('get')->with('alice')->willReturn($user);
		$this->timeFactory->method('getDateTime')->willReturn(new \DateTime());

		$notification = $this->createStub(INotification::class);
		foreach (['setApp', 'setUser', 'setDateTime', 'setObject', 'setSubject'] as $method) {
			$notification->method($method)->willReturnSelf();
		}
		$this->notificationManager->method('isFairUseOfFreePushService')->willReturn(true);
		$this->notificationManager->method('createNotification')->willReturn($notification);
		$this->notificationManager->expects($this->once())->method('notify')
			->with($notification)
			->willThrowException(new \InvalidArgumentException('Internal exception detail'));

		$status = $this->tester->execute(['user-id' => 'alice', '--talk' => true], ['capture_stderr_separately' => true]);

		$this->assertSame(1, $status);
		$this->assertStringNotContainsString('invalid notification data', $this->tester->getDisplay());
		$this->assertStringContainsString('invalid notification data', $this->tester->getErrorOutput());
		$this->assertStringNotContainsString('Internal exception detail', $this->tester->getErrorOutput());
	}

	public function testErrorIsVisibleWithoutSeparateStderr(): void {
		$this->notificationManager->method('isFairUseOfFreePushService')->willReturn(true);
		$this->userManager->method('get')->with('alice')->willReturn(null);

		$status = $this->tester->execute(['user-id' => 'alice']);

		$this->assertSame(1, $status);
		$this->assertStringContainsString('User not found.', $this->tester->getDisplay());
	}
}
