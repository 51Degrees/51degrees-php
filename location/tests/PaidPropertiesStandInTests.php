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

namespace fiftyone\pipeline\geolocation\tests;

use fiftyone\pipeline\geolocation\examples\cloud\classes\Constants;
use fiftyone\pipeline\geolocation\tests\classes\ExampleRun;
use fiftyone\pipeline\geolocation\tests\classes\StandInCloud;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the examples against a stand-in for the cloud service in
 * paidPropertiesStandInCloud.php, as a person runs them, the console
 * examples each in its own PHP and the page with PHP's built-in server.
 * Each asks for Road, which needs a paid resource key. With a free key, it
 * must show Road as needing a paid key and give once the message that says
 * what to do about it, ending with a tagged link to contact us. With a
 * paid key that returns Road, it must show its value and give no such
 * message. No real key and no network are needed.
 */
class PaidPropertiesStandInTests extends TestCase
{
    // The resource keys the stand-in knows.
    private const FREE_KEY = 'free-key';
    private const PAID_KEY = 'paid-key';
    private const AMPERSAND_KEY = 'ampersand-key';

    // The value the stand-in gives Road for a paid key.
    private const ROAD = 'Forbury Road';

    // The class the example that adds device detection needs.
    private const DEVICE_DETECTION_CLOUD = 'fiftyone\pipeline\devicedetection\DeviceDetectionCloud';

    // The source of this repository's device detection cloud package,
    // which deviceDetectionAutoload.php loads the example's classes from.
    private const DEVICE_DETECTION_SOURCE = __DIR__ . '/../../device-detection/cloud/src';

    // A contact link that follows the 51Degrees convention, with exactly
    // the five parameters in order and a term of at most 60 characters,
    // at the end of the text.
    private const CONTACT_LINK = '~https://51degrees\.com/contact-us\?utm_source=code' .
        '&utm_medium=example&utm_campaign=51degrees-php' .
        '&utm_content=[a-z0-9][a-z0-9._-]*&utm_term=[a-z0-9][a-z0-9._-]{0,59}$~';

    /** @var null|StandInCloud */
    private $cloud;

    protected function setUp(): void
    {
        $this->cloud = new StandInCloud(__DIR__ . '/paidPropertiesStandInCloud.php');
    }

    protected function tearDown(): void
    {
        if ($this->cloud !== null) {
            $this->cloud->stop();
        }
        $this->cloud = null;
    }

    /**
     * @dataProvider consoleExamples
     */
    #[DataProvider('consoleExamples')]
    public function testConsoleExampleWithAFreeKey(string $script)
    {
        $run = $this->runConsole($script, self::FREE_KEY);
        $this->assertStringContainsString(
            'Road: ' . Constants::NEEDS_PAID_KEY . "\n",
            $run->output,
            $run->printed()
        );
        $lines = explode("\n", $run->output);
        $said = array_values(array_filter($lines, function ($line) {
            return strpos($line, "a paid Resource Key. A Resource Key's") !== false;
        }));
        $this->assertCount(1, $said, $run->printed());
        $this->assertSame($this->message('examples-cloud-' . $script), $said[0], $run->printed());
        $this->assertMatchesRegularExpression(self::CONTACT_LINK, $said[0], $run->printed());
        $this->assertLessThan(
            strrpos($run->output, ExampleRun::HEADING),
            strpos($run->output, $said[0]),
            $run->printed()
        );
    }

    /**
     * @dataProvider consoleExamples
     */
    #[DataProvider('consoleExamples')]
    public function testConsoleExampleWithAPaidKey(string $script)
    {
        $run = $this->runConsole($script, self::PAID_KEY);
        $this->assertStringContainsString('Road: ' . self::ROAD . "\n", $run->output, $run->printed());
        $this->assertNoMessage($run->output, $run->printed());
    }

