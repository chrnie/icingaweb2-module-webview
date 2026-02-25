<?php

namespace Icinga\Module\Webview\Forms\Config;

use Icinga\Application\Config;
use Icinga\Web\Form;
use Icinga\Web\Notification;

class ConfirmRemoveForm extends Form
{
    /** @var string The section name to remove */
    private $webviewName = '';

    public function init(): void
    {
        $this->setName('form_webview_remove');
        $this->setSubmitLabel('Remove');
    }

    public function setWebviewName(string $name): self
    {
        $this->webviewName = $name;
        return $this;
    }

    public function createElements(array $formData): void
    {
        $this->addElement('hidden', 'name', [
            'required' => true,
            'value'    => $this->webviewName,
        ]);
    }

    public function onSuccess(): void
    {
        $name   = $this->getValue('name');
        $config = Config::module('webview');

        $config->removeSection($name);
        $config->saveIni();

        Notification::success(sprintf('Web View "%s" has been removed', $name));
        $this->setRedirectUrl('webview/config/index');
    }
}
