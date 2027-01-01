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
use fiftyone\pipeline\agentsignature\AgentSignatureElementBuilder;
use fiftyone\pipeline\agentsignature\tests\classes\Harness;
use fiftyone\pipeline\agentsignature\tests\classes\RequestSigner;
use fiftyone\pipeline\agentsignature\Verification\RequestScheme;
use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\EvidenceKeyFilter;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The scheme a signature is checked with, over the cases of the
 * specification's agent-signature-element.md page, which every language is
 * tested with. Each case is checked with real signatures.
 */
class RequestSchemeTests extends TestCase
{
    private const KEYS = [
        'header.forwarded', 'header.x-origin-proto', 'header.x-forwarded-proto',
        'server.request-scheme', 'header.protocol', 'query.protocol',
    ];

    /**
     * The rows of one kind, each by its own text. The values have no
     * quoting, so a quote in one is part of it.
     *
     * @return array<string, array{0: array<string, string>}>
     */
    private static function rows(string $kind): array
    {
        $lines = file(__DIR__ . '/fixtures/scheme-cases.tsv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $names = explode("\t", array_shift($lines));
        $rows = [];
        foreach ($lines as $line) {
            $row = array_combine($names, explode("\t", $line));
            if ($row['kind'] === $kind) {
                $rows[str_replace("\t", ' | ', $line)] = [$row];
            }
        }

        return $rows;
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function directRows(): array
    {
        return self::rows('direct');
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function forwardedRows(): array
    {
        return self::rows('forwarded');
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function authorityRows(): array
    {
        return self::rows('authority');
    }

    public function testEveryRowIsRead(): void
    {
        $this->assertSame([52, 6, 15], [count(self::directRows()), count(self::forwardedRows()), count(self::authorityRows())]);

        // The file is a copy of the specification's, so a changed row fails here.
        $text = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/fixtures/scheme-cases.tsv'));
        $this->assertSame('e8b20d9f1039ead58831e8dc283361ab73fb1be814869251acdbdbda49617ee0', hash('sha256', $text));
    }

    /**
     * @dataProvider directRows
     * @param array<string, string> $row
     */
    #[DataProvider('directRows')]
    public function testTheSchemeOfARequest(array $row): void
    {
        $settings = ['TrustForwardedEvidence' => $row['trusted'] === 'yes'];
        if ($row['fixed-scheme'] !== '<none>') {
            $settings['FixedScheme'] = $row['fixed-scheme'];
        }

        $this->assertSame(self::expected($row), $this->schemeUsed($settings, self::evidenceOf($row)));
    }

    /**
     * Nothing about the request to this server changes the scheme of a
     * signature that was forwarded.
     *
     * @dataProvider forwardedRows
     * @param array<string, string> $row
     */
    #[DataProvider('forwardedRows')]
    public function testTheSchemeOfAForwardedSignature(array $row): void
    {
        $others = [
            [[], []],
            [['FixedScheme' => 'http'], []],
            [['FixedScheme' => 'https'], []],
            [[], ['server.request-scheme' => 'http', 'header.protocol' => 'https']],
            [[], ['header.x-forwarded-proto' => 'http', 'query.request-scheme' => 'http']],
        ];
        foreach ($others as [$settings, $own]) {
            $this->assertSame(self::expected($row), $this->schemeUsed(
                $settings + ['TrustForwardedEvidence' => true],
                self::evidenceOf($row) + $own,
                'query.'
            ));
        }
    }

    /**
     * @dataProvider authorityRows
     * @param array<string, string> $row
     */
    #[DataProvider('authorityRows')]
    public function testTheAuthorityWithEachScheme(array $row): void
    {
        $scheme = self::expected($row);
        $unavailable = $row['authority'] === '<unavailable>';
        $authority = $unavailable ? $row['host'] : $row['authority'];
        $evidence = [
            'header.host' => $row['host'],
            'server.request-scheme' => $scheme ?? 'ftp',
            'server.request-path' => '/a',
            'server.request-query' => 'b=c',
        ];

        $this->assertSame(
            $unavailable ? 'ComponentUnavailable' : 'Verified',
            self::reason([], ['"@authority"' => $authority], $evidence)
        );
        $this->assertSame(
            $scheme === null ? 'ComponentUnavailable' : 'Verified',
            self::reason([], ['"@target-uri"' => ($scheme ?? 'https') . '://' . $authority . '/a?b=c'], $evidence)
        );

        // The same holds for a forwarded signature.
        $this->assertSame(
            $unavailable ? 'ComponentUnavailable' : 'Verified',
            self::reason(
                ['TrustForwardedEvidence' => true],
                ['"@authority"' => $authority],
                ['query.host' => $row['host'], 'query.protocol' => $scheme ?? 'ftp'],
                'query.'
            )
        );
    }

    /**
     * @return array<string, array{0: string, 1: null|string}>
     */
    public static function forwardedHeaders(): array
    {
        $headers = [
            'https' => [
                'proto="https"', 'Proto=https;By=203.0.113.43',
                'for="[2001:db8::1]:4711";proto=https',
                'for="a,b;proto=http";proto="ht\tps"',
                "proto=http,\tproto=https", ';proto=https;',
            ],
            '' => [
                'proto', 'proto=', 'proto=""', 'for="a, proto=https',
                'for=192.0.2.1 proto=https', 'for=192.0.2.1"x";proto=https',
                'a b, proto=https',
            ],
        ];
        $cases = [];
        foreach ($headers as $scheme => $values) {
            foreach ($values as $value) {
                $cases[$value] = [$value, $scheme === '' ? null : $scheme];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider forwardedHeaders
     */
    #[DataProvider('forwardedHeaders')]
    public function testAForwardedHeaderIsReadByItsGrammar(string $header, ?string $scheme): void
    {
        $this->assertSame($scheme, $this->schemeUsed(
            ['TrustForwardedEvidence' => true],
            ['header.forwarded' => $header, 'server.request-scheme' => 'http']
        ));
    }

    /**
     * Only spaces and tabs are taken off a scheme.
     */
    public function testTheWhiteSpaceAroundASchemeIsSpacesAndTabs(): void
    {
        foreach (['server.request-scheme' => 'header.', 'header.protocol' => 'header.', 'query.protocol' => 'query.'] as $key => $prefix) {
            $settings = ['TrustForwardedEvidence' => $prefix === 'query.'];
            $this->assertSame('https', $this->schemeUsed($settings, [$key => " \thttps\t "], $prefix), $key);
            foreach (["https\x0b", "https\0", "\u{a0}https"] as $value) {
                $this->assertNull($this->schemeUsed($settings, [$key => $value], $prefix), $key);
            }
        }
    }

    /**
     * Evidence can hold a number, which names no scheme but is there.
     */
    public function testANumberSettlesNothing(): void
    {
        foreach (['header.forwarded', 'header.x-origin-proto', 'header.x-forwarded-proto', 'server.request-scheme'] as $key) {
            $evidence = [$key => 1, 'header.protocol' => 'https'];
            $this->assertNull(RequestScheme::of(static fn (string $name) => $evidence[$name] ?? null, null, true), $key);
        }
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function otherHeaders(): array
    {
        return [
            'none' => [[]],
            'an https Referer' => [['HTTP_REFERER' => 'https://site.example/']],
            'an http Referer' => [['HTTP_REFERER' => 'http://site.example/']],
            'X-Forwarded-Proto' => [['HTTP_X_FORWARDED_PROTO' => 'https']],
            'Forwarded' => [['HTTP_FORWARDED' => 'proto=https']],
        ];
    }

    /**
     * @dataProvider otherHeaders
     * @param array<string, string> $headers
     */
    #[DataProvider('otherHeaders')]
    public function testAWebRequestIsCheckedWithTheSchemeOfItsConnection(array $headers): void
    {
        foreach ([['on', 'https', 'http'], ['', 'http', 'https']] as [$https, $scheme, $other]) {
            $server = $headers + ['HTTPS' => $https];
            $this->assertSame('Verified', self::webReason([], $server, $scheme));
            $this->assertSame('SignatureMismatch', self::webReason([], $server, $other));
        }
    }

    public function testAWebRequestIsCheckedWithTheSchemeTheSettingsGive(): void
    {
        $server = ['HTTP_X_FORWARDED_PROTO' => 'https'];
        $this->assertSame('Verified', self::webReason(['TrustForwardedEvidence' => true], $server, 'https'));
        $this->assertSame('Verified', self::webReason(['FixedScheme' => 'http', 'TrustForwardedEvidence' => true], $server, 'http'));
    }

    /**
     * One element checks many requests, each with its own scheme.
     */
    public function testEachRequestHasItsOwnScheme(): void
    {
        $element = Harness::element(Harness::answering());
        $pipeline = Harness::pipeline([$element]);
        foreach (['http', 'https', 'http'] as $scheme) {
            $headers = Harness::signed(['extra' => [['"@scheme"', $scheme]]]);
            $this->assertSame('Verified', Harness::reason(
                Harness::process($pipeline, $headers, ['server.request-scheme' => $scheme])
            ));
        }
    }

    /**
     * A server can leave out the request line. The connection still settles
     * the scheme.
     */
    public function testAWebRequestWithNoRequestLineHasTheSchemeOfItsConnection(): void
    {
        foreach ([['REQUEST_URI' => null], ['REQUEST_METHOD' => null]] as $without) {
            $server = $without + ['HTTP_REFERER' => 'https://site.example/'];
            $this->assertSame('Verified', self::webReason([], $server, 'http'));
            $this->assertSame('SignatureMismatch', self::webReason([], $server, 'https'));
            $this->assertSame('Verified', self::webReason([], $server + ['HTTPS' => 'on'], 'https'));
        }
    }

    /**
     * Another element listing the keys changes nothing in the result.
     */
    public function testTheKeysSettleTheSchemeWhereAnotherElementListsThem(): void
    {
        $listing = new class () extends FlowElement {
            public string $dataKey = 'lists-the-keys';

            public function getEvidenceKeyFilter(): EvidenceKeyFilter
            {
                return new BasicListEvidenceKeyFilter(['server.request-scheme', 'header.x-forwarded-proto']);
            }
        };
        $pipeline = Harness::pipeline([$listing, Harness::element(Harness::answering())]);
        foreach (['http' => 'Verified', 'https' => 'SignatureMismatch'] as $scheme => $reason) {
            $headers = Harness::signed(['extra' => [['"@scheme"', $scheme]]]);
            $this->assertSame($reason, Harness::reason(Harness::process($pipeline, $headers, [
                'server.request-scheme' => 'http',
                'header.x-forwarded-proto' => 'https',
            ])));
        }
    }

    public function testTheKeysThatSettleTheSchemeAreAcceptedAndNotListed(): void
    {
        foreach ([[], ['TrustForwardedEvidence' => true], ['FixedScheme' => 'https']] as $settings) {
            $element = new AgentSignatureElement($settings);
            $filter = Harness::pipeline([$element])->getEvidenceKeyFilter();
            $accepted = !isset($settings['FixedScheme']);
            foreach (['server.request-scheme', 'header.forwarded', 'header.x-origin-proto', 'header.x-forwarded-proto'] as $key) {
                $this->assertSame($accepted, $element->filterEvidenceKey($key), $key);
                $this->assertSame($accepted, $filter->filterEvidenceKey(strtoupper($key)), $key);
                $this->assertNotContains($key, $element->getEvidenceKeyFilter()->getList());
            }
        }
    }

    /**
     * The caching headers of a response to a web request.
     *
     * @param array<string, mixed> $settings
     * @param array<string, string> $server
     * @return array{0: string, 1: array<string>}
     */
    private static function cachingHeaders(array $settings, array $server): array
    {
        $flowData = Harness::pipeline([new AgentSignatureElement($settings)])->createFlowData();
        $server += [
            'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'site.example',
            'HTTP_REFERER' => 'https://site.example/', 'HTTP_IF_NONE_MATCH' => '*',
        ];
        $flowData->evidence->setFromWebRequest($server, [], []);
        $headers = Utils::jsonResponse($flowData, $server)->headers;

        return [$headers['ETag'], explode(', ', $headers['Vary'])];
    }

    public function testEachKeyChangesTheEtagOnlyWhereItIsRead(): void
    {
        foreach ([[[], true], [['TrustForwardedEvidence' => true], true], [['FixedScheme' => 'https'], false]] as [$settings, $read]) {
            $etag = static fn (array $server): string => self::cachingHeaders($settings, $server)[0];
            $this->assertSame($etag([]), $etag([]));
            $this->assertSame($read, $etag([]) !== $etag(['HTTPS' => 'on']));
            foreach (['HTTP_FORWARDED' => 'proto=', 'HTTP_X_ORIGIN_PROTO' => '', 'HTTP_X_FORWARDED_PROTO' => ''] as $name => $prefix) {
                $this->assertSame($read, $etag([$name => $prefix . 'http']) !== $etag([$name => $prefix . 'https']), $name);
                $this->assertSame($read, $etag([$name => $prefix . 'http']) !== $etag([]), $name);
            }
        }
    }

    public function testVaryNamesTheGatewayHeadersOnlyWhereTheyCount(): void
    {
        $cases = [
            [[], false],
            [['TrustForwardedEvidence' => true], true],
            [['TrustForwardedEvidence' => true, 'FixedScheme' => 'https'], false],
        ];
        foreach ($cases as [$settings, $named]) {
            $vary = self::cachingHeaders($settings, [])[1];
            $this->assertContains('Signature', $vary);
            $this->assertNotContains('Request-Scheme', $vary);
            foreach (['Forwarded', 'X-Origin-Proto', 'X-Forwarded-Proto'] as $name) {
                $this->assertSame($named, in_array($name, $vary, true), $name);
            }
        }
    }

    public function testTheFixedSchemeIsSetByTheBuilder(): void
    {
        $element = (new AgentSignatureElementBuilder())
            ->setFixedScheme('http')
            ->setHttpClient(Harness::answering())
            ->setClock(static fn (): float => (float) Harness::NOW)
            ->build();
        $headers = Harness::signed(['extra' => [['"@scheme"', 'http']]]);

        $this->assertSame('Verified', Harness::reason(
            Harness::process(Harness::pipeline([$element]), $headers, ['server.request-scheme' => 'https'])
        ));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function badSchemes(): array
    {
        return ['empty' => [''], 'capitals' => ['HTTPS'], 'a space' => [' https'], 'a colon' => ['https:'],
            'another scheme' => ['ftp'], 'a number' => [443], 'a boolean' => [true]];
    }

    /**
     * @dataProvider badSchemes
     * @param mixed $scheme
     */
    #[DataProvider('badSchemes')]
    public function testAFixedSchemeThatIsNotOneIsRefused($scheme): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AgentSignatureElement(['FixedScheme' => $scheme]);
    }

    /**
     * The scheme the element checks a request with, being the one whose
     * signature it verifies, or null where the signature's components are
     * not available.
     *
     * @param array<string, mixed> $settings
     * @param array<string, string> $evidence
     */
    private function schemeUsed(array $settings, array $evidence, string $prefix = 'header.'): ?string
    {
        $reasons = [];
        foreach (['http', 'https'] as $scheme) {
            $reasons[$scheme] = self::reason($settings, ['"@authority"' => 'site.example', '"@scheme"' => $scheme], $evidence, $prefix);
        }
        if ($reasons['http'] === 'ComponentUnavailable') {
            $this->assertSame('ComponentUnavailable', $reasons['https']);

            return null;
        }
        $verified = array_keys($reasons, 'Verified', true);
        $this->assertCount(1, $verified, (string) json_encode($reasons));

        return $verified[0];
    }

    /**
     * The reason reported for a request signed over the components given.
     *
     * @param array<string, mixed> $settings
     * @param array<string, string> $components the value of each identifier
     * @param array<string, string> $evidence
     */
    private static function reason(array $settings, array $components, array $evidence, string $prefix = 'header.'): string
    {
        $flowData = Harness::pipeline([Harness::element(Harness::answering(), $settings)])->createFlowData();
        $flowData->evidence->set($prefix . 'host', 'site.example');
        foreach (self::headers($components) as $name => $value) {
            $flowData->evidence->set($prefix . strtolower($name), $value);
        }
        $flowData->evidence->setArray($evidence);
        $flowData->process();

        return Harness::reason($flowData);
    }

    /**
     * The reason reported for a request the web integration read, signed
     * over the scheme given.
     *
     * @param array<string, mixed> $settings
     * @param array<string, string> $server
     */
    private static function webReason(array $settings, array $server, string $scheme): string
    {
        $flowData = Harness::pipeline([Harness::element(Harness::answering(), $settings)])->createFlowData();
        $headers = self::headers(['"@authority"' => 'site.example', '"@scheme"' => $scheme]);
        $flowData->evidence->setFromWebRequest($server + [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/a',
            'HTTP_HOST' => 'site.example',
            'HTTP_SIGNATURE' => $headers['Signature'],
            'HTTP_SIGNATURE_INPUT' => $headers['Signature-Input'],
            'HTTP_SIGNATURE_AGENT' => $headers['Signature-Agent'],
        ], [], []);
        $flowData->process();

        return Harness::reason($flowData);
    }

    /**
     * @param array<string, string> $components
     * @return array<string, string>
     */
    private static function headers(array $components): array
    {
        return Harness::signed(['coverAuthority' => false, 'extra' => array_map(null, array_keys($components), array_values($components))]);
    }

    /**
     * @param array<string, string> $row
     */
    private static function expected(array $row): ?string
    {
        return $row['scheme'] === '<unknown>' ? null : $row['scheme'];
    }

    /**
     * @param array<string, string> $row
     * @return array<string, string>
     */
    private static function evidenceOf(array $row): array
    {
        $evidence = [];
        foreach (self::KEYS as $key) {
            if ($row[$key] !== '<none>' && $row[$key] !== '-') {
                $evidence[$key] = $row[$key] === '<empty>' ? '' : $row[$key];
            }
        }

        return $evidence;
    }
}
