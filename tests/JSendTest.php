<?php

namespace Experteam\ApiBaseBundle\Tests;

use Experteam\ApiBaseBundle\Service\ELKLogger\ELKLoggerInterface;
use Experteam\ApiBaseBundle\Service\JSend\JSend;
use Experteam\ApiBaseBundle\Service\Transaction\TransactionInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

class JSendTest extends TestCase
{
    private const URL = 'http://api-inventories.internal:8080/api/operation-types/1234567890*~1*/~1/.rem';

    /**
     * @var array<int, array{0: string, 1: array<string, mixed>}>
     */
    private array $records = [];

    public function test_route_not_found(): void
    {
        $error = sprintf('No route found for "GET %s"', self::URL);

        $response = $this->handle(new NotFoundHttpException($error));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['status' => 'fail', 'data' => ['message' => 'Not found.']], json_decode($response->getContent(), true));
        $this->assertCount(1, $this->records);
        $this->assertSame($error, $this->records[0][1]['error']);
    }

    public function test_method_not_allowed(): void
    {
        $response = $this->handle(new MethodNotAllowedHttpException(['GET'], sprintf('No route found for "PATCH %s": Method Not Allowed (Allow: GET)', self::URL)));

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame(['status' => 'fail', 'data' => ['message' => 'Method not allowed.']], json_decode($response->getContent(), true));
    }

    public function test_record_not_found(): void
    {
        $response = $this->handle(new NotFoundHttpException('"App\Entity\OperationType" object not found by "Symfony\Bridge\Doctrine\ArgumentResolver\EntityValueResolver".'));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['status' => 'fail', 'data' => ['message' => 'Not found.']], json_decode($response->getContent(), true));
    }

    public function test_bad_request(): void
    {
        $response = $this->handle(new BadRequestHttpException('The shipment is already invoiced.'));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['status' => 'fail', 'data' => ['message' => 'The shipment is already invoiced.']], json_decode($response->getContent(), true));
    }

    /**
     * @param Throwable $exception
     * @return Response
     */
    private function handle(Throwable $exception): Response
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create(self::URL);
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $parameters = new ParameterBag(['app.prefix' => 'test', 'experteam_api_base.etag' => ['enabled' => false]]);
        $jSend = new JSend($this->logger(), $requestStack, $parameters, $this->createStub(TransactionInterface::class));

        $exceptionEvent = new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception);
        $jSend->onKernelException($exceptionEvent);
        $responseEvent = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exceptionEvent->getResponse());
        $jSend->onKernelResponse($responseEvent);

        return $responseEvent->getResponse();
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
}
