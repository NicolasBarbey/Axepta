<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Axepta\Controller;

use Axepta\Axepta;
use Axepta\Service\PaymentService;
use Axepta\Util\Axepta as AxeptaPayment;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Translation\Translator;
use Thelia\Model\OrderStatusQuery;
use Thelia\Module\BasePaymentModuleController;

class NotificationController extends BasePaymentModuleController
{
    protected function getModuleCode(): string
    {
        return 'Axepta';
    }

    #[Route('/axepta/cancel/{orderId}', name: 'axepta.cancel_url', requirements: ['orderId' => '\d+'])]
    public function cancelPaymentAction(int $orderId, EventDispatcherInterface $dispatcher, Request $request): void
    {
        if (null !== $order = $this->getOrder($orderId)) {
            /** @var Session $session */
            $session = $request->getSession();

            if ($session->getCustomerUser()?->getId() !== $order->getCustomerId()) {
                throw new \InvalidArgumentException('Customer is invalid.');
            }

            $event = (new OrderEvent($order))->setStatus(OrderStatusQuery::getCancelledStatus()->getId());

            $dispatcher->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);

            $this->getLog()->addInfo('Customer canceled payment, cancelling order '.$order->getRef());
        }

        $this->redirectToFailurePage(
            $orderId,
            Translator::getInstance()->trans('Vous avez annulé le paiement', [], Axepta::DOMAIN_NAME)
        );
    }

    /**
     * Called twice by Axepta: server to server (no customer session, the answer is ignored), then by the
     * customer's browser, sent back to the success or failure page.
     */
    #[Route('/axepta/notification', name: 'axepta.notification_url')]
    public function notificationAction(Request $request, PaymentService $paymentService): Response
    {
        $this->getLog()->addInfo('Processing Axcepta notification');

        $parameters = $request->request->all();

        if (!isset($parameters[AxeptaPayment::DATA_FIELD])) {
            $parameters = $request->query->all();
        }

        $action = $paymentService->processNotification($parameters, $this->getLog(), $order, $paymentResponse);

        /** @var Session $session */
        $session = $request->getSession();

        if (null === $session->getCustomerUser()) {
            return new Response();
        }

        if ('success' === $action) {
            $this->redirectToSuccessPage($order->getId());
        }

        $this->redirectToFailurePage($order->getId(), PaymentService::failureCause($paymentResponse));

        return new Response();
    }
}
