<?php

declare(strict_types=1);

namespace Axepta\Tests\Integration;

use Axepta\Axepta;
use Thelia\Model\OrderQuery;
use Thelia\Test\WebIntegrationTestCase;

final class PaymentPagesTest extends WebIntegrationTestCase
{
    public function testAMalformedNotificationIsRefused(): void
    {
        $this->client->request('POST', '/axepta/notification', ['Data' => 'not-hexadecimal']);

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    public function testANotificationForAnUnknownTransactionIsRefused(): void
    {
        $this->client->request('GET', '/axepta/notification', ['TransID' => 'unknown']);

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    public function testAVisitorWhoDoesNotOwnTheOrderCancelsNothing(): void
    {
        $factory = $this->createFixtureFactory();
        $order = $factory->order(overrides: ['paymentModuleCode' => 'Axepta']);

        $this->client->request('GET', '/axepta/cancel/'.$order->getId());

        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertTrue(OrderQuery::create()->findPk($order->getId())->isNotPaid());
    }

    public function testTheFailurePageShowsItsOwnMessageForAnUnsignedAnswer(): void
    {
        $factory = $this->createFixtureFactory();
        $order = $factory->order(overrides: ['paymentModuleCode' => 'Axepta']);
        $order->setTransactionRef('forged-return')->save();
        Axepta::setConfigValue(Axepta::HMAC, 'shop-key');

        $this->client->request('GET', '/axepta/return', [
            'TransID' => 'forged-return',
            'Status' => 'FAILED',
            'Description' => 'call-this-number',
            'MAC' => 'forged',
        ]);

        $location = (string) $this->client->getResponse()->headers->get('Location');

        self::assertStringContainsString((string) $order->getId(), $location);
        self::assertStringNotContainsString('call-this-number', $location);
    }
}
