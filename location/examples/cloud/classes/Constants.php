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



namespace fiftyone\pipeline\geolocation\examples\cloud\classes;

use fiftyone\pipeline\core\Pipeline;

class Constants
{
    // The environment variable the examples read the resource key from.
    const RESOURCE_KEY_VARIABLE = '_51DEGREES_RESOURCE_KEY';

    /**
     * The environment variable read for the resource key when
     * RESOURCE_KEY_VARIABLE is not set or is empty.
     *
     * @deprecated use {@see Constants::RESOURCE_KEY_VARIABLE}
     */
    const RESOURCE_KEY_ENV_VAR = 'resource_key';

    // What an example shows in place of a property that only a paid
    // resource key returns, when the key in use does not return it.
    public const NEEDS_PAID_KEY = 'needs a paid Resource Key';

    // A location property that only a paid resource key returns, which the
    // examples ask for to show what a paid key adds. A free key returns the
    // country, and the address, such as the road, needs a paid one.
    public const PAID_PROPERTY = 'Road';

    // The properties a free Cloud V5 Basic resource key returns, in lower
    // case. A missing one of these does not need a paid resource key, so the
    // examples do not flag it. The address properties, such as the road, are
    // only in the Pro and Bespoke resource keys.
    public const FREE_PROPERTIES = ['country', 'javascript'];

    // Shown in place of the resource key in anything an example prints or
    // logs. A key is never printed, only whether one is set.
    public const KEY_HIDDEN = '(the resource key that is set)';

    // The utm_term of the links given when the resource key does not
    // return properties that need a paid one.
    private const PAID_PROPERTIES_TERM = 'paid-properties';

    // The repository every example lists under "Find out more".
    private const FIND_OUT_MORE_REPOSITORIES = [
        'This example' =>
            'https://github.com/51Degrees/51degrees-php/tree/main/location'
    ];

    // The 51degrees.com pages every example lists under "Find out more",
    // each with the utm_term its link carries.
    private const FIND_OUT_MORE_PAGES = [
        'Location' => ['geolocation', 'find-out-more-location'],
        'Resource keys' => [
            'documentation/_services__cloud__resource_keys.html',
            'find-out-more-resource-keys'
        ],
        'Pricing' => ['pricing', 'find-out-more-pricing'],
        'Contact us' => ['contact-us', 'find-out-more-contact']
    ];

    /**
     * A link to a page on 51degrees.com, tagged as printed by an example so
     * that a visit can be traced to the example that prompted it.
     *
     * @param string $page The page's path, such as contact-us
     * @param string $exampleFile The example's file, __FILE__
     * @param string $term Where in the example the link is
     * @return string
     */
    public static function getTaggedLink($page, $exampleFile, $term)
    {
        return 'https://51degrees.com/' .
            "{$page}?utm_source=code&utm_medium=example" .
            '&utm_campaign=51degrees-php&utm_content=' .
            self::getContentSlug($exampleFile) . "&utm_term={$term}";
    }

    /**
     * The "Find out more" section every example ends with, as text, giving
     * the person running it the links to follow up.
     *
     * @param string $exampleFile The example's file, __FILE__
     * @return string
     */
    public static function getFindOutMore($exampleFile)
    {
        $lines = ['', 'Find out more', '-------------'];
        foreach (self::FIND_OUT_MORE_REPOSITORIES as $label => $url) {
            $lines[] = "{$label}: {$url}";
        }
        foreach (self::FIND_OUT_MORE_PAGES as $label => [$page, $term]) {
            $lines[] = "{$label}: " .
                self::getTaggedLink($page, $exampleFile, $term);
        }

        return implode("\n", $lines);
    }

    /**
     * The "Find out more" section for the end of a web page.
     *
     * @param string $exampleFile The page's file, __FILE__
     * @return string
     */
    public static function getFindOutMoreHtml($exampleFile)
    {
        $items = '';
        foreach (self::FIND_OUT_MORE_REPOSITORIES as $label => $url) {
            $url = htmlspecialchars($url);
            $items .= "        <li>{$label}: <a href=\"{$url}\">{$url}</a></li>\n";
        }
        foreach (self::FIND_OUT_MORE_PAGES as $label => [$page, $term]) {
            $url = htmlspecialchars(
                self::getTaggedLink($page, $exampleFile, $term)
            );
            $items .= "        <li><a href=\"{$url}\">{$label}</a></li>\n";
        }

        return "<div id=\"find-out-more\">\n" .
            "    <h3>Find out more</h3>\n" .
            "    <ul>\n{$items}    </ul>\n</div>\n";
    }

    /**
     * Writes the "Find out more" section, as text from the command line and
     * as HTML from a web server.
     *
     * @param string $exampleFile The example's file, __FILE__
     */
    public static function printFindOutMore($exampleFile)
    {
        echo php_sapi_name() === 'cli'
            ? self::getFindOutMore($exampleFile) . "\n"
            : self::getFindOutMoreHtml($exampleFile);
    }

    /**
     * The text with the resource key replaced by KEY_HIDDEN. The cloud
     * service's errors carry the address of the request, which holds the
     * key.
     *
     * @param string $text
     * @param string $key The resource key in use
     * @return string
     */
    public static function withoutKey($text, $key)
    {
        return $key === '' ? $text : str_replace($key, self::KEY_HIDDEN, $text);
    }

