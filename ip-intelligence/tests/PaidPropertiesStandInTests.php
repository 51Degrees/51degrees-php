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

namespace fiftyone\pipeline\ipintelligence\tests;

use fiftyone\pipeline\ipintelligence\examples\classes\ExampleConstants;
use fiftyone\pipeline\ipintelligence\examples\classes\ExampleUtils;
use fiftyone\pipeline\ipintelligence\tests\classes\ExampleRun;
use fiftyone\pipeline\ipintelligence\tests\classes\StandInCloud;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the cloud examples that ask for properties only a paid resource key
 * returns against a stand-in for the cloud service in
 * paidPropertiesStandInCloud.php, as a person runs them, the console
 * examples each in its own PHP and the pages with PHP's built-in server.
 * With a free key, each must show the properties the key does not return
 * as needing a paid key and give once the message that says what to do
 * about it, ending with a tagged link to contact us. With a paid key that
 * returns them, it must give no such message. No real key and no network
 * are needed.
 */
class PaidPropertiesStandInTests extends TestCase
{
    // The resource keys the stand-in knows: a free key, a paid key with
    // every property the examples print, and a paid key set up without
    // Areas.
    private const FREE_KEY = 'free-key';
    private const PAID_KEY = 'paid-key';
    private const PAID_KEY_WITHOUT_AREAS = 'paid-key-without-areas';
    private const PAID_KEY_WITHOUT_REGISTEREDNAME = 'paid-key-without-registeredname';

    // The properties the examples print that need a paid key, in the order
    // printed, which a free key does not return. A free key returns Country,
    // which is in Cloud V5 Basic, so only Country is left out.
    private const MISSING = 'RegisteredName, RegisteredOwner, ' .
        'RegisteredCountry, IpRangeStart, IpRangeEnd, CountryCode, ' .
        'CountryCode3, Region, State, Town, Latitude, Longitude, Areas, ' .
        'AccuracyRadiusMin, and TimeZoneOffset';

    // The same for the mixed page, which does not show Areas.
    private const MISSING_WEB_MIXED = 'RegisteredName, RegisteredOwner, ' .
        'RegisteredCountry, IpRangeStart, IpRangeEnd, CountryCode, ' .
        'CountryCode3, Region, State, Town, Latitude, Longitude, ' .
        'AccuracyRadiusMin, and TimeZoneOffset';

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

    public function testGettingStartedWithAFreeKey(): void
    {
        $run = $this->runConsole('cloud/gettingstarted-console.php', self::FREE_KEY);
        $this->assertStringContainsString(
            "\tIpRangeStart: " . ExampleUtils::NEEDS_PAID_KEY . "\n",
            $run->output,
            $run->printed()
        );
        $this->assertMessage($run->output, self::MISSING, 'examples-classes-gettingstartedconsolecloud.php', $run->printed());
    }

    public function testGettingStartedWithAPaidKey(): void
    {
        $run = $this->runConsole('cloud/gettingstarted-console.php', self::PAID_KEY);
        $this->assertStringContainsString("\tIpRangeStart: IpRangeStart value\n", $run->output, $run->printed());
        $this->assertNoMessage($run->output, $run->printed());
    }

    public function testGettingStartedWithAPaidKeyWithoutAreas(): void
    {
        $run = $this->runConsole('cloud/gettingstarted-console.php', self::PAID_KEY_WITHOUT_AREAS);
        $this->assertStringContainsString(
            "\tAreas: " . ExampleUtils::NEEDS_PAID_KEY . "\n",
            $run->output,
            $run->printed()
        );
        $this->assertMessage(
            $run->output,
            'Areas',
            'examples-classes-gettingstartedconsolecloud.php',
            $run->printed()
        );
    }

    public function testGettingStartedNotesARegistrationPropertyOnItsOwn(): void
    {
        // RegisteredName is only in the Pro and Bespoke Resource Keys, so a
        // key whose one missing property is RegisteredName still needs a paid
        // Resource Key, and the example notes it.
        $run = $this->runConsole('cloud/gettingstarted-console.php', self::PAID_KEY_WITHOUT_REGISTEREDNAME);
        $this->assertStringContainsString(
            "\tRegisteredName: " . ExampleUtils::NEEDS_PAID_KEY . "\n",
            $run->output,
            $run->printed()
        );
        $this->assertMessage($run->output, 'RegisteredName', 'examples-classes-gettingstartedconsolecloud.php', $run->printed());
    }

