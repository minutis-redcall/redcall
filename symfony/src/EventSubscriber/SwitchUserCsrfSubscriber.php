<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Symfony's switch_user listener also accepts the target user from the query
 * string or a header: a plain link (or an image tag on another site) could
 * then switch a root's session. Before the firewall runs, only let through a
 * POST body carrying a valid "switch_user" CSRF token.
 */
class SwitchUserCsrfSubscriber implements EventSubscriberInterface
{
    public const PARAMETER     = '_switch_user';
    public const CSRF_TOKEN_ID = 'switch_user';
    public const CSRF_FIELD    = '_csrf_token';

    private CsrfTokenManagerInterface $csrfTokenManager;

    public function __construct(CsrfTokenManagerInterface $csrfTokenManager)
    {
        $this->csrfTokenManager = $csrfTokenManager;
    }

    public static function getSubscribedEvents() : array
    {
        // The firewall listens at priority 8.
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 16],
        ];
    }

    public function onKernelRequest(RequestEvent $event) : void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if ($request->query->has(self::PARAMETER) || $request->headers->has(self::PARAMETER)) {
            throw new NotFoundHttpException();
        }

        if (!$request->isMethod('POST') || !$request->request->has(self::PARAMETER)) {
            return;
        }

        $token = new CsrfToken(self::CSRF_TOKEN_ID, (string) $request->request->get(self::CSRF_FIELD));
        if (!$this->csrfTokenManager->isTokenValid($token)) {
            throw new NotFoundHttpException();
        }
    }
}
