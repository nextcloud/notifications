<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Remembers the ids of the latest notifications of each user
 *
 * Every write removes the version of the user and the next read creates a new
 * one. Ids are only valid together with the version that was read before they
 * were loaded from the database, so neither a parallel write nor an evicted
 * version can make old ids valid again.
 */
class LatestIdsCache {
	/**
	 * Ids are not stored while the version is younger than this many seconds,
	 * because the transaction of the write might still be open or a database
	 * replica might not have received it yet
	 */
	public const int SETTLE_TIME = 60;
	public const int IDS_TTL = 300;
	/**
	 * With more users the version of all users is removed instead, which makes
	 * the ids of everybody invalid
	 */
	public const int MAX_SINGLE_USERS = 1000;

	private const string ALL_USERS = 'all';

	private readonly ?ICache $cache;

	public function __construct(
		ICacheFactory $cacheFactory,
		IConfig $config,
		private readonly ITimeFactory $timeFactory,
		private readonly LoggerInterface $logger,
	) {
		// Without a dedicated distributed cache the local cache is used, which
		// does not see the changes of other processes like background jobs
		$cacheClass = ltrim($config->getSystemValueString('memcache.distributed'), '\\');
		$this->cache = \in_array($cacheClass, ['', 'OC\Memcache\APCu'], true) ? null : $cacheFactory->createDistributed('notifications_ids');
	}

	/**
	 * @param \Closure(): list<int> $loadIds
	 * @return list<int>
	 */
	public function get(string $userId, \Closure $loadIds): array {
		if ($this->cache === null) {
			return $loadIds();
		}

		$versions = [
			$this->getVersion(self::ALL_USERS),
			$this->getVersion($this->getUserKey($userId)),
		];

		$idsKey = 'ids/' . $this->getUserKey($userId);
		$cached = $this->cache->get($idsKey);
		if (\is_array($cached) && $cached['versions'] === $versions) {
			return $cached['ids'];
		}

		$ids = $loadIds();
		if (max(array_column($versions, 'time')) + self::SETTLE_TIME < $this->timeFactory->getTime()) {
			$this->store($idsKey, ['versions' => $versions, 'ids' => $ids], self::IDS_TTL);
		}

		return $ids;
	}

	/**
	 * Must be called after each change of the notifications of the users
	 *
	 * @param list<string> $userIds
	 */
	public function invalidate(array $userIds): void {
		if (\count($userIds) > self::MAX_SINGLE_USERS
			|| !$this->removeVersions(array_map($this->getUserKey(...), $userIds))) {
			$this->invalidateAll();
		}
	}

	public function invalidateAll(): void {
		$this->removeVersions([self::ALL_USERS]);
	}

	/**
	 * Stops at the first failure, which is only logged. The ids can then stay
	 * valid until they expire
	 *
	 * @param list<string> $keys
	 * @return bool Whether all versions were removed
	 */
	private function removeVersions(array $keys): bool {
		try {
			foreach ($keys as $key) {
				if ($this->cache?->remove('version/' . $key) === false && $this->cache->get('version/' . $key) !== null) {
					throw new \RuntimeException('The version is still in the cache');
				}
			}
			return true;
		} catch (\Exception $e) {
			$this->logger->warning('Could not invalidate the latest notification ids', ['exception' => $e]);
			return false;
		}
	}

	/**
	 * Failures are only logged, the ids are then loaded again with the next request
	 */
	private function store(string $key, array $value, int $ttl = 0): void {
		try {
			$this->cache?->set($key, $value, $ttl);
		} catch (\Exception $e) {
			$this->logger->warning('Could not remember the latest notification ids', ['exception' => $e]);
		}
	}

	/**
	 * @return array{id: string, time: int}
	 */
	private function getVersion(string $key): array {
		$version = $this->cache?->get('version/' . $key);
		return \is_array($version) ? $version : $this->createVersion($key);
	}

	/**
	 * @return array{id: string, time: int}
	 */
	private function createVersion(string $key): array {
		$version = ['id' => bin2hex(random_bytes(8)), 'time' => $this->timeFactory->getTime()];
		$this->store('version/' . $key, $version);
		return $version;
	}

	private function getUserKey(string $userId): string {
		return 'user/' . hash('xxh128', $userId);
	}
}
