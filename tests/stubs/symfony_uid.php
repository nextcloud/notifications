<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Shipped with the server (3rdparty/symfony/uid). Only what this app uses.

namespace Symfony\Component\Uid {
	class Uuid {
		public static function v4(): UuidV4 {
		}

		public function toRfc4122(): string {
		}
	}

	class UuidV4 extends Uuid {
	}
}
