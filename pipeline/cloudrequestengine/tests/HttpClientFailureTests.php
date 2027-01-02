<?php
/* *********************************************************************
 * This Original Work is copyright of 51 Degrees Mobile Experts Limited.
 * Copyright 2027 51 Degrees Mobile Experts Limited, Davidson House,
 * Forbury Square, Reading, Berkshire, United Kingdom RG1 3EU.
 *
 * This Original Work is licensed under the European Union Public Licence
 * (EUPL) v.1.2 and is subject to its terms as set out below.
 *
 * If a copy of the EUPL was not distributed with this file, You can obtain
 * one at https://opensource.org/licenses/EUPL-1.2.
 *
 * The 'Compatible Licences' set out in the Appendix to the EUPL (as may be
 * amended by the European Commission) shall be deemed incompatible for
 * the purposes of the Work and the provisions of the compatibility
 * clause in Article 5 of the EUPL shall not apply.
 *
 * If using the Work as, or as part of, a network application, by
 * including the attribution notice(s) required under Article 5 of the EUPL
 * in the end user terms of the application under an appropriate heading,
 * such notice(s) shall fulfill the requirements of that article.
 * ********************************************************************* */

declare(strict_types=1);

namespace fiftyone\pipeline\cloudrequestengine\tests;

use fiftyone\pipeline\cloudrequestengine\CloudRequestException;
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A request that never reaches the cloud service is reported as a request
 * that could not be made.
 *
 * curl_exec() answers false for every such failure, among them a name that
 * does not resolve, a connection that is refused, a certificate that cannot
 * be checked and a request that times out. That false went on to substr(),
 * so the caller saw 'substr(): Argument #1 ($string) must be of type
 * string, false given' naming HttpClient, which says nothing about the
 * connection.
 */
class HttpClientFailureTests extends TestCase
{
    /**
     * Port 1 is reserved and nothing listens on it, so the connection is
     * refused at once and the test needs no network of its own.
     */
    private const UNREACHABLE = 'http://127.0.0.1:1/unreachable.json';

    public function testARequestThatCannotBeMadeSaysSo()
    {
        $client = new HttpClient();

        try {
            $client->makeCloudRequest('GET', self::UNREACHABLE, null, null);
            $this->fail('The request answered rather than failing.');
        } catch (CloudRequestException $exception) {
            $this->assertStringContainsString(
                self::UNREACHABLE,
                $exception->getMessage()
            );
            $this->assertStringContainsString(
                'could not be made',
                $exception->getMessage()
            );
        }
    }

    public function testTheFailureIsNotReportedAsAnEmptyResponse()
    {
        $client = new HttpClient();

        try {
            $client->makeCloudRequest('POST', self::UNREACHABLE, 'a=1', null);
            $this->fail('The request answered rather than failing.');
        } catch (CloudRequestException $exception) {
            $this->assertStringNotContainsString(
                'No data in response',
                $exception->getMessage()
            );
        }
    }

    public function testAFailedRequestHoldsOnlyTheMaskedLicenseKey()
    {
        $client = new HttpClient();
        $url = self::UNREACHABLE . '?license=SECRETKEY1234';

        try {
            $client->makeCloudRequest('GET', $url, null, null);
            $this->fail('The request answered rather than failing.');
        } catch (CloudRequestException $exception) {
            $this->assertStringNotContainsString(
                'SECRETKEY',
                $exception->getMessage()
            );
            $this->assertStringContainsString(
                'license=*********1234',
                $exception->getMessage()
            );
        }
    }

    /**
     * The message of a failed request has the value of the response's
     * Retry-After header, whose name is matched in any letter case.
     *
     * @dataProvider retryAfterAnswers
     */
    #[DataProvider('retryAfterAnswers')]
    public function testTheMessageHasTheRetryAfterValue(int $status, string $header, string $body, string $value)
    {
        $message = $this->messageOf($status, ["HTTP/1.1 {$status} ", $header], $body);

        $this->assertStringContainsString("Retry-After header of the response is '{$value}'", $message);
    }

    /**
     * @return array<string, array{int, string, string, string}>
     */
    public static function retryAfterAnswers(): array
    {
        $date = 'Wed, 21 Oct 2026 07:28:00 GMT';

        return [
            'a body of text' => [429, 'Retry-After: 60', 'Too many requests', '60'],
            'another letter case' => [429, 'retry-after: 60', 'Too many requests', '60'],
            'a list of errors' => [429, 'RETRY-AFTER: 60', '{"errors":["Too many requests"]}', '60'],
            'an empty body' => [429, 'Retry-After: 60', '', '60'],
            'a date' => [503, "Retry-After: {$date}", 'Unavailable', $date],
            'a value of 0' => [429, 'Retry-After: 0', 'Too many requests', '0'],
        ];
    }

    public function testTheMessageHasNoRetryAfterWhereTheResponseHasNone()
    {
        foreach ([[], ['Retry-After: ']] as $headers) {
            $this->assertStringNotContainsString(
                'Retry-After',
                $this->messageOf(429, $headers, '{"errors":["Too many requests"]}')
            );
        }
    }

    /**
     * The message of the exception for a response.
     *
     * @param array<string> $headers
     */
    private function messageOf(int $status, array $headers, string $body): string
    {
        $validate = new \ReflectionMethod(HttpClient::class, 'validateResponse');
        if (PHP_VERSION_ID < 80100) {
            $validate->setAccessible(true);
        }

        try {
            $validate->invoke(new HttpClient(), $body, $status, $headers, 'https://cloud.example/evidencekeys');
        } catch (CloudRequestException $exception) {
            $this->assertSame($status, $exception->httpStatusCode);

            return $exception->getMessage();
        }
        $this->fail("A {$status} did not fail.");
    }
}
