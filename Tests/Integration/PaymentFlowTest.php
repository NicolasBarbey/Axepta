<?php

declare(strict_types=1);

namespace Axepta\Tests\Integration;

use Axepta\Axepta;
use Axepta\Event\CreatePaymentEvent;
use Axepta\EventListener\SubscriptionPaymentListener;
use Axepta\Model\AxceptaScheme;
use Axepta\Model\AxceptaSchemeQuery;
use Axepta\Service\PaymentService;
use Axepta\Util\Axepta as AxeptaPayment;
use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Order\Exception\OrderStatusTransitionRefusedException;
use Thelia\Exception\TheliaProcessException;
use Thelia\Log\Tlog;
use Thelia\Model\Order;
use Thelia\Model\OrderHistoryQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;
use Thelia\Test\IntegrationTestCase;

final class PaymentFlowTest extends IntegrationTestCase
{
    private const HMAC_KEY = '4n!BmF3_?9oJ2Q*z(iD7q6[RSb5)a]A8';
    private const CRYPT_KEY = 'Tc5*2D_xs7B[6E?w';
    private const MERCHANT_ID = 'BNP_DEMO_AXEPTA';
    private const TRANSACTION = '17345678901234';

    protected function setUp(): void
    {
        parent::setUp();

        Axepta::setConfigValue(Axepta::HMAC, self::HMAC_KEY);
        Axepta::setConfigValue(Axepta::CRYPT_KEY, self::CRYPT_KEY);
        Axepta::setConfigValue(Axepta::MERCHANT_ID, self::MERCHANT_ID);
        Axepta::setConfigValue(Axepta::PAYMENT_FEATURE, Axepta::PAYMENT_FEATURE_UNIQUE);
        Axepta::setConfigValue(Axepta::MODE, 'TEST');
    }

    public function testThePaymentRequestIsSigned(): void
    {
        $order = $this->order();

        [, $transmit] = $this->service()->createPaymentData($order);
        $fields = $this->decrypt($transmit['Data']);

        $expected = hash_hmac('sha256', implode('*', ['', $fields['TransID'], self::MERCHANT_ID, $fields['Amount'], $fields['Currency']]), self::HMAC_KEY);

        self::assertSame($expected, $fields['MAC'] ?? null);
    }

    public function testASuccessfulAnswerPaysAnUnpaidOrderAndSendsOneConfirmation(): void
    {
        $order = $this->order();
        $confirmations = $this->countConfirmations();

        self::assertSame('success', $this->notify($this->answer('OK')));
        self::assertSame('success', $this->notify($this->answer('OK')));

        self::assertSame('paid', $this->statusOf($order));
        self::assertSame(1, $confirmations->count);
    }

    public function testAnAnswerWithFieldNamesInAnotherCaseIsRead(): void
    {
        $order = $this->order();

        self::assertSame('success', $this->notify($this->answer('OK', names: \CASE_LOWER)));
        self::assertSame('paid', $this->statusOf($order));
    }

    /** @return iterable<string, array{string, string}> */
    public static function answersThatMustChangeNothing(): iterable
    {
        foreach (['processing', 'sent', 'refunded'] as $status) {
            yield "success on a $status order" => [$status, 'OK'];
        }

        foreach (['paid', 'processing', 'sent'] as $status) {
            yield "failure on a $status order" => [$status, 'FAILED'];
        }

        yield 'pending on an unpaid order' => ['not_paid', 'PENDING'];
        yield 'authentication request on an unpaid order' => ['not_paid', 'AUTHENTICATION_REQUEST'];
    }

    #[DataProvider('answersThatMustChangeNothing')]
    public function testTheOrderKeepsItsStatus(string $statusCode, string $answer): void
    {
        $order = $this->order($statusCode);

        $this->notify($this->answer($answer));

        self::assertSame($statusCode, $this->statusOf($order));
    }

