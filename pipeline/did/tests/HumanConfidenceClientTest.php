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

namespace fiftyone\pipeline\did\tests;

use fiftyone\pipeline\did\CloudException;
use fiftyone\pipeline\did\DidClient;
use fiftyone\pipeline\did\HumanConfidence;
use fiftyone\pipeline\did\NotSupportedException;
use fiftyone\pipeline\did\RedeemStatus;
use fiftyone\pipeline\did\HumanConfidenceClient;
use fiftyone\pipeline\did\HumanConfidenceRedeemResult;
use fiftyone\pipeline\did\HumanConfidenceSource;
use fiftyone\pipeline\tests\PhpMessage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The Human Confidence class library makes one request to `hc/redeem` for
 * a sealed result, reports each Redemption outcome, reports a 503 as
 * Unconfirmed, treats a redirect as a failure, and writes no credential,
 * sealed result or transaction to an error. It shares the 51Did client's
 * transport, Redemption outcome and error handling.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#required-tests
 */
final class HumanConfidenceClientTest extends TestCase
{
    private const ENDPOINT = 'https://cloud.example/api/v4/';

    private const LICENSE = 'LICENSE-KEY-0123456789ABCDEF';

    private const SEALED = 'SEALED+Result/abcdefghijklmnopqrstuvwxyz==';

    private const TRANSACTION = 'TRANSACTION-0123456789';

    /** @var array<array{method: string, url: string, headers: string[], body: string}> */
    private array $calls = [];

    /** @var array<array{status: int, body: string}> */
    private array $answers = [];

    private function client(): HumanConfidenceClient
    {
        return new HumanConfidenceClient(
            self::LICENSE,
            self::ENDPOINT,
            function (string $method, string $url, array $headers, string $body): array {
                $this->calls[] = [
                    'method' => $method,
                    'url' => $url,
                    'headers' => $headers,
                    'body' => $body,
                ];

                return array_shift($this->answers)
                    ?? throw new RuntimeException('No answer queued.');
            }
        );
    }

    /**
     * @param array<string, mixed> $json
     */
    private function answerJson(int $status, array $json): void
    {
        $this->answers[] = ['status' => $status, 'body' => (string) json_encode($json)];
    }

    private function redeem(): HumanConfidenceRedeemResult
    {
        return $this->client()->redeem(self::SEALED, self::TRANSACTION);
    }

    public function testRedeemMakesOnePostToHcRedeemWithTheInputsInTheFormBody(): void
    {
        $this->answerJson(200, [
            'status' => 'success',
            'humanConfidence' => 'High',
            'humanConfidenceSource' => 'Active',
        ]);
        $this->redeem();

        $this->assertCount(1, $this->calls);
        $this->assertSame('POST', $this->calls[0]['method']);
        $this->assertSame(self::ENDPOINT . 'hc/redeem', $this->calls[0]['url']);
        parse_str($this->calls[0]['body'], $form);
        $this->assertSame(
            [
                'sealedResult' => self::SEALED,
                'transaction' => self::TRANSACTION,
                'license' => self::LICENSE,
            ],
            $form
        );
    }

    /**
     * The License Key is given as licenseKey, by position or by name, and
     * sent as `license`.
     */
    public function testTheLicenseKeyIsGivenAsLicenseKey(): void
    {
        $this->answerJson(200, ['status' => 'unreadable', 'humanConfidence' => 'Medium']);
        (new HumanConfidenceClient(
            licenseKey: self::LICENSE,
            endpoint: self::ENDPOINT,
            transport: function (string $method, string $url, array $headers, string $body): array {
                $this->calls[] = [
                    'method' => $method,
                    'url' => $url,
                    'headers' => $headers,
                    'body' => $body,
                ];

                return array_shift($this->answers)
                    ?? throw new RuntimeException('No answer queued.');
            }
        ))->redeem(self::SEALED, self::TRANSACTION);

        parse_str($this->calls[0]['body'], $form);
        $this->assertSame(self::LICENSE, $form['license'] ?? null);
    }

