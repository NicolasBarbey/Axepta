<?php

declare(strict_types=1);

namespace Axepta\Form;

use Axepta\Axepta;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;
use Thelia\Core\Translation\Translator;
use Thelia\Form\BaseForm;

class ConfigurationForm extends BaseForm
{
    protected function buildForm(): void
    {
        $this->formBuilder
            ->add(
                Axepta::MODE,
                ChoiceType::class,
                [
                    'constraints' => [new NotBlank()],
                    'required' => true,
                    'choices' => [
                        'Test' => 'TEST',
                        'Production' => 'PRODUCTION',
                    ],
                    'label' => $this->trans('Mode de fonctionnement', []),
                    'data' => Axepta::getConfigValue(Axepta::MODE),
                ]
            )
            ->add(
                Axepta::MERCHANT_ID,
                TextType::class,
                [
                    'constraints' => [new NotBlank()],
                    'required' => true,
                    'label' => $this->trans('Merchant ID'),
                    'data' => Axepta::getConfigValue(Axepta::MERCHANT_ID, 'BNP_DEMO_AXEPTA'),
                ]
            )
            ->add(Axepta::HMAC, PasswordType::class, $this->secretOptions(Axepta::HMAC, 'HMAC key'))
            ->add(Axepta::CRYPT_KEY, PasswordType::class, $this->secretOptions(Axepta::CRYPT_KEY, 'Blowfish encryption key'))
            ->add(
                Axepta::ALLOWED_IP_LIST,
                TextareaType::class,
                [
                    'required' => false,
                    'label' => $this->trans('Allowed IPs in test mode'),
                    'data' => Axepta::getConfigValue(Axepta::ALLOWED_IP_LIST),
                    'label_attr' => [
                        'for' => Axepta::ALLOWED_IP_LIST,
                        'help' => $this->trans(
                            'List of IP addresses allowed to use this payment on the front-office when in test mode (your current IP is %ip). One address per line',
                            ['%ip' => $this->getRequest()->getClientIp()]
                        ),
                        'rows' => 3,
                    ],
                ]
            )
            ->add(
                Axepta::MINIMUM_AMOUNT,
                NumberType::class,
                [
                    'constraints' => [
                        new NotBlank(),
                        new GreaterThanOrEqual(['value' => 0]),
                    ],
                    'required' => true,
                    'label' => $this->trans('Minimum order total'),
                    'data' => Axepta::getConfigValue(Axepta::MINIMUM_AMOUNT, '0'),
                    'label_attr' => [
                        'for' => 'minimum_amount',
                        'help' => $this->trans('Minimum order total in the default currency for which this payment method is available. Enter 0 for no minimum'),
                    ],
                    'attr' => [
                        'step' => 'any',
                    ],
                ]
            )
            ->add(
                Axepta::MAXIMUM_AMOUNT,
                NumberType::class,
                [
                    'constraints' => [
                        new NotBlank(),
                        new GreaterThanOrEqual(['value' => 0]),
                    ],
                    'required' => true,
                    'label' => $this->trans('Maximum order total'),
                    'data' => Axepta::getConfigValue(Axepta::MAXIMUM_AMOUNT, '0'),
                    'label_attr' => [
                        'for' => 'maximum_amount',
                        'help' => $this->trans('Maximum order total in the default currency for which this payment method is available. Enter 0 for no maximum'),
                    ],
                    'attr' => [
                        'step' => 'any',
                    ],
                ]
            )
            ->add(
                Axepta::SEND_CONFIRMATION_MESSAGE_ONLY_IF_PAID,
                CheckboxType::class,
                [
                    'value' => 1,
                    'required' => false,
                    'label' => $this->trans('Send order confirmation on payment success'),
                    'data' => (bool) Axepta::getConfigValue(Axepta::SEND_CONFIRMATION_MESSAGE_ONLY_IF_PAID, '1'),
                    'label_attr' => [
                        'help' => $this->trans(
                            'If checked, the order confirmation message is sent to the customer only when the payment is successful. The order notification is always sent to the shop administrator'
                        ),
                    ],
                ]
            )
            ->add(
                Axepta::PAYMENT_FEATURE,
                ChoiceType::class,
                [
                    'constraints' => [new NotBlank()],
                    'required' => true,
                    'choices' => [
                        $this->trans('Unique payment') => Axepta::PAYMENT_FEATURE_UNIQUE,
                        // Not yet supported
                        // $this->trans('Fixed amount subscription') => Axepta::PAYMENT_FEATURE_FIXED_AMOUNT_SUBSCRIPTION,
                        $this->trans('Variable amount subscription') => Axepta::PAYMENT_FEATURE_VARIABLE_AMOUNT_SUBSCRIPTION,
                    ],
                    'label' => $this->trans('Active payment feature'),
                    'data' => Axepta::getConfigValue(Axepta::PAYMENT_FEATURE),
                ]
            )
            ->add(
                Axepta::LOG_AXCEPTA_RESPONSE,
                CheckboxType::class,
                [
                    'value' => 1,
                    'required' => false,
                    'label' => $this->trans('Log Axcepta request content (for debug purposes only)'),
                    'data' => (bool) Axepta::getConfigValue(Axepta::LOG_AXCEPTA_RESPONSE, ''),
                    'label_attr' => [
                        'help' => $this->trans(
                            'If checked, Axcepta request content will be logged in Thelia log file. Warning, this data may contain confidential information'
                        ),
                    ],
                ]
            )

        ;
    }

    /** @return array<string, mixed> */
    private function secretOptions(string $name, string $label): array
    {
        $stored = '' !== (string) Axepta::getConfigValue($name, '');

        return [
            'constraints' => $stored ? [] : [new NotBlank()],
            'required' => !$stored,
            'label' => $this->trans($label),
            'attr' => ['autocomplete' => 'new-password'],
            // PasswordType keeps the spaces pasted around a key, which then signs nothing the bank accepts.
            'trim' => true,
            'label_attr' => [
                'help' => $stored ? $this->trans('Leave empty to keep the stored key') : null,
            ],
        ];
    }

    public static function getName(): string
    {
        return 'axepta_configuration';
    }

    /** @param array<string, mixed> $params */
    protected function trans(string $str, array $params = []): string
    {
        return Translator::getInstance()->trans($str, $params, Axepta::DOMAIN_NAME);
    }
}
