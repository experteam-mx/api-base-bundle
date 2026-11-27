<?php

namespace Experteam\ApiBaseBundle\Tests;

use Experteam\ApiBaseBundle\Command\SupervisorFatalAlertCommand;
use Experteam\ApiBaseBundle\Service\ELKLogger\ELKLoggerInterface;
use Experteam\ApiBaseBundle\Service\SupervisorFatalAlert\SupervisorFatalAlert;
use Experteam\ApiBaseBundle\Service\SupervisorFatalAlert\SupervisorFatalAlertInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;
use Throwable;

class SupervisorFatalAlertTest extends TestCase
{
    private const EVENT = [
        'processname' => 'messenger_consume_failed',
        'groupname' => 'messenger_consume_failed',
        'from_state' => 'BACKOFF',
    ];

    /**
     * @var array<int, array{0: string, 1: array<string, mixed>}>
     */
    private array $records = [];

    /**
     * @var array<int, array{method: string, url: string, options: array<string, mixed>}>
     */
    private array $requests = [];

    public function test_mailer(): void
    {
        $mailer = $this->mailer();

        $this->assertTrue($this->alert(mailer: $mailer)->sendEmail(self::EVENT));

        $this->assertCount(1, $mailer->sent);
        $email = $mailer->sent[0];
        $this->assertSame('alerts@example.test', $email->getFrom()[0]->getAddress());
        $this->assertSame('Alerts', $email->getFrom()[0]->getName());
        $this->assertSame('fatal@example.test', $email->getTo()[0]->getAddress());
        $this->assertSame('CRA Support', $email->getTo()[0]->getName());
        $this->assertStringContainsString(' exp-cra-test (Pod name: ', $email->getSubject());
        $body = $email->getHtmlBody();
        $this->assertStringContainsString('messenger_consume_failed stopped in ', $body);
        $this->assertStringContainsString('/var/log/supervisord.log.d/supervisor_messenger_consume_failed.err.log', $body);
        $this->assertStringContainsString('OpenShift restarts the container automatically within about 5 minutes.', $body);
        $this->assertStringContainsString('If this email repeats, the cause persists and needs attention', $body);
        $this->assertStringNotContainsString('{{', $body);
        $this->assertSame([], $this->requests);
        $this->assertCount(1, $this->records);
        $this->assertStringEndsWith('_supervisor_worker_fatal', $this->records[0][0]);
        $this->assertStringContainsString($this->records[0][0], $body);
        $this->assertSame('messenger_consume_failed', $this->records[0][1]['process_name']);
        $this->assertSame('exp-cra-test', $this->records[0][1]['namespace']);
        $this->assertSame('test', $this->records[0][1]['environment']);
    }

    public function test_mailer_failure(): void
    {
        $mailer = $this->mailer(new TransportException('Connection refused'), new TransportException('Connection refused'));

        $this->assertFalse($this->alert(mailer: $mailer)->sendEmail(self::EVENT));

        $this->assertSame(2, $mailer->attempts);
        $this->assertStringEndsWith('_supervisor_fatal_alert_exception', $this->records[0][0]);
        $this->assertSame('Connection refused', $this->records[0][1]['message']);
        $this->assertStringEndsWith('_supervisor_worker_fatal', $this->records[1][0]);
        $this->assertNotSame($this->records[0][1]['id'], $this->records[1][1]['id']);
    }

    public function test_mailer_retried(): void
    {
        $mailer = $this->mailer(new TransportException('Connection reset'));

        $this->assertTrue($this->alert(mailer: $mailer)->sendEmail(self::EVENT));

        $this->assertSame(2, $mailer->attempts);
        $this->assertCount(1, $mailer->sent);
        $this->assertCount(1, $this->records);
    }

    public function test_mailer_without_sender(): void
    {
        $mailer = $this->mailer();

        $this->assertFalse($this->alert(['sender_address' => ''], $mailer)->sendEmail(self::EVENT));

        $this->assertSame(0, $mailer->attempts);
        $this->assertStringEndsWith('_supervisor_fatal_alert_exception', $this->records[0][0]);
        $this->assertStringEndsWith('_supervisor_worker_fatal', $this->records[1][0]);
    }