    /**
     * Makes an error that ends the example, such as the cloud service
     * being out of reach, say what went wrong without the resource key.
     * From the command line the message goes to standard error, followed
     * by the "Find out more" section, and the example ends with status 1.
     * From a web server the message goes to the server's log, and the page
     * says only that the example stopped.
     *
     * @param string $key The resource key in use
     * @param string $exampleFile The example's file, __FILE__
     */
    public static function hideKeyInErrors($key, $exampleFile)
    {
        set_exception_handler(function ($error) use ($key, $exampleFile) {
            $message = 'The example stopped. ' . get_class($error) . ': ' .
                self::withoutKey($error->getMessage(), $key);
            if (php_sapi_name() === 'cli') {
                fwrite(STDERR, $message . PHP_EOL);
                self::printFindOutMore($exampleFile);
                exit(1);
            }
            error_log($message);
            http_response_code(500);
            echo "<p>The example stopped. The server's log says why.</p>" . PHP_EOL;
            self::printFindOutMore($exampleFile);
        });
    }

    /**
     * The properties among those named that need a paid resource key and
     * that the key in use does not return. The location engine's properties
     * are the ones the cloud service lists for the key. The FREE_PROPERTIES
     * are held back, so a missing free property is not treated as needing a
     * paid key.
     *
     * @param Pipeline $pipeline
     * @param string[] $names The property names, in any case
     * @return string[] The names the key does not return, as given
     */
    public static function getMissingProperties($pipeline, $names)
    {
        $properties = array_change_key_case(
            $pipeline->getElement('location')->getProperties()
        );

        return array_values(array_filter($names, function ($name) use ($properties) {
            return !in_array(strtolower($name), self::FREE_PROPERTIES, true)
                && !array_key_exists(strtolower($name), $properties);
        }));
    }

    /**
     * Format a property that only a paid resource key returns for display,
     * or say that it needs one when the key in use does not return it. The
     * value is only read when the key returns the property.
     *
     * @param Pipeline $pipeline
     * @param mixed $location The location results
     * @param string $name The property name
     * @return string
     */
    public static function getPaidValue($pipeline, $location, $name)
    {
        if (self::getMissingProperties($pipeline, [$name]) !== []) {
            return self::NEEDS_PAID_KEY;
        }

        $value = $location->{strtolower($name)};

        return $value->hasValue
            ? (string) $value->value
            : 'Unknown (' . $value->noValueMessage . ')';
    }

    /**
     * The message an example gives once when the resource key does not
     * return properties that need a paid one. A resource key's properties
     * cannot be changed after it is created, so the message says to create a
     * new one that includes them, and gives the link to contact us, because
     * the address properties are only in the Pro and Bespoke resource keys.
     *
     * @param string[] $missing The properties the key does not return
     * @param string $exampleFile The example's file, __FILE__
     * @return string
     */
    public static function getPaidPropertiesMessage($missing, $exampleFile)
    {
        $last = array_pop($missing);
        if ($missing === []) {
            $names = "{$last} needs";
            $them = 'it';
        } else {
            $names = implode(', ', $missing) .
                (count($missing) > 1 ? ',' : '') . " and {$last} need";
            $them = 'them';
        }

        return "{$names} a paid Resource Key. A Resource Key's properties " .
            'cannot be changed after it is created, so create a new Resource ' .
            "Key that includes {$them} at " .
            self::getTaggedLink(
                'configure',
                $exampleFile,
                self::PAID_PROPERTIES_TERM
            ) .
            '. Some properties are only in the Pro and Bespoke Resource Keys, ' .
            'so contact us about one at ' .
            self::getTaggedLink(
                'contact-us',
                $exampleFile,
                self::PAID_PROPERTIES_TERM
            );
    }

    /**
     * Writes the message for the properties the resource key does not
     * return, as a line of text from the command line and as a paragraph
     * whose links can be followed from a web server.
     *
     * @param string[] $missing The properties the key does not return
     * @param string $exampleFile The example's file, __FILE__
     */
    public static function printPaidPropertiesMessage($missing, $exampleFile)
    {
        $message = self::getPaidPropertiesMessage($missing, $exampleFile);

        echo php_sapi_name() === 'cli'
            ? $message . PHP_EOL
            : '<p>' . preg_replace(
                '~https://51degrees\.com/[^\s<]*[^\s<.]~',
                '<a href="$0">$0</a>',
                htmlspecialchars($message)
            ) . '</p>' . PHP_EOL;
    }

    /**
     * A line break, being a new line from the command line and an HTML line
     * break from a web server, so that an example reads well run either way.
     *
     * @return string
     */
    public static function lineBreak()
    {
        return php_sapi_name() === 'cli' ? PHP_EOL : '<br/>' . PHP_EOL;
    }

    /**
     * The example's path from the package's folder, in lower case with a
     * hyphen for each folder separator, such as
     * examples-cloud-gettingstarted.php.
     *
     * @param string $exampleFile The example's file
     * @return string
     */
    private static function getContentSlug($exampleFile)
    {
        $path = str_replace('\\', '/', $exampleFile);
        $at = strrpos($path, '/examples/');
        $path = $at === false ? basename($path) : substr($path, $at + 1);

        return strtolower(str_replace('/', '-', $path));
    }
}