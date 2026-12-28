<?php
/* *********************************************************************
 * This Original Work is copyright of 51 Degrees Mobile Experts Limited.
 * Copyright 2026 51 Degrees Mobile Experts Limited, Davidson House,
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

namespace fiftyone\pipeline\cloudrequestengine\tests;

use fiftyone\pipeline\cloudrequestengine\CloudEngine;
use fiftyone\pipeline\cloudrequestengine\CloudRequestEngine;
use fiftyone\pipeline\cloudrequestengine\CloudRequestException;
use fiftyone\pipeline\cloudrequestengine\Constants;
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\PipelineBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The combinations of resource key, license key and requested properties in
 * the Credentials section of the cloud request engine specification, and
 * where each credential travels in the requests the engine makes.
 */
class CredentialsTests extends TestCase
{
    public const resourceKey = 'AAAAAAAAAAAA';
    public const licenseKey = 'LICENSEKEY1234567890';
    public const requested = ['device.ismobile', 'device.istablet'];
    public const failure = 'The request was refused.';

    /**
     * The License Key as a message of the Cloud Request Engine shows it,
     * hidden whole, as no part of it may be written.
     */
    public const maskedLicenseKey = '(hidden)';

    /** @var array<array{string, string, null|string}> */
    private array $requests = [];

    /**
     * A client that records every request as [method, url, body] and
     * answers each endpoint with canned data, the data request with
     * $dataAnswer where one is given. A request whose URL contains $failing
     * is refused instead, with an error that names the license key, as the
     * cloud service's refusal of a license key does.
     */
    private function recordingClient(?string $failing = null, ?string $dataAnswer = null): HttpClient
    {
        $this->requests = [];
        $client = $this->createStub(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            function (string $type, string $url, ?string $content) use ($failing, $dataAnswer): string {
                $this->requests[] = [$type, $url, $content];
                $lower = strtolower($url);
                if ($failing !== null && strpos($lower, $failing) !== false) {
                    throw new CloudRequestException(
                        self::failure . " License key(s): '" . self::licenseKey . "'",
                        403,
                        []
                    );
                }
                if (strpos($lower, 'accessibleproperties') !== false) {
                    return '{"Products": {"device": {"Properties": [' .
                        '{"Name": "IsMobile", "Type": "Boolean"}]}}}';
                }
                if (strpos($lower, 'evidencekeys') !== false) {
                    return '["query.User-Agent"]';
                }

                return $dataAnswer ?? '{"device":{"ismobile":true}}';
            }
        );

        return $client;
    }

    /**
     * A logger that keeps the message of every entry, at every level.
     */
    private static function memoryLogger(): Logger
    {
        return new class ('trace') extends Logger {
            /** @var array<string> */
            public array $messages = [];

            public function logInternal(array $log): void
            {
                $this->messages[] = $log['message'];
            }
        };
    }

    /**
     * Builds the engine, which asks for the evidence keys and accessible
     * properties, in a pipeline and processes one request through it. The
     * engine is null when the build failed.
     *
     * @param array<string, mixed> $settings
     * @return array{requests: array<array{string, string, array<string, string>}>, logged: array<string>, thrown: array<\Throwable>, engine: null|CloudRequestEngine}
     */
    private function process(array $settings, ?string $failing = null): array
    {
        $logger = self::memoryLogger();
        $engine = null;
        $thrown = [];
        try {
            // A refused discovery request fails the build.
            $engine = new CloudRequestEngine(array_merge(
                ['httpClient' => $this->recordingClient($failing)],
                $settings
            ));
            $pipeline = (new PipelineBuilder())->add($engine)->addLogger($logger)->build();
            $data = $pipeline->createFlowData();
            $data->evidence->set('query.User-Agent', 'iPhone');
            $data->process();
        } catch (\Throwable $e) {
            $thrown[] = $e;
        }

        $requests = [];
        foreach ($this->requests as [$type, $url, $content]) {
            $fields = [];
            parse_str((string) $content, $fields);
            // The Sequence Element the builder adds sets these on every
            // request.
            unset($fields['session-id'], $fields['sequence']);
            $requests[] = [$type, $url, $fields];
        }

        return [
            'requests' => $requests,
            'logged' => $logger->messages,
            'thrown' => $thrown,
            'engine' => $engine
        ];
    }

