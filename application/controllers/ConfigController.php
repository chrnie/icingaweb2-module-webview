<?php

namespace Icinga\Module\Webview\Controllers;

use Icinga\Application\Config;
use Icinga\Exception\NotFoundError;
use Icinga\Module\Webview\Forms\Config\ConfirmRemoveForm; // library/Webview/Forms/Config/
use Icinga\Module\Webview\Forms\Config\WebviewForm;      // library/Webview/Forms/Config/
use Icinga\Web\Controller;

class ConfigController extends Controller
{
    public function init(): void
    {
        $this->assertPermission('config/modules');
    }

    /**
     * Lists all configured web views.
     */
    public function indexAction(): void
    {
        $this->view->webviews = Config::module('webview');
    }

    /**
     * Add or edit a web view.
     * GET  ?name=<name>  – shows pre-filled edit form
     * GET  (no name)     – shows blank create form
     * POST               – saves the form
     */
    public function editAction(): void
    {
        $name = $this->params->get('name');
        $form = new WebviewForm();

        if ($name !== null) {
            $config = Config::module('webview');

            if (!$config->hasSection($name)) {
                throw new NotFoundError('Web View "%s" not found', $name);
            }

            $existingData = [];
            foreach ($config->getSection($name) as $key => $value) {
                $existingData[$key] = $value;
            }

            $form->setEditMode($name, $existingData);
            $form->populate(array_merge($existingData, ['name' => $name]));
        }

        $form->handleRequest();

        $this->view->form     = $form;
        $this->view->editName = $name;
    }

    /**
     * Confirms and executes the removal of a web view.
     */
    public function removeAction(): void
    {
        $name   = $this->params->getRequired('name');
        $config = Config::module('webview');

        if (!$config->hasSection($name)) {
            throw new NotFoundError('Web View "%s" not found', $name);
        }

        $form = (new ConfirmRemoveForm())->setWebviewName($name);
        $form->handleRequest();

        $this->view->form  = $form;
        $this->view->name  = $name;
        $this->view->label = $config->getSection($name)->get('label', $name);
    }
}
