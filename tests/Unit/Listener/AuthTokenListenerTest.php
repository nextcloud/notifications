<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Tests\Unit\Listener;

use OC\Authentication\Events\RemoteWipeMarked;
use OC\Authentication\Token\IToken;
use OCA\Notifications\Listener\AuthTokenListener;
use OCA\Notifications\Push;
use OCP\Authentication\Events\TokenInvalidatedEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class AuthTokenListenerTest extends TestCase {
	protected Push&MockObject $push;
	protected AuthTokenListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->push = $this->createMock(Push::class);
		$this->listener = new AuthTokenListener($this->push);
	}

	public static function dataHandle(): array {
		return [
			'token invalidated' => [TokenInvalidatedEvent::class],
			'remote wipe marked' => [RemoteWipeMarked::class],
		];
	}

	#[DataProvider(methodName: 'dataHandle')]
	public function testHandle(string $eventClass): void {
		$token = $this->createMock(IToken::class);
		$token->method('getId')
			->willReturn(42);

		$this->push->expects($this->once())
			->method('deleteProxyPushToken')
			->with(42);

		$deleted = [];
		$this->push->expects($this->exactly(2))
			->method('deleteWebPushToken')
			->willReturnCallback(function (int $tokenId) use (&$deleted): bool {
				$deleted[] = $tokenId;
				return true;
			});

		$this->listener->handle(new $eventClass($token));
		$this->assertSame([42, -42], $deleted);
	}

	public function testUnrelatedEvent(): void {
		$this->push->expects($this->never())
			->method('deleteProxyPushToken');
		$this->push->expects($this->never())
			->method('deleteWebPushToken');

		$this->listener->handle(new Event());
	}
}
