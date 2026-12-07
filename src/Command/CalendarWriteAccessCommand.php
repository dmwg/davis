<?php

namespace App\Command;

use App\Services\CalendarWriteAccess;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'davis:calendar:write-access', description: 'List the user accounts that can write to each calendar')]
class CalendarWriteAccessCommand extends Command
{
    private const FORMATS = ['table', 'csv', 'json'];

    public function __construct(private CalendarWriteAccess $writeAccess)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format: '.implode(', ', self::FORMATS), 'table')
            ->addOption('owner', 'o', InputOption::VALUE_REQUIRED, 'Only list the calendars owned by this username')
            ->addOption('details', 'd', InputOption::VALUE_NONE, 'In the table, show why each account can write (owner, share, delegation, admin)')
            ->addOption('include-admins', 'a', InputOption::VALUE_NONE, 'Also list administrators, who can write to every calendar')
            ->setHelp(<<<'HELP'
                For every calendar, this command lists the accounts that can write to it, following the
                rules the CalDAV server enforces:

                  - <info>owner</info>       the account owning the calendar
                  - <info>share</info>       the calendar was shared with the account with read-write access
                  - <info>delegation</info>  the account is a write delegate of the owner, or of an account the
                                calendar was shared read-write with
                  - <info>admin</info>       the account is an administrator (only with --include-admins)

                The <comment>csv</comment> format has one row per calendar and account, the <comment>json</comment> format
                nests the accounts under each calendar.

                  <info>php %command.full_name%</info>
                  <info>php %command.full_name% --details --owner=alice</info>
                  <info>php %command.full_name% --format=csv > write-access.csv</info>
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $format = $input->getOption('format');
        if (!in_array($format, self::FORMATS, true)) {
            $io->error(sprintf('Unknown format "%s", use one of: %s.', $format, implode(', ', self::FORMATS)));

            return self::INVALID;
        }

        $report = $this->writeAccess->collect((bool) $input->getOption('include-admins'), $input->getOption('owner'));

        match ($format) {
            'json' => $output->writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
            'csv' => $this->writeCsv($output, $report),
            default => $this->writeTable($io, $report, (bool) $input->getOption('details')),
        };

        return self::SUCCESS;
    }

    private function writeTable(SymfonyStyle $io, array $report, bool $details): void
    {
        if (!$report) {
            $io->note('No calendar found.');

            return;
        }

        $rows = [];
        foreach ($report as $calendar) {
            $writers = array_map(
                fn (array $writer) => $details ? $writer['username'].' ('.self::describe($writer['via']).')' : $writer['username'],
                $calendar['writers']
            );

            $rows[] = [
                $calendar['calendarId'],
                $calendar['owner'] ?? '-',
                $calendar['uri'],
                $calendar['displayName'],
                $writers ? implode($details ? "\n" : ', ', $writers) : '-',
            ];
        }

        $io->table(['Id', 'Owner', 'Calendar', 'Display name', 'Can write'], $rows);
    }

    private function writeCsv(OutputInterface $output, array $report): void
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['calendar_id', 'owner', 'calendar_uri', 'calendar_name', 'username', 'display_name', 'via'], ',', '"', '');

        foreach ($report as $calendar) {
            foreach ($calendar['writers'] as $writer) {
                fputcsv($stream, [
                    $calendar['calendarId'],
                    $calendar['owner'],
                    $calendar['uri'],
                    $calendar['displayName'],
                    $writer['username'],
                    $writer['displayName'],
                    self::describe($writer['via']),
                ], ',', '"', '');
            }
        }

        rewind($stream);
        $output->write(stream_get_contents($stream), false, OutputInterface::OUTPUT_RAW);
        fclose($stream);
    }

    /**
     * @param list<array{type: string, of: ?string}> $via
     */
    private static function describe(array $via): string
    {
        return implode(', ', array_map(
            fn (array $reason) => CalendarWriteAccess::VIA_DELEGATION === $reason['type'] ? 'delegate of '.$reason['of'] : $reason['type'],
            $via
        ));
    }
}
