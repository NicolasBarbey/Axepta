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

/*      web : https://www.openstudio.fr */

/*      For the full copyright and license information, please view the LICENSE */
/*      file that was distributed with this source code. */

/**
 * Created by Franck Allimant, OpenStudio <fallimant@openstudio.fr>
 * Projet: thelia25
 * Date: 24/01/2024.
 */

namespace Axepta\Service;

use Axepta\Axepta;
use Axepta\Model\AxceptaScheme;
use Axepta\Model\AxceptaSchemeQuery;
use Axepta\Util\Axepta as AxeptaPayment;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Order\Enum\OrderHistoryEventType;
use Thelia\Domain\Order\Exception\OrderStatusTransitionRefusedException;
use Thelia\Domain\Order\Service\OrderHistoryRecorder;
use Thelia\Exception\TheliaProcessException;
use Thelia\Log\Tlog;
use Thelia\Model\Order;
use Thelia\Model\OrderHistoryQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;
use Thelia\Tools\MoneyFormat;
use Thelia\Tools\URL;

class PaymentService
{
    private const CURRENCIES_WITHOUT_DECIMALS = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    private const CURRENCIES_WITH_THREE_DECIMALS = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    public function __construct(
        protected RequestStack $requestStack,
        protected EventDispatcherInterface $dispatcher,
        #[Autowire(service: 'service_container')]
        private readonly ContainerInterface $container,
        private readonly OrderHistoryRecorder $historyRecorder,
    ) {
    }

    /**
     * @throws \JsonException
     * @throws \Propel\Runtime\Exception\PropelException
     */
    /**
     * @return array{0: AxeptaPayment, 1: array<string, mixed>}
     */
    public function createPaymentData(Order $order, ?AxceptaScheme $schemeData = null): array
    {
        $hmac = Axepta::getConfigValue(Axepta::HMAC, null);
        $merchantId = Axepta::getConfigValue(Axepta::MERCHANT_ID, null);
        $cryptKey = Axepta::getConfigValue(Axepta::CRYPT_KEY, null);
        $mode = Axepta::getConfigValue(Axepta::MODE, null);

        $urlAnnulation = URL::getInstance()->absoluteUrl('/axepta/cancel/'.$order->getId());
        $urlNotification = URL::getInstance()->absoluteUrl(path: '/axepta/notification');
        $urlReturn = URL::getInstance()->absoluteUrl('/axepta/return');

        $paymentRequest = new AxeptaPayment($hmac);
        $paymentRequest->setCryptKey($cryptKey);

        $transId = time().$order->getId();
        $amountToCharge = $this->amountToCharge($order);

        $paymentRequest->setMsgVer('2.0');
        $paymentRequest->setUrl(AxeptaPayment::PAYSSL);
        $paymentRequest->setMerchantID($merchantId);
        $paymentRequest->setTransID($transId);
        $paymentRequest->setAmount(self::amountInMinorUnits($amountToCharge, $order->getCurrency()->getCode()));
        $paymentRequest->setCurrency($order->getCurrency()->getCode());
        $paymentRequest->setRefNr($order->getId());
        $paymentRequest->setURLSuccess($urlReturn);
        $paymentRequest->setURLFailure($urlReturn);
        $paymentRequest->setURLNotify($urlNotification);
        $paymentRequest->setURLBack($urlAnnulation);
        $paymentRequest->setReponse('encrypt');
        /** @var Session|null $session */
        $session = $this->requestStack->getCurrentRequest()?->getSession();
        $paymentRequest->setLanguage($session?->getLang()->getLocale());
        $paymentRequest->setUserData($this->removeAccentsAndSpecialChars($order->getCustomer()->getFirstname().' '.$order->getCustomer()->getLastname()));

        // Customer info mail or mobile phone or landphone required
        $btc = [
            'customerNumber' => $order->getCustomer()->getRef(),
            'consumer' => [
                'salutation' => match ($order->getCustomer()->getTitleId()) {
                    3 => 'Miss',
                    2 => 'Mrs',
                    default => 'Mr',
                },
                'firstName' => $this->removeAccentsAndSpecialChars($order->getCustomer()->getFirstname()),
                'lastName' => $this->removeAccentsAndSpecialChars($order->getCustomer()->getLastname()),
            ],
            'email' => $order->getCustomer()->getEmail(),
        ];

        $paymentRequest->setBillToCustomer(base64_encode(json_encode($btc)));

        // Recurring payment request
        $feature = Axepta::getConfigValue(Axepta::PAYMENT_FEATURE, Axepta::PAYMENT_FEATURE_UNIQUE);

        if (Axepta::PAYMENT_FEATURE_UNIQUE !== $feature) {
            $cof = $schemeData ?
                [
                    'type' => [
                        'unscheduled' => 'MIT',
                    ],
                    'initialPayment' => false,
                ] :
                [
                    'type' => [
                        'unscheduled' => 'CIT',
                    ],
                    'initialPayment' => true,
                    'useCase' => 'ucof',
                ];

            $paymentRequest->setCredentialOnFile(base64_encode(json_encode($cof)));

            if ($schemeData) {
                $paymentRequest->setSchemeReferenceID($schemeData->getSchemeReferenceId());

                $cardParams = [
                    'number' => $schemeData->getNumber(),
                    'brand' => $schemeData->getBrand(),
                    'expiryDate' => $schemeData->getExpiryDate(),
                    'cardholderName' => $schemeData->getName(),
                ];

                $paymentRequest->setCard(base64_encode(json_encode($cardParams)));
            }
        }

        // See https://docs.axepta.bnpparibas/display/DOCBNP/Test+environment
        // In the encrypted data request, use the default parameter OrderDesc with the value "Test:0000".
        // This will give you a correspondingly successful authorization after successful authentication.
        $paymentRequest->setOrderDesc(
            'TEST' === $mode ?
                'Test:0000' :
                $this->removeAccentsAndSpecialChars($order->getCustomer()->getFirstname().' '.$order->getCustomer()->getLastname())
        );

        $paymentRequest->getShaSign();
        $data = $paymentRequest->getBfishCrypt();
        $len = $paymentRequest->getLen();

        $transmit = [
            'MerchantID' => $paymentRequest->getMerchantID(),
            'Len' => $len,
            'Data' => $data,
            'URLBack' => $urlAnnulation,
            'CustomField1' => sprintf(
                '%s, %s',
                MoneyFormat::getInstance($this->requestStack->getCurrentRequest())->format($amountToCharge, 2),
                $order->getCurrency()->getCode()
            ),
            'CustomField2' => $order->getRef(),
        ];

        return [$paymentRequest, $transmit];
    }

