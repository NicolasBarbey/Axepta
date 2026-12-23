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

namespace Axepta;

use Axepta\Service\PaymentService;
use Axepta\Util\Axepta as AxeptaPayment;
use Propel\Runtime\Connection\ConnectionInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Response;
use Thelia\Core\Install\Database;
use Thelia\Log\Tlog;
use Thelia\Model\Order;
use Thelia\Module\AbstractPaymentModule;

class Axepta extends AbstractPaymentModule
{
    public const DOMAIN_NAME = 'axepta';

    public const MERCHANT_ID = 'merchant_id';
    public const HMAC = 'hmac';
    public const CRYPT_KEY = 'crypt_key';
    public const MODE = 'run_mode';
    public const ALLOWED_IP_LIST = 'allowed_ip_list';
    public const MINIMUM_AMOUNT = 'minimum_amount';
    public const MAXIMUM_AMOUNT = 'maximum_amount';
    public const LOG_AXCEPTA_RESPONSE = 'log_axcepta_response';

    public const PAYMENT_FEATURE = 'active_payment_feature';

    public const PAYMENT_FEATURE_UNIQUE = 'unique';
    public const PAYMENT_FEATURE_FIXED_AMOUNT_SUBSCRIPTION = 'fixed_subscription';
    public const PAYMENT_FEATURE_VARIABLE_AMOUNT_SUBSCRIPTION = 'variable_subscription';

    public const SEND_CONFIRMATION_MESSAGE_ONLY_IF_PAID = 'send_confirmation_message_only_if_paid';

    public const AXCEPTA_CREATE_PAYMENT_EVENT = 'axepta.axcepta_create_payment_event';

    public static function isSubscriptionMode(): bool
    {
        return \in_array(self::getConfigValue(self::PAYMENT_FEATURE), [
            self::PAYMENT_FEATURE_VARIABLE_AMOUNT_SUBSCRIPTION,
            self::PAYMENT_FEATURE_FIXED_AMOUNT_SUBSCRIPTION,
        ], true);
    }

    public static function isUniqueMode(): bool
    {
        return self::PAYMENT_FEATURE_UNIQUE === self::getConfigValue(self::PAYMENT_FEATURE);
    }

    public function pay(Order $order): ?Response
    {
        /** @var PaymentService $paymentService */
        $paymentService = $this->getContainer()->get(PaymentService::class);

        [$paymentRequest, $data] = $paymentService->createPaymentData($order);

        $order
            ->setTransactionRef((string) $paymentRequest->getTransID())
            ->save();

        return $this->generateGatewayFormResponse($order, $paymentRequest->getUrl(), $data);
    }

    public function isValidPayment(): bool
    {
        $paymentFeature = self::getConfigValue(self::PAYMENT_FEATURE);
        $hmac = self::getConfigValue(self::HMAC);
        $merchantId = self::getConfigValue(self::MERCHANT_ID);
        $cryptKey = self::getConfigValue(self::CRYPT_KEY);
        $mode = self::getConfigValue(self::MODE);

        if ((null === $paymentFeature || null === $hmac || null === $merchantId || null === $cryptKey) && 'TEST' !== $mode) {
            Tlog::getInstance()->error('Axepta module is not properly configured, some configuration data are missing.');

            return false;
        }

        if (!self::hasUsableKey()) {
            Tlog::getInstance()->error('Axepta payment is not available: '.AxeptaPayment::UNUSABLE_KEY_MESSAGE);

            return false;
        }

        if ('TEST' === $mode && !$this->isClientAllowedInTestMode()) {
            return false;
        }

        return $this->checkMinMaxAmount(self::MINIMUM_AMOUNT, self::MAXIMUM_AMOUNT);
    }

    public static function hasUsableKey(): bool
    {
        return AxeptaPayment::isKeyUsable(self::getConfigValue(self::HMAC), 'TEST' === self::getConfigValue(self::MODE));
    }

    private function isClientAllowedInTestMode(): bool
    {
        $allowedClientIps = array_map(
            'trim',
            explode("\n", (string) self::getConfigValue(self::ALLOWED_IP_LIST, ''))
        );

        return \in_array('*', $allowedClientIps, true)
            || \in_array($this->getRequest()->getClientIp(), $allowedClientIps, true);
    }

    protected function checkMinMaxAmount(string $minimumKey, string $maximumKey): bool
    {
        $orderTotal = $this->getCurrentOrderTotalAmount();

        $minimumAmount = (float) self::getConfigValue($minimumKey, '0');
        $maximumAmount = (float) self::getConfigValue($maximumKey, '0');

        return $orderTotal > 0
            && ($minimumAmount <= 0 || $orderTotal >= $minimumAmount)
            && ($maximumAmount <= 0 || $orderTotal <= $maximumAmount);
    }

    public static function configureServices(ServicesConfigurator $servicesConfigurator): void
    {
        $servicesConfigurator->load(self::getModuleCode().'\\', __DIR__)
            ->exclude([
                __DIR__.'/I18n',
                __DIR__.'/Config',
                __DIR__.'/Tests',
                __DIR__.'/templates',
                __FILE__,
            ])
            ->autowire(true)
            ->autoconfigure(true);

        // pay() runs on a module instance the core builds itself, whose only way to a service is the container.
        $servicesConfigurator->set(PaymentService::class)
            ->autowire(true)
            ->public();
    }

    public function preActivation(?ConnectionInterface $con = null): bool
    {
        if (!self::getConfigValue('is_initialized', '')) {
            $database = new Database($con);

            $database->insertSql(null, [__DIR__.'/Config/TheliaMain.sql']);

            self::setConfigValue('is_initialized', '1');
        }

        return true;
    }

    /**
     * Plays the SQL files of Config/update/ named after a module version newer than the installed one.
     */
    public function update($currentVersion, $newVersion, ?ConnectionInterface $con = null): void
    {
        $finder = Finder::create()
            ->name('*.sql')
            ->depth(0)
            ->sortByName()
            ->in(__DIR__.'/Config/update');

        $database = new Database($con);

        foreach ($finder as $file) {
            if (version_compare($currentVersion, $file->getBasename('.sql'), '<')) {
                $database->insertSql(null, [$file->getPathname()]);
            }
        }
    }
}
