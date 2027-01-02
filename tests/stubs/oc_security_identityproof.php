<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Security\IdentityProof {
	use OCP\IUser;

	class Key {
		public function getPrivate(): string {
		}

		public function getPublic(): string {
		}
	}

	class Manager {
		public function getKey(IUser $user): Key {
		}
	}
}
