<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Tests\Unit\Command;

use OCA\Notifications\App;
use OCA\Notifications\Command\Generate;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Notification\InvalidValueException;
use OCP\RichObjectStrings\InvalidObjectExeption;
use OCP\RichObjectStrings\IValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

#[Group(name: 'DB')]
class GenerateTest extends TestCase {
	protected ITimeFactory&MockObject $timeFactory;
	protected IUserManager&MockObject $userManager;
	protected IManager&MockObject $notificationManager;
	protected IValidator&MockObject $richValidator;
	protected App&MockObject $notificationApp;
	protected Generate $command;

	protected function setUp(): void {
		parent::setUp();

		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->notificationManager = $this->createMock(IManager::class);
		$this->richValidator = $this->createMock(IValidator::class);
		$this->notificationApp = $this->createMock(App::class);

		$this->command = new Generate(
			$this->timeFactory,
			$this->userManager,
			$this->notificationManager,
			$this->richValidator,
			$this->notificationApp,
		);
	}

	public static function dataExecute(): array {
		return [
			['user', '', '', false, null, false, null, false, 1],
			['user', '', '', false, null, false, 'user', false, 1],
			['user', str_repeat('a', 256), '', false, null, false, 'user', false, 1],
			['user', 'short', '', true, false, false, 'user', true, 0],
			['user', 'short', str_repeat('a', 4001), false, null, false, 'user', false, 1],
			['user', 'short', str_repeat('a', 4000), true, false, true, 'user',  true, 0],
			['user', 'short', 'long', true, true, true, 'user', true, 1],
		];
	}

	#[DataProvider(methodName: 'dataExecute')]
	public function testExecute(string $userId, string $short, string $long, bool $createNotification, ?bool $notifyThrows, bool $validLong, ?string $user, bool $isCreated, int $exitCode): void {
		if ($user !== null) {
			$u = $this->createMock(IUser::class);
			$u->expects($createNotification ? $this->once() : $this->never())
				->method('getUID')
				->willReturn($user);
		} else {
			$u = null;
		}
		$this->userManager->expects($this->any())
			->method('get')
			->with($userId)
			->willReturn($u);

		$dateTime = new \DateTime();
		$this->timeFactory->expects(!$isCreated ? $this->never() : $this->once())
			->method('getDateTime')
			->willReturn($dateTime);

		if ($createNotification) {
			$n = $this->createMock(INotification::class);
			$n->expects($this->once())
				->method('setApp')
				->with('admin_notifications')
				->willReturnSelf();
			$n->expects($this->once())
				->method('setUser')
				->with($user)
				->willReturnSelf();
			$n->expects($this->once())
				->method('setDateTime')
				->with($dateTime)
				->willReturnSelf();
			$n->expects($this->once())
				->method('setObject')
				->with('admin_notifications', dechex($dateTime->getTimestamp()))
				->willReturnSelf();
			$n->expects($this->once())
				->method('setSubject')
				->with('cli', [$short])
				->willReturnSelf();
			if ($validLong) {
				$n->expects($this->once())
					->method('setMessage')
					->with('cli', [$long])
					->willReturnSelf();
			} else {
				$n->expects($this->never())
					->method('setMessage');
			}

			$this->notificationManager->expects($this->once())
				->method('createNotification')
				->willReturn($n);

			if ($notifyThrows === null) {
				$this->notificationManager->expects($this->never())
					->method('notify');
			} elseif ($notifyThrows === false) {
				$this->notificationManager->expects($this->once())
					->method('notify')
					->with($n);
				$this->notificationApp->method('getLastInsertedId')
					->willReturn(42);
			} elseif ($notifyThrows === true) {
				$this->notificationManager->expects($this->once())
					->method('notify')
					->willThrowException(new \InvalidArgumentException());
			}
		}

		$input = $this->createMock(InputInterface::class);
		$input->method('getArgument')
			->willReturnMap([
				['user-id', $userId],
				['short-message', $short],
			]);
		$input->method('getOption')
			->willReturnMap([
				['long-message', $long],
				['dummy', false],
			]);
		$output = $this->createStub(OutputInterface::class);

		$return = self::invokePrivate($this->command, 'execute', [$input, $output]);
		$this->assertSame($exitCode, $return);
	}

