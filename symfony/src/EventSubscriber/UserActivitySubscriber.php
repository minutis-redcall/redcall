<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Repository\UserRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

/**
 * Records when a RedCall user was last seen (user.lastSeenAt), at most once
 * an hour so it costs one UPDATE per user per hour. Requests made while
 * impersonating someone do not count as that person's activity.
 */
class UserActivitySubscriber implements EventSubscriberInterface
{
    public const REFRESH_INTERVAL = 3600;

    private TokenStorageInterface $tokenStorage;
    private UserRepository $userRepository;

    public function __construct(TokenStorageInterface $tokenStorage, UserRepository $userRepository)
    {
        $this->tokenStorage   = $tokenStorage;
        $this->userRepository = $userRepository;
    }

    public static function getSubscribedEvents() : array
    {
        // After the firewall (priority 8), so the token is known.
        return [
            KernelEvents::REQUEST => ['onKernelRequest', -16],
        ];
    }

    public function onKernelRequest(RequestEvent $event) : void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $token = $this->tokenStorage->getToken();
        if (!$token || $token instanceof SwitchUserToken) {
            return;
        }

        $user = $token->getUser();
        if (!$user instanceof User) {
            return;
        }

        $now  = new \DateTime();
        $last = $user->getLastSeenAt();
        if ($last && $now->getTimestamp() - $last->getTimestamp() < self::REFRESH_INTERVAL) {
            return;
        }

        $this->userRepository->touchLastSeenAt($user, $now);
    }
}
