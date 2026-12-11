<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\AuditLog;

use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * Operation identifiers of the admin audit log entries emitted by this app.
 */
enum Operation: string {
	case AdminNotificationSent = 'notifications.admin_notification.sent';
	case AdminSettingsUpdated = 'notifications.admin_settings.updated';

	/**
	 * Builds the audit event. Null parameters are logged as empty strings, as admin_audit drops entries with null parameters.
	 *
	 * @param array<string, string|int|null> $parameters named scalar parameters
	 */
	public function event(string $message, array $parameters = []): CriticalActionPerformedEvent {
		$parameters = array_map(static fn (string|int|null $value): string|int => $value ?? '', $parameters);
		return new CriticalActionPerformedEvent($message, $parameters, false, $this->value);
	}
}