	public static function dataRejectedOptions(): array {
		return [
			'object type only' => [['--object-type' => 'update'], '--object-type and --object-id must be supplied together', false],
			'object ID only' => [['--object-id' => 'libx'], '--object-type and --object-id must be supplied together', false],
			'long parameters without a message' => [['--long-parameters' => '{}'], '--long-parameters requires a non-empty --long-message', false],
			'non-string rich object type' => [['--short-parameters' => '{"user":{"type":[]}}'], 'Invalid --short-parameters: "A Rich object type must be a string"', false],
			'validator rejects long parameters' => [['--long-message' => 'Hello {user}', '--long-parameters' => '{}'], 'Invalid --long-parameters: "Parameter is undefined"', true],
		];
	}

	#[DataProvider(methodName: 'dataRejectedOptions')]
	public function testRejectedOptions(array $options, string $diagnostic, bool $validatorThrows): void {
		$this->stubUser();
		if ($validatorThrows) {
			$this->richValidator->expects($this->once())
				->method('validate')
				->willThrowException(new InvalidObjectExeption('Parameter is undefined'));
		} else {
			$this->richValidator->expects($this->never())->method('validate');
		}
		$this->notificationManager->expects($this->never())->method('createNotification');
		$this->notificationManager->expects($this->never())->method('markProcessed');
		$this->notificationManager->expects($this->never())->method('notify');

		$tester = $this->runIdOnly($options);
		$this->assertSame(1, $tester->getStatusCode());
		$this->assertSame('', $tester->getDisplay());
		$this->assertSame($diagnostic . "\n", $tester->getErrorOutput(true));
	}

	public static function dataIdOnlyReplacement(): array {
		return [
			'success' => [42, false, 0, "42\n", ''],
			'missing ID' => [null, false, 1, '', "No notification ID was recorded\nPrevious matching notifications may already have been marked as processed\n"],
			'invalid object ID' => [null, true, 1, '', "--object-id must be non-empty and at most 64 bytes\n"],
		];
	}

	#[DataProvider(methodName: 'dataIdOnlyReplacement')]
	public function testIdOnlyReplacement(?int $id, bool $invalidObjectId, int $exitCode, string $stdout, string $stderr): void {
		$this->stubUser();
		$this->timeFactory->method('getDateTime')->willReturn(new \DateTime());

		$notification = $this->createMock(INotification::class);
		foreach (['setApp', 'setUser', 'setDateTime', 'setSubject'] as $method) {
			$notification->method($method)->willReturnSelf();
		}
		$this->notificationManager->method('createNotification')->willReturn($notification);
		if ($invalidObjectId) {
			$notification->method('setObject')->with('update', '')
				->willThrowException(new InvalidValueException('objectId'));
		} else {
			$notification->method('setObject')->with('update', 'libx')->willReturnSelf();
		}

		$replacementAttempted = false;
		if (!$invalidObjectId) {
			$this->notificationManager->expects($this->once())->method('markProcessed')->with($notification)
				->willReturnCallback(static function () use (&$replacementAttempted): void {
					$replacementAttempted = true;
				});
			$this->notificationManager->expects($this->once())->method('notify')->with($notification)
				->willReturnCallback(function () use (&$replacementAttempted): void {
					$this->assertTrue($replacementAttempted);
				});
			$this->notificationApp->expects($this->once())->method('getLastInsertedId')->willReturn($id);
		} else {
			$this->notificationManager->expects($this->never())->method('markProcessed');
			$this->notificationManager->expects($this->never())->method('notify');
			$this->notificationApp->expects($this->never())->method('getLastInsertedId');
		}

		$tester = $this->runIdOnly([
			'--object-type' => 'update',
			'--object-id' => $invalidObjectId ? '' : 'libx',
			'--short-parameters' => '[]',
		]);
		$this->assertSame($exitCode, $tester->getStatusCode());
		$this->assertSame($stdout, $tester->getDisplay(true));
		$this->assertSame($stderr, $tester->getErrorOutput(true));
	}

	private function stubUser(): void {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('user');
		$this->userManager->method('get')->willReturn($user);
	}

	private function runIdOnly(array $options): CommandTester {
		$tester = new CommandTester($this->command);
		$tester->execute([
			'user-id' => 'user',
			'short-message' => 'Library updated',
			'--output-id-only' => true,
		] + $options, ['capture_stderr_separately' => true]);
		return $tester;
	}
}
