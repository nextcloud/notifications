<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Tests\Unit\Service;

use OC\Memcache\ArrayCache;
use OCA\Notifications\Service\PreparedNotificationCache;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Lockdown\ILockdownManager;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class PreparedNotificationCacheTest extends TestCase {
	protected int $time = 1000;
	protected string $baseUrl = 'https://cloud.example.tld/';
	protected bool $fileAccess = true;
	protected ?string $forcedLanguage = null;
	protected string $acceptedLanguages = '';
	protected PreparedNotificationCache $cache;

	protected function setUp(): void {
		parent::setUp();

		$this->cache = $this->getCache(new ArrayCache(), $this->createStub(LoggerInterface::class));
	}

	protected function getCache(ICache $storage, LoggerInterface $logger): PreparedNotificationCache {
		$cacheFactory = $this->createStub(ICacheFactory::class);
		$cacheFactory->method('createDistributed')
			->willReturn($storage);
		$urlGenerator = $this->createStub(IURLGenerator::class);
		$urlGenerator->method('getAbsoluteURL')
			->willReturnCallback(fn (): string => $this->baseUrl);
		$lockdownManager = $this->createStub(ILockdownManager::class);
		$lockdownManager->method('canAccessFilesystem')
			->willReturnCallback(fn (): bool => $this->fileAccess);
		$timeFactory = $this->createStub(ITimeFactory::class);
		$timeFactory->method('getTime')
			->willReturnCallback(fn (): int => $this->time);
		$request = $this->createStub(IRequest::class);
		$request->method('getParam')
			->willReturnCallback(fn (): ?string => $this->forcedLanguage);
		$request->method('getHeader')
			->willReturnCallback(fn (string $name): string => $name === 'Accept-Language' ? $this->acceptedLanguages : '');

		return new PreparedNotificationCache($cacheFactory, $urlGenerator, $lockdownManager, $timeFactory, $request, $logger);
	}

	public function testExpires(): void {
		$first = ['expires' => 1100, 'data' => ['notification_id' => 1]];
		$second = ['expires' => 1200, 'data' => ['notification_id' => 2]];

		$this->assertSame([], $this->cache->get('user', 'en', 'v2'));
		$this->cache->set('user', 'en', 'v2', [2 => $second, 1 => $first]);
		$this->assertSame([2 => $second, 1 => $first], $this->cache->get('user', 'en', 'v2'));

		$this->time = 1100;
		$this->assertSame([2 => $second], $this->cache->get('user', 'en', 'v2'));
		$this->time = 1200;
		$this->assertSame([], $this->cache->get('user', 'en', 'v2'));
	}

	public function testSeparateEntries(): void {
		$entries = [1 => ['expires' => 1100, 'data' => ['notification_id' => 1]]];
		$this->cache->set('user', 'en', 'v2', $entries);

		$this->assertSame([], $this->cache->get('user2', 'en', 'v2'));
		$this->assertSame([], $this->cache->get('user', 'de', 'v2'));
		$this->assertSame([], $this->cache->get('user', 'en', 'v1'));

		$this->baseUrl = 'https://other.example.tld/';
		$this->assertSame([], $this->cache->get('user', 'en', 'v2'));
		$this->baseUrl = 'https://cloud.example.tld/';

		$this->fileAccess = false;
		$this->assertSame([], $this->cache->get('user', 'en', 'v2'));
		$this->fileAccess = true;

		$this->forcedLanguage = 'de';
		$this->assertSame([], $this->cache->get('user', 'en', 'v2'));
		$this->forcedLanguage = "\xFF";
		$this->assertSame([], $this->cache->get('user', 'en', 'v2'));
		$this->forcedLanguage = null;

		$this->acceptedLanguages = 'de';
		$this->assertSame([], $this->cache->get('user', 'en', 'v2'));
		$this->acceptedLanguages = '';

		$this->assertSame($entries, $this->cache->get('user', 'en', 'v2'));
	}

	public function testFailedWrite(): void {
		$storage = $this->createStub(ICache::class);
		$storage->method('set')
			->willThrowException(new \RuntimeException('OOM command not allowed'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('warning')
			->with('Could not store the prepared notifications: OOM command not allowed', []);

		$this->getCache($storage, $logger)
			->set('user', 'en', 'v2', [1 => ['expires' => 1100, 'data' => ['notification_id' => 1]]]);
	}

	public function testLimitedNumberOfKeys(): void {
		$entries = [1 => ['expires' => 1100, 'data' => ['notification_id' => 1]]];
		$languages = array_map(static fn (int $i): string => 'x' . $i, range(1, 100));
		foreach ($languages as $language) {
			$this->cache->set('user', $language, 'v2', $entries);
		}

		$this->assertSame($entries, $this->cache->get('user', 'x100', 'v2'));
		$stored = array_filter($languages, fn (string $language): bool => $this->cache->get('user', $language, 'v2') !== []);
		$this->assertLessThanOrEqual(16, count($stored));
	}
}
