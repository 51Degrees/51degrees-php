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

namespace fiftyone\pipeline\agentsignature\tests;

use fiftyone\pipeline\agentsignature\AgentSignatureElement;
use fiftyone\pipeline\agentsignature\Messages;
use fiftyone\pipeline\cloudrequestengine\CloudRequestEngine;
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\Constants;
use fiftyone\pipeline\core\EvidenceKeyFilter;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\PipelineBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The cases of agent-signature-element.md for a front Pipeline, which passes
 * its Evidence on to a service that reads the eight signature names. For each
 * request, what the Cloud Request Engine and the JavaScript Builder pass on
 * is read. The names are matched as whole keys in any letter case, as
 * advertize-accepted-evidence.md says under Passing Evidence on.
 */
class PassedOnEvidenceTests extends TestCase
{
    private const NAMES = [
        'signature', 'signature-input', 'signature-agent', 'host', 'protocol',
        'request-method', 'request-path', 'request-query',
    ];

    /**
     * Processes a request in a front Pipeline.
     *
     * @param array<string, string> $query the parameters
     * @param array<string, string> $server what differs from a GET of / over
     *   HTTPS with a Host header
     * @param array<string> $listed keys the service lists
     * @param array<string, string> $added Evidence the application adds
     * @param array<FlowElement> $own elements of the operator's own
     * @return array{0: array<string, string>, 1: array<string, string>} what
     *   was sent to the service and the parameters written to the script
     */
    private function pass(bool $trusted, array $query, array $server = [], array $listed = [], array $added = [], array $own = []): array
    {
        $sent = [];
        $client = $this->createStub(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            static function (string $type, string $url, ?string $content) use (&$sent, $listed): string {
                if (stripos($url, 'accessibleproperties') !== false) {
                    return '{"Products": {"device": {"Properties": [{"Name": "IsMobile", "Type": "Boolean"}]}}}';
                }
                if (stripos($url, 'evidencekeys') !== false) {
                    return (string) json_encode(array_merge(['header.user-agent', 'query.kept'], $listed));
                }
                // Read here, as parse_str changes a dot in a name.
                foreach (explode('&', (string) $content) as $field) {
                    [$name, $value] = array_map('urldecode', explode('=', $field, 2));
                    $sent[$name] = $value;
                }

                return '{"device":{"ismobile":true}}';
            }
        );
        $builder = new PipelineBuilder(['javascriptBuilderSettings' => ['minify' => false]]);
        foreach ($own as $element) {
            $builder->add($element);
        }
        $flowData = $builder
            ->add(new AgentSignatureElement(['TrustForwardedEvidence' => $trusted]))
            ->add(new CloudRequestEngine(['httpClient' => $client, 'resourceKey' => 'AAAAAAAAAAAA']))
            ->build()->createFlowData();
        $flowData->evidence->setFromWebRequest($server + [
            'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTPS' => 'on', 'HTTP_HOST' => 'site.example',
        ], [], $query);
        $flowData->evidence->setArray($added);
        $flowData->process();
        $this->assertSame([], $flowData->errors);
        $this->assertSame(1, preg_match(
            '/var renderedParameters = function\(\) \{ return (.*); \};/',
            $flowData->javascriptbuilder->javascript,
            $matches
        ));

        return [$sent, json_decode($matches[1], true)];
    }

    /**
     * An element that accepts and publishes the key, and keeps the value it
     * was given.
     */
    private static function accepting(string $key): FlowElement
    {
        return new class ($key) extends FlowElement {
            public string $dataKey = 'own';

            /** @var mixed */
            public $seen;

            private string $key;

            public function __construct(string $key)
            {
                parent::__construct();
                $this->key = $key;
            }

            public function getEvidenceKeyFilter(): EvidenceKeyFilter
            {
                return new BasicListEvidenceKeyFilter([$this->key]);
            }

            public function processInternal(FlowData $flowData): void
            {
                $this->seen = $flowData->evidence->get($this->key);
            }
        };
    }

    /**
     * The values with one of the eight names, by the name in lower case.
     *
     * @param array<string, string> $values
     * @return array<string, string>
     */
    private static function named(array $values): array
    {
        $values = array_intersect_key(array_change_key_case($values), array_flip(self::NAMES));
        ksort($values);

        return $values;
    }

