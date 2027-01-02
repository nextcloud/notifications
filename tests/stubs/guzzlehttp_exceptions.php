<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Shipped with the server (3rdparty/guzzlehttp/guzzle). Only what this app uses.

namespace GuzzleHttp\Exception {
	use Psr\Http\Message\ResponseInterface;

	class BadResponseException extends \RuntimeException {
		public function getResponse(): ResponseInterface {
		}
	}

	class ClientException extends BadResponseException {
	}

	class ServerException extends BadResponseException {
	}
}
