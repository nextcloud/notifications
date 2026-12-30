<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Notifications\Tests\Unit;

use OC\Memcache\ArrayCache;
use OCA\Notifications\Exceptions\NotificationNotFoundException;
use OCA\Notifications\Handler;
use OCA\Notifications\Service\LatestIdsCache;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Notification\IAction;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[Group(name: 'DB')]
class HandlerTest extends TestCase {
	/** @var Handler */
	protected $handler;
	protected int $timeOffset = 0;

	protected function setUp(): void {
		parent::setUp();

		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')
			->willReturn('\OC\Memcache\Redis');
		$cacheFactory = $this->createStub(ICacheFactory::class);
		$cacheFactory->method('createDistributed')
			->willReturn(new ArrayCache());
		$timeFactory = $this->createStub(ITimeFactory::class);
		$timeFactory->method('getTime')
			->willReturnCallback(fn (): int => time() + $this->timeOffset);

		$this->handler = new Handler(
			\OCP\Server::get(IDBConnection::class),
			\OCP\Server::get(IManager::class),
			new LatestIdsCache($cacheFactory, $config, $timeFactory, $this->createStub(LoggerInterface::class)),
		);

		$this->handler->delete($this->getNotification([
			'getApp' => 'testing_notifications',
		]));
	}

	protected function tearDown(): void {
		$this->handler->delete($this->getNotification([
			'getApp' => 'testing_notifications',
		]));
		parent::tearDown();
	}

