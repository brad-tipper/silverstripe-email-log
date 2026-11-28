<?php

namespace BradTipper\EmailLog\Tasks;

use BradTipper\EmailLog\EmailLogger;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

class PruneEmailLogTask extends BuildTask
{
    protected static string $commandName = 'prune-email-log';

    protected string $title = 'Prune the email log';

    protected static string $description = 'Deletes email log entries older than EmailLogger.retention_days';

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $option = $input->getOption('days');
        if ($option !== null && !ctype_digit((string) $option)) {
            $output->writeln('--days must be a whole number');
            return Command::INVALID;
        }
        $days = (int) ($option ?? EmailLogger::config()->get('retention_days'));
        if ($days <= 0) {
            $output->writeln('Retention is unlimited; nothing deleted.');
            return Command::SUCCESS;
        }

        $deleted = EmailLogger::singleton()->prune($days);
        $output->writeln("Deleted {$deleted} entries older than {$days} days.");
        return Command::SUCCESS;
    }

    public function getOptions(): array
    {
        return [
            new InputOption('days', null, InputOption::VALUE_REQUIRED, 'Keep this many days instead of retention_days'),
        ];
    }
}
