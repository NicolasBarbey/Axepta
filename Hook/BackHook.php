<?php

declare(strict_types=1);

namespace Axepta\Hook;

use Thelia\Core\Event\Hook\HookRenderEvent;
use Thelia\Core\Hook\BaseHook;
use Thelia\Tools\URL;

/**
 * Back-office only: on the Flexy front office, checkout-gateway.html.twig submits the gateway form by itself.
 */
class BackHook extends BaseHook
{
    /** @return array<string, list<array<string, string>>> */
    public static function getSubscribedHooks(): array
    {
        return [
            'module.configuration' => [['type' => 'back', 'method' => 'onModuleConfiguration']],
        ];
    }

    public function onModuleConfiguration(HookRenderEvent $event): void
    {
        $event->add($this->render('Axepta/module-configuration.html.twig', [
            'save_url' => URL::getInstance()->absoluteUrl('/admin/module/axepta/configure'),
            'close_url' => URL::getInstance()->absoluteUrl('/admin/modules'),
        ]));
    }
}
