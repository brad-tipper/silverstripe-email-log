<?php

namespace BradTipper\EmailLog\Admin;

use BradTipper\EmailLog\Model\EmailLogEntry;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig;

/**
 * Read-only CMS section. Each configured view is a tab with its own GridField.
 */
class EmailLogAdmin extends ModelAdmin
{
    private static string $url_segment = 'email-log';

    private static string $menu_title = 'Email log';

    private static array $managed_models = [
        EmailLogEntry::class,
    ];

    public $showImportForm = false;

    public function getManagedModels()
    {
        $models = [];
        foreach ($this->views() as $key => $view) {
            $models[$key] = [
                'dataClass' => EmailLogEntry::class,
                'title' => $view['title'] ?? ucfirst($key),
            ];
        }
        return $models;
    }

    public function getList()
    {
        $view = $this->currentView();
        $list = EmailLogEntry::get();
        if (!empty($view['filters'])) {
            $list = $list->filter($view['filters']);
        }
        if (!empty($view['sort'])) {
            $list = $list->sort($view['sort']);
        }
        $this->extend('updateList', $list);

        return $list;
    }

    public function getExportFields()
    {
        return EmailLogGrid::exportColumns();
    }

    protected function getGridFieldConfig(): GridFieldConfig
    {
        $config = EmailLogGrid::config($this->config()->get('page_length'));

        if ($export = EmailLogGrid::exportButton()) {
            $config->addComponent($export);
        }

        $this->extend('updateGridFieldConfig', $config);

        return $config;
    }

    protected function getGridField(): GridField
    {
        $grid = parent::getGridField();
        EmailLogGrid::apply(
            $grid,
            EmailLogGrid::columns($this->currentView()['columns'] ?? null),
            $this->getExportFields()
        );

        return $grid;
    }

    private function views(): array
    {
        $views = array_filter($this->config()->get('views') ?? [], 'is_array');
        // ModelAdmin needs at least one tab
        return $views ?: ['all' => ['title' => 'All emails']];
    }

    private function currentView(): array
    {
        return $this->views()[$this->modelTab] ?? [];
    }
}
