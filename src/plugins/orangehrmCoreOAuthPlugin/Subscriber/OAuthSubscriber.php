<?php

/**
 * OrangeHRM is a comprehensive Human Resource Management (HRM) System that captures
 * all the essential functionalities required for any enterprise.
 * Copyright (C) 2006 OrangeHRM Inc., http://www.orangehrm.com
 *
 * OrangeHRM is free software: you can redistribute it and/or modify it under the terms of
 * the GNU General Public License as published by the Free Software Foundation, either
 * version 3 of the License, or (at your option) any later version.
 *
 * OrangeHRM is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY;
 * without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with OrangeHRM.
 * If not, see <https://www.gnu.org/licenses/>.
 */

namespace OrangeHRM\OAuth\Subscriber;

use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use OrangeHRM\Admin\Traits\Service\UserServiceTrait;
use OrangeHRM\Authentication\Exception\SessionExpiredException;
use OrangeHRM\Authentication\Exception\UnauthorizedException;
use OrangeHRM\Authentication\Service\AuthenticationService;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\LoggerTrait;
use OrangeHRM\Core\Traits\Service\ConfigServiceTrait;
use OrangeHRM\Entity\OAuthAccessToken;
use OrangeHRM\Framework\Event\AbstractEventSubscriber;
use OrangeHRM\Framework\Http\Response;
use OrangeHRM\Framework\Http\Session\Session;
use OrangeHRM\Framework\Services;
use OrangeHRM\OAuth\Dto\CryptKey;
use OrangeHRM\OAuth\Repository\AccessTokenRepository;
use OrangeHRM\OAuth\Repository\ClientRepository;
use OrangeHRM\OAuth\Server\BearerTokenValidator;
use OrangeHRM\OAuth\Traits\OAuthServiceTrait;
use OrangeHRM\OAuth\Traits\PsrHttpFactoryHelperTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

class OAuthSubscriber extends AbstractEventSubscriber
{
    use AuthUserTrait;
    use PsrHttpFactoryHelperTrait;
    use UserServiceTrait;
    use ConfigServiceTrait;
    use LoggerTrait;
    use OAuthServiceTrait;

    private AuthenticationService $authenticationService;

    /**
     * @inheritDoc
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => [['onRequestEvent', 98000]],
            KernelEvents::RESPONSE => [['onResponseEvent', 0]],
        ];
    }

    /**
     * @return AuthenticationService
     */
    private function getAuthenticationService(): AuthenticationService
    {
        return $this->authenticationService ??= new AuthenticationService();
    }

    /**
     * @param RequestEvent $event
     */
    public function onRequestEvent(RequestEvent $event): void
    {
        // Fork patch: only `Bearer` headers, so `Basic` client authentication reaches the token endpoint
        if (
            !$this->getAuthUser()->isAuthenticated()
            && preg_match('/^\s*Bearer\s/i', (string)$event->getRequest()->headers->get('authorization')) === 1
        ) {
            // Attempt to check OAuth token

            $tokenEncryptionKey = $this->getConfigService()->getOAuthTokenEncryptionKey();
            $accessTokenRepository = new AccessTokenRepository();
            $server = new ResourceServer(
                $accessTokenRepository,
                new CryptKey(), // We are using opaque token, not JWT
                new BearerTokenValidator($accessTokenRepository, $tokenEncryptionKey),
            );

            try {
                $request = $this->getPsrHttpFactoryHelper()->createPsr7Request($event->getRequest());
                $request = $server->validateAuthenticatedRequest($request);

                /** @var OAuthAccessToken $accessToken */
                $accessToken = $request->getAttribute(BearerTokenValidator::ATTRIBUTE_ACCESS_TOKEN);
                // Fork patch: a client credentials token is valid only while its client is enabled,
                // confidential and still linked to the token's user (who must be able to sign in)
                if (
                    $accessToken->isClientCredentials()
                    && (new ClientRepository())->getClientCredentialsUserId($accessToken->getClientId())
                    !== $accessToken->getUserId()
                ) {
                    throw OAuthServerException::accessDenied('The client no longer allows this token');
                }
                // Fork patch: the mobile app may not punch in/out
                if ($this->isMobilePunchRequest($event->getRequest(), $accessToken->getClientId())) {
                    $event->setResponse($this->getForbiddenResponse('Punch in/out is not allowed from the mobile app'));
                    return;
                }
                $user = $this->getUserService()->geUserDao()->getSystemUser($accessToken->getUserId());

                // Fork patch: refuse here when the token's user is deleted (disabled users throw)
                if (!$this->getAuthenticationService()->setCredentialsForUser($user)) {
                    throw OAuthServerException::accessDenied('The token user is no longer active');
                }
                $this->getAuthUser()->setIsAuthenticated(true);
                // Fork patch (attendance sources): endpoints may need the client, e.g. to tell a punch's source
                $event->getRequest()->attributes->set('_oauth_client_id', $accessToken->getClientId());
            } catch (Throwable $e) {
                $this->getLogger()->error($e->getMessage(), $e instanceof OAuthServerException ? [$e->getHint()] : []);
                $this->handleException($event, $e);
            }
        }
    }

    /**
     * Fork patch: own punch in (POST) / punch out (PUT) with a mobile app token
     */
    private function isMobilePunchRequest(Request $request, int $clientId): bool
    {
        return in_array($request->getMethod(), [Request::METHOD_POST, Request::METHOD_PUT], true)
            && rtrim($request->getPathInfo(), '/') === '/api/v2/attendance/records'
            && $clientId === $this->getOAuthService()->getMobileClientId();
    }

    private function getForbiddenResponse(string $message): Response
    {
        $response = new Response();
        $response->setContent(
            \OrangeHRM\Core\Api\V2\Response::formatError(
                ['error' => ['status' => Response::HTTP_FORBIDDEN, 'message' => $message]]
            )
        );
        $response->setStatusCode(Response::HTTP_FORBIDDEN);
        $response->headers->set(
            \OrangeHRM\Core\Api\V2\Response::CONTENT_TYPE_KEY,
            \OrangeHRM\Core\Api\V2\Response::CONTENT_TYPE_JSON
        );
        return $response;
    }

    /**
     * @param RequestEvent $event
     * @param Throwable $e
     * @throws SessionExpiredException
     * @throws UnauthorizedException
     */
    private function handleException(RequestEvent $event, Throwable $e): void
    {
        $request = $event->getRequest();

        // 'application/json', 'application/x-json'
        if ($request->getContentType() === 'json' || $request->headers->get('accept') === 'application/json') {
            $response = new Response();
            $message = $e instanceof OAuthServerException
                ? $e->getMessage()
                : 'Unexpected error occurred while evaluating the `Bearer` token';
            $response->setContent(
                \OrangeHRM\Core\Api\V2\Response::formatError(
                    ['error' => ['status' => Response::HTTP_UNAUTHORIZED, 'message' => $message]]
                )
            );
            $response->setStatusCode(Response::HTTP_UNAUTHORIZED);
            $response->headers->set(
                \OrangeHRM\Core\Api\V2\Response::CONTENT_TYPE_KEY,
                \OrangeHRM\Core\Api\V2\Response::CONTENT_TYPE_JSON
            );
            throw new UnauthorizedException($response, $message);
        }

        throw new SessionExpiredException();
    }

    /**
     * @param ResponseEvent $event
     */
    public function onResponseEvent(ResponseEvent $event): void
    {
        if ($event->getRequest()->headers->has('authorization') && $this->getAuthUser()->isAuthenticated()) {
            /** @var Session $session */
            $session = $this->getContainer()->get(Services::SESSION);
            $session->invalidate();
        }
    }
}
