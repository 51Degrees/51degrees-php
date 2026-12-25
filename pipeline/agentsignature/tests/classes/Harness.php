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

declare(strict_types=1);

namespace fiftyone\pipeline\agentsignature\tests\classes;

use fiftyone\pipeline\agentsignature\AgentSignatureElement;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\derivedproperty\DerivedPropertyElementBuilder;

/**
 * Builds the Pipelines the tests use and processes requests with them.
 */
final class Harness
{
    /** The time the tests' clock gives, after the signer's created. */
    public const NOW = 1735689700;

    /**
     * An element whose key directory answers from the client given, with
     * the tests' clock.
     *
     * @param array<string, mixed> $settings
     */
    public static function element(FakeHttpClient $client, array $settings = []): AgentSignatureElement
    {
        return new AgentSignatureElement(array_merge([
            'HttpClient' => $client,
            'Clock' => static fn (): float => (float) self::NOW,
        ], $settings));
    }

    /**
     * A client whose key directory holds the test key.
     */
    public static function answering(): FakeHttpClient
    {
        return (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, RequestSigner::directory());
    }

    /**
     * Device detection, the element, IP intelligence and Human Confidence,
     * in the order the specification gives.
     *
     * @param array<FlowElement> $elements in place of the default ones
     */
    public static function pipeline(array $elements, ?Logger $logger = null): Pipeline
    {
        return new Pipeline($elements, [
            'logger' => $logger ?? new Logger(null),
            'suppressProcessExceptions' => true,
        ]);
    }

    /**
     * @param array<FlowElement> $before
     */
    public static function withHumanConfidence(AgentSignatureElement $element, array $before = []): Pipeline
    {
        return self::pipeline(array_merge(
            $before === [] ? [SourceEngine::desktopChrome()] : $before,
            [
                $element,
                SourceEngine::broadband(),
                (new DerivedPropertyElementBuilder())->addBuiltInScript('HumanConfidence')->build(),
            ]
        ));
    }

    /**
     * Processes a desktop Chrome request with the headers given.
     *
     * @param array<string, string> $headers by name
     * @param array<string, string> $evidence more Evidence by key
     */
    public static function process(Pipeline $pipeline, array $headers, array $evidence = [], string $host = 'site.example'): FlowData
    {
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.user-agent', RequestSigner::CHROME);
        $flowData->evidence->set('header.host', $host);
        $flowData->evidence->set('header.protocol', 'https');
        foreach ($headers as $name => $value) {
            $flowData->evidence->set('header.' . strtolower($name), $value);
        }
        foreach ($evidence as $key => $value) {
            $flowData->evidence->set($key, $value);
        }
        $flowData->process();

        return $flowData;
    }

    /**
     * The three headers of a signed request.
     *
     * @param array<string, mixed> $options as RequestSigner::sign takes
     * @return array<string, string>
     */
    public static function signed(array $options = []): array
    {
        $signed = RequestSigner::sign($options);
        $headers = ['Signature' => $signed['signature'], 'Signature-Input' => $signed['input']];
        if ($signed['agent'] !== null) {
            $headers['Signature-Agent'] = $signed['agent'];
        }

        return $headers;
    }

    /**
     * IsCrawler as the device data gives it, or the message of the
     * exception reading it throws.
     *
     * @return bool|string
     */
    public static function isCrawler(FlowData $flowData)
    {
        try {
            $value = $flowData->get('device')->get('IsCrawler');
        } catch (\Throwable $e) {
            return $e->getMessage();
        }

        return $value->hasValue ? $value->value : (string) $value->noValueMessage;
    }

    public static function humanConfidence(FlowData $flowData): string
    {
        $value = $flowData->get('derived')->get('HumanConfidence');

        return $value->hasValue ? (string) $value->value : 'no value: ' . $value->noValueMessage;
    }

    public static function status(FlowData $flowData): string
    {
        return (string) $flowData->get('agent-signature')->get('AgentSignature')->value;
    }

    public static function reason(FlowData $flowData): string
    {
        return (string) $flowData->get('agent-signature')->get('AgentSignatureReason')->value;
    }
}
