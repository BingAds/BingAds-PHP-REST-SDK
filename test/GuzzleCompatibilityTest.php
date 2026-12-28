<?php

namespace Microsoft\MsAds\Rest\Test;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Microsoft\MsAds\Rest\Api\CustomerManagementServiceApi;
use Microsoft\MsAds\Rest\Api\NetworkExceptionClient;
use Microsoft\MsAds\Rest\Auth\ApiEnvironment;
use Microsoft\MsAds\Rest\Auth\AuthorizationData;
use Microsoft\MsAds\Rest\Auth\OAuthRequestParameters;
use Microsoft\MsAds\Rest\Auth\OAuthScope;
use Microsoft\MsAds\Rest\Auth\UriOAuthService;
use Microsoft\MsAds\Rest\ApiException;
use Microsoft\MsAds\Rest\Configuration;
use Microsoft\MsAds\Rest\Manifest;
use PHPUnit\Framework\TestCase;

class GuzzleCompatibilityTest extends TestCase
{
    private function configuration(): Configuration
    {
        $config = new Configuration();
        $config->setAuthorizationData((new AuthorizationData())
            ->withAccountId(1)->withCustomerId(2)->withDeveloperToken('test-token'));
        return $config;
    }

    public function operations(): array
    {
        return [
            ['CustomerManagementServiceApi', 'addAccount'],
            ['AdInsightServiceApi', 'applyRecommendations'],
            ['CustomerBillingServiceApi', 'addInsertionOrder'],
            ['ReportingServiceApi', 'pollGenerateReport'],
            ['BulkServiceApi', 'downloadCampaignsByAccountIds'],
            ['CampaignManagementServiceApi', 'addAdExtensions'],
        ];
    }

    /** @dataProvider operations */
    public function testGeneratedSyncAndAsyncRequests(string $service, string $operation): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{}'), new Response(200, [], '{}')]));
        $stack->push(Middleware::history($history));
        $class = 'Microsoft\\MsAds\\Rest\\Api\\'.$service;
        $api = new $class(new Client(['handler' => $stack]), $this->configuration());
        $input = (object) ['Name' => 'test'];

