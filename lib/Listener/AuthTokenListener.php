<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Listener;

use OC\Authentication\Events\RemoteWipeMarked;
use OCA\Notifications\Push;
use OCP\Authentication\Events\TokenInvalidatedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * @template-implements IEventListener<Event|RemoteWipeMarked|TokenInvalidatedEvent>
 */
class AuthTokenListener implements IEventListener {
	public function __construct(
		private readonly Push $push,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof RemoteWipeMarked && !$event instanceof TokenInvalidatedEvent) {
			// Unrelated
			return;
		}

		$tokenId = $event->getToken()->getId();
		$this->push->deleteProxyPushToken($tokenId);
		$this->push->deleteWebPushToken($tokenId);
		$this->push->deleteWebPushToken(-$tokenId);
	}
}
