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
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class TestPush extends Command {
	public function __construct(
		protected ITimeFactory $timeFactory,
		protected IUserManager $userManager,
		protected IManager $notificationManager,
		protected App $app,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('notification:test-push')
			->setDescription('Test Web Push and mobile push for the given user')
			->setHelp(
				'If neither --talk nor --files is specified, both the Nextcloud Talk and general push tests run. '
				. 'These options select the category, not the delivery method. '
				. 'Each test can use Web Push and mobile push, depending on the user\'s eligible registrations. '
				. 'For mobile push only, the Talk test falls back to other mobile devices if no devices are registered for Talk. '
				. 'Exit code 0 does not confirm delivery.'
			)
			->addArgument(
				'user-id',
				InputArgument::REQUIRED,
				'User ID of the user to notify'
			)
			->addOption(
				'talk',
				null,
				InputOption::VALUE_NONE,
				'Test push notifications for Nextcloud Talk (chat and calls)'
			)
			->addOption(
				'files',
				null,
				InputOption::VALUE_NONE,
				'Test general push notifications (for example, in the main Nextcloud mobile app)'
			)
		;
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$errorOutput = $output instanceof ConsoleOutputInterface
			? $output->getErrorOutput()
			: $output;

		if (!$this->notificationManager->isFairUseOfFreePushService()) {
			$errorOutput->writeln('<error>Push test skipped: this instance is not eligible to use Nextcloud\'s free mobile push proxy.</error>');
			$errorOutput->writeln('<error>This command did not test Web Push either.</error>');
			$errorOutput->writeln('<error>For access to the mobile push proxy, see the Fair Use Policy:</error>');
			$errorOutput->writeln('<error>https://nextcloud.com/fairusepolicy/</error>');
			return 1;
		}

		$userId = $input->getArgument('user-id');
		$user = $this->userManager->get($userId);
		if (!$user instanceof IUser) {
			$errorOutput->writeln('<error>User not found. Check the user ID and try again.</error>');
			return 1;
		}

		if ($input->getOption('talk')) {
			$failed = $this->sendNotification($output, $errorOutput, $user, 'talk');
		} else {
			$failed = false;
		}
		if ($input->getOption('files')) {
			$failed = $this->sendNotification($output, $errorOutput, $user, 'files') || $failed;
		}
		if (!$input->getOption('talk') && !$input->getOption('files')) {
			$failed = $this->sendNotification($output, $errorOutput, $user, 'talk') || $failed;
			$failed = $this->sendNotification($output, $errorOutput, $user, 'files') || $failed;
		}

		if (!$failed) {
			$output->writeln('');
			$output->writeln('Check for a push alert on the intended device or browser.');
			$output->writeln('Seeing the notification in Nextcloud does not confirm push delivery.');
		}

		return $failed ? 1 : 0;
	}

	protected function sendNotification(OutputInterface $output, OutputInterface $errorOutput, IUser $user, string $clients): bool {
		$app = $clients === 'talk' ? 'admin_notification_talk' : 'admin_notifications';
		$notification = $this->notificationManager->createNotification();
		$datetime = $this->timeFactory->getDateTime();

		$output->writeln('');
		if ($clients === 'talk') {
			$output->writeln('Testing Nextcloud Talk push notifications:');
		} else {
			$output->writeln('Testing general Nextcloud push notifications:');
		}

		try {
			$notification->setApp($app)
				->setUser($user->getUID())
				->setDateTime($datetime)
				->setObject('admin_notifications', dechex($datetime->getTimestamp()))
				->setSubject('cli', ['Testing push notifications']);

			$this->app->setOutput($output, false);
			$this->notificationManager->notify($notification);
		} catch (\InvalidArgumentException) {
			$errorOutput->writeln('<error>Could not prepare or send the test notification: invalid notification data.</error>');
			return true;
		}
		return false;
	}
}
