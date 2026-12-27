<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Notifications;

use OCA\Notifications\Exceptions\NotificationNotFoundException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Notification\IAction;
use OCP\Notification\IManager;
use OCP\Notification\INotification;

class Handler {
	public const string FILTER_OBJECT_TYPE_ONLY = 'noone-uses-this-objectid-c72c4349-00d9-4376-95c2-b1fc90f668d9';

	/**
	 * Keeps bulk inserts below 1000 values, which is the lowest limit of the supported databases
	 */
	protected const int MAX_ROWS_PER_INSERT = 80;

	public function __construct(
		protected IDBConnection $connection,
		protected IManager $manager,
	) {
	}

	/**
	 * Add a new notification to the database
	 */
	public function add(INotification $notification): int {
		$sql = $this->connection->getQueryBuilder();
		$sql->insert('notifications');
		$this->sqlInsert($sql, $notification);
		$sql->executeStatement();

		return $sql->getLastInsertId();
	}

	/**
	 * Add the notification for each of the given users
	 *
	 * @param list<string> $userIds Without duplicates
	 * @param list<string> $returnIdsFor Users to return the notification ids for
	 * @return array<int, string> [notification_id => user]
	 */
	public function addForUsers(INotification $notification, array $userIds, array $returnIdsFor): array {
		$values = $this->getInsertValues($notification);

		$this->connection->beginTransaction();
		try {
			$sql = $this->connection->getQueryBuilder();
			$sql->insert('notifications');
			foreach (array_chunk($userIds, self::MAX_ROWS_PER_INSERT) as $chunk) {
				foreach ($chunk as $userId) {
					$sql->addValues(array_map($sql->createNamedParameter(...), ['user' => $userId] + $values));
				}
				$sql->executeStatement();
			}

			$ids = $this->getAddedIds($values, $returnIdsFor);
		} catch (\Throwable $e) {
			$this->connection->rollBack();
			throw $e;
		}
		$this->connection->commit();

		return $ids;
	}

