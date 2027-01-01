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

use fiftyone\pipeline\cloudrequestengine\CloudRequestEngine;
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\EvidenceKeyFilter;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\core\PipelineBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The request carries only the Evidence that usage sharing shares, or that
 * an element in the Pipeline accepts, as the Processing section of the cloud
 * request engine specification requires, whether or not the Pipeline has a
 * Usage Sharing Element.
 *
 * Each test builds a pipeline of the Engine and one element that accepts
 * query.accepted-elsewhere, and in one test the id.email and id.salt keys
 * that test names. The Engine's own filter is the list the cloud service's
 * evidencekeys answer gives, which names query.User-Agent, query.id.email,
 * and query.humanconfidence alone, so every other query key is one no
 * element accepts unless its name starts with 51D_.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/cloud-request-engine.md#processing
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/usage-sharing-element.md#shared-evidence
 */
class UsageSharingRulesTests extends TestCase
{
    public const resourceKey = 'AAAAAAAAAAAA';

    /**
     * The keys the cloud service's evidencekeys answer lists.
     */
    public const listedKeys = ['query.User-Agent', 'query.id.email', 'query.humanconfidence'];

    /**
     * The one key the other element in the pipeline accepts.
     */
    public const acceptedElsewhere = 'query.accepted-elsewhere';

    /** @var array<string> The evidencekeys answer */
    private array $listed = self::listedKeys;

    /** @var array<array{string, string, null|string}> */
    private array $requests = [];

    /**
     * header.cookie is never in the request, as the whole key or after a
     * dot, in any letter case.
     */
    public function testHeaderCookieIsNeverShared(): void
    {
        $sent = [];
        foreach (['header.cookie', 'Header.Cookie', 'server.header.cookie', 'Other.Header.Cookie'] as $key) {
            $fields = $this->sentFields([$key => 'field=value; 51D_field=value']);

            $this->assertArrayNotHasKey('cookie', $fields, $key);
            $this->assertArrayNotHasKey('Cookie', $fields, $key);
            if (in_array('field=value; 51D_field=value', $fields, true)) {
                $sent[] = $key;
            }
        }

        $this->assertSame([], $sent, 'Sent though usage sharing never shares it');
    }

    /**
     * A cookie goes in only where its name starts with 51D_, in any letter
     * case, whether or not the cloud service lists it.
     */
    public function testOnlyCookiesNamed51DAreShared(): void
    {
        $fields = $this->sentFields([
            'cookie.field' => 'value',
            'cookie.51D_experiment' => 'sent',
            'Cookie.51d_lower' => 'sent-too',
        ]);

        $this->assertArrayNotHasKey('field', $fields);
        $this->assertSame('sent', $fields['51D_experiment'] ?? null);
        $this->assertSame('sent-too', $fields['51d_lower'] ?? null);
    }

    /**
     * A query key goes in where its name starts with 51D_ or an element in
     * the pipeline accepts it, the Engine itself included, and not
     * otherwise.
     */
    public function testAQueryValueIsSharedWhereNamed51DOrAccepted(): void
    {
        $fields = $this->sentFields([
            'query.field' => 'value',
            'query.51D_answer' => 'answer',
            'query.User-Agent' => 'iPhone',
            self::acceptedElsewhere => 'kept',
        ]);

        $this->assertArrayNotHasKey('field', $fields);
        $this->assertSame('answer', $fields['51D_answer'] ?? null);
        $this->assertSame('iPhone', $fields['User-Agent'] ?? null);
        $this->assertSame('kept', $fields['accepted-elsewhere'] ?? null);
    }

    /**
     * request-query and request-path are never in the request, as the
     * whole key or after a dot, in any letter case.
     */
    public function testRequestQueryAndRequestPathAreNeverShared(): void
    {
        $fields = $this->sentFields([
            'server.request-query' => 'field=value',
            'server.request-path' => '/page',
            'other.Request-Query' => 'field=value',
        ]);

        $this->assertArrayNotHasKey('request-query', $fields);
        $this->assertArrayNotHasKey('Request-Query', $fields);
        $this->assertArrayNotHasKey('request-path', $fields);
    }

    /**
     * id.email and id.salt, as the whole key or after a dot, are not in the
     * request where no element in the Pipeline accepts the key, whatever
     * the prefix and in any letter case.
     */
    public function testIdEmailAndIdSaltAreLeftOutWhereNoElementAcceptsThem(): void
    {
        $sent = [];
        foreach ([
            'id.email',
            'ID.Salt',
            'header.id.email',
            'Header.ID.Salt',
            'server.id.email',
            'query.id.salt',
        ] as $key) {
            $fields = $this->sentFields([$key => 'value', 'query.User-Agent' => 'iPhone']);

            $this->assertSame('iPhone', $fields['User-Agent'] ?? null, $key);
            if (in_array('value', $fields, true)) {
                $sent[] = $key;
            }
        }

        $this->assertSame([], $sent, 'Sent with no element accepting them');
    }

