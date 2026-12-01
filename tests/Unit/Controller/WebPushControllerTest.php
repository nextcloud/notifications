<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Notifications\Tests\Unit\Controller;

use OC\Authentication\Exceptions\InvalidTokenException;
use OC\Authentication\Token\IProvider;
use OC\Authentication\Token\IToken;
use OC\Security\IdentityProof\Manager;
use OCA\Notifications\Controller\WebPushController;
use OCA\Notifications\WebPush\ActivationSubStatus;
use OCA\Notifications\WebPush\NewSubStatus;
use OCA\Notifications\WebPushClient;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Http\Client\IClientService;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\IRemoteHostValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class WebPushControllerTest extends TestCase {
	protected IRequest&MockObject $request;
	protected IAppConfig&MockObject $appConfig;
	protected IDBConnection&MockObject $db;
	protected ISession&MockObject $session;
	protected IUserSession&MockObject $userSession;
	protected IProvider&MockObject $tokenProvider;
	protected IRemoteHostValidator&MockObject $hostValidator;
	protected IClientService&MockObject $clientService;
	protected Manager&MockObject $identityProof;
	protected LoggerInterface&MockObject $logger;
	protected IUser&MockObject $user;
	protected WebPushController $controller;

	// They are testing values, do not use in production
	protected static string $uaPublicKey = 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4';
	protected static string $auth = 'BTBZMqHH6r4Tts7J_aSIgg';

	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->session = $this->createMock(ISession::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->tokenProvider = $this->createMock(IProvider::class);
		$this->identityProof = $this->createMock(Manager::class);
		$this->hostValidator = $this->createMock(IRemoteHostValidator::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->appConfig->method('getAppValueBool')
			->willReturnMap([
				['webpush_enabled', false, false, true],
				['webpush_browsers_enabled', false, false, true],
			]);
	}

	/**
	 * Positive ids are app password tokens, negative ids browser session tokens
	 */
	protected function mockTokenId(int $tokenId, bool $tokenIsValid): void {
		if ($tokenId === 0) {
			$this->session->expects($this->never())
				->method('get');
			return;
		}

		$this->session->method('get')
			->willReturnMap([
				['app_password', $tokenId > 0 ? '12345-67890' : null],
				['token-id', $tokenId > 0 ? $tokenId : null],
			]);
		$this->session->method('getId')
			->willReturn('session-id');

		$mocker = $this->tokenProvider->expects($this->once())
			->method($tokenId > 0 ? 'getTokenById' : 'getToken')
			->with($tokenId > 0 ? $tokenId : 'session-id');
		if ($tokenIsValid) {
			$token = $this->createMock(IToken::class);
			$token->method('getId')
				->willReturn(abs($tokenId));
			$mocker->willReturn($token);
		} else {
			$mocker->willThrowException(new InvalidTokenException());
		}
	}

	protected function getController(array $methods = []): WebPushController|MockObject {
		if (empty($methods)) {
			return new WebPushController(
				'notifications',
				$this->request,
				$this->appConfig,
				$this->db,
				$this->session,
				$this->userSession,
				$this->tokenProvider,
				$this->identityProof,
				$this->hostValidator,
				$this->clientService,
				$this->logger,
			);
		}

		return $this->getMockBuilder(WebPushController::class)
			->setConstructorArgs([
				'notifications',
				$this->request,
				$this->appConfig,
				$this->db,
				$this->session,
				$this->userSession,
				$this->tokenProvider,
				$this->identityProof,
				$this->hostValidator,
				$this->clientService,
				$this->logger,
			])
			->onlyMethods($methods)
			->getMock();
	}

	public static function dataRegisterWP(): array {
		return [
			'not authenticated' => [
				'https://localhost/',
				'',
				'',
				'all',
				false,
				0,
				false,
				0,
				[],
				Http::STATUS_UNAUTHORIZED
			],
			'too short uaPubKey' => [
				'https://localhost/',
				'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV',
				self::$auth,
				'all',
				true,
				0,
				false,
				0,
				['message' => 'INVALID_P256DH'],
				Http::STATUS_BAD_REQUEST,
			],
			'too long uaPubKey' => [
				'https://localhost/',
				'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4bb',
				self::$auth,
				'all',
				true,
				0,
				false,
				0,
				['message' => 'INVALID_P256DH'],
				Http::STATUS_BAD_REQUEST,
			],
			'invalid char in uaPubKey' => [
				'https://localhost/',
				'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV- JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw',
				self::$auth,
				'all',
				true,
				0,
				false,
				0,
				['message' => 'INVALID_P256DH'],
				Http::STATUS_BAD_REQUEST,
			],
			'too short auth' => [
				'https://localhost/',
				self::$uaPublicKey,
				'BTBZMqHH6r4Tts7J_aSI',
				'all',
				true,
				0,
				false,
				0,
				['message' => 'INVALID_AUTH'],
				Http::STATUS_BAD_REQUEST,
			],
			'too long auth' => [
				'https://localhost/',
				self::$uaPublicKey,
				'BTBZMqHH6r4Tts7J_aSIggxx',
				'all',
				true,
				0,
				false,
				0,
				['message' => 'INVALID_AUTH'],
				Http::STATUS_BAD_REQUEST,
			],
			'invalid char in auth' => [
				'https://localhost/',
				self::$uaPublicKey,
				'BTBZM HH6r4Tts7J_aSIgg',
				'all',
				true,
				0,
				false,
				0,
				['message' => 'INVALID_AUTH'],
				Http::STATUS_BAD_REQUEST,
			],
			'invalid endpoint' => [
				'http://localhost/',
				self::$uaPublicKey,
				self::$auth,
				'all',
				true,
				0,
				false,
				0,
				['message' => 'INVALID_ENDPOINT'],
				Http::STATUS_BAD_REQUEST,
			],
			'too many app_types' => [
				'https://localhost/',
				self::$uaPublicKey,
				self::$auth,
				'all,aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
				true,
				0,
				false,
				0,
				['message' => 'TOO_MANY_APP_TYPES'],
				Http::STATUS_BAD_REQUEST,
			],
			'invalid session' => [
				'https://localhost/',
				self::$uaPublicKey,
				self::$auth,
				'all',
				true,
				23,
				false,
				0,
				['message' => 'INVALID_SESSION_TOKEN'],
				Http::STATUS_BAD_REQUEST,
			],
			'created' => [
				'https://localhost/',
				self::$uaPublicKey,
				self::$auth,
				'all',
				true,
				23,
				true,
				0,
				[],
				Http::STATUS_CREATED,
			],
			'updated' => [
				'https://localhost/',
				self::$uaPublicKey,
				self::$auth,
				'all',
				true,
				23,
				true,
				1,
				[],
				Http::STATUS_OK,
			],
			'invalid browser session' => [
				'https://localhost/',
				self::$uaPublicKey,
				self::$auth,
				'all',
				true,
				-23,
				false,
				0,
				['message' => 'INVALID_SESSION_TOKEN'],
				Http::STATUS_BAD_REQUEST,
			],
			'created browser' => [
				'https://localhost/',
				self::$uaPublicKey,
				self::$auth,
				'all',
				true,
				-23,
				true,
				0,
				[],
				Http::STATUS_CREATED,
			],
		];
	}

	#[DataProvider(methodName: 'dataRegisterWP')]
	public function testRegisterWP(string $endpoint, string $uaPublicKey, string $auth, string $appTypes, bool $userIsValid, int $tokenId, bool $tokenIsValid, int $subStatus, array $payload, int $status): void {
		$controller = $this->getController([
			'saveSubscription',
			'getWPClient'
		]);

		$user = $this->createStub(IUser::class);
		if ($userIsValid) {
			$this->userSession->expects($this->any())
				->method('getUser')
				->willReturn($user);
		} else {
			$this->userSession->expects($this->any())
				->method('getUser')
				->willReturn(null);
		}

		$this->mockTokenId($tokenId, $tokenIsValid);

		if ($tokenIsValid) {
			$controller->expects($this->once())
				->method('saveSubscription')
				->with($user, $tokenId, $endpoint, $uaPublicKey, $auth, $this->anything())
				->willReturn([NewSubStatus::from($subStatus), 'tok']);

			if ($subStatus === 0) {
				$wpClient = $this->createMock(WebPushClient::class);
				$controller->expects($this->once())
					->method('getWPClient')
					->willReturn($wpClient);
			}
		} else {
			$controller->expects($this->never())
				->method('saveSubscription');
		}

		$this->hostValidator->expects($this->any())
			->method('isValid')
			->willReturn(true);

		$response = $controller->registerWP($endpoint, $uaPublicKey, $auth, $appTypes);
		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertSame($status, $response->getStatus());
		$this->assertSame($payload, $response->getData());
	}

	public static function dataActivateWP(): array {
		return [
			'not authenticated' => [
				false,
				0,
				false,
				0,
				[],
				Http::STATUS_UNAUTHORIZED
			],
			'invalid session token' => [
				true,
				23,
				false,
				0,
				['message' => 'INVALID_SESSION_TOKEN'],
				Http::STATUS_BAD_REQUEST,
			],
			'created' => [
				true,
				23,
				true,
				0,
				[],
				Http::STATUS_ACCEPTED,
			],
			'updated' => [
				true,
				42,
				true,
				1,
				[],
				Http::STATUS_OK,
			],
			'invalid activation token' => [
				true,
				42,
				true,
				2,
				['message' => 'INVALID_ACTIVATION_TOKEN'],
				Http::STATUS_BAD_REQUEST,
			],
			'no subscription' => [
				true,
				42,
				true,
				3,
				['message' => 'NO_PUSH_SUBSCRIPTION'],
				Http::STATUS_NOT_FOUND,
			],
			'invalid browser session' => [
				true,
				-23,
				false,
				0,
				['message' => 'INVALID_SESSION_TOKEN'],
				Http::STATUS_BAD_REQUEST,
			],
			'created browser' => [
				true,
				-23,
				true,
				0,
				[],
				Http::STATUS_ACCEPTED,
			],
		];
	}

	#[DataProvider(methodName: 'dataActivateWP')]
	public function testActivateWP(bool $userIsValid, int $tokenId, bool $tokenIsValid, int $subStatus, array $payload, int $status): void {
		$controller = $this->getController([
			'activateSubscription',
		]);

		$user = $this->createStub(IUser::class);
		if ($userIsValid) {
			$this->userSession->expects($this->any())
				->method('getUser')
				->willReturn($user);
		} else {
			$this->userSession->expects($this->any())
				->method('getUser')
				->willReturn(null);
		}

		$this->mockTokenId($tokenId, $tokenIsValid);

		if ($tokenIsValid) {
			$controller->expects($this->once())
				->method('activateSubscription')
				->with($user, $tokenId, 'dummyToken')
				->willReturn(ActivationSubStatus::from($subStatus));
		} else {
			$controller->expects($this->never())
				->method('activateSubscription');
		}

		$response = $controller->activateWP('dummyToken');
		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertSame($status, $response->getStatus());
		$this->assertSame($payload, $response->getData());
	}

	public static function dataRemoveSubscription(): array {
		return [
			'not authenticated' => [
				false,
				0,
				false,
				null,
				[],
				Http::STATUS_UNAUTHORIZED
			],
			'invalid session token' => [
				true,
				23,
				false,
				null,
				['message' => 'INVALID_SESSION_TOKEN'],
				Http::STATUS_BAD_REQUEST,
			],
			'subscription deleted' => [
				true,
				23,
				true,
				true,
				[],
				Http::STATUS_ACCEPTED,
			],
			'subscription non existent' => [
				true,
				42,
				true,
				false,
				[],
				Http::STATUS_OK,
			],
			'invalid browser session' => [
				true,
				-23,
				false,
				null,
				['message' => 'INVALID_SESSION_TOKEN'],
				Http::STATUS_BAD_REQUEST,
			],
			'browser subscription deleted' => [
				true,
				-23,
				true,
				true,
				[],
				Http::STATUS_ACCEPTED,
			],
		];
	}

	#[DataProvider(methodName: 'dataRemoveSubscription')]
	public function testRemoveSubscription(bool $userIsValid, int $tokenId, bool $tokenIsValid, ?bool $subDeleted, array $payload, int $status): void {
		$controller = $this->getController([
			'deleteSubscription',
		]);

		$user = $this->createStub(IUser::class);
		if ($userIsValid) {
			$this->userSession->expects($this->any())
				->method('getUser')
				->willReturn($user);
		} else {
			$this->userSession->expects($this->any())
				->method('getUser')
				->willReturn(null);
		}

		$this->mockTokenId($tokenId, $tokenIsValid);

		if ($tokenIsValid) {
			$controller->expects($this->once())
				->method('deleteSubscription')
				->with($user, $tokenId)
				->willReturn($subDeleted);
		} else {
			$controller->expects($this->never())
				->method('deleteSubscription');
		}

		$response = $controller->removeWP();
		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertSame($status, $response->getStatus());
		$this->assertSame($payload, $response->getData());
	}

	public function testRegisterIsRateLimited(): void {
		$attributes = (new \ReflectionMethod(WebPushController::class, 'registerWP'))->getAttributes(UserRateLimit::class);
		$this->assertCount(1, $attributes);
		$rateLimit = $attributes[0]->newInstance();
		$this->assertSame(20, $rateLimit->getLimit());
		$this->assertSame(600, $rateLimit->getPeriod());
	}
}