    /**
     * @param array<string, mixed> $parameters
     * @param mixed                $order                 out: the order found for the transaction
     * @param mixed                $paymentResponse       out: the answer read from the parameters
     * @param string|null          $expectedTransactionId set for the direct call to the bank, whose answer is not signed
     *
     * @return 'success'|'failure'|'pending'|'unchanged'|'invalid'
     *
     * @param-out Order|null    $order
     * @param-out AxeptaPayment $paymentResponse
     */
    public function processNotification(array $parameters, Tlog $log, &$order, &$paymentResponse, ?string $expectedTransactionId = null): string
    {
        $paymentResponse = new AxeptaPayment(Axepta::getConfigValue(Axepta::HMAC));
        $paymentResponse->setCryptKey(Axepta::getConfigValue(Axepta::CRYPT_KEY));
        $paymentResponse->setMerchantID(Axepta::getConfigValue(Axepta::MERCHANT_ID));
        $paymentResponse->setResponse($parameters);

        if ((bool) Axepta::getConfigValue(Axepta::LOG_AXCEPTA_RESPONSE, '')) {
            $log->addError('Notification parameters: '.print_r($paymentResponse->parameters, true));
        }

        $transId = (string) ($paymentResponse->parameters['TransID'] ?? '');

        if ('' === $transId) {
            throw new \InvalidArgumentException('The answer carries no transaction ID.');
        }

        $order = OrderQuery::create()
            ->filterByPaymentModuleId(Axepta::getModuleId())
            ->filterByTransactionRef($transId)
            ->findOne();

        if (null === $order) {
            $log->addInfo("Failed to find order for transaction ID $transId. Aborting.");

            throw new TheliaProcessException(Translator::getInstance()->trans('Failed to find order for transaction ID %id', ['%id' => $transId], Axepta::DOMAIN_NAME));
        }

        $isDirectAnswer = !$paymentResponse->isSigned() && $expectedTransactionId === $transId;

        if (!$isDirectAnswer && !Axepta::hasUsableKey()) {
            $log->addError('Axepta answer ignored for order '.$order->getRef().': '.AxeptaPayment::UNUSABLE_KEY_MESSAGE);

            return 'invalid';
        }

        if (!$isDirectAnswer && !$paymentResponse->isValid()) {
            $log->addError('Axepta answer with an invalid signature for order '.$order->getRef().', ignored.');

            return 'invalid';
        }

        if ($paymentResponse->isSuccessful()) {
            return $this->pay($order, $paymentResponse, $log);
        }

        if (!$paymentResponse->isFailed()) {
            $log->addInfo('Payment of order '.$order->getRef().' is not settled yet, order left unchanged.');

            return 'pending';
        }

        if ($order->isCancelled()) {
            return 'failure';
        }

        if (!$order->isNotPaid()) {
            $log->addError('Axepta reports a failure for order '.$order->getRef().', which is no longer unpaid: left unchanged.');

            return 'unchanged';
        }

        $log->addInfo('Payment failed, cancelling order '.$order->getRef());

        try {
            $cancelled = $this->moveUnpaidOrder($order, (int) OrderStatusQuery::getCancelledStatus()?->getId());
        } catch (OrderStatusTransitionRefusedException $refusal) {
            $log->addError('Order '.$order->getRef().' cannot be cancelled: '.$refusal->getMessage());

            return 'unchanged';
        }

        if (!$cancelled) {
            $order->reload();

            return $order->isCancelled() ? 'failure' : 'unchanged';
        }

        $log->addInfo('Failure cause: '.self::failureCause($paymentResponse));

        return 'failure';
    }