	public function testFull(): void {
		$notification = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user1',
			'getDateTime' => new \DateTime(),
			'getObjectType' => 'notification',
			'getObjectId' => '1337',
			'getSubject' => 'subject',
			'getSubjectParameters' => [],
			'getMessage' => 'message',
			'getMessageParameters' => [],
			'getLink' => 'https://example.tld/notification',
			'getIcon' => 'https://example.tld/icon',
			'getActions' => [
				[
					'getLabel' => 'action_label',
					'getLink' => 'https://example.tld/action',
					'getRequestType' => 'GET',
					'isPrimary' => false,
				]
			],
		]);
		$limitedNotification1 = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user1',
		]);
		$limitedNotification2 = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user2',
		]);

		// Make sure there is no notification
		$this->assertSame(0, $this->handler->count($limitedNotification1), 'Wrong notification count for user1 before adding');
		$notifications = $this->handler->get($limitedNotification1);
		$this->assertCount(0, $notifications, 'Wrong notification count for user1 before beginning');
		$this->assertSame(0, $this->handler->count($limitedNotification2), 'Wrong notification count for user2 before adding');
		$notifications = $this->handler->get($limitedNotification2);
		$this->assertCount(0, $notifications, 'Wrong notification count for user2 before beginning');

		// Add and count
		$this->assertGreaterThan(0, $this->handler->add($notification));
		$this->assertSame(1, $this->handler->count($limitedNotification1), 'Wrong notification count for user1 after adding');
		$this->assertSame(0, $this->handler->count($limitedNotification2), 'Wrong notification count for user2 after adding');

		// Get and count
		$notifications = $this->handler->get($limitedNotification1);
		$this->assertCount(1, $notifications, 'Wrong notification get for user1 after adding');
		$notifications = $this->handler->get($limitedNotification2);
		$this->assertCount(0, $notifications, 'Wrong notification get for user2 after adding');

		// Delete and count again
		$this->handler->delete($notification);
		$this->assertSame(0, $this->handler->count($limitedNotification1), 'Wrong notification count for user1 after deleting');
		$this->assertSame(0, $this->handler->count($limitedNotification2), 'Wrong notification count for user2 after deleting');
	}

	public function testFullEmptyMessageForOracle(): void {
		$notification = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user1',
			'getDateTime' => new \DateTime(),
			'getObjectType' => 'notification',
			'getObjectId' => '1337',
			'getSubject' => 'subject',
			'getSubjectParameters' => [],
			'getMessage' => '',
			'getMessageParameters' => [],
			'getLink' => 'https://example.tld/notification',
			'getIcon' => 'https://example.tld/icon',
			'getActions' => [
				[
					'getLabel' => 'action_label',
					'getLink' => 'https://example.tld/action',
					'getRequestType' => 'GET',
					'isPrimary' => false,
				]
			],
		]);
		$limitedNotification1 = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user1',
		]);
		$limitedNotification2 = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user2',
		]);

		// Make sure there is no notification
		$this->assertSame(0, $this->handler->count($limitedNotification1), 'Wrong notification count for user1 before adding');
		$notifications = $this->handler->get($limitedNotification1);
		$this->assertCount(0, $notifications, 'Wrong notification count for user1 before beginning');
		$this->assertSame(0, $this->handler->count($limitedNotification2), 'Wrong notification count for user2 before adding');
		$notifications = $this->handler->get($limitedNotification2);
		$this->assertCount(0, $notifications, 'Wrong notification count for user2 before beginning');

		// Add and count
		$this->assertGreaterThan(0, $this->handler->add($notification));
		$this->assertSame(1, $this->handler->count($limitedNotification1), 'Wrong notification count for user1 after adding');
		$this->assertSame(0, $this->handler->count($limitedNotification2), 'Wrong notification count for user2 after adding');

		// Get and count
		$notifications = $this->handler->get($limitedNotification1);
		$this->assertCount(1, $notifications, 'Wrong notification get for user1 after adding');
		$notifications = $this->handler->get($limitedNotification2);
		$this->assertCount(0, $notifications, 'Wrong notification get for user2 after adding');

		// Delete and count again
		$this->handler->delete($notification);
		$this->assertSame(0, $this->handler->count($limitedNotification1), 'Wrong notification count for user1 after deleting');
		$this->assertSame(0, $this->handler->count($limitedNotification2), 'Wrong notification count for user2 after deleting');
	}

	public function testDeleteById(): void {
		$notification = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user1',
			'getDateTime' => new \DateTime(),
			'getObjectType' => 'notification',
			'getObjectId' => '1337',
			'getSubject' => 'subject',
			'getSubjectParameters' => [],
			'getMessage' => 'message',
			'getMessageParameters' => [],
			'getLink' => 'https://example.tld/notification',
			'getIcon' => 'https://example.tld/icon',
			'getActions' => [
				[
					'getLabel' => 'action_label',
					'getLink' => 'https://example.tld/action',
					'getRequestType' => 'GET',
					'isPrimary' => true,
				]
			],
		]);
		$limitedNotification = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user1',
		]);

		// Make sure there is no notification
		$this->assertSame(0, $this->handler->count($limitedNotification));
		$notifications = $this->handler->get($limitedNotification);
		$this->assertCount(0, $notifications);

		// Add and count
		$this->handler->add($notification);
		$this->assertSame(1, $this->handler->count($limitedNotification));

		// Get and count
		$notifications = $this->handler->get($limitedNotification);
		$this->assertCount(1, $notifications);
		$notificationId = array_key_first($notifications);

		// Get with wrong user
		try {
			$this->handler->getById($notificationId, 'test_user2');
			$this->fail('Exception of type NotificationNotFoundException expected');
		} catch (\Exception $e) {
			$this->assertInstanceOf(NotificationNotFoundException::class, $e);
		}

		// Delete with wrong user
		$this->handler->deleteById($notificationId, 'test_user2', $notification);
		$this->assertSame(1, $this->handler->count($limitedNotification), 'Wrong notification count for user1 after trying to delete for user2');

		// Get with correct user
		$getNotification = $this->handler->getById($notificationId, 'test_user1');
		$this->assertInstanceOf(INotification::class, $getNotification);

		// Delete and count
		$this->handler->deleteById($notificationId, 'test_user1');
		$this->assertSame(0, $this->handler->count($limitedNotification), 'Wrong notification count for user1 after deleting');
	}

	public function testFilterByObject(): void {
		$user = 'test_user1';
		foreach ([['reminder', 'token1'], ['reminder', 'token2'], ['chat', 'token1']] as [$objectType, $objectId]) {
			$this->handler->add($this->getNotification([
				'getApp' => 'testing_notifications',
				'getUser' => $user,
				'getDateTime' => new \DateTime(),
				'getObjectType' => $objectType,
				'getObjectId' => $objectId,
				'getSubject' => 'subject',
				'getSubjectParameters' => [],
				'getMessage' => 'message',
				'getMessageParameters' => [],
				'getLink' => 'https://example.tld/notification',
				'getIcon' => 'https://example.tld/icon',
				'getActions' => [],
			]));
		}

		$unfiltered = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => $user,
		]);
		$this->assertCount(3, $this->handler->get($unfiltered), 'Wrong notification count without an object filter');

		$byTypeOnly = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => $user,
			'getObjectType' => 'reminder',
			'getObjectId' => Handler::FILTER_OBJECT_TYPE_ONLY,
		]);
		$this->assertCount(2, $this->handler->get($byTypeOnly), 'Wrong notification count when filtering by object type only');
		$this->assertSame(2, $this->handler->count($byTypeOnly), 'Wrong notification count when filtering by object type only');

		$byTypeAndId = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => $user,
			'getObjectType' => 'reminder',
			'getObjectId' => 'token1',
		]);
		$this->assertCount(1, $this->handler->get($byTypeAndId), 'Wrong notification count when filtering by object type and id');

		$byOtherType = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => $user,
			'getObjectType' => 'chat',
			'getObjectId' => Handler::FILTER_OBJECT_TYPE_ONLY,
		]);
		$this->assertCount(1, $this->handler->get($byOtherType), 'Wrong notification count when filtering by another object type');
	}

	public function testGetIds(): void {
		$add = fn (string $user, string $objectId): int => $this->handler->add($this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => $user,
			'getDateTime' => new \DateTime(),
			'getObjectType' => 'notification',
			'getObjectId' => $objectId,
			'getSubject' => 'subject',
		]));
		$first = $add('test_user1', '1');
		$second = $add('test_user1', '2');
		$add('test_user2', '1');
		$third = $add('test_user1', '1');

		$filter = ['getApp' => 'testing_notifications', 'getUser' => 'test_user1'];
		$this->assertSame([$third, $second, $first], $this->handler->getIds($this->getNotification($filter)));
		$this->assertSame([$third, $second], $this->handler->getIds($this->getNotification($filter), 2));

		$filter += ['getObjectType' => 'notification', 'getObjectId' => '1'];
		$this->assertSame([$third, $first], $this->handler->getIds($this->getNotification($filter)));
		$this->assertSame([], $this->handler->getIds($this->getNotification(['getObjectId' => '3'] + $filter)));
	}

	public function testGetLatestIds(): void {
		$add = fn (string $user): int => $this->handler->add($this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => $user,
			'getDateTime' => (new \DateTime())->setTimestamp(1000),
			'getObjectType' => 'notification',
			'getObjectId' => '1337',
			'getSubject' => 'subject',
		]));
		$assertLatestIds = function (array $expected): void {
			$this->assertSame($expected, $this->handler->getLatestIds('test_user1'));
			$this->timeOffset += LatestIdsCache::SETTLE_TIME + 1;
			$this->assertSame($expected, $this->handler->getLatestIds('test_user1'));
			$this->assertSame($expected, $this->handler->getLatestIds('test_user1'));
		};

		$assertLatestIds([]);
		$first = $add('test_user1');
		$assertLatestIds([$first]);
		$add('test_user2');
		$assertLatestIds([$first]);
		$second = $add('test_user1');
		$third = $add('test_user1');
		$assertLatestIds([$third, $second, $first]);

		$this->handler->deleteById($second, 'test_user2', $this->getNotification());
		$assertLatestIds([$third, $second, $first]);
		$this->handler->deleteById($second, 'test_user1', $this->getNotification());
		$assertLatestIds([$third, $first]);
		$this->handler->delete($this->getNotification(['getApp' => 'testing_notifications']));
		$assertLatestIds([]);

		$fourth = $add('test_user1');
		$assertLatestIds([$fourth]);
		$this->handler->deleteByUser('test_user1');
		$assertLatestIds([]);

		$fifth = $add('test_user1');
		$assertLatestIds([$fifth]);
		$this->handler->expireOlderThan('notification', 2000);
		$assertLatestIds([]);
	}

	public function testExpireOlderThan(): void {
		$now = time();

		$old = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user1',
			'getDateTime' => (new \DateTime())->setTimestamp($now - 400 * 24 * 60 * 60),
			'getObjectType' => 'activity_notification',
			'getObjectId' => '1',
			'getSubject' => 'subject',
		]);
		$recent = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user1',
			'getDateTime' => (new \DateTime())->setTimestamp($now - 1 * 24 * 60 * 60),
			'getObjectType' => 'activity_notification',
			'getObjectId' => '2',
			'getSubject' => 'subject',
		]);
		$otherObjectType = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user1',
			'getDateTime' => (new \DateTime())->setTimestamp($now - 400 * 24 * 60 * 60),
			'getObjectType' => 'other_type',
			'getObjectId' => '3',
			'getSubject' => 'subject',
		]);

		$this->handler->add($old);
		$this->handler->add($recent);
		$this->handler->add($otherObjectType);

		$limitedNotification = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user1',
		]);
		$this->assertSame(3, $this->handler->count($limitedNotification), 'Wrong notification count before expiring');

		$this->handler->expireOlderThan('activity_notification', $now - 200 * 24 * 60 * 60);

		$this->assertSame(2, $this->handler->count($limitedNotification), 'Wrong notification count after expiring');

		$remaining = $this->handler->get($this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user1',
			'getObjectType' => 'activity_notification',
		]));
		$this->assertCount(1, $remaining, 'Recent activity_notification should not have been expired');

		$remainingOtherType = $this->handler->get($this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user1',
			'getObjectType' => 'other_type',
		]));
		$this->assertCount(1, $remainingOtherType, 'Notification of another object type should not have been expired');
	}

	public function testExpireOlderThanRespectsBatchLimit(): void {
		$now = time();

		for ($i = 0; $i < 3; $i++) {
			$this->handler->add($this->getNotification([
				'getApp' => 'testing_notifications',
				'getUser' => 'test_user1',
				'getDateTime' => (new \DateTime())->setTimestamp($now - 400 * 24 * 60 * 60),
				'getObjectType' => 'activity_notification',
				'getObjectId' => (string)$i,
				'getSubject' => 'subject',
			]));
		}

		$limitedNotification = $this->getNotification([
			'getApp' => 'testing_notifications',
			'getUser' => 'test_user1',
		]);
		$this->assertSame(3, $this->handler->count($limitedNotification), 'Wrong notification count before expiring');

		$this->handler->expireOlderThan('activity_notification', $now - 200 * 24 * 60 * 60, 2, 1);

		$this->assertSame(1, $this->handler->count($limitedNotification), 'Only two batches of one should have been expired');
	}

	protected function getNotification(array $values = []): INotification&MockObject {
		$notification = $this->getMockBuilder(INotification::class)
			->getMock();

		foreach ($values as $method => $returnValue) {
			if ($method === 'getActions') {
				$actions = [];
				foreach ($returnValue as $actionData) {
					$action = $this->getMockBuilder(IAction::class)
						->getMock();
					foreach ($actionData as $actionMethod => $actionValue) {
						$action->expects($this->any())
							->method($actionMethod)
							->willReturn($actionValue);
					}
					$actions[] = $action;
				}
				$notification->expects($this->any())
					->method($method)
					->willReturn($actions);
			} else {
				$notification->expects($this->any())
					->method($method)
					->willReturn($returnValue);
			}
		}

		$defaultDateTime = new \DateTime();
		$defaultDateTime->setTimestamp(0);
		$defaultValues = [
			'getApp' => '',
			'getUser' => '',
			'getDateTime' => $defaultDateTime,
			'getObjectType' => '',
			'getObjectId' => '',
			'getSubject' => '',
			'getSubjectParameters' => [],
			'getMessage' => '',
			'getMessageParameters' => [],
			'getLink' => '',
			'getIcon' => '',
			'getActions' => [],
		];
		foreach ($defaultValues as $method => $returnValue) {
			if (isset($values[$method])) {
				continue;
			}

			$notification->expects($this->any())
				->method($method)
				->willReturn($returnValue);
		}

		$defaultValues = [
			'setApp',
			'setUser',
			'setDateTime',
			'setObject',
			'setSubject',
			'setMessage',
			'setLink',
			'setIcon',
			'addAction',
		];
		foreach ($defaultValues as $method) {
			$notification->expects($this->any())
				->method($method)
				->willReturnSelf();
		}

		return $notification;
	}
}