    public function testATransactionNotGivenIsSentEmpty(): void
    {
        $this->answerJson(200, ['status' => 'unreadable', 'humanConfidence' => 'Medium']);
        $this->client()->redeem(self::SEALED);

        parse_str($this->calls[0]['body'], $form);
        $this->assertSame('', $form['transaction']);
    }

    /**
     * The call goes through the 51Did client's transport, so it carries
     * the same headers, the 51Did package's User-Agent among them.
     */
    public function testTheCallGoesThroughThe51DidClientsTransport(): void
    {
        $this->answerJson(200, ['status' => 'expired', 'humanConfidence' => 'Medium']);
        $this->redeem();

        $headers = $this->calls[0]['headers'];
        $this->assertSame('Accept: application/json', $headers[1]);
        $this->assertStringStartsWith('User-Agent: ' . DidClient::PACKAGE_NAME . '/', $headers[0]);
        $this->assertContains('Content-Type: application/x-www-form-urlencoded', $headers);
    }

    public function testASuccessGivesTheValueAndPassive(): void
    {
        $this->assertSuccessGives(HumanConfidenceSource::Passive);
    }

    public function testASuccessGivesTheValueAndActive(): void
    {
        $this->assertSuccessGives(HumanConfidenceSource::Active);
    }

    private function assertSuccessGives(HumanConfidenceSource $source): void
    {
        foreach (['High', 'Medium', 'Low'] as $level) {
            $this->answerJson(200, [
                'status' => 'success',
                'humanConfidence' => $level,
                'humanConfidenceSource' => $source->value,
                'verifiedAt' => '2026-11-29T21:00:00Z',
                'secondsSinceVerified' => 2,
            ]);
            $result = $this->redeem();

            $this->assertSame(RedeemStatus::Success, $result->status, $level);
            $this->assertSame(HumanConfidence::from($level), $result->humanConfidence, $level);
            $this->assertSame($source, $result->humanConfidenceSource, $level);
            $this->assertSame(2, $result->secondsSinceVerified, $level);
            $this->assertSame(200, $result->statusCode, $level);
        }
    }

    public function testEachOtherOutcomeGivesMediumAndNoSource(): void
    {
        $outcomes = [
            'expired' => RedeemStatus::Expired,
            'replayed' => RedeemStatus::Replayed,
            'unreadable' => RedeemStatus::Unreadable,
            'unconfirmed' => RedeemStatus::Unconfirmed,
        ];
        foreach ($outcomes as $word => $outcome) {
            $this->answerJson(200, ['status' => $word, 'humanConfidence' => 'Medium']);
            $result = $this->redeem();

            $this->assertSame($outcome, $result->status, $word);
            $this->assertSame($word, $result->rawStatus, $word);
            $this->assertSame(HumanConfidence::Medium, $result->humanConfidence, $word);
            $this->assertNull($result->humanConfidenceSource, $word);
        }
    }

    public function testA503IsUnconfirmedWhateverItsBodyHolds(): void
    {
        $bodies = [
            'a success' => '{"status":"success","humanConfidence":"High","humanConfidenceSource":"Active"}',
            'not JSON' => '<html>Service Unavailable</html>',
            'empty' => '',
        ];
        foreach ($bodies as $name => $body) {
            $this->answers[] = ['status' => 503, 'body' => $body];
            $result = $this->redeem();

            $this->assertSame(RedeemStatus::Unconfirmed, $result->status, $name);
            $this->assertSame(HumanConfidence::Medium, $result->humanConfidence, $name);
            $this->assertNull($result->humanConfidenceSource, $name);
            $this->assertSame(503, $result->statusCode, $name);
        }
        $this->assertCount(count($bodies), $this->calls);
    }

    public function testAnAnswerThatIsNotAJsonObjectOrHoldsNoStatusIsUnreadable(): void
    {
        $bodies = [
            'not JSON' => '<html>',
            'a JSON array' => '["success"]',
            'a JSON string' => '"success"',
            'an empty object' => '{}',
            'no status' => '{"humanConfidence":"High","humanConfidenceSource":"Active"}',
            'a status not a string' => '{"status":1,"humanConfidence":"High","humanConfidenceSource":"Active"}',
        ];
        foreach ($bodies as $name => $body) {
            $this->answers[] = ['status' => 200, 'body' => $body];
            $result = $this->redeem();

            $this->assertSame(RedeemStatus::Unreadable, $result->status, $name);
            $this->assertSame(HumanConfidence::Medium, $result->humanConfidence, $name);
            $this->assertNull($result->humanConfidenceSource, $name);
        }
    }