    /**
     * id.email and id.salt, as the whole key or after a dot, are in the
     * request where an element in the Pipeline accepts the key, in any
     * letter case. The cloud service lists query.id.email, and the other
     * element accepts the rest.
     */
    public function testIdEmailAndIdSaltGoWhereAnElementAcceptsThem(): void
    {
        $accepted = [self::acceptedElsewhere, 'header.id.salt', 'server.id.email', 'id.salt'];
        foreach ([
            'Query.ID.Email' => 'ID.Email',
            'header.id.salt' => 'id.salt',
            'Server.ID.Email' => 'ID.Email',
            'ID.Salt' => 'Salt',
        ] as $key => $field) {
            $fields = $this->sentFields([$key => 'value'], $accepted);

            $this->assertSame('value', $fields[$field] ?? null, $key);
        }
    }

    /**
     * A header other than header.cookie, and a cookie named 51D_, still go
     * in when the cloud service does not list them.
     */
    public function testHeadersAnd51DCookiesTheServiceDoesNotListAreShared(): void
    {
        $fields = $this->sentFields([
            'header.sec-ch-ua-platform' => 'Windows',
            'cookie.51D_experiment' => 'beta',
        ]);

        $this->assertSame('Windows', $fields['sec-ch-ua-platform'] ?? null);
        $this->assertSame('beta', $fields['51D_experiment'] ?? null);
    }

    /**
     * A web request read by setFromWebRequest, with a posted body and
     * cookies, sends its headers, its 51D_ cookie and the query value an
     * element accepts, and none of the rest.
     */
    public function testAWebRequestSendsOnlyWhatUsageSharingShares(): void
    {
        $pipeline = $this->pipeline();
        $data = $pipeline->createFlowData();
        $data->evidence->setFromWebRequest(
            [
                'HTTP_USER_AGENT' => 'iPhone',
                'HTTP_SEC_CH_UA_PLATFORM' => 'Windows',
                'HTTP_COOKIE' => 'field=value; 51D_experiment=beta',
                'REMOTE_ADDR' => '1.2.3.4',
                'REQUEST_METHOD' => 'POST',
                'REQUEST_URI' => '/page?other=value',
                'QUERY_STRING' => 'other=value',
            ],
            ['field' => 'value', '51D_experiment' => 'beta'],
            ['posted' => 'value', 'accepted-elsewhere' => 'kept']
        );
        $data->process();

        $fields = $this->dataRequestFields();

        $this->assertSame('iPhone', $fields['user-agent'] ?? null);
        $this->assertSame('Windows', $fields['sec-ch-ua-platform'] ?? null);
        $this->assertSame('beta', $fields['51D_experiment'] ?? null);
        $this->assertSame('kept', $fields['accepted-elsewhere'] ?? null);
        $this->assertArrayNotHasKey('posted', $fields);
        $this->assertArrayNotHasKey('field', $fields);
        $this->assertArrayNotHasKey('cookie', $fields);
        $this->assertArrayNotHasKey('request-query', $fields);
        $this->assertArrayNotHasKey('request-path', $fields);
    }

    /**
     * The headers for this server only are never in the request, listed or
     * not and in any letter case, and an element that accepts them still
     * reads them. The same names under another prefix, and other headers
     * with a question mark, go in whole.
     */
    public function testCredentialHeadersAreNeverSent(): void
    {
        $headers = [
            'header.authorization' => 'a', 'Header.Proxy-Authorization' => 'b',
            'own.header.authorization' => 'f', 'a.b.Header.Proxy-Authorization' => 'g',
        ];
        foreach ([self::listedKeys, array_merge(self::listedKeys, array_keys($headers))] as $listed) {
            $this->listed = $listed;
            $fields = $this->sentFields(
                $headers + ['header.x-other' => 'c?d', 'server.authorization' => 'e'],
                array_keys($headers)
            );

            $this->assertSame('c?d', $fields['x-other'] ?? null);
            $this->assertSame('e', $fields['authorization'] ?? null);
            foreach (array_keys(array_change_key_case($fields)) as $name) {
                $this->assertDoesNotMatchRegularExpression('/proxy-authorization|header\.authorization/', $name);
            }
        }
    }

    /**
     * The Referer header goes in up to its first question mark, listed or
     * not, and the Evidence keeps the whole value.
     *
     * @dataProvider referers
     */
    #[DataProvider('referers')]
    public function testRefererIsSentWithoutItsQueryString(string $key, string $value, string $sent): void
    {
        foreach ([self::listedKeys, array_merge(self::listedKeys, [$key])] as $listed) {
            $this->listed = $listed;
            $data = $this->pipeline()->createFlowData();
            $data->evidence->set($key, $value);
            $data->process();

            $this->assertSame($sent, array_change_key_case($this->dataRequestFields())['referer'] ?? null);
            $this->assertSame($value, $data->evidence->getAllIncludingUnaccepted()[$key] ?? null);
        }
    }