    /**
     * @param array<array{string, string, array<string, string>}> $requests
     * @return array{string, string, array<string, string>}
     */
    private static function propertiesRequest(array $requests): array
    {
        foreach ($requests as $request) {
            if (stripos($request[1], 'accessibleproperties') !== false) {
                return $request;
            }
        }
        self::fail('No accessible properties request was made');
    }

    /**
     * @param array<array{string, string, array<string, string>}> $requests
     * @return array{string, string, array<string, string>}
     */
    private static function dataRequest(array $requests): array
    {
        return $requests[count($requests) - 1];
    }

    public function testResourceKeyAloneKeepsItsRouteAndNamesTheKeyInTheBody(): void
    {
        $result = $this->process(['resourceKey' => self::resourceKey]);

        $this->assertSame([], $result['thrown']);
        [$type, $url, $fields] = self::dataRequest($result['requests']);
        $this->assertSame('POST', $type);
        $this->assertSame(CloudEndPoint::expected() . self::resourceKey . '.json?', $url);
        $this->assertSame(
            ['User-Agent' => 'iPhone', 'resource' => self::resourceKey],
            $fields
        );

        [$type, $url, $fields] = self::propertiesRequest($result['requests']);
        $this->assertSame('GET', $type);
        $this->assertSame(
            CloudEndPoint::expected() . 'accessibleProperties?resource=' . self::resourceKey,
            $url
        );
        $this->assertSame([], $fields);
    }

    public function testResourceKeyWithLicenseKeySendsTheLicenseKeyInTheBody(): void
    {
        $result = $this->process([
            'resourceKey' => self::resourceKey,
            'licenseKey' => self::licenseKey
        ]);

        $this->assertSame([], $result['thrown']);
        [$type, $url, $fields] = self::propertiesRequest($result['requests']);
        $this->assertSame('POST', $type);
        $this->assertSame(CloudEndPoint::expected() . 'accessibleProperties', $url);
        $this->assertSame(
            ['resource' => self::resourceKey, 'license' => self::licenseKey],
            $fields
        );

        [, $url, $fields] = self::dataRequest($result['requests']);
        $this->assertSame(CloudEndPoint::expected() . self::resourceKey . '.json?', $url);
        $this->assertSame([
            'User-Agent' => 'iPhone',
            'resource' => self::resourceKey,
            'license' => self::licenseKey
        ], $fields);
    }

    public function testResourceKeyLicenseKeyAndPropertiesSendsAllThree(): void
    {
        $result = $this->process([
            'resourceKey' => self::resourceKey,
            'licenseKey' => self::licenseKey,
            'requestedProperties' => self::requested
        ]);

        $this->assertSame([], $result['thrown']);
        [, $url, $fields] = self::dataRequest($result['requests']);
        $this->assertSame(CloudEndPoint::expected() . self::resourceKey . '.json?', $url);
        $this->assertSame([
            'User-Agent' => 'iPhone',
            'resource' => self::resourceKey,
            'license' => self::licenseKey,
            'values' => 'device.ismobile,device.istablet'
        ], $fields);
    }

    public function testResourceKeyWithPropertiesAndNoLicenseKeySendsTheList(): void
    {
        $result = $this->process([
            'resourceKey' => self::resourceKey,
            'requestedProperties' => self::requested
        ]);

        $this->assertSame([], $result['thrown']);
        [, $url, $fields] = self::dataRequest($result['requests']);
        $this->assertSame(CloudEndPoint::expected() . self::resourceKey . '.json?', $url);
        $this->assertSame([
            'User-Agent' => 'iPhone',
            'resource' => self::resourceKey,
            'values' => 'device.ismobile,device.istablet'
        ], $fields);

        [$type, $url] = self::propertiesRequest($result['requests']);
        $this->assertSame('GET', $type);
        $this->assertSame(
            CloudEndPoint::expected() . 'accessibleProperties?resource=' . self::resourceKey,
            $url
        );
    }

