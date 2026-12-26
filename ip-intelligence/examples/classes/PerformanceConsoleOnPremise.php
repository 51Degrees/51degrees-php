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

namespace fiftyone\pipeline\ipintelligence\examples\classes;

use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\ipintelligence\IpIntelligenceOnPremisePipelineBuilder;

/**
 * Performance benchmark (on-premise). Mirrors
 * ip-intelligence-dotnet-examples OnPremise/Performance-Console: it uses the
 * engine built once when PHP starts, performs a warm-up pass, then a timed
 * pass over a set of IP addresses and reports throughput (detections per
 * second and average milliseconds per detection).
 *
 * Each lookup goes through a Pipeline, with a FlowData of its own, as an
 * application makes it and as the Node and Python benchmarks measure. A call
 * straight to the native engine leaves that work out, and its figure cannot
 * be compared with theirs.
 *
 * PHP has no shared-memory threading in a plain CLI, so this is a
 * single-threaded benchmark (the .NET example also exposes a single-thread
 * mode); the figures therefore reflect per-core performance.
 */
class PerformanceConsoleOnPremise
{
    // Where to ask for a copy of the Enterprise data file, tagged with this
    // example.
    private const CONTACT_US = 'https://51degrees.com/contact-us?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-classes-performanceconsoleonpremise.php&utm_term=enterprise-data-file';

    // Hard upper bound on the number of detections, regardless of the time
    // cap. A safety net so the benchmark can never run away on a large
    // enterprise data file (which contains millions of profiles).
    private const MAX_DETECTIONS = 2000000;

    /**
     * Run a time-bounded benchmark of the engine the extension built when
     * PHP started, from the FiftyOneDegreesIpIntelligenceEngine.data_file
     * php.ini setting. That engine holds the whole data file in memory, which
     * is the MaxPerformance profile.
     *
     * The benchmark runs for at most $maxSeconds of wall-clock time (and at
     * most MAX_DETECTIONS lookups). This matters because an enterprise .ipi
     * data file contains millions of profiles, so an uncapped loop could run
     * for hours; instead we sample throughput over a fixed, short window.
     *
     * The IP addresses come from $evidenceFile when one is given, such as
     * the 20,000 in the data repository's ip-intelligence/evidence.yml, which
     * the Python nightly benchmark looks up too. Otherwise they are the few
     * in ExampleConstants::EVIDENCE_VALUES.
     *
     * @param resource $output
     */
    public function run(
        float $maxSeconds,
        $output,
        ?string $evidenceFile = null
    ): void {
        if (!extension_loaded('FiftyOneDegreesIpIntelligenceEngine')) {
            fwrite($output, "The FiftyOneDegreesIpIntelligenceEngine native extension is not loaded.\n");
            return;
        }

        $ipAddresses = [];
        if ($evidenceFile !== null) {
            $ipAddresses = self::readIpAddresses($evidenceFile);
        } else {
            foreach (ExampleConstants::EVIDENCE_VALUES as $evidence) {
                $ipAddresses[] = $evidence['query.client-ip'];
            }
        }

        // The timed loop below only exits from inside the inner foreach.
        if ($ipAddresses === []) {
            fwrite($output, "No IP addresses to benchmark.\n");

            return;
        }

        // A pipeline holding only the IP Intelligence element, which uses
        // the engine the extension built when PHP started, so the benchmark
        // measures lookups and not loading the data file. The pipeline is
        // closed in the finally block, and the engine belongs to the
        // extension and stays loaded.
        $pipeline = (new IpIntelligenceOnPremisePipelineBuilder([
            'addJavaScriptBuilder' => false,
            'useSetHeaderProperties' => false,
        ]))->build();
        try {
            $this->measure(
                $pipeline,
                $ipAddresses,
                $evidenceFile,
                $maxSeconds,
                $output
            );
        } finally {
            $pipeline->close();
        }
    }

    /**
     * The client IP addresses in a YAML evidence file such as the data
     * repository's ip-intelligence/evidence.yml, which is a stream of YAML
     * documents each holding one IP address under a key ending in
     * .client-ip, in the order the file gives them.
     *
     * @param string $path The YAML evidence file
     * @return array<string>
     * @throws \RuntimeException When the file cannot be read
     */
    public static function readIpAddresses(string $path): array
    {
        $lines = is_file($path) && is_readable($path)
            ? file($path, FILE_IGNORE_NEW_LINES)
            : false;
        if ($lines === false) {
            throw new \RuntimeException("The evidence file {$path} cannot be read.");
        }
        $ipAddresses = [];
        foreach ($lines as $line) {
            if (preg_match('/^[a-z]+\.client-ip:\s*([\'"]?)(.+?)\1\s*$/', $line, $match) === 1) {
                $ipAddresses[] = $match[2];
            }
        }

        return $ipAddresses;
    }