    /**
     * A key is never printed. When the cloud service cannot be reached,
     * its error holds the address of the request, which holds the key, so
     * the example says it stopped with the key left out, and ends with
     * Find out more.
     *
     * @dataProvider consoleExamples
     */
    #[DataProvider('consoleExamples')]
    public function testAnUnreachableCloudDoesNotPrintTheKey(string $script)
    {
        $key = 'key-that-must-not-be-printed';
        $php = [];
        if ($script === 'combiningservices.php' && !class_exists(self::DEVICE_DETECTION_CLOUD)) {
            $php = ['-d', 'auto_prepend_file=' . __DIR__ . '/deviceDetectionAutoload.php'];
        }
        $run = ExampleRun::run(
            __DIR__ . "/../examples/cloud/{$script}",
            $php,
            ExampleRun::RESOURCE_KEY_VARIABLES,
            [
                Constants::RESOURCE_KEY_VARIABLE => $key,
                '_51DEGREES_CLOUD_ENDPOINT' => 'http://' . self::closedAddress() . '/api/v4/',
            ]
        );
        $this->assertSame(1, $run->status, $run->printed());
        $this->assertStringContainsString('The example stopped. ', $run->errors, $run->printed());
        $this->assertStringContainsString(Constants::KEY_HIDDEN, $run->errors, $run->printed());
        $this->assertStringNotContainsString($key, $run->output . $run->errors, $run->printed());
        $run->assertEndsWithFindOutMore();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function consoleExamples(): array
    {
        return [
            'gettingstarted' => ['gettingstarted.php'],
            'configurefromfile' => ['configurefromfile.php'],
            'combiningservices' => ['combiningservices.php']
        ];
    }

    public function testWebIntegrationWithAFreeKey()
    {
        $page = $this->servePage(self::FREE_KEY);
        $this->assertStringContainsString(Constants::NEEDS_PAID_KEY, $page, $page);
        $this->assertSame(1, substr_count($page, "a paid Resource Key. A Resource Key's"), $page);
        $found = preg_match('~<p>([^<]*a paid Resource Key\..*?)</p>~s', $page, $paragraph);
        $this->assertSame(1, $found, $page);
        $text = strip_tags($paragraph[1]);
        $content = 'examples-cloud-webintegration.php';
        $this->assertSame($this->webMessage($content), $text, $page);
        $this->assertMatchesRegularExpression(self::CONTACT_LINK, $text, $page);
        $this->assertStringEndsWith(
            '">' . $this->link('contact-us', $content) . '</a>',
            $paragraph[1],
            $page
        );
    }

    public function testWebIntegrationWithAPaidKey()
    {
        $page = $this->servePage(self::PAID_KEY);
        $this->assertStringContainsString(self::ROAD, $page, $page);
        $this->assertNoMessage($page, $page);
    }

    /**
     * The country is shown as it is, as the other values are, and the
     * page's script shows what the JSON route gives as text.
     */
    public function testWebIntegrationShowsTheCountryAsItIs()
    {
        $run = ExampleRun::serve(
            __DIR__ . '/../examples/cloud/webIntegration.php',
            ExampleRun::RESOURCE_KEY_VARIABLES,
            $this->environment(self::AMPERSAND_KEY)
        );
        $this->assertSame(200, $run->httpStatus, $run->printed());
        $this->assertStringContainsString('<dd>Trinidad &amp; Tobago</dd>', $run->output, $run->printed());
        foreach (['country', 'state', 'county', 'town'] as $name) {
            $this->assertStringContainsString(
                "document.getElementById('{$name}client').textContent = data.location.{$name};",
                $run->output,
                $run->printed()
            );
        }
    }

    /**
     * The web integration page builds its pipeline for each request and
     * keeps no copy of it in a file, because a pipeline read back from a
     * file keeps the resource key it was built with.
     */
    public function testWebIntegrationLeavesNoPipelineBehind()
    {
        foreach (self::pipelineFiles() as $stale) {
            unlink($stale);
        }

        $this->servePage(self::PAID_KEY);

        $this->assertSame([], self::pipelineFiles());
    }

    /**
     * A missing free property is held back, while a missing paid property is
     * noted. Country and JavaScript are free in Cloud V5 Basic, so a key that
     * does not return one of them does not need a paid key for it, but the
     * address properties, such as Road, are only in the Pro and Bespoke
     * Resource Keys, so a missing one is noted.
     */
    public function testFreePropertiesAreHeldBackAndPaidOnesAreNoted()
    {
        $pipeline = $this->pipelineReturning('country', 'javascript');
        $this->assertSame(
            ['Road'],
            Constants::getMissingProperties(
                $pipeline,
                ['Country', 'JavaScript', 'Road']
            )
        );
    }

    /**
     * A stand-in pipeline whose location engine lists the properties named,
     * in lower case, as the cloud service does for a resource key.
     */
    private function pipelineReturning(string ...$names): object
    {
        $element = new class (array_fill_keys($names, [])) {
            /** @var array<string, array<mixed>> */
            private array $properties;

            /** @param array<string, array<mixed>> $properties */
            public function __construct(array $properties)
            {
                $this->properties = $properties;
            }

            /** @return array<string, array<mixed>> */
            public function getProperties(): array
            {
                return $this->properties;
            }
        };

        return new class ($element) {
            private object $element;

            public function __construct(object $element)
            {
                $this->element = $element;
            }

            public function getElement(string $key): object
            {
                return $this->element;
            }
        };
    }

    /**
     * Runs a console example with the key and the stand-in as its cloud
     * service, and checks it ended successfully with Find out more.
     */
    private function runConsole(string $script, string $key): ExampleRun
    {
        $php = [];
        if ($script === 'combiningservices.php' && !class_exists(self::DEVICE_DETECTION_CLOUD)) {
            // The location package does not require device detection, so
            // its classes come from this repository's own package.
            if (!is_dir(self::DEVICE_DETECTION_SOURCE)) {
                $this->markTestSkipped('The device detection cloud package is not here.');
            }
            $php = ['-d', 'auto_prepend_file=' . __DIR__ . '/deviceDetectionAutoload.php'];
        }
        $run = ExampleRun::run(
            __DIR__ . "/../examples/cloud/{$script}",
            $php,
            ExampleRun::RESOURCE_KEY_VARIABLES,
            $this->environment($key)
        );
        $this->assertSame(0, $run->status, $run->printed());
        $run->assertEndsWithFindOutMore();

        return $run;
    }

    /**
     * Serves the web integration page with the key and the stand-in as its
     * cloud service, checks it answered with success and ended with Find
     * out more, and gives its text with the HTML entities decoded.
     */
    private function servePage(string $key): string
    {
        $run = ExampleRun::serve(
            __DIR__ . '/../examples/cloud/webIntegration.php',
            ExampleRun::RESOURCE_KEY_VARIABLES,
            $this->environment($key)
        );
        $this->assertSame(200, $run->httpStatus, $run->printed());
        $run->assertPageEndsWithFindOutMore();

        return html_entity_decode($run->output);
    }

    /**
     * Every serialized pipeline file in the examples folder, in the folders
     * below it, and beside it, as a name built without a separator lands
     * beside its folder rather than in it.
     *
     * @return string[]
     */
    private static function pipelineFiles(): array
    {
        $examples = __DIR__ . '/../examples';
        $found = array_merge(
            (array) glob($examples . '/*.pipeline'),
            (array) glob($examples . '/*/*.pipeline'),
            (array) glob(dirname($examples) . '/*.pipeline')
        );

        return array_values(array_filter($found, 'is_file'));
    }

    /**
     * @return array<string, string>
     */
    private function environment(string $key): array
    {
        return [
            Constants::RESOURCE_KEY_VARIABLE => $key,
            '_51DEGREES_CLOUD_ENDPOINT' => $this->cloud->endPoint()
        ];
    }

    /**
     * Checks the output gives no message about a paid key.
     */
    private function assertNoMessage(string $output, string $printed): void
    {
        $this->assertStringNotContainsString(Constants::NEEDS_PAID_KEY, $output, $printed);
        $this->assertStringNotContainsString('a paid Resource Key', $output, $printed);
        $this->assertStringNotContainsString('utm_term=paid-properties', $output, $printed);
    }

    /**
     * The message for Road, given by the file named, as the console
     * examples that show only Road give it.
     */
    private function message(string $content): string
    {
        return "Road needs a paid Resource Key. A Resource Key's properties " .
            'cannot be changed after it is created, so create a new Resource ' .
            'Key that includes it at ' . $this->link('configure', $content) .
            '. Some properties are only in the Pro and Bespoke Resource Keys, ' .
            'so contact us about one at ' . $this->link('contact-us', $content);
    }

    /**
     * The message for the paid location properties the web page shows,
     * given by the file named. The page shows State, County, Town and
     * Road, so with a free key it names them all.
     */
    private function webMessage(string $content): string
    {
        return 'State, County, Town, and Road need a paid Resource Key. ' .
            "A Resource Key's properties cannot be changed after it is " .
            'created, so create a new Resource Key that includes them at ' .
            $this->link('configure', $content) .
            '. Some properties are only in the Pro and Bespoke Resource Keys, ' .
            'so contact us about one at ' . $this->link('contact-us', $content);
    }

    /**
     * An address on this machine with a port nothing listens on.
     */
    private static function closedAddress(): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new \RuntimeException('No free port was found.');
        }
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return $address;
    }

    /**
     * The link the message gives to a page, tagged with the file that
     * gives it.
     */
    private function link(string $page, string $content): string
    {
        return "https://51degrees.com/{$page}?utm_source=code&utm_medium=example" .
            "&utm_campaign=51degrees-php&utm_content={$content}&utm_term=paid-properties";
    }
}
