<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Tests\Unit\AuditLog;

use OCA\Notifications\AuditLog\Operation;
use Test\TestCase;

class OperationTest extends TestCase {
	public function testOperationIdsMatchServerFormat(): void {
		foreach (Operation::cases() as $operation) {
			$this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
		}
	}

	public function testEventCarriesMessageParametersAndOperation(): void {
		$event = Operation::AdminSettingsUpdated->event('Default web push was set to %s', ['webpushEnabled' => 'yes']);

		$this->assertSame('Default web push was set to %s', $event->getLogMessage());
		$this->assertSame(['webpushEnabled' => 'yes'], $event->getParameters());
		$this->assertSame('notifications.admin_settings.updated', $event->getOperation());
	}

	public function testNullParameterBecomesEmptyString(): void {
		$event = Operation::AdminSettingsUpdated->event('Default web push was set to %s', ['webpushEnabled' => null]);

		$this->assertSame(['webpushEnabled' => ''], $event->getParameters());
	}
}