    /**
     * A word the client does not know is never read as a pass, and a
     * success whose Value or source it does not know is not either.
     */
    public function testAWordNotKnownIsUnreadable(): void
    {
        $answers = [
            'a status not known' => ['status' => 'verified', 'humanConfidence' => 'High', 'humanConfidenceSource' => 'Active'],
            'a Value not known' => ['status' => 'success', 'humanConfidence' => 'VeryHigh', 'humanConfidenceSource' => 'Active'],
            'Absent' => ['status' => 'success', 'humanConfidence' => 'Absent', 'humanConfidenceSource' => 'Active'],
            'no source' => ['status' => 'success', 'humanConfidence' => 'High'],
            'a source not known' => ['status' => 'success', 'humanConfidence' => 'High', 'humanConfidenceSource' => 'active'],
        ];
        foreach ($answers as $name => $json) {
            $this->answerJson(200, $json);
            $result = $this->redeem();

            $this->assertSame(RedeemStatus::Unreadable, $result->status, $name);
            $this->assertSame($json['status'], $result->rawStatus, $name);
            $this->assertSame(HumanConfidence::Medium, $result->humanConfidence, $name);
            $this->assertNull($result->humanConfidenceSource, $name);
        }
    }

    /**
     * A redirect answer is a failure whose error names the endpoint and
     * the status, holds no credential, sealed result or transaction, and
     * comes from the one request.
     */
    public function testARedirectIsAFailure(): void
    {
        foreach ([301, 302, 303, 307, 308] as $status) {
            $this->calls = [];
            $this->answers[] = [
                'status' => $status,
                'body' => 'Moved to https://elsewhere.example/hc/redeem?license=' . self::LICENSE,
            ];
            try {
                $this->redeem();
                $this->fail("A {$status} gave a result.");
            } catch (CloudException $e) {
                $this->assertSame($status, $e->getStatusCode());
                $this->assertStringContainsString(self::ENDPOINT . 'hc/redeem', $e->getMessage());
                $this->assertStringContainsString((string) $status, $e->getMessage());
                $this->assertNoSecretIn($e->getMessage() . $e->getBody());
            }
            $this->assertCount(1, $this->calls, (string) $status);
        }
    }