    public function test_services(): void
    {
        $this->assertTrue($this->alert(responses: [$this->success()])->sendEmail(self::EVENT));

        $this->assertCount(1, $this->requests);
        $request = $this->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('http://services.test/api/emails', $request['url']);
        $this->assertContains('AppKey: test-key', $request['options']['headers']);
        $payload = json_decode($request['options']['body'], true);
        $this->assertSame([['address' => 'fatal@example.test', 'name' => 'CRA Support']], $payload['destinations']);
        $this->assertSame('none', $payload['template']);
        $this->assertTrue($payload['prioritize']);
        $this->assertStringContainsString(' exp-cra-test (Pod name: ', $payload['subject']);
        $this->assertStringContainsString('messenger_consume_failed stopped in ', $payload['body']);
        $this->assertStringNotContainsString('{{', $payload['body']);
        $this->assertCount(1, $this->records);
        $this->assertStringEndsWith('_supervisor_worker_fatal', $this->records[0][0]);
    }

    public function test_rejected(): void
    {
        $rejected = new MockResponse(json_encode(['status' => 'fail', 'data' => ['message' => 'rejected']]));

        $this->assertFalse($this->alert(responses: [$rejected])->sendEmail(self::EVENT));

        $this->assertStringEndsWith('_supervisor_fatal_alert_exception', $this->records[0][0]);
        $this->assertSame(200, $this->records[0][1]['status']);
        $this->assertSame('rejected', $this->records[0][1]['message']);
        $this->assertStringEndsWith('_supervisor_worker_fatal', $this->records[1][0]);
    }

    public function test_server_error(): void
    {
        $badGateway = new MockResponse('<html>Bad gateway</html>', ['http_code' => 502]);

        $this->assertFalse($this->alert(responses: [$badGateway])->sendEmail(self::EVENT));

        $this->assertSame(502, $this->records[0][1]['status']);
        $this->assertStringContainsString('Bad gateway', $this->records[0][1]['message']);
    }

    public function test_unexpected_body(): void
    {
        $loginPage = new MockResponse('<html>Sign in</html>');

        $this->assertFalse($this->alert(responses: [$loginPage])->sendEmail(self::EVENT));

        $this->assertStringEndsWith('_supervisor_fatal_alert_exception', $this->records[0][0]);
        $this->assertSame(200, $this->records[0][1]['status']);
        $this->assertStringContainsString('Sign in', $this->records[0][1]['message']);
    }

    public function test_unreachable(): void
    {
        $this->assertFalse($this->alert(responses: [$this->unreachable(), $this->unreachable()])->sendEmail(self::EVENT));

        $this->assertCount(2, $this->requests);
        $this->assertStringEndsWith('_supervisor_fatal_alert_exception', $this->records[0][0]);
        $this->assertStringContainsString('Connection refused', $this->records[0][1]['message']);
        $this->assertStringEndsWith('_supervisor_worker_fatal', $this->records[1][0]);
    }

    public function test_retried(): void
    {
        $this->assertTrue($this->alert(responses: [$this->unreachable(), $this->success()])->sendEmail(self::EVENT));

        $this->assertCount(2, $this->requests);
        $this->assertCount(1, $this->records);
    }

    public function test_no_transport(): void
    {
        $this->assertFalse($this->alert(['remote_url' => ''])->sendEmail(self::EVENT));

        $this->assertSame([], $this->requests);
        $this->assertStringContainsString('remote_url is empty', $this->records[0][1]['message']);
        $this->assertStringEndsWith('_supervisor_worker_fatal', $this->records[1][0]);
    }

