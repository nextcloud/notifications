<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Command;

use OCA\Notifications\App;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Notification\InvalidValueException;
use OCP\RichObjectStrings\InvalidObjectExeption;
use OCP\RichObjectStrings\IValidator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Generate extends Command {
	public function __construct(
		protected ITimeFactory $timeFactory,
		protected IUserManager $userManager,
		protected IManager $notificationManager,
		protected IValidator $richValidator,
		protected App $notificationApp,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('notification:generate')
			->setDescription('Generate a notification for the given user')
			->addArgument(
				'user-id',
				InputArgument::REQUIRED,
				'User ID of the user to notify'
			)
			->addArgument(
				'short-message',
				InputArgument::REQUIRED,
				'Short message to be sent to the user (max. 255 bytes)'
			)
			->addOption(
				'short-parameters',
				null,
				InputOption::VALUE_REQUIRED,
				'JSON object mapping short-message placeholders to Rich objects',
			)
			->addOption(
				'long-message',
				'l',
				InputOption::VALUE_REQUIRED,
				'Long message to be sent to the user (max. 4000 bytes)',
				''
			)
			->addOption(
				'long-parameters',
				null,
				InputOption::VALUE_REQUIRED,
				'JSON object mapping long-message placeholders to Rich objects',
			)
			->addOption(
				'object-type',
				null,
				InputOption::VALUE_REQUIRED,
				'Object type (max. 64 bytes); use with --object-id to replace matching notifications for this user',
			)
			->addOption(
				'object-id',
				null,
				InputOption::VALUE_REQUIRED,
				'Object ID (max. 64 bytes); use with --object-type to replace matching notifications for this user',
			)
			->addOption(
				'dummy',
				'd',
				InputOption::VALUE_NONE,
				'Create a test notification for client debugging. Use short-message to specify the number of actions (0–3).'
			)
			->addOption(
				'output-id-only',
				null,
				InputOption::VALUE_NONE,
				'When specified only the notification ID that was generated will be printed in case of success'
			)
			->setHelp(<<<'HELP'
Send a simple notification:

  %command.full_name% alice 'Maintenance starts at 22:00' \
    --long-message='File access may be interrupted for 15 minutes.'

To use Rich objects, provide a JSON object mapping placeholders to objects:

  %command.full_name% alice 'Hello {user}' \
    --short-parameters='{"user":{"type":"user","id":"alice","name":"Alice"}}'

--long-parameters requires a non-empty --long-message.

Supply both --object-type and --object-id to replace previous notifications
for the same user with the same type and ID.

For object types and their fields, see:
https://github.com/nextcloud/server/blob/master/lib/public/RichObjectStrings/Definitions.php
HELP)
		;
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$errorOutput = $output instanceof ConsoleOutputInterface
			? $output->getErrorOutput()
			: $output;

		$userId = (string)$input->getArgument('user-id');
		$subject = (string)$input->getArgument('short-message');
		$subjectParametersString = (string)$input->getOption('short-parameters');
		$message = (string)$input->getOption('long-message');
		$messageParametersString = (string)$input->getOption('long-parameters');
		$dummy = $input->getOption('dummy');
		$idOnly = $input->getOption('output-id-only');
		$objectType = $input->getOption('object-type');
		$objectId = $input->getOption('object-id');

		if (($objectType === null) !== ($objectId === null)) {
			$errorOutput->writeln('--object-type and --object-id must be supplied together');
			return 1;
		}

		$user = $this->userManager->get($userId);
		if (!$user instanceof IUser) {
			$errorOutput->writeln('Unknown user');
			return 1;
		}

		if (!$dummy) {
			if ($message === '' && $messageParametersString !== '') {
				$errorOutput->writeln('--long-parameters requires a non-empty --long-message');
				return 1;
			}

			if ($subject === '' || strlen($subject) > 255) {
				$errorOutput->writeln('short-message must be non-empty and at most 255 bytes');
				return 1;
			}

			if ($message !== '' && strlen($message) > 4000) {
				$errorOutput->writeln('long-message must be at most 4000 bytes');
				return 1;
			}

			if ($subjectParametersString !== '') {
				$subjectParameters = json_decode($subjectParametersString, true);
				if (!is_array($subjectParameters)) {
					$errorOutput->writeln('--short-parameters must be a JSON object mapping placeholders to Rich objects');
					return 1;
				}
				try {
					$this->validateRichParameters($subject, $subjectParameters);
				} catch (InvalidObjectExeption $e) {
					$errorOutput->writeln('Invalid --short-parameters: ' . json_encode($e->getMessage(), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
					return 1;
				}
				$storeSubjectParameters = ['subject' => $subject, 'parameters' => $subjectParameters];
			} else {
				$storeSubjectParameters = [$subject];
			}

			if ($message !== '' && $messageParametersString !== '') {
				$messageParameters = json_decode($messageParametersString, true);
				if (!is_array($messageParameters)) {
					$errorOutput->writeln('--long-parameters must be a JSON object mapping placeholders to Rich objects');
					return 1;
				}
				try {
					$this->validateRichParameters($message, $messageParameters);
				} catch (InvalidObjectExeption $e) {
					$errorOutput->writeln('Invalid --long-parameters: ' . json_encode($e->getMessage(), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
					return 1;
				}
				$storeMessageParameters = ['message' => $message, 'parameters' => $messageParameters];
			} else {
				$storeMessageParameters = [$message];
			}

			$subjectTitle = 'cli';
		} else {
			$storeSubjectParameters = [(int)$subject];
			$storeMessageParameters = [];
			$subjectTitle = 'dummy';
		}

		$notification = $this->notificationManager->createNotification();
		$datetime = $this->timeFactory->getDateTime();

		$isCustomObject = $objectId !== null && $objectType !== null;
		if (!$isCustomObject) {
			$objectId = dechex($datetime->getTimestamp());
			$objectType = 'admin_notifications';
		}

		$replacementAttempted = false;
		try {
			$notification->setApp('admin_notifications')
				->setUser($user->getUID())
				->setObject($objectType, $objectId);

			if ($isCustomObject) {
				$replacementAttempted = true;
				$this->notificationManager->markProcessed($notification);
				if (!$idOnly) {
					$output->writeln('<comment>Marked any previous matching notifications as processed.</comment>');
				}
			}

			$notification->setDateTime($datetime)
				->setSubject($subjectTitle, $storeSubjectParameters);

			if ($message !== '') {
				$notification->setMessage('cli', $storeMessageParameters);
			}

			$this->notificationManager->notify($notification);
		} catch (\InvalidArgumentException $e) {
			$field = $e instanceof InvalidValueException ? $e->getFieldIdentifier() : null;
			$errorOutput->writeln(match ($field) {
				'objectType' => '--object-type must be non-empty and at most 64 bytes',
				'objectId' => '--object-id must be non-empty and at most 64 bytes',
				default => 'Error while sending the notification: invalid notification data',
			});
			if ($replacementAttempted) {
				$errorOutput->writeln('Previous matching notifications may already have been marked as processed');
			}
			return 1;
		}

		$notificationId = $this->notificationApp->getLastInsertedId();
		if ($notificationId === null) {
			$errorOutput->writeln('No notification ID was recorded');
			if ($replacementAttempted) {
				$errorOutput->writeln('Previous matching notifications may already have been marked as processed');
			}
			return 1;
		}

		if ($idOnly) {
			$output->writeln((string)$notificationId);
		} else {
			$output->writeln('<info>Notification with ID ' . $notificationId . '</info>');
		}
		return 0;
	}

	private function validateRichParameters(string $message, array $parameters): void {
		foreach ($parameters as $parameter) {
			if (is_array($parameter) && array_key_exists('type', $parameter) && !is_string($parameter['type'])) {
				throw new InvalidObjectExeption('A Rich object type must be a string');
			}
		}

		$this->richValidator->validate($message, $parameters);
	}
}
