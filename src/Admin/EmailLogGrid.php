<?php

namespace BradTipper\EmailLog\Admin;

use BradTipper\EmailLog\Model\EmailLogEntry;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordViewer;
use SilverStripe\Forms\GridField\GridFieldDataColumns;
use SilverStripe\Forms\GridField\GridFieldExportButton;
use SilverStripe\Forms\GridField\GridFieldFilterHeader;
use SilverStripe\Forms\GridField\GridFieldPaginator;
use SilverStripe\ORM\DataList;
use SilverStripe\Security\Member;

/**
 * Sets up the read-only grids from the admin's YAML config.
 */
class EmailLogGrid
{
    /**
     * A read-only grid with search.
     */
    public static function config(?int $pageLength = null): GridFieldConfig
    {
        $config = GridFieldConfig_RecordViewer::create($pageLength);
        // The record viewer has no search; the paginator must come after it to count filtered results
        $paginator = $config->getComponentByType(GridFieldPaginator::class);
        $config->removeComponent($paginator);
        $config->addComponent(GridFieldFilterHeader::create());
        $config->addComponent($paginator);

        return $config;
    }

    /**
     * Configured columns, without those set to false.
     */
    public static function columns(?array $columns = null): array
    {
        return array_filter($columns ?? EmailLogAdmin::config()->get('columns') ?? []);
    }

    /**
     * Apply columns to a grid, including `Data.<key>` custom data columns.
     */
    public static function apply(GridField $grid, array $columns, array $exportColumns = []): void
    {
        $grid->getConfig()->getComponentByType(GridFieldDataColumns::class)?->setDisplayFields($columns);

        $custom = [];
        foreach (array_keys($columns + $exportColumns) as $column) {
            if (str_starts_with($column, 'Data.')) {
                $key = substr($column, 5);
                $custom[$column] = fn (EmailLogEntry $entry) => $entry->dataValue($key);
            }
        }
        if ($custom) {
            $grid->addDataFields($custom);
        }
    }

    /**
     * A CSV export button, or null if exporting is off.
     */
    public static function exportButton(): ?GridFieldExportButton
    {
        if (!EmailLogAdmin::config()->get('export')) {
            return null;
        }
        $export = Injector::inst()->createWithArgs(GridFieldExportButton::class, ['buttons-before-left']);
        $export->setExportColumns(static::exportColumns());

        return $export;
    }

    public static function exportColumns(): array
    {
        return array_filter(EmailLogAdmin::config()->get('export_columns') ?? []);
    }

    /**
     * Emails which went to a member.
     */
    public static function sentTo(Member $member): GridField
    {
        $list = EmailLogEntry::get()->filter('Recipients.MemberID', $member->ID);

        return static::embedded('EmailLogReceived', 'Emails sent to this user', $list, static::columns());
    }

    /**
     * Emails sent because of something a member did.
     */
    public static function triggeredBy(Member $member): GridField
    {
        $columns = static::columns();
        // Every row is the same user
        unset($columns['ActorName']);
        $list = EmailLogEntry::get()->filter('ActorID', $member->ID);

        return static::embedded('EmailLogTriggered', 'Emails triggered by this user', $list, $columns);
    }

    private static function embedded(string $name, string $title, DataList $list, array $columns): GridField
    {
        $config = static::config(EmailLogAdmin::config()->get('page_length'));
        if ($export = static::exportButton()) {
            $config->addComponent($export);
        }
        $grid = GridField::create($name, $title, $list, $config);
        static::apply($grid, $columns, static::exportColumns());

        return $grid;
    }
}