    public function testGetAllPropertiesWithAFreeKey(): void
    {
        $run = $this->runConsole('cloud/getallproperties-console.php', self::FREE_KEY);
        $this->assertMessage($run->output, self::MISSING, 'examples-classes-getallpropertiesconsolecloud.php', $run->printed());
    }

    public function testGetAllPropertiesWithAPaidKey(): void
    {
        $run = $this->runConsole('cloud/getallproperties-console.php', self::PAID_KEY);
        $this->assertNoMessage($run->output, $run->printed());
    }

    public function testMixedWithAFreeKey(): void
    {
        $run = $this->runConsole('cloud/mixed/gettingstarted-console.php', self::FREE_KEY);
        $this->assertStringContainsString(
            "\tIpRangeStart: " . ExampleUtils::NEEDS_PAID_KEY . "\n",
            $run->output,
            $run->printed()
        );
        $this->assertMessage($run->output, self::MISSING, 'examples-classes-mixedconsolecloud.php', $run->printed());
    }

    public function testMixedWithAPaidKey(): void
    {
        $run = $this->runConsole('cloud/mixed/gettingstarted-console.php', self::PAID_KEY);
        $this->assertNoMessage($run->output, $run->printed());
    }

    public function testWebWithAFreeKey(): void
    {
        $page = $this->servePage('cloud/web/index.php', self::FREE_KEY);
        $this->assertPageMessage($page, self::MISSING, 'examples-cloud-web-index.php');
    }

    public function testWebWithAPaidKey(): void
    {
        $page = $this->servePage('cloud/web/index.php', self::PAID_KEY);
        $this->assertNoMessage($page, $page);
    }

    public function testWebMixedWithAFreeKey(): void
    {
        $page = $this->servePage('cloud/web-mixed/index.php', self::FREE_KEY);
        $this->assertPageMessage($page, self::MISSING_WEB_MIXED, 'examples-cloud-web-mixed-index.php');
    }

