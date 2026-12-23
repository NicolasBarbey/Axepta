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

namespace Axepta\Util;

/**
 * @phpstan-consistent-constructor
 *
 * @method void  setMsgVer(mixed $value)
 * @method void  setMerchantID(mixed $value)
 * @method void  setCurrency(mixed $value)
 * @method void  setRefNr(mixed $value)
 * @method void  setURLBack(mixed $value)
 * @method void  setLanguage(mixed $value)
 * @method void  setUserData(mixed $value)
 * @method void  setBillToCustomer(mixed $value)
 * @method void  setCredentialOnFile(mixed $value)
 * @method void  setSchemeReferenceID(mixed $value)
 * @method void  setCard(mixed $value)
 * @method void  setOrderDesc(mixed $value)
 * @method mixed getLen()
 * @method mixed getMerchantID()
 * @method mixed getTransID()
 */
class Axepta extends Blowfish
{
    public const PAYSSL = 'https://paymentpage.axepta.bnpparibas/payssl.aspx';
    public const DIRECT = 'https://paymentpage.axepta.bnpparibas/direct.aspx';

    public const DIRECT3D = 'https://paymentpage.axepta.bnpparibas/direct3d.aspx';
    public const CAPTURE = 'https://paymentpage.axepta.bnpparibas/capture.aspx';
    public const CREDIT = 'https://paymentpage.axepta.bnpparibas/credit.aspx';

    public const INSTALMENT = 'INSTALMENT';

    public const DEMO_HMAC_KEY = '4n!BmF3_?9oJ2Q*z(iD7q6[RSb5)a]A8';

    public const UNUSABLE_KEY_MESSAGE = 'the HMAC key of the module configuration is empty, or is the public demonstration key while the module is in production mode.';

    private mixed $secretKey = null;

    private mixed $cryptKey = null;

    private string $pspURL = self::PAYSSL;

    /** @var array<string, mixed> */
    public array $parameters = [];

    /** Axepta fields **/
    /** @var list<string> */
    private array $pspFields = [
        'MsgVer',
        'Debug',
        'PayID',
        'TransID',
        'MerchantID',
        'Amount',
        'Currency',
        'MAC',

        'RefNr',
        'Amount3D',
        'URLSuccess',
        'URLFailure',
        'URLNotify',
        'Response',
        'UserData',
        'Capture',
        'OrderDesc',
        'ReqID',
        'Plain',
        'Custom',
        'expirationTime',
        'AccVerify',
        'RTF',
        'ChDesc',

        'Len',
        'Data',

        'Template',
        'Language',
        'Background',
        'URLBack',
        'CCSelect',

        'MID',
        'mid',
        'refnr',
        'XID',
        'Status',
        'Description',
        'Code',
        'PCNr',
        'CCNr',
        'CCCVC',
        'CCBrand',
        'CCExpiry',
        'TermURL',
        'UserAgent',
        'HTTPAccept',
        'AboID',
        'ACSXID',
        'MaskedPan',
        'CAVV',
        'ECI',
        'DDD',
        'Type',
        'Plain',
        'Custom',
        'CustomField1', 'CustomField2', 'CustomField3', 'CustomField4', 'CustomField5', 'CustomField6', 'CustomField7',
        'CustomField8', 'CustomField9', 'CustomField10', 'CustomField11', 'CustomField12', 'CustomField13', 'CustomField14',
        'MsgVer',
        'credentialOnFile', 'threeDSPolicy', 'schemeReferenceID', 'Card',
        'billToCustomer',
    ];
    /** Axepta request hmac fields **/
    /** @var list<string> */
    private array $QHMACFields = [
        'PayID', 'TransID', 'MerchantID', 'Amount', 'Currency',
    ];
    /** Axepta response hmac fields **/
    /** @var list<string> */
    private array $RHMACFields = [
        'PayID', 'TransID', 'MerchantID', 'Status', 'Code',
    ];

