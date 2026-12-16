<?php

namespace BradTipper\DataObjectJson\Tasks;

use BradTipper\DataObjectJson\Sync\Synchroniser;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/** `sake tasks:dataobject-json-sync [--dry-run] [--force] [--collection=work]` */
class SyncRecordsTask extends BuildTask
{
    protected static string $commandName = 'dataobject-json-sync';

    protected string $title = 'Sync records from JSON/YAML files';

    protected static string $description = 'Creates and updates DataObjects and taxonomies from the committed files.';

    public function getOptions(): array
    {
        return [
            new InputOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would change without writing'),
            new InputOption('force', null, InputOption::VALUE_NONE, 'Re-sync records even if their file has not changed'),
            new InputOption('collection', null, InputOption::VALUE_REQUIRED, 'Only sync this collection'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $report = (new Synchroniser($output))->syncAll(
            (bool) $input->getOption('dry-run'),
            (bool) $input->getOption('force'),
            $input->getOption('collection') ?: null,
        );
        return $report->errors ? Command::FAILURE : Command::SUCCESS;
    }
}
