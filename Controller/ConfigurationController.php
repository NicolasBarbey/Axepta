<?php

declare(strict_types=1);

namespace Axepta\Controller;

use Axepta\Axepta;
use Axepta\Form\ConfigurationForm;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Controller\Admin\BaseAdminController;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Translation\Translator;
use Thelia\Form\Exception\FormValidationException;
use Thelia\Tools\URL;

class ConfigurationController extends BaseAdminController
{
    #[Route('/admin/module/axepta/configure', name: 'axepta.configure', methods: ['POST'])]
    public function configure(): Response
    {
        if (null !== $response = $this->checkAuth(AdminResources::MODULE, 'Axepta', AccessManager::UPDATE)) {
            return $response;
        }

        $configurationForm = $this->createForm(ConfigurationForm::getName());

        try {
            $form = $this->validateForm($configurationForm, 'POST');

            foreach ($form->getData() as $name => $value) {
                if (\in_array($name, [Axepta::HMAC, Axepta::CRYPT_KEY], true) && '' === (string) $value) {
                    continue;
                }

                if (\is_array($value)) {
                    $value = implode(';', $value);
                }

                Axepta::setConfigValue($name, \is_bool($value) ? (int) $value : $value);
            }

            $this->adminLogAppend('axepta.configuration.message', AccessManager::UPDATE, 'Axepta configuration updated');

            /** @var Session $session */
            $session = $this->getSession();
            $session->getFlashBag()->add(
                'success',
                Translator::getInstance()->trans('Configuration saved', [], Axepta::DOMAIN_NAME)
            );

            $route = 'close' === $this->getRequest()->get('save_mode') ? '/admin/modules' : '/admin/module/Axepta';

            return $this->generateRedirect(URL::getInstance()->absoluteUrl($route));
        } catch (FormValidationException $exception) {
            $errorMessage = $this->createStandardFormValidationErrorMessage($exception);
        } catch (\Exception $exception) {
            $errorMessage = $exception->getMessage();
        }

        $this->setupFormErrorContext(
            Translator::getInstance()->trans('Axepta configuration', [], Axepta::DOMAIN_NAME),
            $errorMessage,
            $configurationForm,
            $exception
        );

        return $this->generateRedirect(URL::getInstance()->absoluteUrl('/admin/module/Axepta'));
    }
}