    public function testWebMixedWithAPaidKey(): void
    {
        $page = $this->servePage('cloud/web-mixed/index.php', self::PAID_KEY);
        $this->assertNoMessage($page, $page);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function consoleExamples(): array
    {
        return [
            'gettingstarted' => ['cloud/gettingstarted-console.php'],
            'getallproperties' => ['cloud/getallproperties-console.php'],
            'metadata' => ['cloud/metadata-console.php'],
            'mixed' => ['cloud/mixed/gettingstarted-console.php'],
        ];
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
    public function testAnUnreachableCloudDoesNotPrintTheKey(string $script): void
    {
        $key = 'key-that-must-not-be-printed';
        $run = ExampleRun::run(
            __DIR__ . "/../examples/{$script}",
            [],
            ExampleRun::RESOURCE_KEY_VARIABLES,
            [
                '_51DEGREES_RESOURCE_KEY' => $key,
                '_51DEGREES_CLOUD_ENDPOINT' => 'http://' . self::closedAddress() . '/api/v4/',
            ]
        );
        $this->assertSame(1, $run->status, $run->printed());
        $this->assertStringContainsString('The example stopped. ', $run->errors, $run->printed());
        $this->assertStringContainsString(ExampleUtils::KEY_HIDDEN, $run->errors, $run->printed());
        $this->assertStringNotContainsString($key, $run->output . $run->errors, $run->printed());
        $run->assertEndsWithFindOutMore();
    }

    /**
     * The message names one property as needing a paid key, and two or
     * more as needing one, with "it" or "them" to match.
     */
    public function testThePaidPropertiesMessageNamesTheMissingProperties(): void
    {
        $this->assertStringStartsWith(
            "Town needs a paid Resource Key. A Resource Key's properties cannot be changed",
            ExampleUtils::getPaidPropertiesMessage(['Town'], __FILE__)
        );
        $this->assertStringStartsWith(
            "Region and Town need a paid Resource Key. A Resource Key's properties cannot be changed",
            ExampleUtils::getPaidPropertiesMessage(['Region', 'Town'], __FILE__)
        );
        $this->assertSame(
            ['RegisteredName', 'Town'],
            ExampleUtils::getMissingPaidProperties(
                new class () {
                    /** @return array<string, array<string, string>> */
                    public function getProperties(): array
                    {
                        return ['country' => []];
                    }
                },
                ['Country', 'RegisteredName', 'Town']
            ),
            'A property the key does not return needs a paid key, whichever it is.'
        );
        $this->assertSame(
            ['Town'],
            ExampleUtils::getMissingPaidProperties(
                new class () {
                    /** @return array<string, array<string, string>> */
                    public function getProperties(): array
                    {
                        return [];
                    }
                },
                ['Country', 'Town']
            ),
            'Country is free, so a missing Country is held back while Town is noted.'
        );
    }

    /**
     * Runs a console example with the key and the stand-in as its cloud
     * service, and checks it ended successfully with Find out more.
     */
    private function runConsole(string $script, string $key): ExampleRun
    {
        $run = ExampleRun::run(
            __DIR__ . "/../examples/{$script}",
            [],
            ExampleRun::RESOURCE_KEY_VARIABLES,
            $this->environment($key)
        );
        $this->assertSame(0, $run->status, $run->printed());
        $run->assertEndsWithFindOutMore();

        return $run;
    }

    /**
     * Serves a page with the key and the stand-in as its cloud service,
     * checks it answered with success and ended with Find out more, and
     * gives its text with the HTML entities decoded.
     */
    private function servePage(string $script, string $key): string
    {
        $run = ExampleRun::serve(
            __DIR__ . "/../examples/{$script}",
            ExampleRun::RESOURCE_KEY_VARIABLES,
            $this->environment($key)
        );
        $this->assertSame(200, $run->httpStatus, $run->printed());
        $run->assertPageEndsWithFindOutMore();

        // The page encodes quotes with ENT_QUOTES. The flags are given because
        // PHP 8.0 does not decode &#039; by default, and 8.1 and later do.
        return html_entity_decode($run->output, ENT_QUOTES | ENT_HTML401, 'UTF-8');
    }

    /**
     * @return array<string, string>
     */
    private function environment(string $key): array
    {
        return [
            '_51DEGREES_RESOURCE_KEY' => $key,
            '_51DEGREES_CLOUD_ENDPOINT' => $this->cloud->endPoint(),
        ];
    }

    /**
     * Checks the console output holds the message once, on a line of its
     * own before Find out more, ending with a contact link that follows
     * the convention.
     */
    private function assertMessage(string $output, string $missing, string $content, string $printed): void
    {
        $lines = explode("\n", $output);
        $said = array_values(array_filter($lines, static function (string $line): bool {
            return strpos($line, "a paid Resource Key. A Resource Key's") !== false;
        }));
        $this->assertCount(1, $said, $printed);
        $this->assertSame($this->message($missing, $content), $said[0], $printed);
        $this->assertMatchesRegularExpression(self::CONTACT_LINK, $said[0], $printed);
        $this->assertLessThan(
            strrpos($output, ExampleRun::HEADING),
            strpos($output, $said[0]),
            $printed
        );
    }

    /**
     * Checks the page shows the properties as needing a paid key, and the
     * message once, as a paragraph ending with a contact link.
     */
    private function assertPageMessage(string $page, string $missing, string $content): void
    {
        $this->assertStringContainsString(ExampleUtils::NEEDS_PAID_KEY, $page, $page);
        $this->assertSame(1, substr_count($page, "a paid Resource Key. A Resource Key's"), $page);
        $found = preg_match('~<p class="c-eg-message__text">(.*?)</p>~s', $page, $paragraph);
        $this->assertSame(1, $found, $page);
        $text = strip_tags($paragraph[1]);
        $this->assertSame($this->message($missing, $content), $text, $page);
        $this->assertMatchesRegularExpression(self::CONTACT_LINK, $text, $page);
        $this->assertStringEndsWith(
            '">' . $this->link('contact-us', $content) . '</a>',
            $paragraph[1],
            $page
        );
    }

    /**
     * Checks the output gives no message about a paid key.
     */
    private function assertNoMessage(string $output, string $printed): void
    {
        $this->assertStringNotContainsString(ExampleUtils::NEEDS_PAID_KEY, $output, $printed);
        $this->assertStringNotContainsString('a paid Resource Key', $output, $printed);
        $this->assertStringNotContainsString('utm_term=paid-properties', $output, $printed);
    }

    /**
     * The message for the properties, given by the file named.
     */
    private function message(string $missing, string $content): string
    {
        $one = strpos($missing, ' ') === false;

        return $missing . ($one ? ' needs' : ' need') . ' a paid Resource Key. ' .
            "A Resource Key's properties cannot be changed after it is " .
            'created, so create a new Resource Key that includes ' .
            ($one ? 'it' : 'them') . ' at ' . $this->link('configure', $content) .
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
