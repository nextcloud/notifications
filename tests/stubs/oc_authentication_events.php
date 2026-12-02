<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Authentication\Events {
	use OCP\Authentication\Token\IToken;
	use OCP\EventDispatcher\Event;

	abstract class ARemoteWipeEvent extends Event {
		public function __construct(IToken $token) {
		}

		public function getToken(): IToken {
		}
	}

	class RemoteWipeMarked extends ARemoteWipeEvent {
	}
}
