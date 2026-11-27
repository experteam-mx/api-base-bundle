<?php

namespace Experteam\ApiBaseBundle\Command;

use Experteam\ApiBaseBundle\Service\SupervisorFatalAlert\SupervisorFatalAlertInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'experteam:supervisor:fatal-alert', description: 'Receives Supervisor FATAL events and sends an alert email.')]
class SupervisorFatalAlertCommand extends Command
{
    public function __construct(private readonly SupervisorFatalAlertInterface $supervisorFatalAlert)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('test', null, InputOption::VALUE_NONE, 'Send a test email to verify the email route');
    }

    /**
     * Send a test email with --test, otherwise run the Supervisor event listener until its input closes.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$input->getOption('test')) {
            return $this->listen(STDIN, STDOUT);
        }

        $io = new SymfonyStyle($input, $output);
        $sent = $this->supervisorFatalAlert->sendEmail([
            'processname' => 'messenger_consume_test',
            'groupname' => 'messenger_consume_test',
            'from_state' => 'BACKOFF (TEST)',
        ]);

        if ($sent) {
            $io->success('Test fatal alert email sent successfully.');
            return Command::SUCCESS;
        }

        $io->error('Failed to send test email. Check the ELK log.');
        return Command::FAILURE;
    }

    /**
     * Run the Supervisor event listener protocol: acknowledge every event and email support on PROCESS_STATE_FATAL.
     *
     * @param resource $input
     * @param resource $output
     * @return int
     */
    public function listen($input, $output): int
    {
        while (true) {
            fwrite($output, "READY\n");
            fflush($output);

            $header = fgets($input);

            if ($header === false) {
                return Command::SUCCESS;
            }

            try {
                $headers = self::parseKeyValueLine(trim($header));
                $payloadLength = (int)($headers['len'] ?? 0);
                $payload = $payloadLength > 0
                    ? (string)stream_get_contents($input, $payloadLength)
                    : '';

                if (($headers['eventname'] ?? '') === 'PROCESS_STATE_FATAL') {
                    $this->supervisorFatalAlert->sendEmail(array_merge($headers, self::parseKeyValueLine(trim($payload))));
                }
            } catch (Throwable $exception) {
                fwrite(STDERR, 'Supervisor event processing failed: ' . $exception->getMessage() . PHP_EOL);
            } finally {
                fwrite($output, "RESULT 2\nOK");
                fflush($output);
            }
        }
    }

    /**
     * Parse a Supervisor header or payload line into its key and value pairs.
     *
     * @param string $line
     * @return array<string, string>
     */
    public static function parseKeyValueLine(string $line): array
    {
        $values = [];

        foreach (preg_split('/\s+/', $line) ?: [] as $part) {
            $separator = str_contains($part, ':') ? ':' : '=';
            [$key, $value] = array_pad(explode($separator, $part, 2), 2, '');

            if ($key !== '') {
                $values[$key] = $value;
            }
        }

        return $values;
    }
}
