<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Service;

use OCA\Notifications\ResponseDefinitions;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Lockdown\ILockdownManager;
use Psr\Log\LoggerInterface;

/**
 * Remembers prepared notifications whose notifier allowed it with INotification::setParsedMaxAge()
 *
 * @psalm-import-type NotificationsNotification from ResponseDefinitions
 */
class PreparedNotificationCache {
	private readonly ICache $cache;

	public function __construct(
		ICacheFactory $cacheFactory,
		private readonly IURLGenerator $urlGenerator,
		private readonly ILockdownManager $lockdownManager,
		private readonly ITimeFactory $timeFactory,
		private readonly IRequest $request,
		private readonly LoggerInterface $logger,
	) {
		$this->cache = $cacheFactory->createDistributed('notifications_prepared');
	}

	/**
	 * @return array<int, array{expires: int, timestamp: int, data: NotificationsNotification}> [notification_id => entry]
	 */
	public function get(string $userId, string $language, string $apiVersion): array {
		$variant = $this->getVariant($userId, $language, $apiVersion);
		$stored = $this->cache->get($this->getKey($userId, $variant));
		if (!\is_array($stored) || $stored['variant'] !== $variant) {
			return [];
		}

		$now = $this->timeFactory->getTime();
		return array_filter($stored['entries'], static fn (array $entry): bool => $entry['expires'] > $now);
	}

	/**
	 * A failed write is only logged, without the notifications
	 *
	 * @param array<int, array{expires: int, timestamp: int, data: NotificationsNotification}> $entries
	 */
	public function set(string $userId, string $language, string $apiVersion, array $entries): void {
		$variant = $this->getVariant($userId, $language, $apiVersion);
		try {
			$this->cache->set(
				$this->getKey($userId, $variant),
				['variant' => $variant, 'entries' => $entries],
				max(0, ...array_column($entries, 'expires')) - $this->timeFactory->getTime(),
			);
		} catch (\Exception $e) {
			$this->logger->warning('Could not store the prepared notifications: ' . $e->getMessage());
		}
	}

	/**
	 * Clients can request any number of variants, so they share 16 keys per user
	 */
	private function getKey(string $userId, string $variant): string {
		return hash('xxh128', $userId) . '/' . $variant[0];
	}

	/**
	 * Identifies the values which the prepared texts and links depend on
	 *
	 * An app that is not translated to the language of the user falls back to the Accept-Language header.
	 */
	private function getVariant(string $userId, string $language, string $apiVersion): string {
		return hash('xxh128', json_encode([
			$userId,
			$language,
			$apiVersion,
			// Overrides the language of the texts
			$this->request->getParam('forceLanguage'),
			$this->request->getHeader('Accept-Language'),
			// Links are absolute
			$this->urlGenerator->getAbsoluteURL('/'),
			// Notifiers can not find files without file access
			$this->lockdownManager->canAccessFilesystem(),
		], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
	}
}
