<?php

namespace Icinga\Module\Webview\Forms\Config;

use Icinga\Application\Config;
use Icinga\Web\Form;
use Icinga\Web\Notification;

class WebviewForm extends Form
{
    /** @var string|null Section name when editing an existing view, null when creating */
    private $editName = null;

    /** @var array Existing config values when in edit mode */
    private $existingData = [];

    public function init(): void
    {
        $this->setName('form_webview_edit');
        $this->setSubmitLabel('Save');
    }

    /**
     * Switches the form into edit mode for an existing web view.
     *
     * @param string $name         The section name (INI key)
     * @param array  $existingData Current config values for pre-population
     */
    public function setEditMode(string $name, array $existingData): self
    {
        $this->editName     = $name;
        $this->existingData = $existingData;
        return $this;
    }

    public function createElements(array $formData): void
    {
        if ($this->editName === null) {
            // Create mode: name is user-supplied
            $this->addElement('text', 'name', [
                'label'       => 'Name',
                'required'    => true,
                'description' => 'Unique identifier — letters, digits, hyphens, underscores',
                'validators'  => [
                    ['Regex', false, [
                        'pattern'  => '/^[a-zA-Z0-9_-]+$/',
                        'messages' => [
                            \Zend_Validate_Regex::NOT_MATCH =>
                                'Only letters, digits, hyphens and underscores are allowed',
                        ],
                    ]],
                ],
            ]);
        } else {
            // Edit mode: name is fixed, show as read-only
            $this->addElement('text', 'name_display', [
                'label'    => 'Name',
                'value'    => $this->editName,
                'disabled' => 'disabled',
            ]);
            $this->addElement('hidden', 'name', ['value' => $this->editName]);
        }

        $this->addElement('text', 'label', [
            'label'       => 'Label',
            'required'    => true,
            'description' => 'Display name shown in the sidebar navigation',
        ]);

        $this->addElement('text', 'url', [
            'label'       => 'URL',
            'required'    => true,
            'description' => 'Base URL of the target application (e.g. https://grafana.internal:3000)',
        ]);

        $this->addElement('checkbox', 'verify_ssl', [
            'label'       => 'Verify SSL certificate',
            'description' => 'Disable only for self-signed certificates in isolated lab environments',
        ]);

        $this->addElement('text', 'auth', [
            'label'       => 'HTTP Basic Auth',
            'description' => 'Optional: user:password — leave blank when editing to keep the existing value',
        ]);

        $this->addElement('text', 'groups', [
            'label'       => 'Restrict to groups',
            'description' => 'Comma-separated Icinga Web 2 group names. '
                           . 'Leave empty to allow all authenticated users.',
        ]);
    }

    public function onSuccess()
    {
        $name   = $this->getValue('name');
        $config = Config::module('webview');

        // Guard against accidental overwrites when creating
        if ($this->editName === null && $config->hasSection($name)) {
            Notification::error(sprintf('A web view named "%s" already exists', $name));
            return;
        }

        $data = [
            'label'      => $this->getValue('label'),
            'url'        => rtrim((string) $this->getValue('url'), '/'),
            'verify_ssl' => $this->getValue('verify_ssl') ? '1' : '0',
        ];

        $auth = trim((string) $this->getValue('auth'));
        if ($auth !== '') {
            $data['auth'] = $auth;
        } elseif ($this->editName !== null && isset($this->existingData['auth'])) {
            // Preserve existing credentials when the field is left blank
            $data['auth'] = $this->existingData['auth'];
        }

        $groups = trim((string) $this->getValue('groups'));
        if ($groups !== '') {
            $data['groups'] = $groups;
        }

        $config->setSection($name, $data);
        $config->saveIni();

        Notification::success(
            $this->editName === null
                ? sprintf('Web View "%s" has been created', $name)
                : sprintf('Web View "%s" has been updated', $name)
        );

        $this->setRedirectUrl('webview/config/index');
    }
}