    public function testLicenseKeyWithPropertiesSendsLicenseAndValuesOnly(): void
    {
        $result = $this->process([
            'licenseKey' => self::licenseKey,
            'requestedProperties' => self::requested
        ]);

        $this->assertSame([], $result['thrown']);
        [$type, $url, $fields] = self::dataRequest($result['requests']);
        $this->assertSame('POST', $type);
        $this->assertSame(CloudEndPoint::expected() . 'json', $url);
        $this->assertSame([
            'User-Agent' => 'iPhone',
            'license' => self::licenseKey,
            'values' => 'device.ismobile,device.istablet'
        ], $fields);
    }

    public function testLicenseKeyAloneDiscoversPropertiesAndEvidenceKeys(): void
    {
        $result = $this->process([
            'licenseKey' => self::licenseKey,
            'requestedProperties' => self::requested
        ]);

        $this->assertSame([], $result['thrown']);
        [$type, $url, $fields] = self::propertiesRequest($result['requests']);
        $this->assertSame('POST', $type);
        $this->assertSame(CloudEndPoint::expected() . 'accessibleProperties', $url);
        $this->assertSame(['license' => self::licenseKey], $fields);
        $this->assertArrayHasKey('ismobile', $result['engine']->flowElementProperties['device']);

        $this->assertContains(
            ['GET', CloudEndPoint::expected() . 'evidencekeys', []],
            $result['requests']
        );
        $this->assertSame(
            ['query.User-Agent'],
            $result['engine']->getEvidenceKeyFilter()->getList()
        );
    }

    public function testAListMayBeOneCommaSeparatedString(): void
    {
        $engine = new CloudRequestEngine([
            'licenseKey' => self::licenseKey,
            'requestedProperties' => ' device.ismobile , device.istablet,',
            'httpClient' => $this->recordingClient()
        ]);

        $this->assertSame(self::requested, $engine->requestedProperties);
    }

    public function testABlankKeyIsAbsentAndAnyOtherKeyIsKeptAsGiven(): void
    {
        $engine = new CloudRequestEngine([
            'resourceKey' => ' ' . self::resourceKey . "\n",
            'licenseKey' => '   ',
            'requestedProperties' => [' ', ''],
            'httpClient' => $this->recordingClient()
        ]);

        $this->assertSame(' ' . self::resourceKey . "\n", $engine->resourceKey);
        $this->assertSame('', $engine->licenseKey);
        $this->assertSame([], $engine->requestedProperties);
    }

    public function testLicenseKeyWithoutPropertiesIsRefused(): void
    {
        foreach ([[], ['requestedProperties' => []], ['requestedProperties' => ' , ']] as $extra) {
            try {
                new CloudRequestEngine(array_merge(['licenseKey' => self::licenseKey], $extra));
                $this->fail('The engine should not build');
            } catch (\Exception $e) {
                $this->assertSame(Constants::MESSAGE_LICENSE_KEY_NEEDS_PROPERTIES, $e->getMessage());
            }
        }
        $this->assertStringContainsString('400', Constants::MESSAGE_LICENSE_KEY_NEEDS_PROPERTIES);
    }