    /** Axepta blowfish crypt fields **/
    /** @var list<string> */
    private array $BfishFields = [
        'PayID', 'TransID', 'Amount', 'Currency', 'MAC',
        'RefNr', 'Amount3D', 'URLSuccess', 'URLFailure', 'URLNotify', 'Response', 'UserData', 'Capture', 'OrderDesc', 'ReqID',
        'Plain', 'Custom', 'expirationTime', 'AccVerify', 'RTF', 'ChDesc',
        'MID', 'XID', 'Status', 'Description', 'Code', 'PCNr', 'CCNr', 'CCCVC', 'CCBrand', 'CCExpiry', 'TermURL', 'UserAgent',
        'HTTPAccept', 'AboID', 'ACSXID', 'MaskedPan', 'CAVV', 'ECI', 'DDD', 'Type', 'Plain', 'Custom', 'MsgVer',
        'credentialOnFile', 'threeDSPolicy', 'schemeReferenceID', 'Card',
        // 'CustomField1','CustomField2','CustomField3','CustomField4','CustomField5','CustomField6','CustomField7',
        // 'CustomField8','CustomField9','CustomField10','CustomField11','CustomField12','CustomField13','CustomField14'
    ];

    /** Axepta request required fields **/
    /** @var list<string> */
    private array $requiredFields = [
        // 'MerchantID', 'TransID', 'Amount', 'Currency','URLSuccess','URLFailure','URLNotify','OrderDesc'
        'MerchantID', 'TransID', 'Amount', 'Currency', 'OrderDesc',
    ];

    /** @var list<string> */
    public array $allowedlanguages = [
        'nl', 'fr', 'de', 'it', 'es', 'cy', 'en',
    ];

    public function __construct(mixed $secret)
    {
        $this->secretKey = $secret;				// HMAC key
    }

    public function setCryptKey(mixed $secret): void
    {
        $this->cryptKey = $secret;				// blowfish crypt key
    }

    /** hack to retrieve response field **/
    public function setReponse(mixed $encrypt = 'encrypt'): void
    {
        $this->parameters['Response'] = $encrypt;
    }

    /** HMAC compute and store in MAC field**/
    /** @param list<string> $parameters */
    public function shaCompose(array $parameters): string
    {
        return $this->parameters['MAC'] = $this->sign($parameters);
    }

    /** @param list<string> $parameters */
    private function sign(array $parameters): string
    {
        // compose SHA string
        $shaString = '';
        foreach ($parameters as $key) {
            $shaString .= (string) ($this->parameters[$key] ?? '');
            $shaString .= (array_search($key, $parameters) != (\count($parameters) - 1)) ? '*' : '';
        }
        return hash_hmac('sha256', $shaString, (string) $this->secretKey);
    }

    public function getShaSign(): string
    {
        $this->validate();

        return $this->shaCompose($this->QHMACFields);
    }

    /** @param list<string> $parameters */
    public function BfishCompose(array $parameters): string
    {
        // compose Blowfish hex string
        $blowfishString = '';

        foreach ($parameters as $key) {
            if (\array_key_exists($key, $this->parameters) && !empty($this->parameters[$key])) {
                $value = $this->parameters[$key];
                $blowfishString .= $key.'='.$value.'&';
            }
        }

        $blowfishString = rtrim($blowfishString, '&');

        $this->parameters['Debug'] = $blowfishString;
        $this->parameters['Len'] = \strlen($blowfishString);

        $plaintext = $this->expand($blowfishString);
        $this->bf_set_key($this->cryptKey);
        $this->parameters[self::DATA_FIELD] = bin2hex($this->encrypt($plaintext));

        return $this->parameters[self::DATA_FIELD];
    }

    public function getBfishCrypt(): string
    {
        $this->validate();

        return $this->BFishCompose($this->BfishFields);
    }

    public function getUrl(): string
    {
        return $this->pspURL;
    }

    public function setUrl(mixed $pspUrl): void
    {
        $this->validateUri($pspUrl);
        $this->pspURL = $pspUrl;
    }

    public function setURLSuccess(mixed $url): void
    {
        $this->validateUri($url);
        $this->parameters['URLSuccess'] = $url;
    }

    public function setURLFailure(mixed $url): void
    {
        $this->validateUri($url);
        $this->parameters['URLFailure'] = $url;
    }

    public function setURLNotify(mixed $url): void
    {
        $this->validateUri($url);
        $this->parameters['URLNotify'] = $url;
    }

