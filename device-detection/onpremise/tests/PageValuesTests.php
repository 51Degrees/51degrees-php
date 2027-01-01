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

namespace fiftyone\pipeline\devicedetection\tests;

use PHPUnit\Framework\TestCase;

/**
 * The getting started web example's page shows each value as it is. The
 * page is filled from stand-ins for the engine and its results, so no data
 * file is needed.
 */
class PageValuesTests extends TestCase
{
    /** The properties the page shows. */
    private const PROPERTIES = [
        'hardwarevendor', 'hardwarename', 'devicetype', 'platformvendor',
        'platformname', 'platformversion', 'browservendor', 'browsername',
        'browserversion', 'screenpixelswidth', 'screenpixelsheight', 'deviceid'
    ];

    public function testPageShowsEachValueAsItIs()
    {
        $device = new \stdClass();
        foreach (self::PROPERTIES as $name) {
            $device->{$name} = (object) ['hasValue' => true, 'value' => 'Smith & Sons'];
        }
        $flowData = (object) [
            'device' => $device,
            'evidence' => self::answering(['getAll' => []]),
            'pipeline' => self::answering(['getElement' => (object) ['engine' => self::engine()]])
        ];
        $page = '';
        $output = function ($text) use (&$page) {
            $page .= $text;
        };

        ob_start();
        try {
            include __DIR__ . '/../examples/onpremise/static/page.php';
        } finally {
            ob_end_clean();
        }

        $this->assertSame(count(self::PROPERTIES), substr_count($page, 'Smith &amp; Sons'), $page);
    }

    /**
     * An engine with the properties the page shows and a data file of
     * today.
     */
    private static function engine(): object
    {
        $properties = new class (self::PROPERTIES) {
            /** @var string[] */
            private $names;

            /** @param string[] $names */
            public function __construct(array $names)
            {
                $this->names = $names;
            }

            public function getSize(): int
            {
                return count($this->names);
            }

            public function getByIndex(int $index): object
            {
                $name = $this->names[$index];

                return new class ($name) {
                    /** @var string */
                    private $name;

                    public function __construct(string $name)
                    {
                        $this->name = $name;
                    }

                    public function getName(): string
                    {
                        return $this->name;
                    }
                };
            }
        };

        return self::answering([
            'getMetaData' => self::answering(['getProperties' => $properties]),
            'getProduct' => 'Enterprise',
            'getPublishedTime' => self::answering([
                'getMonth' => (int) date('n'),
                'getDay' => (int) date('j'),
                'getYear' => (int) date('Y')
            ])
        ]);
    }

    /**
     * An object that answers each method named with the value given.
     *
     * @param array<string, mixed> $answers
     */
    private static function answering(array $answers): object
    {
        return new class ($answers) {
            /** @var array<string, mixed> */
            private $answers;

            /** @param array<string, mixed> $answers */
            public function __construct(array $answers)
            {
                $this->answers = $answers;
            }

            /**
             * @param array<mixed> $arguments
             * @return mixed
             */
            public function __call(string $name, array $arguments)
            {
                return $this->answers[$name];
            }
        };
    }
}
