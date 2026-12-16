<?php

namespace BradTipper\DataObjectJson\Extensions;

use BradTipper\DataObjectJson\ContentException;
use BradTipper\DataObjectJson\Sync\Synchroniser;
use Psr\Log\LoggerInterface;
use SilverStripe\Control\Director;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\Command\DbBuild;
use SilverStripe\PolyExecution\PolyOutput;

/**
 * Runs the sync after dev/build (sake db:build), which every deploy runs. A bad file throws in dev so it is noticed;
 * in live it is logged and that record keeps its current content, so a typo cannot break a deploy.
 *
 * @extends Extension<DbBuild>
 */
class SyncOnBuildExtension extends Extension
{
    protected function onAfterBuild(PolyOutput $output, bool $populate = true, bool $testMode = false): void
    {
        if (!$populate || $testMode) {
            return;
        }
        $output->writeln('<options=bold>Syncing records from files</>');
        $report = (new Synchroniser($output))->syncAll();
        if (!$report->errors) {
            return;
        }
        $lines = array_map(
            static fn (string $label, string $message) => "$label: $message",
            array_keys($report->errors),
            $report->errors
        );
        if (Director::isDev()) {
            throw new ContentException("Record files could not be synced:\n - " . implode("\n - ", $lines));
        }
        foreach ($lines as $line) {
            Injector::inst()->get(LoggerInterface::class)->error("DataObject JSON: $line");
        }
    }
}
