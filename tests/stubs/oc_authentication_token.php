<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Authentication\Token {
	use OCP\Authentication\Exceptions\InvalidTokenException;
	use OCP\Authentication\Token\IToken;

	interface IProvider {
		/**
		 * @throws InvalidTokenException
		 */
		public function getToken(string $tokenId): IToken;

		/**
		 * @throws InvalidTokenException
		 */
		public function getTokenById(int $tokenId): IToken;
	}
}