    public function setTransID(mixed $transactionReference): void
    {
        if (preg_match('/[^a-zA-Z0-9_-]/', $transactionReference)) {
            throw new \InvalidArgumentException('TransactionReference cannot contain special characters');
        }
        $this->parameters['TransID'] = $transactionReference;
    }

    /**
     * Set amount in cents, eg EUR 12.34 is written as 1234.
     */
    public function setAmount(mixed $amount): void
    {
        if (!\is_int($amount)) {
            throw new \InvalidArgumentException('Integer expected. Amount is always in cents');
        }
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Amount must be a positive number');
        }
        $this->parameters['Amount'] = $amount;
    }

    public function setCaptureDay(mixed $number): void
    {
        if (\strlen($number) > 2) {
            throw new \InvalidArgumentException('captureDay is too long');
        }
        $this->parameters['captureDay'] = $number;
    }

    // Methodes liees a la lutte contre la fraude

    public function setFraudDataBypass3DS(mixed $value): void
    {
        if (\strlen($value) > 128) {
            throw new \InvalidArgumentException('fraudData.bypass3DS is too long');
        }
        $this->parameters['fraudData.bypass3DS'] = $value;
    }

    // Methodes liees au paiement one-click

    public function setMerchantWalletId(mixed $wallet): void
    {
        if (\strlen($wallet) > 21) {
            throw new \InvalidArgumentException('merchantWalletId is too long');
        }
        $this->parameters['merchantWalletId'] = $wallet;
    }

    public function setPaymentPattern(mixed $paymentPattern): void
    {
        $this->parameters['paymentPattern'] = $paymentPattern;
    }

    /**
     * @param list<mixed> $args
     */
    public function __call(string $method, array $args): mixed
    {
        if ('set' === substr($method, 0, 3)) {
            // $field = lcfirst(substr($method, 3));
            $field = substr($method, 3);
            if (\in_array($field, $this->pspFields)) {
                $this->parameters[$field] = $args[0];

                return null;
            }

            $field = lcfirst($field);
            if (\in_array($field, $this->pspFields)) {
                $this->parameters[$field] = $args[0];

                return null;
            }
        }
        if ('get' === substr($method, 0, 3)) {
            $field = substr($method, 3);
            if (\array_key_exists($field, $this->parameters)) {
                return $this->parameters[$field];
            }

            $field = lcfirst($field);
            if (\array_key_exists($field, $this->parameters)) {
                return $this->parameters[$field];
            }
        }

        throw new \BadMethodCallException("Unknown method $method");
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->parameters;
    }

    public function toParameterString(): string
    {
        $parameterString = '';
        foreach ($this->parameters as $key => $value) {
            $parameterString .= $key.'='.$value;
            $parameterString .= (array_search($key, array_keys($this->parameters)) != (\count($this->parameters) - 1)) ? '|' : '';
        }

        return $parameterString;
    }

    /** @param array<string, mixed> $parameters */
    public static function createFromArray(mixed $shaComposer, array $parameters): static
    {
        $instance = new static($shaComposer);
        foreach ($parameters as $key => $value) {
            $instance->{"set$key"}($value);
        }

        return $instance;
    }

    public function validate(): void
    {
        foreach ($this->requiredFields as $field) {
            if (empty($this->parameters[$field])) {
                throw new \RuntimeException($field.' can not be empty');
            }
        }
    }

    protected function validateUri(mixed $uri): void
    {
        if (!filter_var($uri, \FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('Uri is not valid');
        }
        if (\strlen($uri) > 200) {
            throw new \InvalidArgumentException('Uri is too long');
        }
    }

    // Traitement des reponses d'Axepta
    // -----------------------------------

    /** @var string */
    public const SHASIGN_FIELD = 'MAC';

    /** @var string */
    public const DATA_FIELD = 'Data';

    private const ANSWER_FIELDS = [
        'Data', 'MAC', 'PayID', 'TransID', 'MerchantID', 'Status', 'Code', 'Description', 'Amount', 'Currency',
        'PCNr', 'CCExpiry', 'CCBrand', 'CardHolder', 'schemeReferenceID', 'card',
    ];

    /** @param array<string, mixed> $httpRequest */
    public function setResponse(array $httpRequest): void
    {
        // use lowercase internally
        // $httpRequest = array_change_key_case($httpRequest, CASE_UPPER);

        // set sha sign
        // $this->shaSign = $this->extractShaSign($httpRequest);

        // filter request for Sips parameters
        $this->parameters = $this->filterRequestParameters($httpRequest);
    }

    private ?string $dataString = null;

    /**
     * Filter http request parameters.
     */
    /**
     * @param array<string, mixed> $httpRequest
     *
     * @return array<string, mixed>
     */
    private function filterRequestParameters(array $httpRequest): array
    {
        $parameters = $this->parameters;
        $request = $this->withKnownNames(array_filter($httpRequest, \is_scalar(...)));

        if ('' === (string) ($request[self::DATA_FIELD] ?? '')) {
            $parameters['Debug'] = implode('&', $request);

            return array_merge($parameters, $request);
        }

        $data = (string) $request[self::DATA_FIELD];

        if (!ctype_xdigit($data) || 0 !== \strlen($data) % 16) {
            throw new \InvalidArgumentException('The Data parameter is not an encrypted answer.');
        }

        $parameters[self::DATA_FIELD] = $data;
        $this->bf_set_key($this->cryptKey);
        // The last Blowfish block is padded, with NUL bytes by expand() and with spaces by the bank: the padding
        // would end the last value, the MAC, and fail its check.
        $this->dataString = rtrim($this->decrypt(hex2bin($data)), "\0 ");
        $parameters['Debug'] = $this->dataString;
        $answer = [];

        foreach (explode('&', $this->dataString) as $pair) {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $answer[$name] = $value;
        }

        return array_merge($parameters, $this->withKnownNames($answer));
    }

    /**
     * The bank asks not to rely on the case of the field names.
     *
     * @param array<array-key, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function withKnownNames(array $fields): array
    {
        $names = ['mid' => 'MerchantID'];

        foreach (self::ANSWER_FIELDS as $field) {
            $names[strtolower($field)] = $field;
        }

        $known = [];

        foreach ($fields as $name => $value) {
            $known[$names[strtolower((string) $name)] ?? (string) $name] = $value;
        }

        return $known;
    }

    public function getSeal(): ?string
    {
        // the sign is never stored: the MAC is checked by isValid()
        return null;
    }

    /** @param array<string, mixed> $parameters */
    private function extractShaSign(array $parameters): mixed
    {
        if (!\array_key_exists(self::SHASIGN_FIELD, $parameters) || '' == $parameters[self::SHASIGN_FIELD]) {
            throw new \InvalidArgumentException('SHASIGN parameter not present in parameters.');
        }

        return $parameters[self::SHASIGN_FIELD];
    }

    public function isSigned(): bool
    {
        return '' !== (string) ($this->parameters[self::SHASIGN_FIELD] ?? '');
    }

    public static function isKeyUsable(?string $key, bool $isTestMode): bool
    {
        return '' !== trim((string) $key) && ($isTestMode || self::DEMO_HMAC_KEY !== $key);
    }

    public function isValid(): bool
    {
        return $this->isSigned()
            && '' !== (string) $this->secretKey
            && hash_equals($this->sign($this->RHMACFields), strtolower((string) $this->parameters[self::SHASIGN_FIELD]));
    }

    /**
     * Retrieves a response parameter.
     *
     * @throws \InvalidArgumentException
     */
    public function getParam(string $key): mixed
    {
        if (method_exists($this, 'get'.$key)) {
            return $this->{'get'.$key}();
        }

        // always use uppercase
        // $key = strtoupper($key);
        // $parameters = array_change_key_case($this->parameters,CASE_UPPER);
        $parameters = $this->parameters;
        if (!\array_key_exists($key, $parameters)) {
            throw new \InvalidArgumentException('Parameter '.$key.' does not exist.');
        }

        return $parameters[$key];
    }

    /**
     * @return int Amount in cents
     */
    public function getAmount(): int
    {
        $value = trim($this->parameters['Amount']);

        return (int) $value;
    }

    public function isSuccessful(): bool
    {
        return \in_array($this->parameters['Status'] ?? null, ['OK', 'AUTHORIZED'], true);
    }

    public function isFailed(): bool
    {
        return 'FAILED' === ($this->parameters['Status'] ?? null);
    }

    public function getDataString(): ?string
    {
        return $this->dataString;
    }
}
