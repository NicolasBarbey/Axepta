<?php

declare(strict_types=1);

namespace Axepta\Tests\Integration;

use Axepta\Axepta;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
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

    public function testTheKeysPastedWithSpacesAroundThemAreSavedWithout(): void
    {
        $admin = $this->createFixtureFactory()->admin(['password' => 'a-password']);
        // The request the fixture factory leaves on the stack has no session, which the login page needs.
        $requestStack = static::getContainer()->get(RequestStack::class);

        while (($request = $requestStack->getCurrentRequest()) instanceof Request && !$request->hasSession()) {
            $requestStack->pop();
        }

        $login = $this->client->request('GET', '/admin/login');
        $this->client->submit($login->filter('form[action*="checklogin"]')->form([
            'thelia_admin_login[username]' => $admin->getLogin(),
            'thelia_admin_login[password]' => 'a-password',
        ]));

        $page = $this->client->request('GET', '/admin/module/Axepta');
        $form = $page->filter('[data-testid="axepta-config-form"]')->form();

        $this->client->submit($form, [
            'axepta_configuration[hmac]' => "  shop-hmac-key \t",
            'axepta_configuration[crypt_key]' => ' shop-crypt-key  ',
        ]);

        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertSame('shop-hmac-key', Axepta::getConfigValue(Axepta::HMAC));
        self::assertSame('shop-crypt-key', Axepta::getConfigValue(Axepta::CRYPT_KEY));
    }
}