        $response = $api->{$operation.'WithHttpInfo'}($input);
        self::assertSame(200, $response[1]);
        $promise = $api->{$operation.'AsyncWithHttpInfo'}($input);
        self::assertInstanceOf(PromiseInterface::class, $promise);
        self::assertSame(200, $promise->wait()[1]);
        self::assertCount(2, $history);
        foreach ($history as $transfer) {
            self::assertSame('POST', $transfer['request']->getMethod());
            self::assertSame('{"Name":"test"}', (string) $transfer['request']->getBody());
            self::assertSame('1', $transfer['request']->getHeaderLine('CustomerAccountId'));
            self::assertSame('2', $transfer['request']->getHeaderLine('CustomerId'));
            self::assertSame(Manifest::SDK_API_REVISION, $transfer['request']->getHeaderLine('Api-Revision'));
        }
    }

    /** @dataProvider operations */
    public function testNoResponseTimeoutKeepsSyncApiException(string $service, string $operation): void
    {
        $class = 'Microsoft\\MsAds\\Rest\\Api\\'.$service;
        $config = $this->configuration();
        $request = (new $class(null, $config))->{$operation.'Request'}((object) ['Name' => 'test']);
        $exceptionClass = class_exists(NetworkTimeoutException::class) ? NetworkTimeoutException::class : ConnectException::class;
        $error = new $exceptionClass('No response before timeout', $request);
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([$error]))]);
        $api = new $class($client, $config);

        try {
            $api->{$operation.'WithHttpInfo'}((object) ['Name' => 'test']);
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame('[0] No response before timeout', $e->getMessage());
            self::assertSame(0, $e->getCode());
            self::assertNull($e->getResponseHeaders());
            self::assertNull($e->getResponseBody());
            self::assertNull($e->getPrevious());
        }
    }

    public function testAsyncHttpFailureKeepsResponseDetails(): void
    {
        $response = new Response(429, ['Retry-After' => '3'], '{"error":"retry"}');
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([$response]))]);
        $api = new CustomerManagementServiceApi($client, $this->configuration());

        try {
            $api->addAccountAsync((object) ['Name' => 'test'])->wait();
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(429, $e->getCode());
            self::assertSame(['Retry-After' => ['3']], $e->getResponseHeaders());
            self::assertSame('{"error":"retry"}', $e->getResponseBody());
        }
    }

    public function testInjectedClientInterfaceIsUsed(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())->method('send')->willReturn(new Response(200, [], '{}'));
        $api = new CustomerManagementServiceApi($client, $this->configuration());
        self::assertSame(200, $api->addAccountWithHttpInfo((object) ['Name' => 'test'])[1]);
    }

    public function testExistingConnectionFailureAndAsyncRejectionAreUnchanged(): void
    {
        $request = new Request('POST', 'https://example.invalid/test');
        $error = new ConnectException('Connection failed', $request);
        $asyncError = class_exists(NetworkTimeoutException::class)
            ? new NetworkTimeoutException('No response before timeout', $request) : $error;
        $promise = new RejectedPromise($asyncError);
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())->method('send')->with($request, ['timeout' => 1])->willThrowException($error);
        $client->expects(self::once())->method('sendAsync')->with($request, ['timeout' => 1])->willReturn($promise);
        $adapter = new NetworkExceptionClient($client);

        try {
            $adapter->send($request, ['timeout' => 1]);
            self::fail('Expected the original connection failure');
        } catch (ConnectException $e) {
            self::assertSame($error, $e);
        }
        self::assertSame($promise, $adapter->sendAsync($request, ['timeout' => 1]));
        $promise->then(null, function ($reason) use ($asyncError) {
            self::assertSame($asyncError, $reason);
        })->wait();
    }

    public function testOAuthFormRequestUsesInjectedClient(): void
    {
        $response = new Response(200, [], '{"access_token":"test-access","refresh_token":"test-refresh","expires_in":3600}');
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([$response]))]);
        $service = new UriOAuthService($client);
        $parameters = (new OAuthRequestParameters())->withClientId('test-client')
            ->withGrantType('refresh_token')->withGrantParamName('refresh_token')->withGrantValue('test-refresh');
        $tokens = $service->GetAccessTokens($parameters, ApiEnvironment::PRODUCTION, OAuthScope::ADS_MANAGE, 'common');
        self::assertSame('test-access', $tokens->AccessToken);
        self::assertSame('test-refresh', $tokens->RefreshToken);
    }

    public function testMultipartAndRepeatedQueryValues(): void
    {
        $api = new CustomerManagementServiceApi(null, $this->configuration());
        $request = $api->setupAndSendRequest('POST', '/test', ['Content-Type' => 'multipart/form-data'],
            [], null, ['payload' => 'test'], true, false, false, false, null, null, [], ['name' => 'a b', 'id' => [1, 2]]);
        self::assertSame('name=a%20b&id=1&id=2', $request->getUri()->getQuery());
        self::assertStringContainsString('name="payload"', (string) $request->getBody());
        self::assertStringContainsString("\r\n\r\ntest\r\n", (string) $request->getBody());
    }

    public function testJsonFormBody(): void
    {
        $api = new CustomerManagementServiceApi(null, $this->configuration());
        $request = $api->setupAndSendRequest('POST', '/test', ['Content-Type' => 'application/json'],
            [], null, ['Name' => 'test'], false, false, false, false, null, null, [], []);
        self::assertSame('{"Name":"test"}', (string) $request->getBody());
    }

    public function testInvalidJsonKeepsGuzzleException(): void
    {
        $api = new CustomerManagementServiceApi(null, $this->configuration());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(0);
        $this->expectExceptionMessage('json_encode error: Malformed UTF-8 characters, possibly incorrectly encoded');
        $api->addAccountRequest((object) ['Name' => "\xB1\x31"]);
    }
}