	/**
	 * Find the rows that were just added by comparing all values, as the ids
	 * of a bulk insert are not known
	 *
	 * @param array<string, string|int> $values
	 * @param list<string> $userIds
	 * @return array<int, string> [notification_id => user]
	 */
	protected function getAddedIds(array $values, array $userIds): array {
		$ids = [];
		foreach (array_chunk($userIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$sql = $this->connection->getQueryBuilder();
			$sql->select('*')
				->from('notifications')
				->where($sql->expr()->in('user', $sql->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
				->orderBy('notification_id', 'ASC');
			foreach (['object_type', 'timestamp', 'object_id', 'app', 'subject'] as $column) {
				$sql->andWhere($sql->expr()->eq($column, $sql->createNamedParameter($values[$column])));
			}

			$result = $sql->executeQuery();
			while ($row = $result->fetch()) {
				if (array_diff_assoc($values, $row) === []) {
					$ids[$row['user']] = (int)$row['notification_id'];
				}
			}
			$result->closeCursor();
		}

		return array_map(strval(...), array_flip($ids));
	}

	/**
	 * Count the notifications matching the given Notification
	 */
	public function count(INotification $notification): int {
		$sql = $this->connection->getQueryBuilder();
		$sql->select($sql->createFunction('COUNT(*)'))
			->from('notifications');

		$this->sqlWhere($sql, $notification);

		$statement = $sql->executeQuery();
		$count = (int)$statement->fetchOne();
		$statement->closeCursor();

		return $count;
	}

	/**
	 * Delete the notifications matching the given Notification
	 *
	 * @return array A Map with all deleted notifications [user => [notifications]]
	 */
	public function delete(INotification $notification): array {
		$sql = $this->connection->getQueryBuilder();
		$sql->select('*')
			->from('notifications');

		$this->sqlWhere($sql, $notification);
		$statement = $sql->executeQuery();

		$deleted = [];
		$notifications = [];
		while ($row = $statement->fetch()) {
			if (!isset($deleted[$row['user']])) {
				$deleted[$row['user']] = [];
			}

			$deleted[$row['user']][] = [
				'id' => (int)$row['notification_id'],
				'app' => $row['app'],
			];
			$notifications[(int)$row['notification_id']] = $this->notificationFromRow($row);
		}
		$statement->closeCursor();

		if (count($notifications) === 0) {
			return [];
		}

		$this->connection->beginTransaction();
		try {
			$shouldFlush = $this->manager->defer();

			foreach ($notifications as $n) {
				$this->manager->dismissNotification($n);
			}

			$notificationIds = array_keys($notifications);
			foreach (array_chunk($notificationIds, 1000) as $chunk) {
				$this->deleteIds($chunk);
			}

			if ($shouldFlush) {
				$this->manager->flush();
			}
		} catch (\Throwable $e) {
			$this->connection->rollBack();
			throw $e;
		}
		$this->connection->commit();

		return $deleted;
	}

	/**
	 * Delete the notification of a given user
	 */
	public function deleteByUser(string $user): bool {
		$notification = $this->manager->createNotification();
		try {
			$notification->setUser($user);
		} catch (\InvalidArgumentException) {
			return false;
		}
		return !empty($this->delete($notification));
	}

	/**
	 * Delete the notification matching the given id
	 *
	 * @throws NotificationNotFoundException
	 */
	public function deleteById(int $id, string $user, ?INotification $notification = null): bool {
		if (!$notification instanceof INotification) {
			$notification = $this->getById($id, $user);
		}

		$this->manager->dismissNotification($notification);

		$sql = $this->connection->getQueryBuilder();
		$sql->delete('notifications')
			->where($sql->expr()->eq('notification_id', $sql->createNamedParameter($id)))
			->andWhere($sql->expr()->eq('user', $sql->createNamedParameter($user)));
		return (bool)$sql->executeStatement();
	}

	/**
	 * Delete the notification matching the given ids
	 *
	 * @param int[] $ids
	 */
	public function deleteIds(array $ids): void {
		$sql = $this->connection->getQueryBuilder();
		$sql->delete('notifications')
			->where($sql->expr()->in('notification_id', $sql->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
		$sql->executeStatement();
	}

	/**
	 * Delete notifications of the given object type that are older than the given timestamp
	 *
	 * Unlike delete(), this skips IManager::dismissNotification() per row: these are
	 * long-expired cleanup candidates, not notifications a user is actively dismissing,
	 * and the point is to remove potentially large backlogs cheaply.
	 */
	public function expireOlderThan(string $objectType, int $olderThan, int $maxBatches = 50, int $batchSize = IQueryBuilder::MAX_IN_PARAMETERS): void {
		$selectQuery = $this->connection->getQueryBuilder();
		$selectQuery->select('notification_id')
			->from('notifications')
			->where($selectQuery->expr()->eq('object_type', $selectQuery->createNamedParameter($objectType)))
			->andWhere($selectQuery->expr()->lt('timestamp', $selectQuery->createNamedParameter($olderThan, IQueryBuilder::PARAM_INT)))
			->setMaxResults($batchSize);

		$deleteQuery = $this->connection->getQueryBuilder();
		$deleteQuery->delete('notifications')
			->where($deleteQuery->expr()->in('notification_id', $deleteQuery->createParameter('ids')));

		for ($i = 0; $i < $maxBatches; $i++) {
			$result = $selectQuery->executeQuery();
			$ids = array_map('intval', $result->fetchAll(\PDO::FETCH_COLUMN));
			$result->closeCursor();

			if ($ids === []) {
				return;
			}

			$deleteQuery->setParameter('ids', $ids, IQueryBuilder::PARAM_INT_ARRAY);
			$deleteQuery->executeStatement();

			if (count($ids) < $batchSize) {
				return;
			}
		}
	}

	/**
	 * Get the notification matching the given id
	 *
	 * @throws NotificationNotFoundException
	 */
	public function getById(int $id, string $user): INotification {
		$sql = $this->connection->getQueryBuilder();
		$sql->select('*')
			->from('notifications')
			->where($sql->expr()->eq('notification_id', $sql->createNamedParameter($id)))
			->andWhere($sql->expr()->eq('user', $sql->createNamedParameter($user)));
		$statement = $sql->executeQuery();
		$row = $statement->fetch();
		$statement->closeCursor();

		if ($row === false) {
			throw new NotificationNotFoundException('No entry returned from database');
		}

		try {
			return $this->notificationFromRow($row);
		} catch (\InvalidArgumentException) {
			throw new NotificationNotFoundException('Could not create notification from database row');
		}
	}

	/**
	 * Confirm that the notification ids still exist for the user
	 *
	 * @param list<int> $ids
	 * @return list<int>
	 */
	public function confirmIdsForUser(string $user, array $ids): array {
		$query = $this->connection->getQueryBuilder();
		$query->select('notification_id')
			->from('notifications')
			->where($query->expr()->in('notification_id', $query->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($query->expr()->eq('user', $query->createNamedParameter($user)));
		$result = $query->executeQuery();

		$existing = [];
		while ($row = $result->fetch()) {
			$existing[] = (int)$row['notification_id'];
		}
		$result->closeCursor();

		return $existing;
	}

	/**
	 * Get the notifications after (and excluding) the given id
	 *
	 * @return array<int, INotification> [notification_id => INotification]
	 */
	public function getAfterId(int $startAfterId, string $userId, int $limit = 25): array {
		$sql = $this->connection->getQueryBuilder();
		$sql->select('*')
			->from('notifications')
			->where($sql->expr()->gt('notification_id', $sql->createNamedParameter($startAfterId)))
			->andWhere($sql->expr()->eq('user', $sql->createNamedParameter($userId)))
			->orderBy('notification_id', 'DESC')
			->setMaxResults($limit);
		$statement = $sql->executeQuery();

		$notifications = [];
		while ($row = $statement->fetch()) {
			try {
				$notifications[(int)$row['notification_id']] = $this->notificationFromRow($row);
			} catch (\InvalidArgumentException) {
				continue;
			}
		}
		$statement->closeCursor();

		return $notifications;
	}

	/**
	 * Return the notifications matching the given Notification
	 *
	 * @return array [notification_id => INotification]
	 */
	public function get(INotification $notification, int $limit = 25): array {
		$sql = $this->connection->getQueryBuilder();
		$sql->select('*')
			->from('notifications')
			->orderBy('notification_id', 'DESC')
			->setMaxResults($limit);

		$this->sqlWhere($sql, $notification);
		$statement = $sql->executeQuery();

		$notifications = [];
		while ($row = $statement->fetch()) {
			try {
				$notifications[(int)$row['notification_id']] = $this->notificationFromRow($row);
			} catch (\InvalidArgumentException) {
				continue;
			}
		}
		$statement->closeCursor();

		return $notifications;
	}

	/**
	 * Add where statements to a query builder matching the given notification
	 */
	protected function sqlWhere(IQueryBuilder $sql, INotification $notification) {
		if ($notification->getApp() !== '') {
			$sql->andWhere($sql->expr()->eq('app', $sql->createNamedParameter($notification->getApp())));
		}

		if ($notification->getUser() !== '') {
			$sql->andWhere($sql->expr()->eq('user', $sql->createNamedParameter($notification->getUser())));
		}

		$timestamp = $notification->getDateTime()->getTimestamp();
		if ($timestamp !== 0) {
			$sql->andWhere($sql->expr()->eq('timestamp', $sql->createNamedParameter($timestamp)));
		}

		if ($notification->getObjectType() !== '') {
			$sql->andWhere($sql->expr()->eq('object_type', $sql->createNamedParameter($notification->getObjectType())));
		}

		if ($notification->getObjectId() !== '' && $notification->getObjectId() !== self::FILTER_OBJECT_TYPE_ONLY) {
			$sql->andWhere($sql->expr()->eq('object_id', $sql->createNamedParameter($notification->getObjectId())));
		}

		if ($notification->getSubject() !== '') {
			$sql->andWhere($sql->expr()->eq('subject', $sql->createNamedParameter($notification->getSubject())));
		}

		if ($notification->getMessage() !== '') {
			$sql->andWhere($sql->expr()->eq('message', $sql->createNamedParameter($notification->getMessage())));
		}
	}

	/**
	 * Turn a notification into an input statement
	 */
	protected function sqlInsert(IQueryBuilder $sql, INotification $notification) {
		$sql->setValue('user', $sql->createNamedParameter($notification->getUser()));
		foreach ($this->getInsertValues($notification) as $column => $value) {
			$sql->setValue($column, $sql->createNamedParameter($value));
		}
	}

	/**
	 * Get the values of all columns that do not depend on the user
	 *
	 * @return array<string, string|int>
	 */
	protected function getInsertValues(INotification $notification): array {
		$actions = [];
		foreach ($notification->getActions() as $action) {
			/** @var IAction $action */
			$actions[] = [
				'label' => $action->getLabel(),
				'link' => $action->getLink(),
				'type' => $action->getRequestType(),
				'primary' => $action->isPrimary(),
			];
		}

		return [
			'app' => $notification->getApp(),
			'timestamp' => $notification->getDateTime()->getTimestamp(),
			'object_type' => $notification->getObjectType(),
			'object_id' => $notification->getObjectId(),
			'subject' => $notification->getSubject(),
			'subject_parameters' => (string)json_encode($notification->getSubjectParameters()),
			'message' => $notification->getMessage(),
			'message_parameters' => (string)json_encode($notification->getMessageParameters()),
			'link' => $notification->getLink(),
			'icon' => $notification->getIcon(),
			'actions' => (string)json_encode($actions),
		];
	}

	/**
	 * Turn a database row into a INotification
	 * @throws \InvalidArgumentException
	 */
	protected function notificationFromRow(array $row): INotification {
		$dateTime = new \DateTime();
		$dateTime->setTimestamp((int)$row['timestamp']);

		$notification = $this->manager->createNotification();
		$notification->setApp($row['app'])
			->setUser($row['user'])
			->setDateTime($dateTime)
			->setObject($row['object_type'], $row['object_id'])
			->setSubject($row['subject'], (array)json_decode((string)$row['subject_parameters'], true));

		if ($row['message'] !== '' && $row['message'] !== null) {
			$notification->setMessage($row['message'], (array)json_decode((string)$row['message_parameters'], true));
		}
		if ($row['link'] !== '' && $row['link'] !== null) {
			$notification->setLink($row['link']);
		}
		if ($row['icon'] !== '' && $row['icon'] !== null) {
			$notification->setIcon($row['icon']);
		}

		$actions = (array)json_decode((string)$row['actions'], true);
		foreach ($actions as $actionData) {
			$action = $notification->createAction();
			$action->setLabel($actionData['label'])
				->setLink($actionData['link'], $actionData['type']);
			if (isset($actionData['primary'])) {
				$action->setPrimary($actionData['primary']);
			}
			$notification->addAction($action);
		}

		return $notification;
	}
}
