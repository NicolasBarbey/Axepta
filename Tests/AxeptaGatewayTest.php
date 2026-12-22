<?php

declare(strict_types=1);

namespace Axepta\Tests;

use Axepta\Service\PaymentService;
use Axepta\Util\Axepta as AxeptaPayment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Axepta exchange as the gateway sees it: the encrypted request the shop sends, the encrypted and signed answer
 * it receives. Keys are the public demonstration keys of the Axepta documentation, never the shop's.
 */
final class AxeptaGatewayTest extends TestCase
{
    private const HMAC_KEY = '4n!BmF3_?9oJ2Q*z(iD7q6[RSb5)a]A8';
    private const CRYPT_KEY = 'Tc5*2D_xs7B[6E?w';
    private const MERCHANT_ID = 'BNP_DEMO_AXEPTA';

    /**
     * @return iterable<string, array{float, int}>
     */
    public static function amounts(): iterable
    {
        yield 'truncated by a cast' => [19.99, 1999];
        yield 'small amount' => [0.29, 29];
        yield 'two decimals' => [1.15, 115];
        yield 'round amount' => [42.0, 4200];
    }

    #[DataProvider('amounts')]
    public function testTheAmountSentIsTheOrderTotalInCents(float $total, int $cents): void
    {
        self::assertSame($cents, PaymentService::amountInCents($total));
    }

    public function testTheGatewayReadsTheRequestTheShopEncrypts(): void
    {
        $request = new AxeptaPayment(self::HMAC_KEY);
        $request->setCryptKey(self::CRYPT_KEY);
        $request->setMsgVer('2.0');
        $request->setMerchantID(self::MERCHANT_ID);
        $request->setTransID('17345678901234');
        $request->setAmount(PaymentService::amountInCents(19.99));
        $request->setCurrency('EUR');
        $request->setRefNr(1234);
        $request->setURLNotify('https://shop.test/axepta/notification');
        $request->setReponse('encrypt');
        $request->setOrderDesc('Test:0000');

        $data = $request->getBfishCrypt();

        $gateway = new AxeptaPayment(self::HMAC_KEY);
        $gateway->setCryptKey(self::CRYPT_KEY);
        $gateway->bf_set_key(self::CRYPT_KEY);
        parse_str(rtrim($gateway->decrypt(hex2bin($data)), "\0"), $fields);

        self::assertSame('1999', $fields['Amount']);
        self::assertSame('17345678901234', $fields['TransID']);
        self::assertSame('https://shop.test/axepta/notification', $fields['URLNotify']);
        self::assertSame('Test:0000', $fields['OrderDesc']);
    }

    public function testASignedSuccessfulAnswerIsValidAndSuccessful(): void
    {
        $answer = $this->answerFromTheGateway(status: 'OK', code: '00000000', hmacKey: self::HMAC_KEY);

        self::assertTrue($answer->isValid());
        self::assertTrue($answer->isSuccessful());
        self::assertSame('17345678901234', $answer->getTransID());
    }

    /**
     * The bank fills the last Blowfish block with spaces, right after the MAC.
     */
    public function testAnAnswerPaddedWithSpacesByTheGatewayIsValid(): void
    {
        $answer = $this->answerFromTheGateway(status: 'AUTHORIZED', code: '00000000', hmacKey: self::HMAC_KEY, padding: '   ');

        self::assertTrue($answer->isValid());
        self::assertTrue($answer->isSuccessful());
    }

    public function testAnAnswerSignedWithAnotherKeyIsRejected(): void
    {
        $answer = $this->answerFromTheGateway(status: 'OK', code: '00000000', hmacKey: 'not-the-shop-key');

        self::assertFalse($answer->isValid());
    }

    public function testAnUnencryptedAnswerWithoutTheShopSignatureIsRejected(): void
    {
        $answer = new AxeptaPayment(self::HMAC_KEY);
        $answer->setCryptKey(self::CRYPT_KEY);
        $answer->setResponse([
            'PayID' => 'forged',
            'TransID' => '17345678901234',
            'mid' => self::MERCHANT_ID,
            'Status' => 'OK',
            'Code' => '00000000',
            'MAC' => 'anything',
        ]);

        self::assertTrue($answer->isSuccessful());
        self::assertFalse($answer->isValid());
    }

    public function testARefusedPaymentIsNotSuccessful(): void
    {
        $answer = $this->answerFromTheGateway(status: 'FAILED', code: '0305', hmacKey: self::HMAC_KEY);

        self::assertTrue($answer->isValid());
        self::assertFalse($answer->isSuccessful());
    }

    private function answerFromTheGateway(string $status, string $code, string $hmacKey, string $padding = ''): AxeptaPayment
    {
        $payId = 'a1b2c3d4e5f6';
        $transId = '17345678901234';
        $mac = hash_hmac('sha256', implode('*', [$payId, $transId, self::MERCHANT_ID, $status, $code]), $hmacKey);

        $gateway = new AxeptaPayment($hmacKey);
        $gateway->bf_set_key(self::CRYPT_KEY);
        $plain = http_build_query([
            'PayID' => $payId,
            'TransID' => $transId,
            'mid' => self::MERCHANT_ID,
            'Status' => $status,
            'Code' => $code,
            'Description' => $status,
            'MAC' => $mac,
        ]).$padding;
        $data = bin2hex($gateway->encrypt($gateway->expand($plain)));

        $answer = new AxeptaPayment(self::HMAC_KEY);
        $answer->setCryptKey(self::CRYPT_KEY);
        $answer->setResponse([AxeptaPayment::DATA_FIELD => $data]);

        return $answer;
    }
}
