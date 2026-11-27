<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Tests\Unit\Listener;

use OCA\Notifications\Handler;
use OCA\Notifications\Listener\UserDeletedListener;
use OCA\Notifications\Model\SettingsMapper;
use OCA\Notifications\Push;
use OCP\EventDispatcher\Event;
use OCP\IUser;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class UserDeletedListenerTest extends TestCase {
	protected Handler&MockObject $handler;
	protected SettingsMapper&MockObject $settingsMapper;
	protected Push&MockObject $push;
	protected UserDeletedListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->handler = $this->createMock(Handler::class);
		$this->settingsMapper = $this->createMock(SettingsMapper::class);
		$this->push = $this->createMock(Push::class);
		$this->listener = new UserDeletedListener($this->handler, $this->settingsMapper, $this->push);
	}

	public function testUserDeleted(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')
			->willReturn('alice');

		$this->handler->expects($this->once())
			->method('deleteByUser')
			->with('alice');
		$this->settingsMapper->expects($this->once())
			->method('deleteSettingsByUser')
			->with('alice');
		$this->push->expects($this->once())
			->method('deleteDevicesForUser')
			->with('alice');

		$this->listener->handle(new UserDeletedEvent($user));
	}

	public function testUnrelatedEvent(): void {
		$this->handler->expects($this->never())
			->method('deleteByUser');
		$this->push->expects($this->never())
			->method('deleteDevicesForUser');

		$this->listener->handle(new Event());
	}
}