    /**
     * The default transport follows no redirect. A stand-in answers 302 and
     * then 307 with a Location on a second stand-in's port, and nothing
     * reaches the second port.
     */
    public function testTheDefaultTransportFollowsNoRedirect(): void
    {
        $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR .
            'hc-client-redirect-' . bin2hex(random_bytes(8));
        mkdir($folder);
        $reached = $folder . DIRECTORY_SEPARATOR . 'reached.log';
        $second = self::serve($folder, 'second', '<?php
file_put_contents(' . var_export($reached, true) . ', $_SERVER["REQUEST_URI"] . "\n", FILE_APPEND);
header("Content-Type: application/json");
echo json_encode(["status" => "success", "humanConfidence" => "High", "humanConfidenceSource" => "Active"]);
');
        try {
            foreach ([302, 307] as $status) {
                $first = self::serve($folder, 'first' . $status, '<?php
http_response_code(' . $status . ');
header("Location: ' . $second['url'] . 'api/v4/hc/redeem");
');
                try {
                    $client = new HumanConfidenceClient(self::LICENSE, $first['url'] . 'api/v4/');
                    try {
                        $client->redeem(self::SEALED, self::TRANSACTION);
                        $this->fail("A {$status} gave a result.");
                    } catch (CloudException $e) {
                        $this->assertSame($status, $e->getStatusCode());
                        $this->assertStringContainsString($first['url'] . 'api/v4/hc/redeem', $e->getMessage());
                        $this->assertNoSecretIn($e->getMessage() . $e->getBody());
                    }
                } finally {
                    self::stop($first);
                }
                $this->assertFileDoesNotExist($reached, (string) $status);
            }
        } finally {
            self::stop($second);
            PhpMessage::take(static fn () => is_file($reached) ? unlink($reached) : true);
            PhpMessage::take(static fn () => rmdir($folder));
        }
    }

    public function testOtherStatusesThrowAndReportNoOutcome(): void
    {
        $this->answers[] = ['status' => 404, 'body' => 'Not found'];
        try {
            $this->redeem();
            $this->fail('A 404 gave a result.');
        } catch (NotSupportedException $e) {
            $this->assertStringContainsString(self::ENDPOINT . 'hc/redeem', $e->getMessage());
        }

        $this->answers[] = ['status' => 500, 'body' => 'Failed'];
        try {
            $this->redeem();
            $this->fail('A 500 gave a result.');
        } catch (CloudException $e) {
            $this->assertSame(500, $e->getStatusCode());
            $this->assertStringContainsString('500', $e->getMessage());
        }

        $this->answerJson(400, ['errors' => ['sealedResult is required.']]);
        try {
            $this->redeem();
            $this->fail('A 400 gave a result.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('The redeem endpoint answered 400: sealedResult is required.', $e->getMessage());
        }
        $this->assertCount(3, $this->calls);
    }

    /**
     * No error message, and no body an error carries, holds the License
     * Key, the sealed result or the transaction, as they are, URL encoded,
     * or as JSON writes them.
     */
    public function testNoErrorHoldsTheLicenseKeyTheSealedResultOrTheTransaction(): void
    {
        $echo = '';
        foreach ([self::LICENSE, self::SEALED, self::TRANSACTION] as $secret) {
            $echo .= $secret . ' ' . rawurlencode($secret) . ' ' . urlencode($secret) . ' ' .
                substr((string) json_encode($secret), 1, -1) . ' ';
        }
        foreach ([400, 404, 302, 500] as $status) {
            $this->answers[] = [
                'status' => $status,
                'body' => (string) json_encode(['errors' => ['Refused ' . $echo], 'detail' => $echo]),
            ];
            try {
                $this->redeem();
                $this->fail("A {$status} gave a result.");
            } catch (CloudException $e) {
                $this->assertNoSecretIn($e->getMessage() . $e->getBody());
            } catch (InvalidArgumentException $e) {
                $this->assertNoSecretIn($e->getMessage());
            }
        }

        $client = new HumanConfidenceClient(
            self::LICENSE,
            self::ENDPOINT,
            static function () use ($echo): array {
                throw new RuntimeException('Could not connect: ' . $echo);
            }
        );
        try {
            $client->redeem(self::SEALED, self::TRANSACTION);
            $this->fail('A failed connection gave a result.');
        } catch (RuntimeException $e) {
            $this->assertNoSecretIn($e->getMessage());
        }
    }

    /**
     * The License Key is hidden whole, and a sealed result that overlaps it is
     * hidden only where the two are apart.
     */
    public function testTheLicenseKeyIsHiddenWithASealedResultThatOverlapsIt(): void
    {
        $before = 'Sorry, but this call was refused. The key is ';
        $after = ' for this account of yours, sorry';
        foreach ([
            [substr(self::LICENSE, -1) . $after, $before . '(hidden)(hidden)'],
            [$before . substr(self::LICENSE, 0, 1), '(hidden)(hidden)' . $after],
            ['KEY-0123', $before . '(hidden)' . $after],
            [$after, $before . '(hidden)(hidden)'],
        ] as [$sealed, $shown]) {
            $text = $this->errorFor($sealed, $before . self::LICENSE . $after);
            for ($i = 0; $i <= strlen(self::LICENSE) - 4; ++$i) {
                $this->assertStringNotContainsString(substr(self::LICENSE, $i, 4), $text);
            }
            $this->assertSame($shown, $text);
        }
        $this->assertSame('is (hidden).', $this->errorFor('abcabc', 'is abcabcabc.'));
    }

    /** What replaced the key isn't searched for the sealed result. */
    public function testWhatReplacedTheLicenseKeyIsNotSearchedAgain(): void
    {
        foreach (['hidden', '(', 'hid', 'd)'] as $sealed) {
            $this->assertSame('Refused (hidden).', $this->errorFor($sealed, 'Refused ' . self::LICENSE . '.'));
            foreach ([404, 500] as $status) {
                $this->answers[] = ['status' => $status, 'body' => 'Refused ' . self::LICENSE . '.'];
                try {
                    $this->client()->redeem($sealed, self::TRANSACTION);
                    $this->fail("A {$status} gave a result.");
                } catch (CloudException $e) {
                    $this->assertSame('Refused (hidden).', $e->getBody());
                }
            }
        }
    }

    /**
     * An exception of the caller's own transport keeps its type, its status
     * and its headers with a sealed result that is one digit or one letter.
     */
    public function testAShortSealedResultChangesOnlyTheMessageOfTheTransport(): void
    {
        foreach (['60', '4', 'e'] as $sealed) {
            $sent = new class ('Status 460 for ' . self::LICENSE, 460) extends RuntimeException {
                public int $status = 460;

                /** @var array<string, string> */
                public array $headers = ['Retry-After' => '60', 'X-Name' => 'other'];
            };
            $client = new HumanConfidenceClient(
                self::LICENSE,
                self::ENDPOINT,
                static function () use ($sent): array {
                    throw $sent;
                }
            );
            try {
                $client->redeem($sealed, self::TRANSACTION);
                $this->fail('A failed transport gave a result.');
            } catch (RuntimeException $e) {
                $this->assertSame($sent, $e);
                $this->assertSame([460, 460], [$e->getCode(), $sent->status]);
                $this->assertSame(['Retry-After' => '60', 'X-Name' => 'other'], $sent->headers);
                $this->assertSame(
                    str_replace($sealed, '(hidden)', 'Status 460 for ') . '(hidden)',
                    $e->getMessage()
                );
            }
        }
    }

    public function testASealedResultIsHiddenInTheMessageOfAnError(): void
    {
        foreach ([str_repeat('Ab1.', 1000), str_repeat('+', 4000)] as $sealed) {
            $text = $this->errorFor($sealed, 'Refused ' . strtolower(self::LICENSE) . " and {$sealed} end");
            $this->assertTrue($text === 'Refused (hidden) and (hidden) end');
        }
    }

    /** A sealed result is hidden beside a text that is like it. */
    public function testASealedResultIsHiddenBesideATextLikeIt(): void
    {
        foreach (self::resultsAndTextsLikeThem() as $name => [$sealed, $beside]) {
            $error = 'Refused ' . self::LICENSE . " and {$sealed} {$beside}";
            $shown = '(hidden)';
            $this->assertSame("Refused (hidden) and (hidden) {$shown}", $this->errorFor($sealed, $error), $name);
        }
    }

    /** A sealed result is hidden in an answer that lists errors. */
    public function testASealedResultIsHiddenInAnAnswerThatListsErrors(): void
    {
        $sealed = str_repeat('b', 4000);
        $errors = array_map(static fn (int $i): string => "entry {$i}", range(1, 500));
        $this->assertSame(
            implode(' ', [...$errors, '(hidden)', '(hidden)']),
            $this->errorFor($sealed, ...$errors, ...[self::LICENSE, $sealed])
        );
    }

    /**
     * Sealed results, each with a text like it to put beside it.
     *
     * @return array<string, array{string, string}>
     */
    private static function resultsAndTextsLikeThem(): array
    {
        $run = str_repeat('a', 400);
        $text = str_repeat('a', 3200);

        return [
            'one other letter in the middle' => ["{$run}b{$run}", $text],
            'one other letter second' => ["ab{$run}{$run}", $text],
            'one other letter last' => ["{$run}{$run}b", $text],
            'one letter alone' => [$run, $text],
            'one that repeats' => [str_repeat('ab', 400) . 'a', str_repeat('ab', 400)],
        ];
    }

    /** The message of the error for a refusal that gives the reasons. */
    private function errorFor(string $sealed, string ...$reasons): string
    {
        $client = new HumanConfidenceClient(
            self::LICENSE,
            self::ENDPOINT,
            static fn (): array => ['status' => 400, 'body' => (string) json_encode(['errors' => $reasons])]
        );
        try {
            $client->redeem($sealed, self::TRANSACTION);
        } catch (InvalidArgumentException $e) {
            $start = 'The redeem endpoint answered 400: ';
            $this->assertStringStartsWith($start, $e->getMessage());

            return substr($e->getMessage(), strlen($start));
        }
        $this->fail('A 400 gave a result.');
    }

    public function testEachLicenseKeyOfSeveralIsHiddenInAnyLetterCase(): void
    {
        foreach ([400, 500] as $status) {
            $client = new HumanConfidenceClient(
                'FIRSTKEY1|SECONDKEY2',
                self::ENDPOINT,
                static fn (): array => ['status' => $status, 'body' => 'Refused secondkey2.']
            );
            try {
                $client->redeem(self::SEALED, self::TRANSACTION);
                $this->fail("A {$status} gave a result.");
            } catch (RuntimeException | InvalidArgumentException $e) {
                $this->assertStringContainsString('Refused (hidden).', $e->getMessage());
            }
        }
    }

    /** The key is hidden in the result of an answer that worked. */
    public function testTheLicenseKeyIsHiddenInAResult(): void
    {
        foreach ([200, 503] as $status) {
            $client = new HumanConfidenceClient(
                'SECRET+KEY/1',
                self::ENDPOINT,
                static fn (): array => ['status' => $status, 'body' => '{"status": "Redeemed", '
                    . '"SECRET+KEY/1": 1.50, "context": {"humanConfidence": null, '
                    . '"humanConfidenceNullReason": "Not with \\u0053ECRET\\u002bKEY\\/1."}}']
            );
            $result = $client->redeem(self::SEALED, self::TRANSACTION);
            $this->assertStringContainsString('"(hidden)": 1.50', $result->raw);
            $this->assertStringContainsString('Not with (hidden).', $result->raw);
            $this->assertStringNotContainsString('ECRET', print_r([$result, $client], true));
        }
    }

    /**
     * An exception of the caller's own transport is the one given, with the
     * key, the sealed result, and the transaction hidden in its message and
     * its stack trace.
     */
    public function testAnExceptionOfTheTransportHasNoSecretInItsMessageOrStackTrace(): void
    {
        foreach ([\DomainException::class, RuntimeException::class, \TypeError::class] as $type) {
            $sent = null;
            $client = new HumanConfidenceClient(
                self::LICENSE,
                self::ENDPOINT,
                static function (string $method, string $url, array $headers, string $body) use ($type, &$sent): array {
                    throw $sent = new $type("Not sent: {$body}", 3, new RuntimeException($body));
                }
            );
            try {
                $client->redeem(self::SEALED, self::TRANSACTION);
                $this->fail('A failed transport gave a result.');
            } catch (\Throwable $e) {
                $this->assertSame($sent, $e);
                $this->assertSame(3, $e->getCode());
                $this->assertSame(
                    'Not sent: sealedResult=(hidden)&transaction=(hidden)&license=(hidden)',
                    $e->getMessage()
                );
                $this->assertStringContainsString(rawurlencode(self::LICENSE), $e->getPrevious()->getMessage());
                $arguments = array_column($e->getTrace(), 'args');
                array_walk_recursive($arguments, function ($argument): void {
                    if (is_string($argument)) {
                        $this->assertStringNotContainsString(self::LICENSE, $argument);
                        $this->assertStringNotContainsString(rawurlencode(self::LICENSE), $argument);
                        $this->assertStringNotContainsString(self::SEALED, $argument);
                        $this->assertStringNotContainsString(rawurlencode(self::SEALED), $argument);
                        $this->assertStringNotContainsString(self::TRANSACTION, $argument);
                    }
                });
            }
        }
    }

    /** The stack trace of an error has none of what the call was given. */
    public function testNoStackTraceHasASecret(): void
    {
        foreach ([302, 400, 404, 500] as $status) {
            $this->answers[] = ['status' => $status, 'body' => 'Refused'];
            try {
                $this->client()->redeem(self::SEALED, self::TRANSACTION);
                $this->fail("A {$status} gave a result.");
            } catch (RuntimeException | InvalidArgumentException $e) {
                $this->assertNoSecretInTrace($e);
            }
        }
        // Nothing listens on port 1, so the default transport throws.
        try {
            (new HumanConfidenceClient(self::LICENSE, 'http://127.0.0.1:1/'))
                ->redeem(self::SEALED, self::TRANSACTION);
            $this->fail('No answer gave a result.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No response from', $e->getMessage());
            $this->assertNoSecretInTrace($e);
        }
    }

    public function testTheEndpointIsTheOneGivenThenTheEnvironmentThenTheDefault(): void
    {
        $previous = getenv(HumanConfidenceClient::CLOUD_ENDPOINT_VARIABLE);
        try {
            putenv(HumanConfidenceClient::CLOUD_ENDPOINT_VARIABLE . '=https://from.environment/api/v4');
            $this->assertSame(
                'https://given.example/api/v4/',
                (new HumanConfidenceClient(self::LICENSE, 'https://given.example/api/v4'))->getEndpoint()
            );
            $this->assertSame(
                'https://from.environment/api/v4/',
                (new HumanConfidenceClient(self::LICENSE))->getEndpoint()
            );
            putenv(HumanConfidenceClient::CLOUD_ENDPOINT_VARIABLE);
            $this->assertSame(
                HumanConfidenceClient::DEFAULT_ENDPOINT,
                (new HumanConfidenceClient(self::LICENSE))->getEndpoint()
            );
        } finally {
            putenv($previous === false
                ? HumanConfidenceClient::CLOUD_ENDPOINT_VARIABLE
                : HumanConfidenceClient::CLOUD_ENDPOINT_VARIABLE . '=' . $previous);
        }
    }

    public function testAnEmptyLicenseKeyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HumanConfidenceClient(' ');
    }

    private function assertNoSecretInTrace(\Throwable $failure): void
    {
        $arguments = array_column($failure->getTrace(), 'args');
        $this->assertNotEmpty($arguments);
        array_walk_recursive($arguments, function ($argument): void {
            // An object can hold the whole test run.
            if (is_string($argument)) {
                $this->assertNoSecretIn($argument);
            }
        });
    }

    private function assertNoSecretIn(string $text): void
    {
        foreach ([self::LICENSE, self::SEALED, self::TRANSACTION] as $secret) {
            foreach ([$secret, rawurlencode($secret), urlencode($secret), substr((string) json_encode($secret), 1, -1)] as $form) {
                $this->assertStringNotContainsString($form, $text);
            }
        }
    }


    /**
     * Serves a router script with PHP's built-in server on a free port.
     *
     * @return array{process: resource, url: string, router: string}
     */
    private static function serve(string $folder, string $name, string $script): array
    {
        $router = $folder . DIRECTORY_SEPARATOR . $name . '.php';
        file_put_contents($router, $script);
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            self::fail('No free port: ' . $errstr);
        }
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($address, (int) strrpos($address, ':') + 1);

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [0 => ['pipe', 'r'], 1 => ['file', $router . '.out', 'a'], 2 => ['file', $router . '.out', 'a']],
            $pipes
        );
        if (!is_resource($process)) {
            self::fail('The stand-in could not be started.');
        }
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $connection = PhpMessage::take(static function () use ($port) {
                return fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            });
            if ($connection !== false) {
                fclose($connection);

                return ['process' => $process, 'url' => 'http://127.0.0.1:' . $port . '/', 'router' => $router];
            }
            usleep(100000);
        }
        self::fail('The stand-in did not start.');
    }

    /**
     * Stops a stand-in and removes its router and its output.
     *
     * @param array{process: resource, url: string, router: string} $server
     */
    private static function stop(array $server): void
    {
        proc_terminate($server['process']);
        proc_close($server['process']);
        foreach ([$server['router'], $server['router'] . '.out'] as $file) {
            PhpMessage::take(static fn () => is_file($file) ? unlink($file) : true);
        }
    }
}
