<?php

declare(strict_types=1);

namespace Axepta\Tests\Integration;

use Axepta\Axepta;
use Axepta\Service\PaymentService;
use Axepta\Util\Axepta as AxeptaPayment;
use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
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
        foreach (['processing', 'sent', 'canceled', 'refunded'] as $status) {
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

    public function testAPaymentThatLosesAgainstACancellationIsNotReportedAsASuccess(): void
    {
        $order = $this->order();
        $canceled = OrderStatusQuery::getCancelledStatus()?->getId();

        $this->dispatcher()->addListener(TheliaEvents::ORDER_UPDATE_STATUS, static function (OrderEvent $event) use ($canceled): void {
            OrderQuery::create()->filterById($event->getOrder()->getId())->update(['StatusId' => $canceled]);
        }, 1000);

        self::assertSame('unchanged', $this->notify($this->answer('OK')));
        self::assertSame('canceled', $this->statusOf($order));
    }

    public function testAPaymentOnACanceledOrderIsNotedOnceForTheMerchant(): void
    {
        $order = $this->order('canceled');

        $this->notify($this->answer('OK'));
        $this->notify($this->answer('OK'));

        self::assertSame(1, $this->notesOf($order));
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
    private function answer(string $status, array $extra = [], bool $signed = true, ?int $names = null): string
    {
        $fields = [
            'PayID' => 'a1b2c3d4e5f6',
            'TransID' => self::TRANSACTION,
            'mid' => self::MERCHANT_ID,
            'Status' => $status,
            'Code' => 'FAILED' === $status ? '22720040' : '00000000',
        ] + $extra;

        if ($signed) {
            $fields['MAC'] = hash_hmac('sha256', implode('*', [$fields['PayID'], $fields['TransID'], $fields['mid'], $fields['Status'], $fields['Code']]), self::HMAC_KEY);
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
