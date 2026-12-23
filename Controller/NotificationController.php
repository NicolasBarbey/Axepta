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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Translation\Translator;
use Thelia\Exception\TheliaProcessException;
use Thelia\Module\BasePaymentModuleController;

class NotificationController extends BasePaymentModuleController
{
    protected function getModuleCode(): string
    {
        return 'Axepta';
    }

    #[Route('/axepta/cancel/{orderId}', name: 'axepta.cancel_url', requirements: ['orderId' => '\d+'])]
    public function cancelPaymentAction(int $orderId, PaymentService $paymentService, Request $request): void
    {
        $message = null;

        if (null !== $order = $this->getOrder($orderId)) {
            /** @var Session $session */
            $session = $request->getSession();

            if ($session->getCustomerUser()?->getId() !== $order->getCustomerId()) {
                $this->redirectToFailurePage($orderId, null);
            }

            if ($paymentService->cancelByCustomer($order)) {
                $this->getLog()->addInfo('Customer canceled payment, cancelling order '.$order->getRef());
                $message = Translator::getInstance()->trans('Vous avez annulé le paiement', [], Axepta::DOMAIN_NAME);
            } elseif ($order->isPaid(false)) {
                $this->redirectToSuccessPage($orderId);
            }
        }

        $this->redirectToFailurePage($orderId, $message);
    }

    /**
     * Server to server call of the bank: it only reads the status code.
     */
    #[Route('/axepta/notification', name: 'axepta.notification_url')]
    public function notificationAction(Request $request, PaymentService $paymentService): Response
    {
        $this->getLog()->addInfo('Processing Axcepta notification');

        try {
            $paymentService->processNotification($this->answerOf($request), $this->getLog(), $order, $paymentResponse);
        } catch (\InvalidArgumentException|TheliaProcessException $exception) {
            $this->getLog()->addError('Axepta notification refused: '.$exception->getMessage());

            return new Response(status: Response::HTTP_BAD_REQUEST);
        }

        return new Response();
    }

    /**
     * The customer's browser, sent back by the bank with the same signed answer, sometimes before the notification.
     * The session cannot tell who comes back: the bank posts from its own site, so a SameSite=Lax cookie is left out,
     * and a guest leaves the session as soon as the order exists. The page redirected to reads the session itself.
     */
    #[Route('/axepta/return', name: 'axepta.return_url')]
    public function returnAction(Request $request, PaymentService $paymentService): void
    {
        $this->getLog()->addInfo('Customer is back from Axepta');

        try {
            $action = $paymentService->processNotification($this->answerOf($request), $this->getLog(), $order, $paymentResponse);
        } catch (\InvalidArgumentException|TheliaProcessException $exception) {
            $this->getLog()->addError('Axepta return refused: '.$exception->getMessage());

            throw new BadRequestHttpException(previous: $exception);
        }

        if ('success' === $action) {
            $this->redirectToSuccessPage($order->getId());
        }

        $translator = Translator::getInstance();

        $this->redirectToFailurePage($order->getId(), match ($action) {
            'failure' => PaymentService::failureCause($paymentResponse),
            'pending' => $translator->trans('Your payment is being processed by the bank. Please do not pay again.', [], Axepta::DOMAIN_NAME),
            'unchanged' => $translator->trans('This order no longer awaits a payment. Please contact us.', [], Axepta::DOMAIN_NAME),
            'invalid' => $translator->trans('Your payment could not be confirmed. Please contact us before paying again.', [], Axepta::DOMAIN_NAME),
        });
    }

    /** @return array<string, mixed> */
    private function answerOf(Request $request): array
    {
        $parameters = $request->request->all();

        return \array_key_exists(strtolower(AxeptaPayment::DATA_FIELD), array_change_key_case($parameters))
            ? $parameters
            : $request->query->all();
    }
}