    /**
     * The parameters, what the service gets for the eight names where that
     * isn't what a GET over HTTPS with the Host header gives, and the rest of
     * the front Pipeline.
     *
     * @return array<string, array<mixed>>
     */
    public static function requests(): array
    {
        $all = ['host' => 'other.example', 'signature' => 'x', 'signature-input' => 'x'];
        $cases = [
            'host' => [['host' => 'other.example']],
            'signature' => [['signature' => 'x']],
            'signature-input' => [['signature-input' => 'x']],
            'all three, and signature headers' => [
                $all,
                ['signature' => 'from the header', 'signature-input' => 'from the header'],
                ['HTTP_SIGNATURE' => 'from the header', 'HTTP_SIGNATURE_INPUT' => 'from the header'],
            ],
            'all three as form fields' => [$all, ['request-method' => 'POST'], ['REQUEST_METHOD' => 'POST']],
            'host, which the service lists' => [['host' => 'other.example'], [], [], ['query.host']],
            'HOST' => [['HOST' => 'other.example']],
            'protocol' => [['protocol' => 'other']],
            'request-method of a POST' => [
                ['request-method' => 'GET'], ['request-method' => 'POST'], ['REQUEST_METHOD' => 'POST'],
            ],
            'signature-agent' => [['signature-agent' => 'x']],
            'host that the application added' => [[], [], [], [], ['query.host' => 'other.example']],
            'request-path and request-query' => [['request-path' => 'x', 'request-query' => 'x']],
        ];
        $requests = [];
        foreach ($cases as $name => $case) {
            foreach ([false, true] as $trusted) {
                $requests[$name . ($trusted ? ', trusted' : '')] = array_merge([$trusted], $case);
            }
        }

        return $requests;
    }

    /**
     * @dataProvider requests
     * @param array<string, string> $query
     * @param array<string, string> $differs
     * @param array<string, string> $server
     * @param array<string> $listed
     * @param array<string, string> $added
     */
    #[DataProvider('requests')]
    public function testTheServiceGetsTheEightNamesFromTheRequestItself(
        bool $trusted,
        array $query,
        array $differs = [],
        array $server = [],
        array $listed = [],
        array $added = []
    ): void {
        [$sent, $written] = $this->pass($trusted, $query, $server, $listed, $added);

        $expected = $differs + ['host' => 'site.example', 'protocol' => 'https', 'request-method' => 'GET'];
        ksort($expected);
        $this->assertSame($expected, self::named($sent));
        $this->assertSame([], self::named($written));
    }

    public function testAnElementOfTheOperatorsOwnStillGetsTheHostParameter(): void
    {
        foreach ([false, true] as $trusted) {
            $own = self::accepting('query.host');
            [$sent, $written] = $this->pass($trusted, ['host' => 'other.example'], [], [], [], [$own]);
            $this->assertSame('other.example', $own->seen);
            $this->assertSame('site.example', self::named($sent)['host']);
            $this->assertSame([], self::named($written));
        }
    }

    public function testARequestMethodHeaderDoesNotReplaceTheMethod(): void
    {
        foreach ([false, true] as $trusted) {
            $own = self::accepting('header.request-method');
            [$sent] = $this->pass(
                $trusted,
                [],
                ['REQUEST_METHOD' => 'POST', 'HTTP_REQUEST_METHOD' => 'GET'],
                [],
                [],
                [$own]
            );
            $this->assertSame('GET', $own->seen);
            $this->assertSame('POST', self::named($sent)['request-method']);
        }
    }

    public function testAnyOtherAcceptedParameterIsPassedOn(): void
    {
        $query = ['kept' => 'yes', 'my.host' => 'yes'];
        [$sent, $written] = $this->pass(false, $query, [], ['query.my.host']);
        $this->assertSame($query, array_intersect_key($sent, $query));
        $this->assertSame($query, array_intersect_key($written, $query));
    }

    public function testTheQueryKeysAreAcceptedAndNeverListed(): void
    {
        $this->assertSame(
            array_map(static fn (string $name): string => 'query.' . $name, self::NAMES),
            Constants::EVIDENCE_NEVER_PASSED_ON
        );
        $trusted = ['TrustForwardedEvidence' => true];
        foreach ([[[], false], [$trusted, true], [$trusted + ['FixedScheme' => 'https'], true]] as [$settings, $accepted]) {
            $filter = (new AgentSignatureElement($settings))->getEvidenceKeyFilter();
            foreach (Constants::EVIDENCE_NEVER_PASSED_ON as $key) {
                // The two signature keys say whether a signature was passed on.
                $expected = $accepted || in_array($key, ['query.signature', 'query.signature-input'], true);
                $this->assertSame($expected, $filter->filterEvidenceKey($key), $key);
                $this->assertSame($expected, $filter->filterEvidenceKey(strtoupper($key)), $key);
                $this->assertNotContains($key, $filter->getList());
            }
            $this->assertContains('header.signature', $filter->getList());
        }
    }

    /**
     * The filter here takes a list alone, as in an earlier core package.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testACoreThatDoesNotKnowUnlistedKeysIsRefused(): void
    {
        eval('namespace fiftyone\pipeline\core;
            class BasicListEvidenceKeyFilter extends EvidenceKeyFilter {
                private $list;
                public function __construct($list) { $this->list = $list; }
                public function filterEvidenceKey(string $key): bool { return in_array($key, $this->list, true); }
                public function getList(): array { return $this->list; }
            }');
        $this->assertContains(
            'header.host',
            (new AgentSignatureElement(['FixedScheme' => 'https']))->getEvidenceKeyFilter()->getList()
        );
        foreach ([[], ['FixedScheme' => 'https', 'TrustForwardedEvidence' => true]] as $settings) {
            try {
                new AgentSignatureElement($settings);
                $this->fail('The element was built.');
            } catch (\LogicException $e) {
                $this->assertSame(Messages::CORE_VERSION, $e->getMessage());
            }
        }
    }
}