    public function testNoCredentialIsRefused(): void
    {
        foreach ([
            [],
            ['requestedProperties' => self::requested],
            ['resourceKey' => ' ', 'licenseKey' => "\t", 'requestedProperties' => self::requested]
        ] as $settings) {
            try {
                new CloudRequestEngine($settings);
                $this->fail('The engine should not build');
            } catch (\Exception $e) {
                $this->assertSame(Constants::MESSAGE_NO_CREDENTIAL, $e->getMessage());
            }
        }
        $this->assertStringContainsString('401', Constants::MESSAGE_NO_CREDENTIAL);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function withLicenseKey(): array
    {
        return [
            'resource and license keys' => [[
                'resourceKey' => self::resourceKey,
                'licenseKey' => self::licenseKey
            ]],
            'resource and license keys and properties' => [[
                'resourceKey' => self::resourceKey,
                'licenseKey' => self::licenseKey,
                'requestedProperties' => self::requested
            ]],
            'license key and properties' => [[
                'licenseKey' => self::licenseKey,
                'requestedProperties' => self::requested
            ]]
        ];
    }

    /**
     * @dataProvider withLicenseKey
     * @param array<string, mixed> $settings
     */
    #[DataProvider('withLicenseKey')]
    public function testNoRequestCarriesTheLicenseKeyInItsUrl(array $settings): void
    {
        $requests = $this->process($settings)['requests'];

        $this->assertGreaterThan(2, count($requests));
        foreach ($requests as [, $url]) {
            $this->assertStringNotContainsString(self::licenseKey, $url);
        }
    }

    /**
     * @dataProvider withLicenseKey
     * @param array<string, mixed> $settings
     */
    #[DataProvider('withLicenseKey')]
    public function testFailedRequestsLogAndThrowNothingHoldingTheLicenseKey(array $settings): void
    {
        // The discovery request, then the data request, which is named by
        // the resource key where there is one, and is otherwise the data
        // path under the address the engine uses.
        $dataPath = isset($settings['resourceKey'])
            ? strtolower(self::resourceKey) . '.json'
            : strtolower(CloudEndPoint::expected() . Constants::LICENSE_DATA_PATH);
        foreach (['accessibleproperties', $dataPath] as $failing) {
            $result = $this->process($settings, $failing);

            $this->assertCount(1, $result['thrown'], $failing);
            $text = implode("\n", $result['logged']);
            foreach ($result['thrown'] as $e) {
                $text .= "\n" . $e->getMessage();
            }
            $this->assertStringContainsString(self::failure, $text);
            $this->assertStringContainsString(
                "License key(s): '" . self::maskedLicenseKey . "'",
                $text
            );
            $this->assertStringNotContainsString(self::licenseKey, $text);
            $this->assertStringNotContainsString(substr(self::licenseKey, -4), $text);
        }
    }

    public function testPropertiesTheAnswerLeavesOutAreLoggedOnce(): void
    {
        // Names match in any case, and a null with its reason counts as
        // answered.
        $engine = new CloudRequestEngine([
            'licenseKey' => self::licenseKey,
            'requestedProperties' => ['Device.IsMobile', 'device.istablet', 'device.iscrawler'],
            'httpClient' => $this->recordingClient(
                null,
                '{"device":{"ismobile":true,"istablet":null,' .
                    '"istabletnullreason":"No value on this request"}}'
            )
        ]);
        $logger = self::memoryLogger();
        $pipeline = (new PipelineBuilder())->add($engine)->addLogger($logger)->build();
        for ($i = 0; $i < 2; $i++) {
            $data = $pipeline->createFlowData();
            $data->evidence->set('query.User-Agent', 'iPhone');
            $data->process();
        }

        $this->assertSame(
            [sprintf(Constants::MESSAGE_PROPERTIES_NOT_COVERED, 'device.iscrawler')],
            $logger->messages
        );
    }

    public function testANameAResourceKeyAnswerLeavesOutIsReportedAsNotAProperty(): void
    {
        $engine = new CloudRequestEngine([
            'resourceKey' => self::resourceKey,
            'requestedProperties' => ['device.ismobile', 'device.notaproperty'],
            'httpClient' => $this->recordingClient()
        ]);
        $logger = self::memoryLogger();
        $pipeline = (new PipelineBuilder())->add($engine)->addLogger($logger)->build();
        $data = $pipeline->createFlowData();
        $data->evidence->set('query.User-Agent', 'iPhone');
        $data->process();

        $this->assertCount(1, $logger->messages);
        $this->assertStringContainsString('device.notaproperty', $logger->messages[0]);
        $this->assertStringContainsString(
            'not properties the cloud service knows',
            $logger->messages[0]
        );
        $this->assertStringNotContainsString('keys in use', $logger->messages[0]);
    }

    /**
     * The Property metadata comes from the accessible properties answer
     * alone, under a resource key or a license key. A requested name the
     * answer leaves out gets none, because its type would be unknown.
     */
    public function testPropertyMetadataComesOnlyFromTheAccessiblePropertiesAnswer(): void
    {
        foreach ([
            ['resourceKey' => self::resourceKey],
            ['licenseKey' => self::licenseKey]
        ] as $settings) {
            $engine = new CloudRequestEngine(array_merge($settings, [
                'requestedProperties' => ['device.ismobile', 'device.istablet'],
                'httpClient' => $this->recordingClient()
            ]));
            $device = new CloudEngine();
            $device->dataKey = 'device';
            (new PipelineBuilder())->add($engine)->add($device)->build();

            $this->assertSame(['device'], array_keys($engine->flowElementProperties));
            $this->assertSame(
                ['ismobile'],
                array_keys($engine->flowElementProperties['device'])
            );
            $this->assertSame(
                'Boolean',
                $engine->flowElementProperties['device']['ismobile']['type']
            );
            $this->assertSame(['ismobile'], array_keys($device->getProperties()));
        }
    }

    /**
     * The key as written, in lower case, and escaped for a URL and by JSON,
     * and one key of several joined in the setting.
     */
    public function testTheLicenseKeyIsHiddenInAValueAndAReason(): void
    {
        foreach ([
            ['SECRET+KEY123', 'SECRET+KEY123'],
            ['SECRET+KEY123', 'secret+key123'],
            ['SECRET+KEY123', 'SECRET\u002BKEY123'],
            ['SECRET+KEY123', 'SECRET%2bKEY123'],
            ['SECRET+KEY123|OTHER+KEY456', 'other+key456'],
            ['SECRET+KEY123, OTHER+KEY456', 'OTHER+KEY456'],
        ] as [$setting, $sent]) {
            $answer = '{"device": {"ismobile": null, "ismobilenullreason": "Not with KEY.", ' .
                '"name": "Is \"KEY\"", "id": 12345678901234567890, "price": 51.50, "none": {}, "names": ["KEY"]}}';
            $engine = new CloudRequestEngine([
                'licenseKey' => $setting,
                'requestedProperties' => ['device.ismobile'],
                'httpClient' => $this->recordingClient(null, str_replace('KEY"', $sent . '"', str_replace(
                    ['KEY.', 'KEY\\"'],
                    [$sent . '.', $sent . '\\"'],
                    $answer
                ))),
            ]);
            $device = new CloudEngine();
            $device->dataKey = 'device';
            $data = (new PipelineBuilder())->add($engine)->add($device)->build()->createFlowData();
            $data->process();

            $this->assertSame('Not with (hidden).', $data->device->ismobile->noValueMessage, $sent);
            // Everything else stays as the cloud service sent it.
            $this->assertSame(
                str_replace(['KEY.', 'KEY'], ['(hidden).', '(hidden)'], $answer),
                $data->getFromElement($engine)->cloud,
                $sent
            );
        }
    }

    /** The key is hidden in text that isn't JSON, a member name, and a number. */
    public function testTheLicenseKeyIsHiddenInTextANameAndANumber(): void
    {
        foreach ([
            ['SECRET+KEY/1', '<p>SECRET%2BKEY%2f1</p>', '<p>(hidden)</p>'],
            ['SECRET+KEY/1', '{"SECRET\\u002BKEY\\/1": 1.50}', '{"(hidden)": 1.50}'],
            ['SECRET+KEY/1', '{"a": "\\u0053ECRET+KEY\\/1"}', '{"a": "(hidden)"}'],
            ['12345678901234567890', '{"a": 12345678901234567890, "b": 1.0}', '{"a": "(hidden)", "b": 1.0}'],
        ] as [$key, $answer, $shown]) {
            $engine = new CloudRequestEngine([
                'licenseKey' => $key,
                'requestedProperties' => ['device.ismobile'],
                'httpClient' => $this->recordingClient(null, $answer),
            ]);
            $data = (new PipelineBuilder())->add($engine)->build()->createFlowData();
            try {
                $data->process();
            } catch (\Throwable $notJson) {
                // The pipeline says so once the answer is kept.
            }

            $this->assertSame($shown, $data->getFromElement($engine)->cloud);
        }
    }

    /** The key is hidden in what the engine reads when it is built. */
    public function testTheLicenseKeyIsHiddenInTheDiscoveryResults(): void
    {
        $client = $this->createStub(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            static fn (string $type, string $url): string => stripos($url, 'evidencekeys') !== false
                ? '["query.SECRET\\u002BKEY1"]'
                : '{"Products": {"device": {"Properties": [{"Name": "IsMobile", "Type": "Boolean", ' .
                    '"Description": "For SECRET\\u002BKEY1"}]}}}'
        );
        $engine = new CloudRequestEngine([
            'licenseKey' => 'SECRET+KEY1',
            'requestedProperties' => ['device.ismobile'],
            'httpClient' => $client,
        ]);
        $this->assertSame('For (hidden)', $engine->flowElementProperties['device']['ismobile']['description']);
        $this->assertStringNotContainsString('SECRET', print_r($engine->getDiscoveryResults(), true));
    }

    /**
     * An exception of the caller's own client, of any type, is the one given
     * with the key hidden in its message and its stack trace. A
     * CloudRequestException also has it hidden in its headers.
     */
    public function testAnExceptionOfTheClientHasNoLicenseKey(): void
    {
        foreach ([
            static fn (string $body): \Throwable => new CloudRequestException(
                "Refused {$body}",
                403,
                ['X-Echo' => $body, "X-{$body}" => 'name'],
                [$body],
                [$body]
            ),
            static fn (string $body): \Throwable => new \DomainException("Refused {$body}", 3, new \Exception($body)),
            static fn (string $body): \Throwable => new \TypeError("Refused {$body}", 3, new \Exception($body)),
        ] as $failure) {
            $thrown = null;
            $sending = false;
            $client = $this->createStub(HttpClient::class);
            $answers = $this->recordingClient();
            $client->method('makeCloudRequest')->willReturnCallback(
                static function (string $type, string $url, ?string $content, ?string $origin) use ($failure, $answers, &$thrown, &$sending): string {
                    if ($sending) {
                        throw $thrown = $failure((string) $content);
                    }

                    return $answers->makeCloudRequest($type, $url, $content, $origin);
                }
            );
            $engine = new CloudRequestEngine([
                'licenseKey' => 'SECRET+KEY/1=',
                'requestedProperties' => ['device.ismobile'],
                'httpClient' => $client,
            ]);
            $sending = true;
            $logger = self::memoryLogger();
            $data = (new PipelineBuilder())->add($engine)->addLogger($logger)->build()->createFlowData();
            try {
                $data->process();
                $this->fail('The failure was not thrown.');
            } catch (\Throwable $e) {
                $given = $e;
            }
            while ($given !== null && $given !== $thrown) {
                $given = $given->getPrevious();
            }
            $this->assertSame($thrown, $given);
            $this->assertStringContainsString('license=(hidden)', $thrown->getMessage());
            // The rest of the site's own exception is as it was.
            $own = !$thrown instanceof CloudRequestException;
            $previous = $thrown->getPrevious();
            $this->assertSame($own, $previous !== null && strpos($previous->getMessage(), 'SECRET') !== false);
            $held = [$logger->messages, $own ? [] : get_object_vars($thrown)];
            for ($each = $e; $each !== null; $each = $each === $thrown ? null : $each->getPrevious()) {
                $held[] = $each->getMessage();
                $arguments = array_column($each->getTrace(), 'args');
                array_walk_recursive($arguments, static function ($argument) use (&$held): void {
                    // An object can hold the whole test run.
                    $held[] = is_string($argument) ? $argument : '';
                });
            }
            $this->assertStringNotContainsString('SECRET', print_r($held, true));
        }
    }

    /** An exception of the site's own logger has no key either. */
    public function testAnExceptionOfTheLoggerHasNoLicenseKey(): void
    {
        $logger = new class ('trace') extends Logger {
            public function logInternal(array $log): void
            {
                if (strpos($log['message'], 'a warning') !== false) {
                    throw new \DomainException('The log is full.');
                }
            }
        };
        $engine = new CloudRequestEngine([
            'licenseKey' => 'SECRET+KEY/1=',
            'requestedProperties' => ['device.ismobile'],
            'httpClient' => $this->recordingClient(null, '{"device": {}, "warnings": ["a warning"]}'),
        ]);
        $data = (new PipelineBuilder())->add($engine)->addLogger($logger)->build()->createFlowData();
        $given = null;
        try {
            $data->process();
        } catch (\Throwable $e) {
            $given = $e;
        }
        while ($given !== null && !$given instanceof \DomainException) {
            $given = $given->getPrevious();
        }
        $this->assertNotNull($given);
        $arguments = array_column($given->getTrace(), 'args');
        $text = '';
        array_walk_recursive($arguments, static function ($argument) use (&$text): void {
            // An object can hold the whole test run.
            $text .= is_string($argument) ? $argument . "\n" : '';
        });
        $this->assertStringContainsString('license=(hidden)', $text);
        $this->assertStringNotContainsString('SECRET', $text);
    }

    /**
     * A key that is a number is hidden where it is an entry of the errors
     * array.
     */
    public function testAKeyThatIsANumberIsHiddenInAnError(): void
    {
        $validate = new \ReflectionMethod(HttpClient::class, 'validateResponse');
        if (PHP_VERSION_ID < 80100) {
            $validate->setAccessible(true);
        }
        $client = $this->createStub(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            static function () use ($validate): string {
                $validate->invoke(new HttpClient(), '{"errors": [12345678901234567890]}', 400, [], 'https://cloud.example/');

                return '';
            }
        );
        try {
            new CloudRequestEngine([
                'licenseKey' => '12345678901234567890',
                'requestedProperties' => ['device.ismobile'],
                'httpClient' => $client,
            ]);
            $this->fail('An error was not thrown.');
        } catch (CloudRequestException $e) {
            $this->assertSame(sprintf(Constants::EXCEPTION_CLOUD_ERROR, '(hidden)'), $e->getMessage());
            $this->assertSame(['(hidden)'], $e->errors);
        }
    }

    /** Printing the engine doesn't show the key. */
    public function testPrintingTheEngineShowsNoLicenseKey(): void
    {
        $engine = new CloudRequestEngine([
            'licenseKey' => 'SECRET+KEY1',
            'requestedProperties' => ['device.ismobile'],
            'httpClient' => $this->recordingClient(),
        ]);
        $printed = print_r($engine, true);
        $this->assertStringContainsString('ismobile', $printed);
        $this->assertStringContainsString('SECRET+KEY1', $engine->licenseKey);
        $this->assertStringNotContainsString('[licenseKey] => SECRET', $printed);
    }

    public function testAnAnswerWithoutTheLicenseKeyIsUnchanged(): void
    {
        foreach (['No match', 'SECRET'] as $name) {
            $answer = '{ "device": {"ismobile": true, "price": 51.50, "name": "' . $name . '"} }';
            $engine = new CloudRequestEngine([
                'licenseKey' => 'SECRET+KEY1',
                'requestedProperties' => ['device.ismobile'],
                'httpClient' => $this->recordingClient(null, $answer),
            ]);
            $data = (new PipelineBuilder())->add($engine)->build()->createFlowData();
            $data->process();

            $this->assertSame($answer, $data->getFromElement($engine)->cloud);
        }
    }

    public function testAnErrorHidesTheLicenseKeyInAnyLetterCase(): void
    {
        $client = $this->createStub(HttpClient::class);
        $client->method('makeCloudRequest')->willThrowException(
            new CloudRequestException('Refused ' . strtolower(self::licenseKey), 403, [])
        );
        $this->expectException(CloudRequestException::class);
        $this->expectExceptionMessage('Refused ' . self::maskedLicenseKey);
        new CloudRequestEngine([
            'licenseKey' => self::licenseKey,
            'requestedProperties' => ['device.ismobile'],
            'httpClient' => $client,
        ]);
    }

    public function testNothingIsLoggedWhenEveryPropertyCameBackOrNoneWasNamed(): void
    {
        foreach ([
            ['licenseKey' => self::licenseKey, 'requestedProperties' => ['device.IsMobile']],
            ['resourceKey' => self::resourceKey]
        ] as $settings) {
            $result = $this->process($settings);

            $this->assertSame([], $result['thrown']);
            $this->assertSame([], $result['logged']);
        }
    }
}
