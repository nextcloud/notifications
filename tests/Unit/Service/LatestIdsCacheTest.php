<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Tests\Unit\Service;

use OC\Memcache\ArrayCache;
use OCA\Notifications\Service\LatestIdsCache;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class LatestIdsCacheTest extends TestCase {
	protected ICacheFactory&MockObject $cacheFactory;
	protected LoggerInterface&MockObject $logger;
	protected ArrayCache $cache;
	protected LatestIdsCache $latestIdsCache;
	protected int $time = 1_000_000;
	protected int $loaded = 0;

	protected function setUp(): void {
		parent::setUp();

		$this->cache = new ArrayCache();
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->cacheFactory->method('createDistributed')
			->willReturn($this->cache);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->latestIdsCache = $this->getLatestIdsCache('\OC\Memcache\Redis');
	}

	protected function getLatestIdsCache(string $cacheClass): LatestIdsCache {
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')
			->willReturnMap([['memcache.distributed', '', $cacheClass]]);
		$timeFactory = $this->createStub(ITimeFactory::class);
		$timeFactory->method('getTime')
			->willReturnCallback(fn (): int => $this->time);
		return new LatestIdsCache($this->cacheFactory, $config, $timeFactory, $this->logger);
	}

	protected function useCache(ICache $cache): void {
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->cacheFactory->method('createDistributed')
			->willReturn($cache);
		$this->latestIdsCache = $this->getLatestIdsCache('\OC\Memcache\Redis');
	}

	protected function assertIds(array $expected, bool $expectLoad, string $userId = 'user1'): void {
		$loadedBefore = $this->loaded;
		$this->assertSame($expected, $this->latestIdsCache->get($userId, function () use ($expected): array {
			$this->loaded++;
			return $expected;
		}));
		$this->assertSame($expectLoad ? 1 : 0, $this->loaded - $loadedBefore);
	}

	protected function settle(): void {
		$this->time += LatestIdsCache::SETTLE_TIME + 1;
	}

	public static function dataNoSharedCache(): array {
		return [
			[''],
			['\OC\Memcache\APCu'],
			['OC\Memcache\APCu'],
		];
	}

	#[DataProvider(methodName: 'dataNoSharedCache')]
	public function testNoSharedCache(string $cacheClass): void {
		$this->cacheFactory->expects($this->never())
			->method('createDistributed');
		$this->latestIdsCache = $this->getLatestIdsCache($cacheClass);

		$this->assertIds([2, 1], true);
		$this->settle();
		$this->assertIds([2, 1], true);
		$this->assertIds([2, 1], true);
		$this->latestIdsCache->invalidate(['user1']);
		$this->latestIdsCache->invalidateAll();
	}

	public function testOnlyStoredWhenSettled(): void {
		$this->assertIds([2, 1], true);
		$this->assertIds([2, 1], true);
		$this->settle();
		$this->assertIds([2, 1], true);
		$this->assertIds([2, 1], false);
		$this->assertIds([3], true, 'user2');
	}

	public function testInvalidate(): void {
		$this->assertIds([1], true);
		$this->assertIds([2], true, 'user2');
		$this->settle();
		$this->assertIds([1], true);
		$this->assertIds([2], true, 'user2');

		$this->latestIdsCache->invalidate(['user1']);
		$this->assertIds([3, 1], true);
		$this->assertIds([2], false, 'user2');
		$this->settle();
		$this->assertIds([3, 1], true);
		$this->assertIds([3, 1], false);
	}

	public function testInvalidateManyOtherUsers(): void {
		$this->assertIds([1], true);
		$this->settle();
		$this->assertIds([1], true);

		$this->latestIdsCache->invalidate(array_map(static fn (int $i): string => 'other' . $i, range(1, 500)));
		$this->assertIds([1], false);
	}

	public function testFullCache(): void {
		$cache = new class extends ArrayCache {
			public bool $full = false;

			#[\Override]
			public function set($key, $value, $ttl = 0) {
				return $this->full ? throw new \RuntimeException('OOM command not allowed') : parent::set($key, $value, $ttl);
			}
		};
		$this->useCache($cache);

		$this->assertIds([1], true);
		$this->settle();
		$cache->full = true;
		$this->assertIds([1], true);
		$cache->full = false;
		$this->assertIds([1], true);
		$this->assertIds([1], false);

		$cache->full = true;
		$this->latestIdsCache->invalidate(['user1']);
		$this->assertIds([2, 1], true);
		$this->latestIdsCache->invalidateAll();
		$this->assertIds([2, 1], true);
		$cache->full = false;
		$this->assertIds([2, 1], true);
	}

	public static function dataInvalidateWithSingleFailure(): array {
		return [
			'Redis' => [true],
			'Memcached' => [false],
		];
	}

	#[DataProvider(methodName: 'dataInvalidateWithSingleFailure')]
	public function testInvalidateWithSingleFailure(bool $throws): void {
		$cache = new class($throws) extends ArrayCache {
			public bool $failOnce = false;

			public function __construct(
				private readonly bool $throws,
			) {
				parent::__construct();
			}

			#[\Override]
			public function remove($key) {
				if ($this->failOnce) {
					$this->failOnce = false;
					return $this->throws ? throw new \RuntimeException('read error on connection') : false;
				}
				return parent::remove($key);
			}
		};
		$this->useCache($cache);

		foreach (['user1', 'user2'] as $userId) {
			$this->assertIds([1], true, $userId);
			$this->settle();
			$this->assertIds([1], true, $userId);
			$this->assertIds([1], false, $userId);
		}

		$cache->failOnce = true;
		$this->latestIdsCache->invalidate(['user1', 'user2']);
		$this->assertIds([], true, 'user1');
		$this->assertIds([], true, 'user2');
	}

	public function testInvalidateWithoutVersion(): void {
		$cache = $this->createMock(ICache::class);
		$cache->expects($this->exactly(2))
			->method('remove')
			->willReturn(false);
		$cache->method('get')
			->willReturn(null);
		$this->useCache($cache);

		$this->logger->expects($this->never())
			->method('warning');
		$this->latestIdsCache->invalidate(['user1', 'user2']);
	}

	public function testInvalidateWithUnreachableCache(): void {
		$cache = $this->createStub(ICache::class);
		$cache->method('remove')
			->willThrowException(new \Exception('Redis server went away'));
		$this->useCache($cache);

		$this->logger->expects($this->exactly(3))
			->method('warning');
		$this->latestIdsCache->invalidate(['user1', 'user2']);
		$this->latestIdsCache->invalidateAll();
	}

	public static function dataInvalidateEverybody(): array {
		return [
			'all users' => [null],
			'many users' => [array_map(static fn (int $i): string => 'other' . $i, range(0, LatestIdsCache::MAX_SINGLE_USERS))],
		];
	}

	#[DataProvider(methodName: 'dataInvalidateEverybody')]
	public function testInvalidateEverybody(?array $userIds): void {
		$this->assertIds([1], true);
		$this->settle();
		$this->assertIds([1], true);
		$this->assertIds([1], false);

		if ($userIds === null) {
			$this->latestIdsCache->invalidateAll();
		} else {
			$this->latestIdsCache->invalidate($userIds);
		}
		$this->assertIds([], true);
	}

	public function testOpenTransaction(): void {
		$this->assertIds([1], true);
		$this->settle();
		$this->assertIds([1], true);

		// Written, but not committed yet
		$this->latestIdsCache->invalidate(['user1']);
		$this->assertIds([1], true);
		// Committed
		$this->assertIds([2, 1], true);
	}

	public function testParallelWriteWhileLoading(): void {
		$this->assertIds([1], true);
		$this->settle();

		$this->assertSame([1], $this->latestIdsCache->get('user1', function (): array {
			$this->latestIdsCache->invalidate(['user1']);
			return [1];
		}));
		$this->assertIds([2, 1], true);
		$this->settle();
		$this->assertIds([2, 1], true);
		$this->assertIds([2, 1], false);
	}

	public static function dataEvictedVersion(): array {
		return [
			['version/all'],
			['version/user/' . hash('xxh128', 'user1')],
		];
	}

	#[DataProvider(methodName: 'dataEvictedVersion')]
	public function testEvictedVersion(string $key): void {
		$this->assertIds([1], true);
		$this->settle();
		$this->assertIds([1], true);
		$this->assertIds([1], false);

		$this->assertTrue($this->cache->remove($key));
		$this->assertIds([2, 1], true);
		$this->settle();
		$this->assertIds([2, 1], true);
		$this->assertIds([2, 1], false);
	}
}
