<?php

declare(strict_types=1);

namespace Axepta\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Keeps the customer's session through the return from the bank.
 *
 * The bank posts from its own site, so the browser leaves out the shop's SameSite=Lax cookies: the shop opens an empty
 * session and its cookie would replace the customer's one, right before the confirmation page reads it. The answer to
 * that post therefore sets no cookie; the redirection it carries is a GET, sent with the customer's own cookies.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: self::AFTER_THE_SESSION_LISTENER)]
final class CustomerReturnListener
{
    /** Symfony's session listener adds the session cookie at -1000. */
    private const AFTER_THE_SESSION_LISTENER = -1024;

    public function __invoke(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        if ('axepta.return_url' !== $request->attributes->get('_route') || $request->hasPreviousSession()) {
            return;
        }

        $headers = $event->getResponse()->headers;

        foreach ($headers->getCookies() as $cookie) {
            $headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
        }
    }
}