    /**
     * Looks up one IP address through the pipeline and reads the property,
     * returning the length of its value, or zero when it has none. The
     * FlowData is closed in the finally block, which releases the results
     * of the lookup straight away.
     */
    private function lookUp(Pipeline $pipeline, string $ip, string $property): int
    {
        $flowData = $pipeline->createFlowData();
        try {
            $flowData->evidence->set('query.client-ip', $ip);
            $value = $flowData->process()->ip->get($property);

            // Read the value so the lookup cannot be optimised away.
            return $value->hasValue ? strlen((string) $value->value) : 0;
        } finally {
            $flowData->close();
        }
    }

    /**
     * Times lookups of the IP addresses through the pipeline, and writes
     * the throughput.
     *
     * @param array<string> $ipAddresses
     * @param string|null $evidenceFile The file the IP addresses came from,
     * if any
     * @param resource $output
     */
    private function measure(
        Pipeline $pipeline,
        array $ipAddresses,
        ?string $evidenceFile,
        float $maxSeconds,
        $output
    ): void {
        $engine = $pipeline->getElement('ip')->engine;

        // The free ASN data file has AsnName in place of RegisteredName, so
        // the benchmark reads whichever the data file has.
        $property = ExampleUtils::hasProperty($engine, 'RegisteredName')
            ? 'registeredname'
            : 'asnname';

        fwrite($output, "Performance benchmark (on-premise IP intelligence)\n");
        // The tier, date and path come from the data file the engine loaded,
        // not from php.ini, so the output shows which file was measured.
        $published = $engine->getPublishedTime();
        fwrite($output, sprintf(
            "\tUsing a '%s' data file created '%02d/%02d/%04d' from location '%s'\n",
            $engine->getProduct(),
            $published->getDay(),
            $published->getMonth(),
            $published->getYear(),
            $engine->getDataFilePath()
        ));
        fwrite($output, "\tProfile: MaxPerformance\n");
        if ($evidenceFile !== null) {
            fwrite($output, sprintf("\tEvidence: %s\n", $evidenceFile));
        }
        fwrite($output, sprintf("\tIP addresses: %d, time cap: %.1f s\n", count($ipAddresses), $maxSeconds));

        // Warm-up pass (not timed) so the data file pages and caches are hot.
        foreach ($ipAddresses as $ip) {
            $this->lookUp($pipeline, $ip, $property);
        }

        // Timed pass, bounded by wall-clock time and a detection ceiling.
        $count = 0;
        $checksum = 0;
        $deadline = microtime(true) + $maxSeconds;
        $start = microtime(true);
        $stop = false;
        while (!$stop) {
            foreach ($ipAddresses as $ip) {
                $checksum += $this->lookUp($pipeline, $ip, $property);
                ++$count;
                // Respect the wall-clock cap and detection ceiling. Checked
                // every detection: lookups against a large enterprise file can
                // each take hundreds of milliseconds, so a coarser check could
                // overshoot the cap badly.
                if (microtime(true) >= $deadline || $count >= self::MAX_DETECTIONS) {
                    $stop = true;
                    break;
                }
            }
        }
        $elapsed = microtime(true) - $start;

        $detectionsPerSecond = $elapsed > 0 ? $count / $elapsed : 0;
        $msPerDetection = $count > 0 ? ($elapsed * 1000.0) / $count : 0;

        fwrite($output, "Results:\n");
        fwrite($output, sprintf("\tDetections: %d\n", $count));
        fwrite($output, sprintf("\tElapsed: %.3f s\n", $elapsed));
        fwrite($output, sprintf("\tDetections per second: %.0f\n", $detectionsPerSecond));
        fwrite($output, sprintf("\tAvg ms per detection: %.4f\n", $msPerDetection));
        fwrite($output, sprintf("\t(checksum: %d)\n", $checksum));
        if (ExampleUtils::isFreeDataFile($engine)) {
            fwrite($output, "\n" . ExampleUtils::getEnterpriseOffer(self::CONTACT_US) . "\n");
        }
    }
}