    /**
     * A Referer header given as a list goes in joined, up to the first
     * question mark.
     */
    public function testARefererGivenAsAListIsSentWithoutItsQueryString(): void
    {
        $data = $this->pipeline()->createFlowData();
        $data->evidence->set('header.referer', ['https://site.example/a', 'https://site.example/b?c']);
        $data->process();

        $this->assertSame(
            'https://site.example/a, https://site.example/b',
            $this->dataRequestFields()['referer'] ?? null
        );
    }

    /**
     * @return array<array{string, string, string}>
     */
    public static function referers(): array
    {
        return [
            ['header.referer', 'https://site.example/a?b=c?d', 'https://site.example/a'],
            ['Header.Referer', 'https://site.example/a?', 'https://site.example/a'],
            ['header.referer', 'https://site.example/a', 'https://site.example/a'],
            ['server.referer', 'https://site.example/a?b', 'https://site.example/a?b'],
        ];
    }

    /**
     * The keys that say how the request reached the Pipeline go in only
     * where the cloud service lists them. Another element accepting one
     * does not send it.
     */
    public function testHowTheRequestArrivedIsSentOnlyWhereItIsListed(): void
    {
        $values = [
            'server.request-scheme' => 'https',
            'header.forwarded' => 'proto=https',
            'header.x-origin-proto' => 'https',
            'Header.X-Forwarded-Proto' => 'https',
        ];
        $names = array_map(static fn (string $key): string => explode('.', $key, 2)[1], array_keys($values));

        $fields = $this->sentFields($values + ['header.user-agent' => 'agent'], array_keys($values));

        $this->assertSame('agent', $fields['user-agent'] ?? null);
        $this->assertSame([], array_intersect($names, array_keys($fields)));

        foreach (array_keys($values) as $index => $key) {
            $this->listed = array_merge(self::listedKeys, [strtoupper($key)]);
            $fields = $this->sentFields($values);

            $this->assertSame([$index => $names[$index]], array_intersect($names, array_keys($fields)), $key);
        }
    }

    /**
     * The Engine and an element that accepts the keys given, which are
     * query.accepted-elsewhere alone unless a test names more.
     *
     * @param array<string> $accepted
     */
    private function pipeline(array $accepted = [self::acceptedElsewhere]): Pipeline
    {
        $engine = new CloudRequestEngine([
            'httpClient' => $this->recordingClient(),
            'resourceKey' => self::resourceKey,
        ]);

        return (new PipelineBuilder())
            ->add($engine)
            ->add(new class ($accepted) extends FlowElement {
                public string $dataKey = 'accepts-one-query-key';

                /** @var array<string> */
                private array $accepted;

                /** @param array<string> $accepted */
                public function __construct(array $accepted)
                {
                    parent::__construct();
                    $this->accepted = $accepted;
                }

                public function getEvidenceKeyFilter(): EvidenceKeyFilter
                {
                    return new BasicListEvidenceKeyFilter($this->accepted);
                }
            })
            ->build();
    }

    /**
     * Processes one request with the Evidence given, and returns the fields
     * of the data request, with the fields the Sequence Element sets on
     * every request removed.
     *
     * @param array<string, int|string> $evidence
     * @param array<string> $accepted The keys the other element accepts
     * @return array<string, string>
     */
    private function sentFields(array $evidence, array $accepted = [self::acceptedElsewhere]): array
    {
        $data = $this->pipeline($accepted)->createFlowData();
        foreach ($evidence as $key => $value) {
            $data->evidence->set($key, $value);
        }
        $data->process();

        return $this->dataRequestFields();
    }

    /**
     * The fields of the last request recorded, which is the data request,
     * read back from the form encoded body.
     *
     * @return array<string, string>
     */
    private function dataRequestFields(): array
    {
        $this->assertNotSame([], $this->requests, 'No request was made');
        $content = (string) $this->requests[count($this->requests) - 1][2];
        // Read by hand rather than with parse_str, which changes the dots
        // in a name such as id.email.
        $fields = [];
        foreach ($content === '' ? [] : explode('&', $content) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $fields[urldecode($name)] = urldecode($value);
        }
        unset($fields['session-id'], $fields['sequence']);

        return $fields;
    }

    /**
     * A client that records every request as [method, url, body] and answers
     * each endpoint with canned data. The evidencekeys answer lists
     * $this->listed alone.
     */
    private function recordingClient(): HttpClient
    {
        $this->requests = [];
        $client = $this->createStub(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            function (string $type, string $url, ?string $content): string {
                $this->requests[] = [$type, $url, $content];
                $lower = strtolower($url);
                if (strpos($lower, 'accessibleproperties') !== false) {
                    return '{"Products": {"device": {"Properties": [' .
                        '{"Name": "IsMobile", "Type": "Boolean"}]}}}';
                }
                if (strpos($lower, 'evidencekeys') !== false) {
                    return (string) json_encode($this->listed);
                }

                return '{"device":{"ismobile":true}}';
            }
        );

        return $client;
    }
}