    public function cancelByCustomer(Order $order): bool
    {
        if ($order->getPaymentModuleId() !== (int) Axepta::getModuleId() || !$order->isNotPaid()) {
            return false;
        }

        try {
            return $this->moveUnpaidOrder($order, (int) OrderStatusQuery::getCancelledStatus()?->getId());
        } catch (OrderStatusTransitionRefusedException $refusal) {
            Tlog::getInstance()->error('Order '.$order->getRef().' cannot be cancelled: '.$refusal->getMessage());

            return false;
        }
    }

    public static function failureCause(AxeptaPayment $paymentResponse): string
    {
        return ($paymentResponse->parameters['Description'] ?? '').' ('.($paymentResponse->parameters['Code'] ?? '').')';
    }

    public static function amountInMinorUnits(float $amount, string $currencyCode): int
    {
        $digits = match (true) {
            \in_array($currencyCode, self::CURRENCIES_WITHOUT_DECIMALS, true) => 0,
            \in_array($currencyCode, self::CURRENCIES_WITH_THREE_DECIMALS, true) => 3,
            default => 2,
        };

        return (int) round($amount * 10 ** $digits);
    }

    private function amountToCharge(Order $order): float
    {
        $module = new Axepta();
        $module->setContainer($this->container);

        return (float) $module->getAmountToCharge($order);
    }

    /** @return 'success'|'unchanged'|'invalid' */
    private function pay(Order $order, AxeptaPayment $paymentResponse, Tlog $log): string
    {
        if ($order->isPaid(false)) {
            $log->addInfo('Order '.$order->getRef().' is already paid');

            return 'success';
        }

        if (!$this->isAwaitingPayment($order)) {
            $log->addError('Axepta reports a payment for order '.$order->getRef().', which is not awaiting one: left unchanged, check it with the bank.');

            if ($order->isCancelled()) {
                $this->noteForTheMerchant($order, $paymentResponse);
            }

            return 'unchanged';
        }

        if (!$this->matchesTheOrder($order, $paymentResponse)) {
            $log->addError('Axepta reports a payment whose amount or currency is not the one of order '.$order->getRef().', ignored.');
            $this->noteForTheMerchant($order, $paymentResponse);

            return 'invalid';
        }

        $log->addInfo('Payment of order '.$order->getRef()." is successful, setting order status to 'paid'");

        $statusId = (int) $order->getStatusId();

        try {
            $moved = $this->moveUnpaidOrder($order, (int) OrderStatusQuery::getPaidStatus()?->getId());
        } catch (OrderStatusTransitionRefusedException|TheliaProcessException $refusal) {
            $log->addError('Axepta reports a payment the shop cannot apply to order '.$order->getRef().': '.$refusal->getMessage());
            $this->noteForTheMerchant($order, $paymentResponse);

            return 'unchanged';
        }

        if (!$moved) {
            $order->reload();

            if ((int) $order->getStatusId() === $statusId) {
                $log->addError('The payment of order '.$order->getRef().' could not be applied, check it with the bank.');
                $this->noteForTheMerchant($order, $paymentResponse);

                return 'unchanged';
            }

            return $this->pay($order, $paymentResponse, $log);
        }

        $this->rememberScheme($order, $paymentResponse, $log);

        return 'success';
    }

