<?php

namespace Experteam\ApiBaseBundle\Service\SupervisorFatalAlert;

use Experteam\ApiBaseBundle\Service\ELKLogger\ELKLoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface as MailerTransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

class SupervisorFatalAlert implements SupervisorFatalAlertInterface
{
    private const TEMPLATE = __DIR__ . '/../../Resources/supervisor-fatal-alert.html';
    private const DEFAULT_RECIPIENT = 'crasupport@experteam.com.ec';
    private const DEFAULT_NAMESPACE = 'local';
    private const RECIPIENT_NAME = 'CRA Support';

    public function __construct(
        private readonly ELKLoggerInterface    $elkLogger,
        private readonly HttpClientInterface   $httpClient,
        private readonly ParameterBagInterface $parameterBag,
        private readonly ?MailerInterface      $mailer = null,
        private readonly ?string               $namespace = null,
        private readonly ?string               $recipient = null
    )
    {
    }

    /**
     * Email support about a FATAL worker, by Symfony Mailer when the API has it or else through the API Services email route, then log the event.
     *
     * @param array<string, string> $eventData
     * @return bool True when the email was accepted.
     */
    public function sendEmail(array $eventData): bool
    {
        $podName = (string)gethostname();
        $deployment = self::deploymentName($podName);
        $namespace = $this->namespace ?: self::DEFAULT_NAMESPACE;
        $logPrefix = str_replace('-', '_', $deployment);
        $processName = $eventData['processname'] ?? 'unknown';
        $groupName = $eventData['groupname'] ?? 'unknown';
        $fromState = $eventData['from_state'] ?? 'unknown';

        try {
            $subject = sprintf('Supervisor worker FATAL in %s %s (Pod name: %s)!', $deployment, $namespace, $podName);
            $body = $this->renderBody([
                'api' => $deployment,
                'process' => $processName,
                'group' => $groupName,
                'from_state' => $fromState,
                'namespace' => $namespace,
                'pod' => $podName,
                'detected_at' => gmdate('Y-m-d H:i:s') . ' UTC',
                'worker_log' => "/var/log/supervisord.log.d/supervisor_{$processName}.err.log",
                'elk_event' => "{$logPrefix}_supervisor_worker_fatal",
            ]);
            $config = $this->parameterBag->get('experteam_api_base.supervisor_alert');

            $sent = is_null($this->mailer)
                ? $this->sendThroughServices($config, $subject, $body, $logPrefix)
                : $this->sendThroughMailer($config, $subject, $body);
        } catch (Throwable $throwable) {
            $sent = false;
            $this->log("{$logPrefix}_supervisor_fatal_alert_exception", [
                'code' => $throwable->getCode(),
                'message' => $throwable->getMessage(),
            ]);
        }

        $this->log("{$logPrefix}_supervisor_worker_fatal", [
            'process_name' => $processName,
            'group_name' => $groupName,
            'from_state' => $fromState,
            'pod_name' => $podName,
            'namespace' => $namespace,
            'environment' => (string)$this->parameterBag->get('kernel.environment'),
        ]);

        return $sent;
    }

    /**
     * Get the deployment name from a DeploymentConfig or Deployment pod name.
     *
     * @param string $podName
     * @return string
     */
    public static function deploymentName(string $podName): string
    {
        return (string)preg_replace('/-(?:\d+|[a-z0-9]{9,10})-[a-z0-9]{5}$/', '', $podName);
    }

    /**
     * Send the email by Symfony Mailer, retrying once on a transport error such as a dropped kept-alive SMTP connection.
     *
     * @param array<string, mixed> $config
     * @param string $subject
     * @param string $body
     * @return bool
     * @throws MailerTransportExceptionInterface
     */
    private function sendThroughMailer(array $config, string $subject, string $body): bool
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $this->mailer->send((new Email())
                    ->from(new Address((string)$config['sender_address'], (string)$config['sender_name']))
                    ->to(new Address($this->recipient ?: self::DEFAULT_RECIPIENT, self::RECIPIENT_NAME))
                    ->subject($subject)
                    ->html($body));

                return true;
            } catch (MailerTransportExceptionInterface $exception) {
                if ($attempt >= 2) {
                    throw $exception;
                }

                sleep(1);
            }
        }
    }

    /**
     * Post the email to the API Services email route, retrying once on a connection error, and log a rejection.
     *
     * @param array<string, mixed> $config
     * @param string $subject
     * @param string $body
     * @param string $logPrefix
     * @return bool
     * @throws TransportExceptionInterface
     */
    private function sendThroughServices(array $config, string $subject, string $body, string $logPrefix): bool
    {
        if (empty($config['remote_url'])) {
            throw new RuntimeException('No email transport: symfony/mailer is not installed and experteam_api_base.supervisor_alert.remote_url is empty.');
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->httpClient->request('POST', (string)$config['remote_url'], [
                    'headers' => ['Accept' => 'application/json', 'AppKey' => (string)$config['app_key']],
                    'json' => [
                        'destinations' => [
                            [
                                'address' => $this->recipient ?: self::DEFAULT_RECIPIENT,
                                'name' => self::RECIPIENT_NAME,
                            ],
                        ],
                        'subject' => $subject,
                        'template' => 'none',
                        'body' => $body,
                        'prioritize' => true,
                    ],
                    'timeout' => 10,
                    'max_duration' => 10,
                ]);
                $status = $response->getStatusCode();
                $content = $response->getContent(false);
                break;
            } catch (TransportExceptionInterface $exception) {
                if ($attempt >= 2) {
                    throw $exception;
                }

                sleep(1);
            }
        }

        $data = json_decode($content, true);

        if ($status < 300 && ($data['status'] ?? null) === 'success') {
            return true;
        }

        $this->log("{$logPrefix}_supervisor_fatal_alert_exception", [
            'status' => $status,
            'message' => $data['data']['message'] ?? $data['message'] ?? substr($content, 0, 500),
        ]);

        return false;
    }

    /**
     * Fill the HTML email template with the escaped values.
     *
     * @param array<string, string> $values
     * @return string
     */
    private function renderBody(array $values): string
    {
        $replacements = [];

        foreach ($values as $key => $value) {
            $replacements['{{' . $key . '}}'] = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        return strtr((string)file_get_contents(self::TEMPLATE), $replacements);
    }

    /**
     * Write to the ELK log, falling back to stderr when it fails.
     *
     * @param string $message
     * @param array<string, mixed> $context
     * @return void
     */
    private function log(string $message, array $context): void
    {
        try {
            $this->elkLogger->errorLog($message, ['id' => uniqid()] + $context);
        } catch (Throwable $exception) {
            error_log('ELK log failed: ' . $exception->getMessage());
        }
    }
}