    public function test_escaped(): void
    {
        $mailer = $this->mailer();

        $this->alert(mailer: $mailer)->sendEmail(['processname' => '<b>x</b>']);

        $body = $mailer->sent[0]->getHtmlBody();
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $body);
        $this->assertStringNotContainsString('<b>x</b>', $body);
    }

    public function test_log_failure(): void
    {
        $mailer = $this->mailer();
        $logger = $this->createMock(ELKLoggerInterface::class);
        $logger->method('errorLog')->willThrowException(new RuntimeException('Log unavailable'));
        $alert = new SupervisorFatalAlert($logger, $this->httpClient([]), $this->parameters([]), $mailer, 'exp-cra-test', 'fatal@example.test');
        $errorLog = ini_set('error_log', '/dev/null');

        try {
            $this->assertTrue($alert->sendEmail(self::EVENT));
        } finally {
            ini_set('error_log', (string)$errorLog);
        }

        $this->assertCount(1, $mailer->sent);
    }

    public function test_defaults(): void
    {
        $mailer = $this->mailer();

        (new SupervisorFatalAlert($this->logger(), $this->httpClient([]), $this->parameters([]), $mailer, null, ''))->sendEmail(self::EVENT);
        (new SupervisorFatalAlert($this->logger(), $this->httpClient([$this->success()]), $this->parameters([]), null, '', null))->sendEmail(self::EVENT);

        $this->assertSame('crasupport@experteam.com.ec', $mailer->sent[0]->getTo()[0]->getAddress());
        $this->assertStringContainsString(' local (Pod name: ', $mailer->sent[0]->getSubject());
        $payload = json_decode($this->requests[0]['options']['body'], true);
        $this->assertSame('crasupport@experteam.com.ec', $payload['destinations'][0]['address']);
        $this->assertStringContainsString(' local (Pod name: ', $payload['subject']);
    }

    public function test_test_option(): void
    {
        $tester = new CommandTester(new SupervisorFatalAlertCommand($this->fakeAlert(true)));

        $this->assertSame(0, $tester->execute(['--test' => true]));
    }

    public function test_test_option_failure(): void
    {
        $tester = new CommandTester(new SupervisorFatalAlertCommand($this->fakeAlert(false)));

        $this->assertSame(1, $tester->execute(['--test' => true]));
    }

    public function test_protocol(): void
    {
        $payload = 'processname:messenger_consume_failed groupname:messenger_consume_failed from_state:BACKOFF';
        $input = $this->stream('ver:3.0 server:supervisor eventname:PROCESS_STATE_FATAL len:' . strlen($payload) . "\n" . $payload
            . "ver:3.0 server:supervisor eventname:PROCESS_STATE_RUNNING len:0\n");
        $output = $this->stream('');
        $alert = $this->fakeAlert(true);

        $this->assertSame(0, (new SupervisorFatalAlertCommand($alert))->listen($input, $output));

        rewind($output);
        $this->assertSame("READY\nRESULT 2\nOKREADY\nRESULT 2\nOKREADY\n", stream_get_contents($output));
        $this->assertCount(1, $alert->events);
        $this->assertSame('PROCESS_STATE_FATAL', $alert->events[0]['eventname']);
        $this->assertSame('messenger_consume_failed', $alert->events[0]['processname']);
        $this->assertSame('BACKOFF', $alert->events[0]['from_state']);
    }

    public function test_protocol_failure(): void
    {
        $payload = 'processname:messenger_consume_failed groupname:messenger_consume_failed from_state:BACKOFF';
        $input = $this->stream('ver:3.0 server:supervisor eventname:PROCESS_STATE_FATAL len:' . strlen($payload) . "\n" . $payload);
        $output = $this->stream('');

        $this->assertSame(0, (new SupervisorFatalAlertCommand($this->fakeAlert(new RuntimeException('boom'))))->listen($input, $output));

        rewind($output);
        $this->assertSame("READY\nRESULT 2\nOKREADY\n", stream_get_contents($output));
    }

    public function test_event_parsing(): void
    {
        $this->assertSame(
            ['ver' => '3.0', 'server' => 'supervisor', 'eventname' => 'PROCESS_STATE_FATAL', 'len' => '58'],
            SupervisorFatalAlertCommand::parseKeyValueLine('ver:3.0 server:supervisor eventname:PROCESS_STATE_FATAL len:58')
        );
        $this->assertSame(
            ['processname' => 'messenger_consume_failed', 'groupname' => 'messenger_consume_failed', 'from_state' => 'BACKOFF'],
            SupervisorFatalAlertCommand::parseKeyValueLine('processname:messenger_consume_failed groupname:messenger_consume_failed from_state:BACKOFF')
        );
    }

    public function test_deployment_name(): void
    {
        $this->assertSame('api-cash-operations', SupervisorFatalAlert::deploymentName('api-cash-operations-12-abcde'));
        $this->assertSame('api-cash-operations', SupervisorFatalAlert::deploymentName('api-cash-operations-7d9f8c6b5-x2kq9'));
        $this->assertSame('a36372cash-operations', SupervisorFatalAlert::deploymentName('a36372cash-operations'));
    }

    /**
     * @param array<string, string> $config
     * @param MailerInterface|null $mailer
     * @param array<int, MockResponse> $responses
     * @return SupervisorFatalAlert
     */
    private function alert(array $config = [], ?MailerInterface $mailer = null, array $responses = []): SupervisorFatalAlert
    {
        return new SupervisorFatalAlert($this->logger(), $this->httpClient($responses), $this->parameters($config), $mailer, 'exp-cra-test', 'fatal@example.test');
    }

    /**
     * @param array<string, string> $config
     * @return ParameterBag
     */
    private function parameters(array $config): ParameterBag
    {
        return new ParameterBag([
            'experteam_api_base.supervisor_alert' => $config + [
                    'sender_address' => 'alerts@example.test',
                    'sender_name' => 'Alerts',
                    'remote_url' => 'http://services.test/api/emails',
                    'app_key' => 'test-key',
                ],
            'kernel.environment' => 'test',
        ]);
    }

    /**
     * @param array<int, MockResponse> $responses
     * @return MockHttpClient
     */
    private function httpClient(array $responses): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses) ?? throw new RuntimeException('Unexpected request');
        });
    }

    /**
     * @return ELKLoggerInterface
     */
    private function logger(): ELKLoggerInterface
    {
        $logger = $this->createMock(ELKLoggerInterface::class);
        $logger->method('errorLog')->willReturnCallback(function (string $message, array $data = []): void {
            $this->records[] = [$message, $data];
        });

        return $logger;
    }

    /**
     * @param Throwable ...$failures Thrown by the first sends, in order.
     * @return MailerInterface
     */
    private function mailer(Throwable ...$failures): MailerInterface
    {
        return new class($failures) implements MailerInterface {
            /**
             * @var array<int, RawMessage>
             */
            public array $sent = [];

            public int $attempts = 0;

            /**
             * @param array<int, Throwable> $failures
             */
            public function __construct(private array $failures)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                $this->attempts++;

                if ($this->failures !== []) {
                    throw array_shift($this->failures);
                }

                $this->sent[] = $message;
            }
        };
    }

    /**
     * @param bool|Throwable $result
     * @return SupervisorFatalAlertInterface
     */
    private function fakeAlert(bool|Throwable $result): SupervisorFatalAlertInterface
    {
        return new class($result) implements SupervisorFatalAlertInterface {
            /**
             * @var array<int, array<string, string>>
             */
            public array $events = [];

            public function __construct(private readonly bool|Throwable $result)
            {
            }

            public function sendEmail(array $eventData): bool
            {
                $this->events[] = $eventData;

                if ($this->result instanceof Throwable) {
                    throw $this->result;
                }

                return $this->result;
            }
        };
    }

    /**
     * @return MockResponse
     */
    private function success(): MockResponse
    {
        return new MockResponse(json_encode(['status' => 'success', 'data' => []]));
    }

    /**
     * @return MockResponse
     */
    private function unreachable(): MockResponse
    {
        return new MockResponse('', ['error' => 'Connection refused']);
    }

    /**
     * @param string $content
     * @return resource
     */
    private function stream(string $content)
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }
}