    private function isAwaitingPayment(Order $order): bool
    {
        return $order->isNotPaid() || ($order->isCancelled() && null === $order->getInvoiceDate());
    }

    private function noteForTheMerchant(Order $order, AxeptaPayment $paymentResponse): void
    {
        $note = Translator::getInstance()->trans(
            'Axepta confirmed a payment (transaction %id) that was not applied to this order. Check it with the bank.',
            ['%id' => $paymentResponse->parameters['TransID']],
            Axepta::DOMAIN_NAME
        );
        $noted = OrderHistoryQuery::create()
            ->filterByOrderId($order->getId())
            ->filterByEventType(OrderHistoryEventType::NOTE->value)
            ->filterByComment($note)
            ->count();

        if (0 === $noted) {
            $this->historyRecorder->record((int) $order->getId(), OrderHistoryEventType::NOTE->value, comment: $note, moduleCode: Axepta::getModuleCode());
        }
    }

    private function matchesTheOrder(Order $order, AxeptaPayment $paymentResponse): bool
    {
        $currencyCode = $order->getCurrency()->getCode();
        $amount = trim((string) ($paymentResponse->parameters['Amount'] ?? ''));
        $currency = trim((string) ($paymentResponse->parameters['Currency'] ?? ''));

        return ('' === $amount || $amount === (string) self::amountInMinorUnits($this->amountToCharge($order), $currencyCode))
            && ('' === $currency || 0 === strcasecmp($currency, $currencyCode));
    }

    /** False when another request changed the status first: the core then drops the move. */
    private function moveUnpaidOrder(Order $order, int $statusId): bool
    {
        $event = (new OrderEvent($order))
            ->expectStatus((int) $order->getStatusId())
            ->setStatus($statusId);

        $this->dispatcher->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);

        return (int) $order->getStatusId() === $statusId;
    }

    private function rememberScheme(Order $order, AxeptaPayment $paymentResponse, Tlog $log): void
    {
        if (!isset($paymentResponse->parameters['schemeReferenceID'], $paymentResponse->parameters['card']) || !Axepta::isSubscriptionMode()) {
            return;
        }

        $schemeId = $paymentResponse->parameters['schemeReferenceID'];

        // Store SchemeReferenceId the first time we get it. See transaction chaining here
        // https://docs.axepta.bnpparibas/pages/viewpage.action?pageId=41585166#Recurringcardpayments(Subscription)-Principles
        if (null !== AxceptaSchemeQuery::create()->findOneBySchemeReferenceId($schemeId)) {
            return;
        }

        (new AxceptaScheme())
            ->setOrderId($order->getId())
            ->setSchemeReferenceId($schemeId)
            ->setNumber($paymentResponse->parameters['PCNr'] ?? '')
            ->setExpiryDate($paymentResponse->parameters['CCExpiry'] ?? '')
            ->setBrand($paymentResponse->parameters['CCBrand'] ?? '')
            ->setName($paymentResponse->parameters['CardHolder'] ?? '')
            ->save();

        $log->addInfo('Saved scheme '.$schemeId.' for order '.$order->getRef());
    }

    public function removeAccentsAndSpecialChars(string $string): string
    {
        return (new AsciiSlugger())->slug($string, ' ')->lower()->toString();
    }
}