    public function testAFailureCancelsAnUnpaidOrder(): void
    {
        $order = $this->order();

        self::assertSame('failure', $this->notify($this->answer('FAILED')));
        self::assertSame('canceled', $this->statusOf($order));
    }

    public function testTheCustomerBackAfterTheNotificationStillReadsTheRefusal(): void
    {
        $order = $this->order();

        $this->notify($this->answer('FAILED'));

        self::assertSame('failure', $this->notify($this->answer('FAILED')));
        self::assertSame('canceled', $this->statusOf($order));
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function amountsThatDoNotMatch(): iterable
    {
        yield 'another amount' => [['Amount' => '1']];
        yield 'another currency' => [['Currency' => 'XXX']];
    }

    /** @param array<string, string> $extra */
    #[DataProvider('amountsThatDoNotMatch')]
    public function testASuccessForSomethingElseDoesNotPayTheOrder(array $extra): void
    {
        $order = $this->order();

        self::assertSame('invalid', $this->notify($this->answer('OK', $extra)));
        self::assertSame('not_paid', $this->statusOf($order));
    }

    public function testAMoveMadeByAnotherRequestSendsNoSecondConfirmation(): void
    {
        $order = $this->order();
        $confirmations = $this->countConfirmations();
        $paid = OrderStatusQuery::getPaidStatus()?->getId();

        $this->dispatcher()->addListener(TheliaEvents::ORDER_UPDATE_STATUS, static function (OrderEvent $event) use ($paid): void {
            OrderQuery::create()->filterById($event->getOrder()->getId())->update(['StatusId' => $paid]);
        }, 1000);

        $this->notify($this->answer('OK'));

        self::assertSame('paid', $this->statusOf($order));
        self::assertSame(0, $confirmations->count);
    }

    public function testAPaymentMadeAfterACancellationOfTheSameMomentIsKept(): void
    {
        $order = $this->order();
        $canceled = OrderStatusQuery::getCancelledStatus()?->getId();

        $this->dispatcher()->addListener(TheliaEvents::ORDER_UPDATE_STATUS, static function (OrderEvent $event) use ($canceled): void {
            OrderQuery::create()->filterById($event->getOrder()->getId())->update(['StatusId' => $canceled]);
        }, 1000);

        self::assertSame('success', $this->notify($this->answer('OK')));
        self::assertSame('paid', $this->statusOf($order));
    }

    public function testAPaymentOfAnOrderCancelledBeforeBeingPaidIsKept(): void
    {
        $order = $this->order('canceled');

        self::assertSame('success', $this->notify($this->answer('OK')));
        self::assertSame('paid', $this->statusOf($order));
        self::assertSame(0, $this->notesOf($order));
    }

    public function testAPaymentOnAnOrderCancelledAfterItsInvoiceIsNotedOnceForTheMerchant(): void
    {
        $order = $this->order('canceled');
        $order->setInvoiceDate('2026-01-01')->save();

        self::assertSame('unchanged', $this->notify($this->answer('OK')));
        self::assertSame('unchanged', $this->notify($this->answer('OK')));
        self::assertSame('canceled', $this->statusOf($order));
        self::assertSame(1, $this->notesOf($order));
    }

    public function testAPaymentTheShopRefusesToApplyIsNotedForTheMerchant(): void
    {
        $order = $this->order('canceled');

        $this->dispatcher()->addListener(TheliaEvents::ORDER_UPDATE_STATUS, static function (): void {
            throw new TheliaProcessException('Not enough stock');
        }, 1000);

        self::assertSame('unchanged', $this->notify($this->answer('OK')));
        self::assertSame('canceled', $this->statusOf($order));
        self::assertSame(1, $this->notesOf($order));
    }

    /** @return iterable<string, array{string, string}> */
    public static function keysThatProveNothing(): iterable
    {
        yield 'an empty key' => ['TEST', ''];
        yield 'the demonstration key in production' => ['PRODUCTION', self::HMAC_KEY];
    }

    #[DataProvider('keysThatProveNothing')]
    public function testAKeyAnyoneKnowsProvesNothing(string $mode, string $key): void
    {
        Axepta::setConfigValue(Axepta::MODE, $mode);
        Axepta::setConfigValue(Axepta::HMAC, $key);
        $order = $this->order();

        self::assertSame('invalid', $this->notify($this->answer('OK', key: $key)));
        self::assertSame('not_paid', $this->statusOf($order));
    }

    #[DataProvider('keysThatProveNothing')]
    public function testThePaymentMeanIsHiddenWithAKeyThatProvesNothing(string $mode, string $key): void
    {
        Axepta::setConfigValue(Axepta::MODE, $mode);
        Axepta::setConfigValue(Axepta::HMAC, $key);

        self::assertFalse(Axepta::hasUsableKey());
    }

    public function testAnAnswerWithoutTheMerchantIdIsStillVerified(): void
    {
        $order = $this->order();

        self::assertSame('success', $this->notify($this->answer('OK', withMerchantId: false)));
        self::assertSame('paid', $this->statusOf($order));
    }

    public function testAPaymentOfAnotherAmountIsNotedForTheMerchant(): void
    {
        $order = $this->order();

        $this->notify($this->answer('OK', ['Amount' => '1']));

        self::assertSame(1, $this->notesOf($order));
    }

    public function testAnOrdinaryPaymentLeavesNoNote(): void
    {
        $order = $this->order();

        $this->notify($this->answer('OK'));
        $this->notify($this->answer('OK'));

        self::assertSame(0, $this->notesOf($order));
    }

    public function testSettingAPaidOrderToPaidAgainSendsNoConfirmation(): void
    {
        $order = $this->order('paid');
        $confirmations = $this->countConfirmations();

        $this->dispatcher()->dispatch(
            (new OrderEvent($order))->setStatus((int) OrderStatusQuery::getPaidStatus()?->getId()),
            TheliaEvents::ORDER_UPDATE_STATUS
        );

        self::assertSame(0, $confirmations->count);
    }

    public function testAnUnsignedDirectAnswerIsAcceptedOnlyForTheTransactionJustSent(): void
    {
        $order = $this->order();
        $answer = $this->answer('OK', signed: false);

        self::assertSame('invalid', $this->notify($answer));
        self::assertSame('invalid', $this->notify($answer, expectedTransactionId: 'another'));
        self::assertSame('not_paid', $this->statusOf($order));

        self::assertSame('success', $this->notify($answer, expectedTransactionId: self::TRANSACTION));
        self::assertSame('paid', $this->statusOf($order));
    }

    public function testOnlyAnUnpaidAxeptaOrderCanBeCancelledByItsCustomer(): void
    {
        $paid = $this->order('paid');
        $otherModule = $this->order(paymentModuleCode: 'Cheque', transactionRef: 'other');
        $unpaid = $this->order(transactionRef: 'unpaid');

        self::assertFalse($this->service()->cancelByCustomer($paid));
        self::assertFalse($this->service()->cancelByCustomer($otherModule));
        self::assertTrue($this->service()->cancelByCustomer($unpaid));

        self::assertSame('paid', $this->statusOf($paid));
        self::assertSame('not_paid', $this->statusOf($otherModule));
        self::assertSame('canceled', $this->statusOf($unpaid));
    }

    /** @return iterable<string, array{string}> */
    public static function answersThatMoveAnUnpaidOrder(): iterable
    {
        yield 'success' => ['OK'];
        yield 'failure' => ['FAILED'];
    }

    #[DataProvider('answersThatMoveAnUnpaidOrder')]
    public function testATransitionTheShopRefusesLeavesTheOrderAsItIs(string $answer): void
    {
        $order = $this->order();

        $this->dispatcher()->addListener(TheliaEvents::ORDER_UPDATE_STATUS, static function (OrderEvent $event): void {
            throw new OrderStatusTransitionRefusedException('ref', 'not_paid', 'other');
        }, 1000);

        self::assertSame('unchanged', $this->notify($this->answer($answer)));
        self::assertFalse($this->service()->cancelByCustomer($order));
        self::assertSame('not_paid', $this->statusOf($order));
    }

    public function testAStatusMoveDroppedByAListenerIsNotRetriedForEver(): void
    {
        $order = $this->order();
        $attempts = new class {
            public int $count = 0;
        };

        $this->dispatcher()->addListener(TheliaEvents::ORDER_UPDATE_STATUS, static function (OrderEvent $event) use ($attempts): void {
            if (++$attempts->count > 5) {
                throw new \LogicException('Retried for ever.');
            }

            $event->stopPropagation();
        }, 1000);

        self::assertSame('unchanged', $this->notify($this->answer('OK')));
        self::assertSame(1, $attempts->count);
        self::assertSame(1, $this->notesOf($order));
    }

    public function testAnEmptyAmountAndCurrencyAreNotAMismatch(): void
    {
        $order = $this->order();

        self::assertSame('success', $this->notify($this->answer('OK', ['Amount' => '', 'Currency' => ''])));
        self::assertSame('paid', $this->statusOf($order));
    }

    public function testASchemeWithoutCardHolderIsStillRemembered(): void
    {
        Axepta::setConfigValue(Axepta::PAYMENT_FEATURE, Axepta::PAYMENT_FEATURE_VARIABLE_AMOUNT_SUBSCRIPTION);
        $order = $this->order();

        self::assertSame('success', $this->notify($this->answer('OK', ['schemeReferenceID' => 'scheme-1', 'card' => 'x'])));
        self::assertNotNull(AxceptaSchemeQuery::create()->findOneByOrderId($order->getId()));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function ordersTheCommandMustNotCharge(): iterable
    {
        yield 'a paid order' => ['paid', 'Axepta', true];
        yield 'an order of another payment module' => ['not_paid', 'Cheque', true];
        yield 'an order of another customer' => ['not_paid', 'Axepta', false];
    }

    #[DataProvider('ordersTheCommandMustNotCharge')]
    public function testTheCommandChargesOnlyAnOrderThatCanRecordThePayment(string $statusCode, string $moduleCode, bool $sameCustomer): void
    {
        $original = $this->subscribedOrder();
        $order = $this->order($statusCode, $moduleCode, 'renewal');

        if ($sameCustomer) {
            $order->setCustomerId($original->getCustomerId())->save();
        }

        $listener = $this->subscriptionListener();
        $event = new CreatePaymentEvent($original, $order);
        $listener->createPayment($event);

        self::assertSame(0, $listener->calls);
        self::assertFalse($event->isSuccess());
        self::assertNotSame('', (string) $event->getErrorMessage());
    }

    public function testTheCommandPaysARenewalFromTheUnsignedAnswerOfTheBank(): void
    {
        $original = $this->subscribedOrder();
        $order = $this->order(transactionRef: 'renewal');
        $order->setCustomerId($original->getCustomerId())->save();

        $listener = $this->subscriptionListener();
        $event = new CreatePaymentEvent($original, $order);
        $listener->createPayment($event);

        self::assertSame(1, $listener->calls);
        self::assertTrue($event->isSuccess());
        self::assertSame('paid', $this->statusOf($order));
    }

    private function subscribedOrder(): Order
    {
        Axepta::setConfigValue(Axepta::PAYMENT_FEATURE, Axepta::PAYMENT_FEATURE_VARIABLE_AMOUNT_SUBSCRIPTION);
        $order = $this->order('paid', transactionRef: 'original');

        (new AxceptaScheme())
            ->setOrderId($order->getId())
            ->setSchemeReferenceId('scheme-1')
            ->setNumber('1')
            ->setExpiryDate('202912')
            ->setBrand('VISA')
            ->setName('A')
            ->save();

        return $order;
    }

    private function subscriptionListener(): SubscriptionPaymentListener
    {
        return new class($this->service(), static::getContainer()->get(Translator::class)) extends SubscriptionPaymentListener {
            public int $calls = 0;

            protected function sendPaymentRequest(array $data): string
            {
                ++$this->calls;
                $bank = new AxeptaPayment('');
                $bank->bf_set_key('Tc5*2D_xs7B[6E?w');
                parse_str(rtrim($bank->decrypt(hex2bin($data['Data'])), "\0"), $sent);

                return http_build_query([
                    'Data' => bin2hex($bank->encrypt($bank->expand('TransID='.$sent['TransID'].'&Status=OK&Code=00000000'))),
                ]);
            }
        };
    }

    private function service(): PaymentService
    {
        return static::getContainer()->get(PaymentService::class);
    }

    private function dispatcher(): \Symfony\Component\EventDispatcher\EventDispatcherInterface
    {
        return static::getContainer()->get('event_dispatcher');
    }

    private function countConfirmations(): object
    {
        $counter = new class {
            public int $count = 0;
        };

        $this->dispatcher()->addListener(TheliaEvents::ORDER_SEND_CONFIRMATION_EMAIL, static function (OrderEvent $event) use ($counter): void {
            ++$counter->count;
            $event->stopPropagation();
        }, 500);

        return $counter;
    }

    private function order(string $statusCode = 'not_paid', string $paymentModuleCode = 'Axepta', string $transactionRef = self::TRANSACTION): Order
    {
        $factory = $this->createFixtureFactory();
        $order = $factory->order(overrides: ['statusCode' => $statusCode, 'paymentModuleCode' => $paymentModuleCode]);
        $factory->orderProduct($order, ['price' => '19.990000', 'promoPrice' => '19.990000']);
        $order->setTransactionRef($transactionRef)->save();

        return $order;
    }

    /** @param array<string, string> $extra */
    private function answer(string $status, array $extra = [], bool $signed = true, ?int $names = null, string $key = self::HMAC_KEY, bool $withMerchantId = true): string
    {
        $fields = [
            'PayID' => 'a1b2c3d4e5f6',
            'TransID' => self::TRANSACTION,
            'mid' => self::MERCHANT_ID,
            'Status' => $status,
            'Code' => 'FAILED' === $status ? '22720040' : '00000000',
        ] + $extra;

        if ($signed) {
            $fields['MAC'] = hash_hmac('sha256', implode('*', [$fields['PayID'], $fields['TransID'], $fields['mid'], $fields['Status'], $fields['Code']]), $key);
        }

        if (!$withMerchantId) {
            unset($fields['mid']);
        }

        if (null !== $names) {
            $fields = array_change_key_case($fields, $names);
        }

        $gateway = new AxeptaPayment(self::HMAC_KEY);
        $gateway->bf_set_key(self::CRYPT_KEY);

        return bin2hex($gateway->encrypt($gateway->expand(urldecode(http_build_query($fields)))));
    }

    /** @return array<string, string> */
    private function decrypt(string $data): array
    {
        $gateway = new AxeptaPayment(self::HMAC_KEY);
        $gateway->bf_set_key(self::CRYPT_KEY);
        $fields = [];

        foreach (explode('&', rtrim($gateway->decrypt(hex2bin($data)), "\0")) as $pair) {
            [$name, $value] = explode('=', $pair, 2);
            $fields[$name] = $value;
        }

        return $fields;
    }

    private function notify(string $data, ?string $expectedTransactionId = null): string
    {
        return $this->service()->processNotification(['Data' => $data], Tlog::getInstance(), $order, $response, $expectedTransactionId);
    }

    private function notesOf(Order $order): int
    {
        return OrderHistoryQuery::create()->filterByOrderId($order->getId())->filterByEventType('note')->count();
    }

    private function statusOf(Order $order): string
    {
        return OrderQuery::create()->findPk($order->getId())->getOrderStatus()->getCode();
    }
}
